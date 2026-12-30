<?php

declare(strict_types=1);

/**
 * Prépare la position de chaque rue (config/street-points.tsv), pour vérifier
 * qu'une adresse trouvée sur la carte est bien dans la bonne commune.
 *
 * Source : BeST Address (BOSA, données ouvertes), fichier Wallonie :
 *   https://opendata.bosa.be/download/best/openaddress-bewal.zip
 *
 * Usage :
 *   php -d memory_limit=1G bin/street-points.php openaddress-bewal.csv > config/street-points.tsv
 *
 * Une ligne par rue et par code postal : code postal, nom simplifié, latitude,
 * longitude (une vraie adresse, au milieu de la rue) et distance de la maison
 * la plus éloignée en mètres. La ligne « * » décrit tout le code postal.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Keepnew\Geo\Distance;
use Keepnew\Geo\StreetPoints;

$in = $argc > 1 ? @fopen($argv[1], 'rb') : false;
$head = $in !== false ? fgetcsv($in, 0, ',', '"', '') : false;
$col = is_array($head) ? array_flip($head) : [];
if ($in === false || !isset($col['EPSG:4326_lat'], $col['EPSG:4326_lon'], $col['postcode'], $col['status'], $col['streetname_fr'], $col['streetname_de'])) {
    fwrite(STDERR, "Usage : php -d memory_limit=1G bin/street-points.php openaddress-bewal.csv > config/street-points.tsv\n");
    exit(1);
}

/** @var array<string, array<string, list<array{0:float, 1:float}>>> $points */
$points = [];
while (($r = fgetcsv($in, 0, ',', '"', '')) !== false) {
    $postal = (string) ($r[$col['postcode']] ?? '');
    $lat = (float) ($r[$col['EPSG:4326_lat']] ?? 0);
    $lng = (float) ($r[$col['EPSG:4326_lon']] ?? 0);
    // Provinces couvertes seulement ; coordonnées absentes ou fausses écartées.
    if (($r[$col['status']] ?? '') !== 'current' || !preg_match('/^(4\d{3}|5\d{3}|6[6-9]\d{2})$/', $postal)
        || $lat < 49.4 || $lat > 51.6 || $lng < 2.5 || $lng > 6.5) {
        continue;
    }
    foreach (array_unique([StreetPoints::normalize((string) $r[$col['streetname_fr']]), StreetPoints::normalize((string) $r[$col['streetname_de']])]) as $name) {
        if ($name !== '') {
            $points[$postal][$name][] = [$lat, $lng];
        }
    }
}
fclose($in);

/** @param list<array{0:float, 1:float}> $list @return array{0:float, 1:float, 2:int} */
$middle = static function (array $list): array {
    $lats = array_column($list, 0);
    $lngs = array_column($list, 1);
    sort($lats);
    sort($lngs);
    $half = intdiv(count($list), 2);
    [$la, $ln] = [$lats[$half], $lngs[$half]];
    // La vraie adresse la plus proche du milieu : toujours dans la rue.
    $best = $list[0];
    foreach ($list as $p) {
        if (($p[0] - $la) ** 2 + 0.4 * ($p[1] - $ln) ** 2 < ($best[0] - $la) ** 2 + 0.4 * ($best[1] - $ln) ** 2) {
            $best = $p;
        }
    }
    $far = array_map(static fn (array $p): float => Distance::haversineKm($p[0], $p[1], $best[0], $best[1]) * 1000, $list);
    sort($far);
    // Une adresse mal placée dans le registre ne doit pas agrandir la rue :
    // au-delà de 4 fois la distance de la plupart des maisons, elle est ignorée.
    $most = $far[(int) floor(0.9 * (count($far) - 1))];
    $kept = array_filter($far, static fn (float $d): bool => $d <= max(500.0, 4 * $most));

    return [$best[0], $best[1], (int) ceil(max($kept))];
};

ksort($points, SORT_STRING);
echo "# Position des rues. Source : BeST Address (BOSA, données ouvertes). Produit par bin/street-points.php, ne pas modifier à la main.\n";
$n = 0;
foreach ($points as $postal => $streets) {
    vprintf("%s\t*\t%.5f\t%.5f\t%d\n", [$postal, ...$middle(array_merge(...array_values($streets)))]);
    ksort($streets, SORT_STRING);
    foreach ($streets as $name => $list) {
        vprintf("%s\t%s\t%.5f\t%.5f\t%d\n", [$postal, $name, ...$middle($list)]);
        $n++;
    }
}
echo ltrim(StreetPoints::END, "\n");
fwrite(STDERR, count($points) . " codes postaux, $n rues\n");
