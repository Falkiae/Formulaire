<?php

declare(strict_types=1);

namespace Keepnew\Technician;

/**
 * Où un technicien travaille pendant une plage horaire.
 *
 *  - onsite   : sur la route, chez les clients ;
 *  - workshop : à l'atelier ;
 *  - both     : l'un ou l'autre, selon les réservations — le premier
 *               rendez-vous réservé prend la place.
 */
final class WorkMode
{
    public const ONSITE = 'onsite';
    public const WORKSHOP = 'workshop';
    public const BOTH = 'both';

    public const LABELS = [
        self::ONSITE => 'Route',
        self::WORKSHOP => 'Atelier',
        self::BOTH => 'Route ou atelier',
    ];

    /**
     * Mode d'une ligne technician_availability. Sans la colonne `mode`
     * (migration 017 pas encore importée), il se déduit de l'atelier.
     *
     * @param array<string, mixed> $row
     */
    public static function of(array $row): string
    {
        $mode = (string) ($row['mode'] ?? '');
        if (isset(self::LABELS[$mode])) {
            return $mode;
        }

        return ($row['location_id'] ?? null) !== null ? self::WORKSHOP : self::ONSITE;
    }

    public static function normalize(string $mode): string
    {
        return isset(self::LABELS[$mode]) ? $mode : self::ONSITE;
    }

    /** La plage accepte-t-elle des rendez-vous de ce type (onsite | workshop) ? */
    public static function serves(string $mode, string $scope): bool
    {
        return $mode === self::BOTH || $mode === $scope;
    }

    public static function needsLocation(string $mode): bool
    {
        return $mode !== self::ONSITE;
    }

    /**
     * La plage s'applique-t-elle ce jour-là (dates de validité des horaires
     * temporaires) ? $date au format Y-m-d, heure belge.
     *
     * @param array<string, mixed> $row
     */
    public static function validOn(array $row, string $date): bool
    {
        $from = $row['valid_from'] ?? null;
        $until = $row['valid_until'] ?? null;

        return ($from === null || $from === '' || (string) $from <= $date)
            && ($until === null || $until === '' || (string) $until >= $date);
    }
}
