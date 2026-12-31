<?php

declare(strict_types=1);

namespace Keepnew\Tech;

/** Petits éléments communs aux écrans de l'app technicien. */
final class Ui
{
    private const ICONS = [
        'van' => '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7"/><circle cx="7.5" cy="17.5" r="1.8"/><circle cx="17" cy="17.5" r="1.8"/>',
        'shop' => '<path d="M4 10v9h16v-9M3 9l2-5h14l2 5"/><path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0M10 19v-5h4v5"/>',
        'exchange' => '<path d="M4 8h15M15 4l4 4-4 4M20 16H5M9 12l-4 4 4 4"/>',
        'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5M12 16.2v.3"/>',
        'more' => '<circle cx="5" cy="12" r="1.6" fill="currentColor"/><circle cx="12" cy="12" r="1.6" fill="currentColor"/><circle cx="19" cy="12" r="1.6" fill="currentColor"/>',
        'search' => '<circle cx="11" cy="11" r="6.5"/><path d="M16 16l4.5 4.5"/>',
        'right' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'left' => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
        'next' => '<path d="M9 5l7 7-7 7"/>',
        'grip' => '<circle cx="9" cy="6" r="1.4" fill="currentColor"/><circle cx="15" cy="6" r="1.4" fill="currentColor"/><circle cx="9" cy="12" r="1.4" fill="currentColor"/><circle cx="15" cy="12" r="1.4" fill="currentColor"/><circle cx="9" cy="18" r="1.4" fill="currentColor"/><circle cx="15" cy="18" r="1.4" fill="currentColor"/>',
        'x' => '<path d="M6 6l12 12M18 6L6 18"/>',
        'drop' => '<path d="M12 3s6 6.4 6 11a6 6 0 0 1-12 0c0-4.6 6-11 6-11z"/>',
        'plug' => '<path d="M9 3v5M15 3v5M6 8h12v3a6 6 0 0 1-12 0zM12 17v4"/>',
        'pin' => '<path d="M12 21s7-6.3 7-12a7 7 0 0 0-14 0c0 5.7 7 12 7 12z"/><circle cx="12" cy="9" r="2.5"/>',
        'edit' => '<path d="M4 20h4L19 9l-4-4L4 16z"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'minus' => '<path d="M5 12h14"/>',
        'check' => '<path d="M5 13l4 4L19 7"/>',
        'home' => '<path d="M4 11l8-7 8 7v9H4z"/><path d="M10 20v-5h4v5"/>',
        'tool' => '<path d="M14.5 6.5a4 4 0 0 0 5 5L11 20a2.8 2.8 0 0 1-4-4z"/>',
        'phone' => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>',
        'doc' => '<path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4M9 12h6M9 16h6"/>',
        'receipt' => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'building' => '<path d="M4 21V5l8-2v18M12 8h8v13M8 8v.01M8 12v.01M8 16v.01M16 12v.01M16 16v.01"/>',
        'camera' => '<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>',
        'nav' => '<path d="M3 11l18-8-8 18-2-8z"/>',
        'chev' => '<path d="M9 6l6 6-6 6"/>',
        'down' => '<path d="M6 9l6 6 6-6"/>',
        'copy' => '<rect x="9" y="9" width="11" height="12" rx="2"/><path d="M5 15H4V4a1 1 0 0 1 1-1h10v2"/>',
        'back' => '<path d="M15 6l-6 6 6 6"/>',
        'play' => '<path d="M8 5l11 7-11 7z" fill="currentColor"/>',
        'pause' => '<path d="M9 5v14M15 5v14"/>',
        'warn' => '<path d="M12 3l10 18H2z"/><path d="M12 10v5M12 18v.01"/>',
        'qr' => '<path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h2v2h-2zM18 14h2v2h-2zM14 18h2v2h-2zM18 18h2v2h-2z"/>',
        'cash' => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="3"/>',
        'bank' => '<path d="M3 10l9-6 9 6M5 10v8M9 10v8M15 10v8M19 10v8M3 20h18"/>',
        'rug' => '<rect x="4" y="5" width="16" height="14" rx="1"/><path d="M4 9h16M4 15h16M2 7v10M22 7v10"/>',
        'car' => '<path d="M5 16V12l2-5h10l2 5v4M3 16h18v3H3zM7 19v1M17 19v1"/>',
        'timer' => '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2 2M9 2h6"/>',
        'calendar' => '<rect x="4" y="5" width="16" height="16" rx="2"/><path d="M4 10h16M8 3v4M16 3v4"/>',
        'calendar-x' => '<rect x="4" y="5" width="16" height="16" rx="2"/><path d="M4 10h16M8 3v4M16 3v4M10 13.5l4 4M14 13.5l-4 4"/>',
        'check-circle' => '<circle cx="12" cy="12" r="9"/><path d="M8 12.2l2.8 2.8 5.4-5.8"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3.5 7l8.5 6 8.5-6"/>',
        'list' => '<path d="M9 6h11M9 12h11M9 18h11M4 6v.01M4 12v.01M4 18v.01"/>',
        'team' => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20a6 6 0 0 1 12 0M16 5.2a3.2 3.2 0 0 1 0 5.6M18 14.5a6 6 0 0 1 3 5.5"/>',
        'refresh' => '<path d="M20 11a8 8 0 1 0-2.3 6.3"/><path d="M20 5v6h-6"/>',
        'swap' => '<path d="M4 8h14M14 4l4 4-4 4M20 16H6M10 12l-4 4 4 4"/>',
        'out' => '<path d="M10 4H5v16h5M14 8l4 4-4 4M18 12H9"/>',
        'euro' => '<path d="M18 6a7 7 0 1 0 0 12M4 10h9M4 14h9"/>',
        'bell' => '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 21h4"/>',
        'bell-off' => '<path d="M6 16V11a6 6 0 0 1 9-5.2M18 11v5l2 2H8"/><path d="M10 21h4M4 4l16 16"/>',
        'mobile' => '<rect x="7" y="2" width="10" height="20" rx="2.5"/><path d="M11 18.5h2"/>',
        'screen' => '<rect x="3" y="4" width="18" height="12" rx="1.5"/><path d="M8 20h8M12 16v4"/>',
        'share' => '<path d="M12 3v12M8 7l4-4 4 4"/><path d="M7 11H5v10h14V11h-2"/>',
        'add-box' => '<rect x="4" y="4" width="16" height="16" rx="4"/><path d="M12 8v8M8 12h8"/>',
        'trash' => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/>',
        'lock' => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
        'dots' => '<circle cx="12" cy="5" r="1.7" fill="currentColor"/><circle cx="12" cy="12" r="1.7" fill="currentColor"/><circle cx="12" cy="19" r="1.7" fill="currentColor"/>',
        'msg' => '<path d="M4 5h16v11H8l-4 4z"/><path d="M8 10h8"/>',
    ];

    /** Types d'arrêt : libellé et icône (couleurs : .tk-type.is-* dans tech.css). */
    public const TYPES = [
        'dom' => ['Domicile', 'home'],
        'atl' => ['Atelier', 'tool'],
        'abo' => ['Abonnement', 'car'],
        'tap' => ['Tapis', 'rug'],
        'bloc' => ['Bloqué', 'lock'],
    ];

    public const METHODS = ['qr' => 'QR code', 'transfer' => 'virement', 'cash' => 'cash', 'invoice' => 'sur facture',
        'bancontact' => 'Bancontact', 'card' => 'carte', 'online' => 'en ligne'];

    public static function icon(string $name, int $size = 18, float $width = 2): string
    {
        return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' . $width
            . '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . (self::ICONS[$name] ?? '') . '</svg>';
    }

    public static function type(string $type): string
    {
        [$label, $icon] = self::TYPES[$type] ?? self::TYPES['dom'];

        return '<span class="tk-type is-' . $type . '">' . self::icon($icon, 13, 2.2) . $label . '</span>';
    }

    /**
     * Frise d'étapes. $active = nombre d'étapes pour « tout est fait ».
     *
     * @param list<string> $labels
     */
    public static function steps(array $labels, int $active, string $attr = ''): string
    {
        $out = '';
        foreach ($labels as $i => $l) {
            $state = $i < $active ? 'is-done' : ($i === $active ? 'is-now' : '');
            $out .= '<li class="' . $state . '"' . ($i === $active ? ' aria-current="step"' : '') . '><i data-n="' . ($i + 1) . '">'
                . self::icon('check', 12, 3) . '</i><span>' . htmlspecialchars($l, ENT_QUOTES) . '</span></li>';
        }

        return '<ol class="tk-steps" aria-label="Étapes"' . ($attr !== '' ? ' ' . $attr : '') . '>' . $out . '</ol>';
    }

    public static function eur(int $cents): string
    {
        return str_replace(',00', '', number_format($cents / 100, 2, ',', ' ')) . ' €';
    }
}
