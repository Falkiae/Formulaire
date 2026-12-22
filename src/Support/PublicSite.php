<?php

declare(strict_types=1);

namespace Keepnew\Support;

use Keepnew\Core\Database;

/**
 * Adresse du site public (ex. https://keepnew.be), déduite du réglage
 * « Page de réservation ». Sert à ne jamais laisser un client sur
 * l'application : sa racine mène à la connexion admin.
 */
final class PublicSite
{
    /**
     * Racine du site public, ou null si la page de réservation n'est pas
     * renseignée ou si elle est hébergée sur l'application elle-même.
     */
    public static function url(Database $db, string $appUrl): ?string
    {
        try {
            $page = trim((string) ($db->scalar("SELECT `value` FROM settings WHERE `key` = 'company.booking_page_url'") ?? ''));
        } catch (\Throwable) {
            return null;
        }
        $parts = parse_url($page);
        if (!is_array($parts) || !isset($parts['host']) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower((string) $parts['host']);
        $appHost = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
        if ($appHost !== '' && $host === $appHost) {
            return null;
        }

        return strtolower((string) $parts['scheme']) . '://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '') . '/';
    }
}
