<?php

declare(strict_types=1);

namespace Keepnew\Review;

/** Les trois visages de la satisfaction : libellé et dessin. */
final class Face
{
    public const LABELS = ['top' => 'Ravi', 'ok' => 'Correct', 'ko' => 'Un souci'];

    /** Trait et fond de chaque visage. */
    private const COLORS = ['top' => ['#2F6640', '#E3EFE5'], 'ok' => ['#8A5A00', '#FFF1CF'], 'ko' => ['#B3261E', '#FBE4E1']];

    private const MOUTHS = [
        'top' => '<path d="M7.2 13.4h9.6a4.8 4.8 0 0 1-9.6 0z" fill="currentColor"/>',
        'ok' => '<path d="M8.4 15h7.2"/>',
        'ko' => '<path d="M8 16.4a4.6 4.6 0 0 1 8 0"/>',
    ];

    public static function svg(string $face, int $size): string
    {
        [$color, $bg] = self::COLORS[$face] ?? self::COLORS['ok'];

        return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="' . $bg . '" stroke="currentColor" stroke-width="1.5"'
            . ' stroke-linecap="round" stroke-linejoin="round" style="color:' . $color . ';flex:none" aria-hidden="true"><circle cx="12" cy="12" r="10"/>'
            . '<path d="M9 9.2v.9M15 9.2v.9" stroke-width="2.1"/>' . (self::MOUTHS[$face] ?? '') . '</svg>';
    }
}
