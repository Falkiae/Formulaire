<?php

declare(strict_types=1);

/**
 * Prépare la position de chaque code postal belge (config/postal-points.php).
 *
 * Sert à estimer la route quand on ne connaît que le code postal : le client
 * qui réserve en ligne choisit son créneau avant de donner son adresse.
 *
 * Source : BeST Address (BOSA, données ouvertes), un fichier par région :
 *   https://opendata.bosa.be/download/best/openaddress-bewal.zip  (Wallonie)
 *   https://opendata.bosa.be/download/best/openaddress-bevlg.zip  (Flandre)
 *   https://opendata.bosa.be/download/best/openaddress-bebru.zip  (Bruxelles)
 *
 * Usage :
 *   php bin/postal-points.php openaddress-bewal.csv openaddress-bevlg.csv \
 *       openaddress-bebru.csv > config/postal-points.php
 *
 * La position d'un code postal est la moyenne de ses adresses : l'endroit où
 * les gens habitent, pas le milieu des champs.
 */

if ($argc < 2) {
    fwrite(STDERR, "Usage : php bin/postal-points.php fichier.csv [fichier.csv ...] > config/postal-points.php\n");
    exit(1);
}

/** @var array<string, array{lat:float, lng:float, n:int}> $sums */
$sums = [];

foreach (array_slice($argv, 1) as $path) {
    $in = @fopen($path, 'rb');
    $head = $in !== false ? fgetcsv($in, 0, ',', '"', '') : false;
    $col = is_array($head) ? array_flip($head) : [];
    if ($in === false || !isset($col['EPSG:4326_lat'], $col['EPSG:4326_lon'], $col['postcode'], $col['status'])) {
        fwrite(STDERR, "Fichier illisible ou colonne manquante : $path\n");
        exit(1);
    }
    while (($r = fgetcsv($in, 0, ',', '"', '')) !== false) {
        $postal = (string) ($r[$col['postcode']] ?? '');
        $lat = (float) ($r[$col['EPSG:4326_lat']] ?? 0);
        $lng = (float) ($r[$col['EPSG:4326_lon']] ?? 0);
        // Hors de Belgique : coordonnées absentes ou fausses.
        if (($r[$col['status']] ?? '') !== 'current' || !preg_match('/^[1-9]\d{3}$/', $postal)
            || $lat < 49.4 || $lat > 51.6 || $lng < 2.5 || $lng > 6.5) {
            continue;
        }
        $sums[$postal] ??= ['lat' => 0.0, 'lng' => 0.0, 'n' => 0];
        $sums[$postal]['lat'] += $lat;
        $sums[$postal]['lng'] += $lng;
        $sums[$postal]['n']++;
    }
    fclose($in);
}

ksort($sums, SORT_STRING);

echo "<?php\n\ndeclare(strict_types=1);\n\n";
echo "// Position de chaque code postal belge : [latitude, longitude].\n";
echo "// Source : BeST Address (BOSA, données ouvertes). Fichier produit par\n";
echo "// bin/postal-points.php, ne pas modifier à la main.\n\nreturn [\n";
foreach ($sums as $postal => $s) {
    printf("    '%s' => [%.4f, %.4f],\n", $postal, $s['lat'] / $s['n'], $s['lng'] / $s['n']);
}
echo "];\n";
fwrite(STDERR, count($sums) . " codes postaux\n");
