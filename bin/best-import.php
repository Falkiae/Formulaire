<?php

declare(strict_types=1);

/**
 * Prépare l'import des adresses belges (BeST Address) pour phpMyAdmin.
 *
 * Source : fichier « openaddress-bewal.csv » (Wallonie) publié par BOSA :
 *   https://opendata.bosa.be/download/best/openaddress-bewal.zip
 *
 * Usage :
 *   php bin/best-import.php chemin/openaddress-bewal.csv \
 *       > database/geo/best-liege-namur-luxembourg.sql
 *
 * Seules les provinces couvertes sont gardées : Liège (4000-4999),
 * Namur (5000-5999) et Luxembourg (6600-6999). Le fichier produit remplace
 * entièrement le contenu des tables geo_localities et geo_streets : on le
 * réimporte tel quel pour mettre la liste à jour (quelques fois par an).
 */

if ($argc < 2 || !is_readable($argv[1])) {
    fwrite(STDERR, "Usage : php bin/best-import.php openaddress-bewal.csv > sortie.sql\n");
    exit(1);
}

/** Codes postaux des trois provinces couvertes. */
function inCoveredProvinces(int $postal): bool
{
    return ($postal >= 4000 && $postal <= 5999) || ($postal >= 6600 && $postal <= 6999);
}

/** Nettoie un nom (« Liège_ » existe dans la source). */
function clean(string $s): string
{
    $s = preg_replace('/\s+/u', ' ', trim($s)) ?? '';

    return rtrim($s, " _");
}

/**
 * Clé de comparaison insensible à la casse et aux accents, comme la
 * collation de la base : deux noms qui ne diffèrent que par là sont un seul.
 */
function sameKey(string $s): string
{
    $s = mb_strtolower($s, 'UTF-8');
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);

    return $t !== false ? $t : $s;
}

$in = fopen($argv[1], 'rb');
$head = fgetcsv($in, 0, ',', '"', '');
$col = array_flip($head);
foreach (['postcode', 'postname_fr', 'municipality_name_fr', 'municipality_name_de', 'streetname_fr', 'streetname_de', 'streetname_nl', 'status'] as $c) {
    if (!isset($col[$c])) {
        fwrite(STDERR, "Colonne manquante dans le fichier : $c\n");
        exit(1);
    }
}

/** @var array<string, array<string, array{name:string, municipality:string, n:int}>> $localities */
$localities = [];
/** @var array<string, array<string, array{name:string, n:int, loc:array<string,int>}>> $streets */
$streets = [];
$rows = 0;

while (($r = fgetcsv($in, 0, ',', '"', '')) !== false) {
    $postal = (int) ($r[$col['postcode']] ?? 0);
    if (!inCoveredProvinces($postal) || ($r[$col['status']] ?? '') !== 'current') {
        continue;
    }
    $rows++;
    $pc = (string) $postal;
    $municipality = clean($r[$col['municipality_name_fr']] ?: $r[$col['municipality_name_de']]);
    $locality = clean($r[$col['postname_fr']] ?: $municipality);
    if ($locality === '') {
        continue;
    }
    $lk = sameKey($locality);
    $localities[$pc][$lk] ??= ['name' => $locality, 'municipality' => $municipality, 'n' => 0];
    $localities[$pc][$lk]['n']++;

    $street = clean($r[$col['streetname_fr']] ?: ($r[$col['streetname_de']] ?: $r[$col['streetname_nl']]));
    if ($street === '') {
        continue;
    }
    $sk = sameKey($street);
    $streets[$pc][$sk] ??= ['name' => $street, 'n' => 0, 'loc' => []];
    $streets[$pc][$sk]['n']++;
    $streets[$pc][$sk]['loc'][$locality] = ($streets[$pc][$sk]['loc'][$locality] ?? 0) + 1;
}
fclose($in);

// Localités marginales (quelques adresses rattachées par erreur à un code
// postal voisin) : écartées, sauf si c'est la seule du code postal.
foreach ($localities as $pc => $list) {
    $total = array_sum(array_column($list, 'n'));
    foreach ($list as $k => $l) {
        if (count($list) > 1 && $l['n'] < 10 && $l['n'] < $total * 0.02) {
            unset($localities[$pc][$k]);
        }
    }
}

$q = static fn (string $s): string => "'" . str_replace(["\\", "'"], ["\\\\", "''"], $s) . "'";
$out = [];
$out[] = '-- Adresses belges : provinces de Liège, Namur et Luxembourg.';
$out[] = '-- Source : BeST Address (BOSA, données ouvertes), fichier openaddress-bewal.';
$out[] = '-- Généré le ' . date('d/m/Y') . ' par bin/best-import.php. Remplace tout le contenu';
$out[] = '-- des tables geo_localities et geo_streets (migration 010 requise).';
$out[] = '';
$out[] = 'SET NAMES utf8mb4;';
$out[] = 'DELETE FROM geo_streets;';
$out[] = 'DELETE FROM geo_localities;';
$out[] = '';

$batch = static function (string $table, string $cols, array $values) use (&$out): void {
    foreach (array_chunk($values, 500) as $chunk) {
        $out[] = "INSERT IGNORE INTO $table ($cols) VALUES\n" . implode(",\n", $chunk) . ';';
    }
};

$locRows = [];
$nLoc = 0;
ksort($localities);
foreach ($localities as $pc => $list) {
    foreach ($list as $l) {
        $locRows[] = '(' . $q((string) $pc) . ',' . $q($l['name']) . ',' . $q($l['municipality']) . ',' . $l['n'] . ')';
        $nLoc++;
    }
}
$batch('geo_localities', 'postal_code, name, municipality, address_count', $locRows);

$stRows = [];
$nSt = 0;
ksort($streets);
foreach ($streets as $pc => $list) {
    foreach ($list as $s) {
        arsort($s['loc']);
        $stRows[] = '(' . $q((string) $pc) . ',' . $q($s['name']) . ',' . $q((string) array_key_first($s['loc'])) . ',' . $s['n'] . ')';
        $nSt++;
    }
}
$batch('geo_streets', 'postal_code, name, locality, address_count', $stRows);

$info = date('Y-m-d') . " · $nLoc localités · $nSt rues";
$out[] = '';
$out[] = 'DELETE FROM settings WHERE `key` = \'geo.best_version\';';
$out[] = 'INSERT INTO settings (`key`, `value`, value_type, `group`, label, is_secret) VALUES '
    . "('geo.best_version', " . $q($info) . ", 'string', 'integrations', 'Adresses BeST : version importée', 0);";
$out[] = '';

echo implode("\n", $out);
fwrite(STDERR, "$rows adresses lues · $nLoc localités · $nSt rues\n");
