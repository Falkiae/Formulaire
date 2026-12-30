<?php

declare(strict_types=1);

namespace Keepnew\Geo;

use Keepnew\Core\Database;

/**
 * Repli par matrice de trajets entre codes postaux (table postal_travel_matrix).
 *
 * Ne répond que si les deux points portent un code postal, et que c'est le même
 * ou que le couple existe dans la matrice.
 *
 * Même code postal : le trajet n'est pas forcément court (16 min dans Liège,
 * 21 à Manhay). On part donc des positions exactes, avec quelques minutes en
 * plus : sur ces petits trajets, les rues et les carrefours pèsent davantage que
 * dans l'estimation générale. Valeurs réglées sur 672 trajets réels.
 */
final class PostalMatrixGeoProvider implements GeoProviderInterface
{
    /** Même code postal : jamais moins que ça, même porte à porte. */
    private const SAME_MIN_S = 5 * 60;

    /** Même code postal, positions connues : ajouté à l'estimation. */
    private const SAME_EXTRA_S = 3 * 60;

    /** Même code postal, une adresse pas encore connue (réservation en ligne). */
    private const SAME_UNKNOWN_S = 10 * 60;

    public function __construct(
        private readonly Database $db,
        private readonly GeoProviderInterface $estimate = new HaversineGeoProvider(),
    ) {
    }

    public function name(): string
    {
        return 'postal_matrix';
    }

    public function travelSeconds(GeoPoint $from, GeoPoint $to): ?int
    {
        if (($from->postal ?? '') === '' || ($to->postal ?? '') === '') {
            return null;
        }

        if ($from->postal === $to->postal) {
            $seconds = $this->estimate->travelSeconds($from, $to);

            return $seconds === null ? self::SAME_UNKNOWN_S : max(self::SAME_MIN_S, $seconds + self::SAME_EXTRA_S);
        }

        $minutes = $this->db->scalar(
            'SELECT duration_min FROM postal_travel_matrix WHERE from_postal = :f AND to_postal = :t',
            ['f' => $from->postal, 't' => $to->postal],
        );

        if ($minutes === null) {
            // Essaie le sens inverse (la matrice peut n'être renseignée qu'un sens).
            $minutes = $this->db->scalar(
                'SELECT duration_min FROM postal_travel_matrix WHERE from_postal = :t AND to_postal = :f',
                ['f' => $from->postal, 't' => $to->postal],
            );
        }

        return $minutes === null ? null : (int) $minutes * 60;
    }
}
