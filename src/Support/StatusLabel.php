<?php

declare(strict_types=1);

namespace Keepnew\Support;

/**
 * Libellés français des statuts stockés en base (codes anglais).
 */
final class StatusLabel
{
    private const BOOKING = [
        'draft' => 'Brouillon', 'pending' => 'En attente', 'confirmed' => 'Confirmée',
        'in_progress' => 'En cours', 'completed' => 'Terminée', 'cancelled' => 'Annulée', 'no_show' => 'Client absent',
    ];

    private const JOB = [
        'unscheduled' => 'À planifier', 'scheduled' => 'Planifiée', 'en_route' => 'En route',
        'in_progress' => 'En cours', 'completed' => 'Terminée', 'cancelled' => 'Annulée', 'no_show' => 'Client absent',
    ];

    public static function booking(?string $code): string
    {
        return $code === null || $code === '' ? '—' : (self::BOOKING[$code] ?? $code);
    }

    public static function job(?string $code): string
    {
        return $code === null || $code === '' ? '—' : (self::JOB[$code] ?? $code);
    }
}
