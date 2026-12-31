<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Config;
use Keepnew\Core\Database;

/**
 * Apparence commune à tous les e-mails (Réglages → Apparence des e-mails) :
 * logo ou nom en texte dans le bandeau, couleurs du bandeau et des boutons,
 * signature, liens du pied de page, nom d'expéditeur et adresse de réponse.
 *
 * Rangée dans la table `settings` (clés « email.* »). Sans réglage, les
 * valeurs des maquettes validées s'appliquent.
 */
final class EmailAppearance
{
    public const DEFAULTS = [
        'email.logo_mode' => 'keepnew',        // keepnew (logo de la plateforme) | image (le vôtre) | text
        'email.logo_path' => '',               // uploads/email/… (public/uploads)
        'email.header_color' => EmailLayout::NAVY,
        'email.button_color' => EmailLayout::ROYAL,
        'email.signature' => '',               // vide : « L'équipe » + nom de l'entreprise
        'email.link_site' => '',
        'email.link_facebook' => '',
        'email.link_instagram' => '',
        'email.sender_name' => '',             // vide : MAIL_FROM_NAME (.env)
        'email.reply_to' => '',                // vide : BREVO_REPLY_TO (.env)
    ];

    /** Logo Keepnew blanc, pour un bandeau foncé (PNG : le WebP n'est pas lu partout). */
    public const LOGO = '/assets/logo-email.png';
    public const LOGO_WIDTH = 170;

    /** Couleurs proposées (maquette) : bandeau, boutons. */
    public const HEADER_SWATCHES = ['#24355C', '#1B2A4A', '#2F40A3', '#3B4560'];
    public const BUTTON_SWATCHES = ['#2F40A3', '#24355C', '#8E4A57'];

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    /**
     * @return array<string, string>
     */
    public static function load(Database $db): array
    {
        $key = spl_object_hash($db);
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $values = self::DEFAULTS;
        try {
            foreach ($db->select("SELECT `key`, `value` FROM settings WHERE `key` LIKE 'email.%'") as $row) {
                if (array_key_exists((string) $row['key'], $values)) {
                    $values[(string) $row['key']] = (string) $row['value'];
                }
            }
        } catch (\Throwable) {
            // Base indisponible : valeurs par défaut.
        }

        return self::$cache[$key] = $values;
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    /**
     * @param array<string, string> $values
     */
    public static function save(Database $db, array $values): void
    {
        foreach (self::DEFAULTS as $k => $default) {
            if (!array_key_exists($k, $values)) {
                continue;
            }
            $db->run(
                'INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
                ['k' => $k, 'v' => trim($values[$k])],
            );
        }
        self::forget();
    }

    /**
     * Nom d'expéditeur et adresse de réponse : réglage, sinon .env.
     *
     * @return array{name:string, reply_to:string}
     */
    public static function sender(Database $db, Config $config): array
    {
        $a = self::load($db);
        $reply = $a['email.reply_to'];

        return [
            'name' => $a['email.sender_name'] !== '' ? $a['email.sender_name'] : (string) $config->get('mail.from_name', 'Keepnew'),
            'reply_to' => filter_var($reply, FILTER_VALIDATE_EMAIL) !== false ? $reply : (string) $config->get('brevo.reply_to', ''),
        ];
    }

    /**
     * Ce que le gabarit reçoit : couleurs, logo (URL absolue), signature,
     * liens du pied de page.
     *
     * @param array<string, string> $a valeurs de load()
     * @return array{header:string, button:string, logo:string, signature:string, links:list<array{label:string, url:string}>}
     */
    public static function theme(array $a, string $appUrl): array
    {
        $logo = '';
        $width = 0;
        if ($a['email.logo_mode'] === 'image' && $a['email.logo_path'] !== '') {
            $logo = rtrim($appUrl, '/') . '/uploads/' . ltrim($a['email.logo_path'], '/');
        } elseif ($a['email.logo_mode'] === 'keepnew') {
            $logo = rtrim($appUrl, '/') . self::LOGO;
            $width = self::LOGO_WIDTH;
        }
        $links = [];
        foreach (['email.link_site' => 'Site', 'email.link_facebook' => 'Facebook', 'email.link_instagram' => 'Instagram'] as $k => $label) {
            $url = self::url($a[$k] ?? '');
            if ($url !== '') {
                $links[] = ['label' => $label, 'url' => $url];
            }
        }

        return [
            'header' => self::color($a['email.header_color'] ?? '', EmailLayout::NAVY),
            'button' => self::color($a['email.button_color'] ?? '', EmailLayout::ROYAL),
            'logo' => $logo,
            'logo_width' => $width,
            'signature' => trim($a['email.signature'] ?? ''),
            'links' => $links,
        ];
    }

    /** « #24355c », « 24355C » → « #24355C » ; sinon la valeur par défaut. */
    public static function color(string $value, string $default): string
    {
        $v = strtoupper(ltrim(trim($value), '#'));

        return preg_match('/^[0-9A-F]{6}$/', $v) === 1 ? '#' . $v : $default;
    }

    /** « keepnew.be » → « https://keepnew.be » ; rien d'autre que http(s). */
    public static function url(string $value): string
    {
        $v = trim($value);
        if ($v === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $v) !== 1) {
            $v = 'https://' . $v;
        }

        return filter_var($v, FILTER_VALIDATE_URL) !== false ? $v : '';
    }

    /**
     * Rapport de contraste du texte blanc sur cette couleur (WCAG).
     */
    public static function contrastWithWhite(string $hex): float
    {
        $hex = ltrim(self::color($hex, '#000000'), '#');
        $lum = 0.0;
        foreach ([0.2126, 0.7152, 0.0722] as $i => $w) {
            $c = hexdec(substr($hex, $i * 2, 2)) / 255;
            $lum += $w * ($c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4);
        }

        return round(1.05 / ($lum + 0.05), 2);
    }
}
