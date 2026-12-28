<?php

declare(strict_types=1);

namespace Keepnew\Geo;

/**
 * Estimation du trajet quand un des deux points n'a qu'un code postal.
 *
 * Le client qui réserve en ligne choisit son créneau avant de donner son
 * adresse : on place alors son point au centre habité de son code postal
 * (config/postal-points.php), ce qui suffit pour ne pas proposer une heure où
 * le technicien est encore sur la route. Même repli pour une adresse que la
 * carte n'a pas trouvée.
 *
 * Aucun appel réseau : la recherche de créneaux d'un mois compare des dizaines
 * de rendez-vous et doit répondre tout de suite.
 */
final class PostalPointGeoProvider implements GeoProviderInterface
{
    /** Deux codes postaux voisins : jamais moins que le trajet interne (5 min). */
    private const MIN_SECONDS = 300;

    /** @var array<string, array{0:float, 1:float}>|null */
    private ?array $points = null;

    public function __construct(
        private readonly string $file,
        private readonly GeoProviderInterface $estimate = new HaversineGeoProvider(),
    ) {
    }

    public function name(): string
    {
        return 'postal_point';
    }

    public function travelSeconds(GeoPoint $from, GeoPoint $to): ?int
    {
        $seconds = $this->estimate->travelSeconds($this->locate($from), $this->locate($to));

        return $seconds === null ? null : max(self::MIN_SECONDS, $seconds);
    }

    private function locate(GeoPoint $point): GeoPoint
    {
        if ($point->hasCoordinates() || $point->postal === null) {
            return $point;
        }
        // Fichier absent : trajet inconnu, comme avant.
        $this->points ??= is_file($this->file) ? (array) require $this->file : [];
        $found = $this->points[trim($point->postal)] ?? null;

        return $found === null ? $point : new GeoPoint($found[0], $found[1], $point->postal);
    }
}
