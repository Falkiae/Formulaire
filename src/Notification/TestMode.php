<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Database;

/**
 * « Mode test » : tant qu'il est actif, aucun message n'atteint un client.
 *
 *   - chaque e-mail part vers l'adresse de test, avec un bandeau
 *     « destinataire réel : … » (factures vers Accountable comprises) ;
 *   - aucun SMS ne part (noté « écarté » dans l'historique) ;
 *   - rien n'est envoyé à Brevo (ni événement, ni fiche contact) ;
 *   - les envois automatiques sont en pause (voir SendingPause) : un rappel
 *     ou une relance « envoyé » à l'adresse de test serait perdu pour le
 *     vrai client à la mise en production.
 *
 * Le filtre est posé sur l'expéditeur lui-même (TestModeMailer, TestModeSms) :
 * aucun chemin d'envoi ne peut l'oublier.
 */
final class TestMode
{
    public const KEY = 'messages.test_mode';
    public const EMAIL_KEY = 'messages.test_email';
    public const SMS_REASON = 'Mode test : SMS non envoyé';

    /** @var array<string, string|null> */
    private static array $cache = [];

    public static function isActive(Database $db): bool
    {
        return self::read($db, self::KEY) === '1';
    }

    /** Adresse qui reçoit tous les e-mails en mode test ('' si absente). */
    public static function email(Database $db): string
    {
        $v = trim((string) self::read($db, self::EMAIL_KEY));

        return filter_var($v, FILTER_VALIDATE_EMAIL) !== false ? $v : '';
    }

    /** Active le mode test (et met les envois automatiques en pause). */
    public static function enable(Database $db, string $email): void
    {
        $email = trim($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Adresse e-mail de test invalide.');
        }
        self::write($db, self::EMAIL_KEY, $email, 'string', 'Mode test : adresse qui reçoit tous les e-mails');
        self::write($db, self::KEY, '1', 'bool', 'Mode test : aucun message ne part vers les clients');
        SendingPause::pause($db);
    }

    /** Désactive le mode test. Les envois automatiques restent en pause. */
    public static function disable(Database $db): void
    {
        self::write($db, self::KEY, '0', 'bool', 'Mode test : aucun message ne part vers les clients');
    }

    /** Bandeau placé en tête d'un e-mail détourné. */
    public static function banner(string $realRecipient): string
    {
        $who = htmlspecialchars($realRecipient, ENT_QUOTES, 'UTF-8');

        return '<div style="background:#FFF4D6;border:1px solid #E8C766;color:#5A4500;padding:10px 14px;'
            . 'font:14px/1.4 Arial,sans-serif;margin:0 0 12px">'
            . '<strong>Mode test</strong> : cet e-mail n\'a pas été envoyé au client. '
            . 'Destinataire réel : <strong>' . $who . '</strong></div>';
    }

    /** Vide le cache (tests, ou après une écriture hors de cette classe). */
    public static function forget(): void
    {
        self::$cache = [];
    }

    private static function read(Database $db, string $key): ?string
    {
        if (!array_key_exists($key, self::$cache)) {
            try {
                $v = $db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]);
            } catch (\PDOException) {
                $v = null;
            }
            self::$cache[$key] = $v === null || $v === false ? null : (string) $v;
        }

        return self::$cache[$key];
    }

    private static function write(Database $db, string $key, string $value, string $type, string $label): void
    {
        $db->run(
            "INSERT INTO settings (`key`, `value`, value_type, `group`, label)
             VALUES (:k, :v, :t, 'messages', :l)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['k' => $key, 'v' => $value, 't' => $type, 'l' => $label],
        );
        self::$cache[$key] = $value;
    }
}
