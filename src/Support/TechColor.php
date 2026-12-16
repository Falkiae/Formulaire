<?php

declare(strict_types=1);

namespace Keepnew\Support;

/**
 * Teinte d'un technicien dans le planning (fond clair + texte foncé lisible
 * dessus, contraste AA). Même technicien, même teinte, sur toutes les vues.
 * Le statut ne passe jamais par cette couleur : il est écrit en toutes
 * lettres sur la carte.
 */
final class TechColor
{
    private const TINTS = [
        ['#E3E8FB', '#2A3A9C'], // bleu
        ['#F8E1EC', '#8E1F55'], // framboise
        ['#DCF1EF', '#0B5E5A'], // sarcelle
        ['#E4F0DA', '#3F6212'], // vert
        ['#ECE6FA', '#5B3E94'], // violet
        ['#FBEBD5', '#7A4306'], // ambre
    ];

    /** @return array{bg:string, fg:string} */
    public static function of(?int $technicianId): array
    {
        if ($technicianId === null || $technicianId <= 0) {
            return ['bg' => '#EFEDE6', 'fg' => '#3B4560'];
        }
        [$bg, $fg] = self::TINTS[($technicianId - 1) % count(self::TINTS)];

        return ['bg' => $bg, 'fg' => $fg];
    }

    public static function initials(string $first, string $last): string
    {
        return mb_strtoupper(mb_substr($first, 0, 1) . mb_substr($last, 0, 1));
    }

    /** « Karim B. » */
    public static function shortName(string $first, string $last): string
    {
        return trim($first . ($last !== '' ? ' ' . mb_substr($last, 0, 1) . '.' : ''));
    }
}
