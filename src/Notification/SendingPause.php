<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * « Envois aux clients en pause » : avant la mise en production, la tâche
 * planifiée ne programme ni n'expédie aucun message automatique (rappels,
 * relances, paniers, devis, tapis, événements Brevo).
 *
 * Les e-mails déclenchés par une action (réservation, envoi d'un devis,
 * « M'envoyer un test ») partent toujours : on peut tester la plateforme.
 *
 * À la reprise, rien n'est rattrapé : ce qui attendait dans la file est
 * écarté, et les relances ne partent que pour des échéances qui tombent
 * après la reprise (settings `messages.active_since`).
 */
final class SendingPause
{
    public const KEY = 'messages.paused';
    public const SINCE_KEY = 'messages.active_since';
    public const PAUSED_AT_KEY = 'messages.paused_at';
    public const SKIP_REASON = 'Envois en pause : non rattrapé à la reprise';
    public const CATCHUP_KEY = 'messages.catchup_per_day';
    /** Premier jour de la relance étalée (AAAA-MM-JJ, heure de Bruxelles). */
    public const CATCHUP_FROM_KEY = 'messages.catchup_from';
    /** Tous les anciens clients sont passés (UTC). */
    public const CATCHUP_DONE_KEY = 'messages.catchup_done_at';
    public const CATCHUP_DEFAULT = 40;
    public const CATCHUP_MIN = 5;
    public const CATCHUP_MAX = 300;

    /** @var array<string, string|null> */
    private static array $cache = [];

    public static function isPaused(Database $db): bool
    {
        return self::read($db, self::KEY) === '1';
    }

    /** Date (UTC) de la dernière reprise, ou null si jamais mise en pause. */
    public static function activeSince(Database $db): ?string
    {
        $v = trim((string) self::read($db, self::SINCE_KEY));

        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) === 1 ? $v : null;
    }

    /** Date (UTC) de la mise en pause, ou null. */
    public static function pausedAt(Database $db): ?string
    {
        $v = trim((string) self::read($db, self::PAUSED_AT_KEY));

        return $v !== '' ? $v : null;
    }

    public static function pause(Database $db): void
    {
        if (self::isPaused($db)) {
            return;
        }
        self::write($db, self::KEY, '1', 'bool', 'Envois automatiques aux clients en pause');
        self::write($db, self::PAUSED_AT_KEY, Clock::nowUtc()->format('Y-m-d H:i:s'), 'string', 'Mise en pause des envois');
    }

    /**
     * Reprend les envois. Écarte ce qui attendait et renvoie le nombre de
     * messages écartés.
     */
    public static function resume(Database $db, ?\DateTimeImmutable $now = null): int
    {
        if (!self::isPaused($db)) {
            return 0;
        }
        $now ??= Clock::nowUtc();
        $nowStr = $now->format('Y-m-d H:i:s');
        $skipped = $db->run(
            "UPDATE notifications_log SET status = 'skipped', error = :r
              WHERE status = 'queued' AND (scheduled_at IS NULL OR scheduled_at <= :now)",
            ['r' => self::SKIP_REASON, 'now' => $nowStr],
        )->rowCount();
        // Événements Brevo en attente (relances signalées, etc.) : écartés
        // aussi, les fiches contact restent à synchroniser.
        try {
            $db->run(
                "UPDATE brevo_sync_queue SET status = 'failed', last_error = :r WHERE status = 'queued' AND kind = 'event'",
                ['r' => self::SKIP_REASON],
            );
        } catch (\PDOException) {
            // Table absente (Brevo jamais installé) : rien à écarter.
        }
        self::write($db, self::SINCE_KEY, $nowStr, 'string', 'Reprise des envois (rien d\'antérieur n\'est rattrapé)');
        self::write($db, self::KEY, '0', 'bool', 'Envois automatiques aux clients en pause');

        return $skipped;
    }

    /**
     * Borne basse pour les relances : `max($oldest, reprise)`. Une échéance
     * antérieure à la reprise n'est jamais rattrapée.
     */
    public static function notBefore(Database $db, string $oldest): string
    {
        $since = self::activeSince($db);

        return $since !== null && $since > $oldest ? $since : $oldest;
    }

    /**
     * Pour une relance due « N après un envoi » : l'envoi d'origine doit être
     * postérieur à `reprise − délai` (l'échéance tombe alors après la reprise).
     * `$delay` au format DateTime::modify, ex. '3 days', '120 minutes'.
     */
    public static function sentNotBefore(Database $db, string $delay): string
    {
        $since = self::activeSince($db);
        if ($since === null) {
            return '1970-01-01 00:00:00';
        }

        return (new \DateTimeImmutable($since, new \DateTimeZone('UTC')))->modify('-' . $delay)->format('Y-m-d H:i:s');
    }

    /**
     * Relance étalée des anciens clients (Réglages → Lancement) : nombre de
     * clients relancés par jour, 0 = pas programmée.
     */
    public static function catchupPerDay(Database $db): int
    {
        return max(0, min(self::CATCHUP_MAX, (int) self::read($db, self::CATCHUP_KEY)));
    }

    /** Premier jour (AAAA-MM-JJ, heure de Bruxelles), ou null. */
    public static function catchupFrom(Database $db): ?string
    {
        $v = trim((string) self::read($db, self::CATCHUP_FROM_KEY));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : null;
    }

    public static function catchupDoneAt(Database $db): ?string
    {
        $v = trim((string) self::read($db, self::CATCHUP_DONE_KEY));

        return $v !== '' ? $v : null;
    }

    public static function setCatchup(Database $db, int $perDay, ?string $from = null): void
    {
        $perDay = $perDay <= 0 ? 0 : max(self::CATCHUP_MIN, min(self::CATCHUP_MAX, $perDay));
        self::write($db, self::CATCHUP_KEY, (string) $perDay, 'int', 'Relance des anciens clients (clients par jour, 0 = aucune)');
        if ($perDay > 0) {
            self::write($db, self::CATCHUP_FROM_KEY, (string) $from, 'string', 'Relance des anciens clients : premier jour');
            self::write($db, self::CATCHUP_DONE_KEY, '', 'string', 'Relance des anciens clients : terminée');
        }
    }

    /** Tout le monde est passé : la relance s'arrête d'elle-même. */
    public static function finishCatchup(Database $db): void
    {
        self::setCatchup($db, 0);
        self::write($db, self::CATCHUP_DONE_KEY, Clock::nowUtc()->format('Y-m-d H:i:s'), 'string', 'Relance des anciens clients : terminée');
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
