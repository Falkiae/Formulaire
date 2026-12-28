<?php

declare(strict_types=1);

namespace Keepnew\Geo;

/**
 * Estimation du trajet sans aucun service externe : distance à vol d'oiseau
 * (haversine), allongée d'un facteur de détour, puis convertie en temps.
 *
 * Plus le trajet est long, plus il passe par de grands axes : les premiers
 * kilomètres sont comptés en ville, les suivants sur route, le reste sur
 * autoroute. Une vitesse unique rendait Visé–Namur deux fois trop long.
 *
 * Dernier recours du planning : volontairement un peu prudente, sans viser la
 * précision d'un vrai calcul d'itinéraire.
 */
final class HaversineGeoProvider implements GeoProviderInterface
{
    private const EARTH_RADIUS_M = 6_371_000;

    /** Paliers : [jusqu'à combien de km de route, vitesse moyenne en km/h]. */
    private const SPEEDS = [
        [10.0, 40.0],
        [30.0, 60.0],
        [INF, 90.0],
    ];

    public function __construct(
        // Facteur de détour route vs vol d'oiseau.
        private readonly float $detourFactor = 1.3,
    ) {
    }

    public function name(): string
    {
        return 'haversine';
    }

    public function travelSeconds(GeoPoint $from, GeoPoint $to): ?int
    {
        if (!$from->hasCoordinates() || !$to->hasCoordinates()) {
            return null;
        }

        $km = $this->haversineMeters($from->lat, $from->lng, $to->lat, $to->lng) * $this->detourFactor / 1000;

        $hours = 0.0;
        $done = 0.0;
        foreach (self::SPEEDS as [$until, $speed]) {
            $hours += max(0.0, min($km, $until) - $done) / $speed;
            $done = $until;
            if ($km <= $until) {
                break;
            }
        }

        return (int) round($hours * 3600);
    }

    private function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return self::EARTH_RADIUS_M * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
