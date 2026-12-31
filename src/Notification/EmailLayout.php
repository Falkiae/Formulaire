<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Gabarit HTML commun à tous les e-mails clients (maquettes validées) :
 * bandeau KEEPNEW, sur-titre, titre, texte, blocs (récapitulatif, conseils…),
 * un bouton, la signature, puis un pied de page crème.
 *
 * Mise en page en tableaux et styles en ligne : c'est ce que Gmail, Outlook
 * et les applications mobiles affichent de façon fiable. Les polices du site
 * (Playfair Display, Jost) s'affichent là où elles sont prises en charge
 * (Apple Mail, iOS), sinon Georgia et Arial prennent le relais.
 *
 * Classe pure : elle reçoit du HTML déjà échappé et n'accède à rien.
 */
final class EmailLayout
{
    public const NAVY = '#24355C';
    public const CREAM = '#F7F4EC';
    public const OUTER = '#EFEAE0';
    public const ROYAL = '#2F40A3';
    public const ROSE = '#EFC6CB';
    public const MUTED = '#5C6479';
    public const LINE = '#E4DECF';

    private const SERIF = "'Playfair Display', Georgia, 'Times New Roman', serif";
    private const SANS = "Jost, 'Helvetica Neue', Arial, sans-serif";

    /**
     * @param array{
     *   brand?: string, preheader?: string, overline?: string, headline?: string,
     *   intro?: string, blocks?: list<string>,
     *   button?: array{label:string, url:string}|null, secondary?: array{label:string, url:string}|null,
     *   note?: string, signature?: string, footer?: list<string>, unsubscribe?: string,
     *   theme?: array{header?:string, button?:string, logo?:string}
     * } $p Textes en HTML déjà échappé (sauf les URL, échappées ici). `theme` :
     *   couleurs du bandeau et du bouton, logo (URL) à la place du nom.
     */
    public static function render(array $p): string
    {
        $brand = $p['brand'] ?? 'KEEPNEW';
        $headerBg = $p['theme']['header'] ?? self::NAVY;
        $buttonBg = $p['theme']['button'] ?? self::ROYAL;
        $logo = (string) ($p['theme']['logo'] ?? '');
        $brandCell = $logo !== ''
            ? '<img src="' . self::attr($logo) . '" alt="' . self::attr(strip_tags($brand)) . '" ' . (($p['theme']['logo_width'] ?? 0) > 0
                ? 'width="' . (int) $p['theme']['logo_width'] . '" style="display:block;width:' . (int) $p['theme']['logo_width'] . 'px;max-width:100%;height:auto;border:0;">'
                : 'height="34" style="display:block;height:34px;width:auto;max-width:300px;border:0;">')
            : $brand;
        $pre = $p['preheader'] ?? '';
        $out = '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="color-scheme" content="light only">'
            . '<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&amp;family=Jost:wght@400;600&amp;display=swap" rel="stylesheet">'
            . '<title>' . strip_tags($p['headline'] ?? $brand) . '</title></head>'
            . '<body style="margin:0;padding:0;background:' . self::OUTER . ';">';
        if ($pre !== '') {
            // Aperçu de la boîte de réception, invisible dans l'e-mail.
            $out .= '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:' . self::OUTER . ';">'
                . $pre . str_repeat('&#847;&zwnj;&nbsp;', 40) . '</div>';
        }
        $out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . self::OUTER . ';">'
            . '<tr><td align="center" style="padding:24px 12px 32px;">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:6px;overflow:hidden;">'
            // Bandeau
            . '<tr><td style="background:' . $headerBg . ';padding:22px 36px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
            . '<td style="font-family:' . self::SERIF . ';font-size:20px;font-weight:700;letter-spacing:.22em;color:#ffffff;">' . $brandCell . '</td>'
            . ($logo === '' ? '<td align="right" style="font-size:16px;color:' . self::ROSE . ';">&#10022;</td>' : '')
            . '</tr></table></td></tr>'
            // Contenu
            . '<tr><td style="padding:34px 36px 30px;font-family:' . self::SANS . ';color:' . self::NAVY . ';font-size:16px;line-height:1.55;">';
        if (($p['overline'] ?? '') !== '') {
            $out .= '<div style="font-size:12px;font-weight:600;letter-spacing:.16em;text-transform:uppercase;color:' . self::MUTED . ';margin:0 0 10px;">' . $p['overline'] . '</div>';
        }
        if (($p['headline'] ?? '') !== '') {
            $out .= '<h1 style="margin:0 0 18px;font-family:' . self::SERIF . ';font-size:28px;line-height:1.2;font-weight:700;color:' . self::NAVY . ';">' . $p['headline'] . '</h1>';
        }
        $out .= $p['intro'] ?? '';
        foreach ($p['blocks'] ?? [] as $block) {
            $out .= $block;
        }
        if (!empty($p['button'])) {
            $out .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:26px 0 0;"><tr>'
                . '<td style="background:' . $buttonBg . ';border-radius:4px;">'
                . '<a href="' . self::attr($p['button']['url']) . '" style="display:inline-block;padding:14px 26px;font-family:' . self::SANS . ';font-size:16px;font-weight:600;color:#ffffff;text-decoration:none;">' . $p['button']['label'] . '</a>'
                . '</td></tr></table>';
        }
        if (!empty($p['secondary'])) {
            $out .= '<p style="margin:14px 0 0;font-size:15px;"><a href="' . self::attr($p['secondary']['url']) . '" style="color:' . self::ROYAL . ';">' . $p['secondary']['label'] . '</a></p>';
        }
        if (($p['note'] ?? '') !== '') {
            $out .= '<p style="margin:12px 0 0;font-size:14px;color:' . self::MUTED . ';">' . $p['note'] . '</p>';
        }
        if (($p['signature'] ?? '') !== '') {
            $out .= '<p style="margin:28px 0 0;font-family:' . self::SERIF . ';font-style:italic;font-size:17px;color:' . self::NAVY . ';">' . $p['signature'] . '</p>';
        }
        $out .= '</td></tr>';
        // Pied de page
        $footer = $p['footer'] ?? [];
        if (($p['unsubscribe'] ?? '') !== '') {
            $footer[] = '<a href="' . self::attr($p['unsubscribe']) . '" style="color:' . self::MUTED . ';">Ne plus recevoir ces e-mails</a>';
        }
        if ($footer !== []) {
            $out .= '<tr><td align="center" style="background:' . self::CREAM . ';padding:20px 36px;font-family:' . self::SANS . ';font-size:13px;line-height:1.6;color:' . self::MUTED . ';">'
                . implode('<br>', $footer) . '</td></tr>';
        }

        return $out . '</table></td></tr></table></body></html>';
    }

    /**
     * Encadré récapitulatif : une ligne par information (libellé, valeur).
     *
     * @param list<array{0:string, 1:string}> $rows HTML échappé
     */
    public static function recap(array $rows, bool $struck = false): string
    {
        $rows = array_values(array_filter($rows, static fn (array $r): bool => trim(strip_tags($r[1])) !== ''));
        if ($rows === []) {
            return '';
        }
        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0 0;background:' . self::CREAM . ';border:1px solid ' . self::LINE . ';border-radius:8px;">';
        $last = count($rows) - 1;
        foreach ($rows as $i => [$label, $value]) {
            $border = $i < $last ? 'border-bottom:1px solid ' . self::LINE . ';' : '';
            $html .= '<tr>'
                . '<td valign="top" width="110" style="padding:12px 0 12px 20px;' . $border . 'font-family:' . self::SANS . ';font-size:14px;color:' . self::MUTED . ';">' . $label . '</td>'
                . '<td valign="top" style="padding:12px 20px 12px 12px;' . $border . 'font-family:' . self::SANS . ';font-size:15px;font-weight:600;color:' . self::NAVY . ';' . ($struck ? 'text-decoration:line-through;color:' . self::MUTED . ';' : '') . '">' . $value . '</td>'
                . '</tr>';
        }

        return $html . '</table>';
    }

    /** Carte bleu nuit « Karim viendra chez vous ». */
    public static function personCard(string $initial, string $title, string $text): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 0;background:' . self::NAVY . ';border-radius:8px;"><tr>'
            . '<td width="52" valign="middle" style="padding:16px 0 16px 18px;">'
            . '<div style="width:52px;height:52px;line-height:52px;border-radius:26px;background:' . self::ROSE . ';color:' . self::NAVY . ';text-align:center;font-family:' . self::SERIF . ';font-size:22px;font-weight:700;">' . $initial . '</div></td>'
            . '<td valign="middle" style="padding:16px 18px;font-family:' . self::SANS . ';font-size:15px;line-height:1.45;color:#ffffff;">'
            . '<b style="font-size:17px;">' . $title . '</b><br>' . $text . '</td>'
            . '</tr></table>';
    }

    /**
     * Liste de conseils : numérotée (rappel) ou à puces ✦ (confirmation).
     *
     * Les éléments sont soit des lignes (HTML échappé), soit des groupes
     * ['title' => …, 'tips' => […]] (HTML échappé) : un groupe titré reçoit
     * un sous-titre, la numérotation continue d'un groupe à l'autre.
     *
     * @param list<string|array{title: string, tips: list<string>}> $items
     */
    public static function tips(string $title, array $items, bool $numbered, string $note = ''): string
    {
        $groups = [];
        foreach ($items as $item) {
            $groups[] = is_array($item) ? $item : ['title' => '', 'tips' => [$item]];
        }
        if (array_sum(array_map(static fn (array $g): int => count($g['tips']), $groups)) === 0) {
            return '';
        }
        $html = '<h2 style="margin:26px 0 10px;font-family:' . self::SANS . ';font-size:17px;font-weight:600;color:' . self::NAVY . ';">' . $title . '</h2>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0">';
        $i = 0;
        foreach ($groups as $g) {
            if ($g['title'] !== '') {
                $html .= '<tr><td colspan="2" style="padding:' . ($i > 0 ? '14px' : '2px') . ' 0 4px;font-family:' . self::SANS . ';font-size:13px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:' . self::ROYAL . ';">' . $g['title'] . '</td></tr>';
            }
            foreach ($g['tips'] as $item) {
                $html .= self::tipRow($item, $numbered, $i++);
            }
        }
        $html .= '</table>';
        if ($note !== '') {
            $html .= '<p style="margin:8px 0 0;font-size:13px;color:' . self::MUTED . ';">' . $note . '</p>';
        }

        return $html;
    }

    private static function tipRow(string $item, bool $numbered, int $i): string
    {
        $mark = $numbered
            ? '<div style="width:26px;height:26px;line-height:26px;border:1px solid ' . self::NAVY . ';border-radius:13px;text-align:center;font-size:14px;font-weight:600;">' . ($i + 1) . '</div>'
            : '<span style="color:' . self::ROYAL . ';">&#10022;</span>';

        return '<tr><td valign="top" width="38" style="padding:4px 0;font-family:' . self::SANS . ';color:' . self::NAVY . ';">' . $mark . '</td>'
            . '<td valign="top" style="padding:' . ($numbered ? '6px' : '4px') . ' 0;font-family:' . self::SANS . ';font-size:15px;line-height:1.45;color:' . self::NAVY . ';">' . $item . '</td></tr>';
    }

    public static function rugBox(string $title, array $lines, string $note): string
    {
        // « Vos tapis partent avec nous » : un tapis par ligne et son prix estimé.
        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0 0;border:1px solid ' . self::LINE . ';border-left:4px solid ' . self::ROYAL . ';border-radius:8px;">'
            . '<tr><td colspan="2" style="padding:14px 20px 6px;font-family:' . self::SANS . ';font-size:15px;font-weight:700;color:' . self::NAVY . ';">' . $title . '</td></tr>';
        foreach ($lines as [$label, $price]) {
            $html .= '<tr><td style="padding:4px 0 4px 20px;font-family:' . self::SANS . ';font-size:14px;color:' . self::NAVY . ';">' . $label . '</td>'
                . '<td align="right" style="padding:4px 20px 4px 8px;font-family:' . self::SANS . ';font-size:14px;font-weight:600;color:' . self::NAVY . ';white-space:nowrap;">' . $price . '</td></tr>';
        }

        return $html . '<tr><td colspan="2" style="padding:8px 20px 14px;font-family:' . self::SANS . ';font-size:13px;line-height:1.5;color:' . self::MUTED . ';">' . $note . '</td></tr></table>';
    }

    /** Encadré pointillé ✦ (astuce). */
    public static function tipBox(string $html): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0 0;border:1px dashed ' . self::LINE . ';border-radius:8px;"><tr>'
            . '<td valign="top" width="30" style="padding:14px 0 14px 18px;color:' . self::ROYAL . ';">&#10022;</td>'
            . '<td style="padding:14px 18px 14px 6px;font-family:' . self::SANS . ';font-size:15px;line-height:1.5;color:' . self::NAVY . ';">' . $html . '</td>'
            . '</tr></table>';
    }

    /**
     * Carte bleu nuit du solde d'abonnement : « 10 nettoyages restants »,
     * barre de progression, ligne de détail.
     */
    public static function balance(int $left, int $total, string $detailHtml): string
    {
        $pct = $total > 0 ? max(0, min(100, (int) round(100 * $left / $total))) : 0;
        $bar = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:14px 0 0;"><tr>'
            . ($pct > 0 ? '<td width="' . $pct . '%" style="height:8px;background:' . self::ROSE . ';border-radius:4px 0 0 4px;font-size:0;line-height:0;">&nbsp;</td>' : '')
            . ($pct < 100 ? '<td style="height:8px;background:#3B4C77;border-radius:' . ($pct > 0 ? '0 4px 4px 0' : '4px') . ';font-size:0;line-height:0;">&nbsp;</td>' : '')
            . '</tr></table>';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0 0;background:' . self::NAVY . ';border-radius:8px;"><tr>'
            . '<td style="padding:20px 22px;font-family:' . self::SANS . ';color:#ffffff;">'
            . '<div style="font-size:12px;letter-spacing:1.5px;text-transform:uppercase;color:' . self::ROSE . ';">Votre solde</div>'
            . '<div style="margin-top:4px;font-family:' . self::SERIF . ';font-size:30px;font-weight:700;line-height:1.15;">' . $left . ' nettoyage' . ($left > 1 ? 's' : '') . ' <span style="font-family:' . self::SANS . ';font-size:16px;font-weight:400;">restant' . ($left > 1 ? 's' : '') . ' sur ' . $total . '</span></div>'
            . $bar
            . ($detailHtml !== '' ? '<div style="margin-top:12px;font-size:14px;line-height:1.5;color:#D9DEEA;">' . $detailHtml . '</div>' : '')
            . '</td></tr></table>';
    }

    /** Encadré vert « Inclus dans votre abonnement, rien à payer. » */
    public static function included(string $html): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0 0;background:#E8F3EC;border:1px solid #B9DCC6;border-radius:8px;"><tr>'
            . '<td valign="top" width="30" style="padding:14px 0 14px 18px;color:#1F6B3A;font-size:16px;">&#10003;</td>'
            . '<td style="padding:14px 18px 14px 6px;font-family:' . self::SANS . ';font-size:15px;line-height:1.5;color:#17442A;">' . $html . '</td>'
            . '</tr></table>';
    }

    /**
     * Liste des dates de passage (bienvenue d'abonnement).
     *
     * @param list<array{date:string, window:string, cars:string}> $dates
     */
    public static function dateList(string $title, array $dates, string $more = ''): string
    {
        if ($dates === []) {
            return '';
        }
        $html = '<p style="margin:26px 0 8px;font-family:' . self::SANS . ';font-size:13px;letter-spacing:1.5px;text-transform:uppercase;color:' . self::MUTED . ';">' . $title . '</p>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid ' . self::LINE . ';border-radius:8px;">';
        $last = count($dates) - 1;
        foreach ($dates as $i => $d) {
            $border = $i < $last ? 'border-bottom:1px solid ' . self::LINE . ';' : '';
            $html .= '<tr>'
                . '<td style="padding:10px 0 10px 18px;' . $border . 'font-family:' . self::SANS . ';font-size:15px;font-weight:600;color:' . self::NAVY . ';">' . self::esc(self::ucfirstText($d['date'])) . '</td>'
                . '<td align="right" style="padding:10px 18px 10px 8px;' . $border . 'font-family:' . self::SANS . ';font-size:14px;color:' . self::MUTED . ';white-space:nowrap;">' . self::esc(trim($d['window'] . ' · ' . $d['cars'], ' ·')) . '</td>'
                . '</tr>';
        }
        $html .= '</table>';
        if ($more !== '') {
            $html .= '<p style="margin:8px 0 0;font-family:' . self::SANS . ';font-size:14px;color:' . self::MUTED . ';">' . $more . '</p>';
        }

        return $html;
    }

    /**
     * Liste de lignes avec un lien chacune : « Lundi 18 janvier, à 8 h 30 /
     * Voiture, intérieur et extérieur / Gérer ». Textes échappés ici.
     *
     * @param list<array{title:string, text:string, label:string, url:string}> $rows
     */
    public static function linkList(string $title, array $rows): string
    {
        if ($rows === []) {
            return '';
        }
        $html = '<p style="margin:26px 0 8px;font-family:' . self::SANS . ';font-size:16px;font-weight:600;color:' . self::NAVY . ';">' . self::esc($title) . '</p>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid ' . self::LINE . ';border-radius:8px;">';
        $last = count($rows) - 1;
        foreach ($rows as $i => $r) {
            $border = $i < $last ? 'border-bottom:1px solid ' . self::LINE . ';' : '';
            $html .= '<tr>'
                . '<td style="padding:12px 0 12px 16px;' . $border . 'font-family:' . self::SANS . ';font-size:15px;line-height:1.4;color:' . self::NAVY . ';"><b style="font-weight:600;">' . self::esc($r['title']) . '</b>'
                . ($r['text'] !== '' ? '<br><span style="color:' . self::MUTED . ';font-size:14px;">' . self::esc($r['text']) . '</span>' : '') . '</td>'
                . '<td align="right" style="padding:12px 16px 12px 8px;' . $border . 'font-family:' . self::SANS . ';font-size:15px;font-weight:600;"><a href="' . self::attr($r['url']) . '" style="color:' . self::ROYAL . ';">' . self::esc($r['label']) . '</a></td>'
                . '</tr>';
        }

        return $html . '</table>';
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function ucfirstText(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    /** Cinq étoiles cliquables (demande d'avis). */
    public static function stars(string $url): string
    {
        $star = '<a href="' . self::attr($url) . '" style="text-decoration:none;color:#E0A526;font-size:34px;line-height:1;">&#9733;</a>';

        return '<p style="margin:22px 0 0;letter-spacing:6px;">' . str_repeat($star, 5) . '</p>';
    }

    /** Encadré de l'offre (relance longue durée). */
    public static function offer(string $offer, string $code, string $until): string
    {
        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0 0;border:3px double ' . self::NAVY . ';border-radius:8px;"><tr>'
            . '<td align="center" style="padding:22px 20px;font-family:' . self::SANS . ';color:' . self::NAVY . ';">'
            . '<div style="font-family:' . self::SERIF . ';font-size:24px;font-weight:700;line-height:1.25;">' . $offer . '</div>';
        if ($code !== '') {
            $html .= '<div style="margin:12px 0 0;font-size:14px;color:' . self::MUTED . ';">Code</div>'
                . '<div style="display:inline-block;margin:4px 0 0;padding:6px 14px;background:' . self::CREAM . ';border-radius:4px;font-size:18px;font-weight:600;letter-spacing:.08em;">' . $code . '</div>';
        }
        if ($until !== '') {
            $html .= '<div style="margin:10px 0 0;font-size:14px;color:' . self::MUTED . ';">Valable jusqu\'au ' . $until . '</div>';
        }

        return $html . '</td></tr></table>';
    }

    /**
     * Créneaux cliquables (« Mardi 22 décembre · entre 9 h et 11 h      Choisir »).
     *
     * @param list<array{label:string, url:string}> $slots libellés non échappés
     */
    public static function slotChoices(string $intro, array $slots): string
    {
        if ($slots === []) {
            return '';
        }
        $html = '<p style="margin:22px 0 10px;font-family:' . self::SANS . ';font-size:16px;line-height:1.55;color:' . self::NAVY . ';">' . $intro . '</p>';
        foreach ($slots as $slot) {
            [$day, $time] = array_pad(explode(' · ', $slot['label'], 2), 2, '');
            $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 8px;border:1px solid ' . self::LINE . ';border-radius:8px;">'
                . '<tr><td style="padding:14px 18px;font-family:' . self::SANS . ';font-size:15px;color:' . self::NAVY . ';">'
                . '<a href="' . self::attr($slot['url']) . '" style="color:' . self::NAVY . ';text-decoration:none;"><b>' . htmlspecialchars($day, ENT_QUOTES, 'UTF-8') . '</b>'
                . ($time !== '' ? ' · ' . htmlspecialchars($time, ENT_QUOTES, 'UTF-8') : '') . '</a></td>'
                . '<td align="right" style="padding:14px 18px;font-family:' . self::SANS . ';font-size:15px;font-weight:600;white-space:nowrap;">'
                . '<a href="' . self::attr($slot['url']) . '" style="color:' . self::ROYAL . ';text-decoration:none;">Choisir</a></td></tr></table>';
        }

        return $html;
    }

    /** Paragraphe de texte courant. */
    public static function paragraph(string $html, bool $small = false): string
    {
        return '<p style="margin:0 0 14px;font-family:' . self::SANS . ';font-size:' . ($small ? '14px' : '16px') . ';line-height:1.55;color:' . ($small ? self::MUTED : self::NAVY) . ';">' . $html . '</p>';
    }

    /** Liste à puces ✦ dans le texte. @param list<string> $items */
    public static function bullets(array $items): string
    {
        $html = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 14px;">';
        foreach ($items as $item) {
            $html .= '<tr><td valign="top" width="26" style="padding:2px 0;color:' . self::ROYAL . ';">&#10022;</td>'
                . '<td style="padding:2px 0;font-family:' . self::SANS . ';font-size:16px;line-height:1.5;color:' . self::NAVY . ';">' . $item . '</td></tr>';
        }

        return $html . '</table>';
    }

    public static function attr(string $url): string
    {
        return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    }
}
