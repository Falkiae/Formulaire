<?php

declare(strict_types=1);

namespace Keepnew\Launch;

use Keepnew\Booking\SeriesService;
use Keepnew\Core\Database;
use Keepnew\Notification\ClientMute;
use Keepnew\Notification\NotificationService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\SchemaStatus;

/**
 * E-mail de bienvenue sur la nouvelle plateforme : une seule fois, aux clients
 * qui ont un rendez-vous ou un abonnement à venir et qui n'ont encore reçu
 * aucun lien pour le gérer.
 *
 * Une ligne par client dans `launch_recipients` : c'est elle qui garantit que
 * personne ne le reçoit deux fois, même si la page est rechargée ou si la tâche
 * planifiée passe pendant l'envoi.
 */
final class Welcome
{
    public const ONE = 'launch_booking';
    public const SEVERAL = 'launch_bookings';
    public const SUBSCRIPTION = 'launch_subscription';
    public const SENT_KEY = 'launch.welcome_sent_at';

    /** Parti chez le client. En mode test (« test:… »), c'est l'adresse de test qui l'a reçu : le client attend toujours son lien. */
    private const RECEIVED = "l.status = 'sent' AND (l.provider_ref IS NULL OR l.provider_ref NOT LIKE 'test:%')";

    /** Un envoi réservé mais jamais terminé (serveur coupé) : vérifié après ce délai. */
    private const STUCK_MINUTES = 15;

    public function __construct(
        private readonly Database $db,
        private readonly NotificationService $notifications,
    ) {
    }

    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'launch_recipients', 'status');
    }

    /**
     * Rendez-vous à venir d'un client (ou de tous) qui n'a pas encore reçu de
     * lien pour les gérer.
     *
     * @return array<int, list<array<string, mixed>>> par client
     */
    private static function visits(Database $db, ?int $customerId = null, bool $all = false): array
    {
        $told = $all ? '' : "AND NOT EXISTS (SELECT 1 FROM notifications_log l
                                WHERE l.booking_id = b.id AND l.channel = 'email' AND " . self::RECEIVED . "
                                  AND l.event_key IN ('booking_confirmed', 'booking_link', 'booking_link_reminder'))"
            . (SchemaStatus::hasColumn($db, 'bookings', 'series_id')
                ? " AND NOT EXISTS (SELECT 1 FROM notifications_log l WHERE l.series_id = b.series_id AND l.channel = 'email'
                                       AND " . self::RECEIVED . " AND l.event_key = 'series_confirmed')" : '');
        $rows = $db->select(
            "SELECT b.customer_id, b.id AS booking_id, b.manage_token, j.id AS job_id, j.scheduled_start, j.mode
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
              WHERE j.status = 'scheduled' AND j.scheduled_start > :now AND b.status = 'confirmed'
                AND b.subscription_id IS NULL AND b.reference NOT LIKE 'KN-DEMO-%'" . ClientMute::sql($db, 'b') . "
                AND c.anonymized_at IS NULL AND c.email LIKE '%_@_%' AND c.email NOT LIKE '%@demo.invalid'
                " . ($customerId !== null ? 'AND b.customer_id = :c' : '') . " {$told}
              ORDER BY j.scheduled_start, j.id",
            ['now' => Clock::nowUtc()->format('Y-m-d H:i:s')] + ($customerId !== null ? ['c' => $customerId] : []),
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['customer_id']][] = $r;
        }

        return $out;
    }

    /**
     * Abonnements en cours dont le client n'a pas encore reçu la page.
     *
     * @return array<int, list<array<string, mixed>>> par client
     */
    private static function subscriptions(Database $db, ?int $customerId = null, bool $all = false): array
    {
        $rows = $db->select(
            "SELECT s.customer_id, s.id, s.label, s.manage_token,
                    (SELECT COUNT(*) FROM jobs j JOIN bookings b ON b.id = j.booking_id
                      WHERE b.subscription_id = s.id AND b.status <> 'cancelled' AND j.status = 'scheduled' AND j.scheduled_start > :now) AS passages,
                    (SELECT MIN(j.scheduled_start) FROM jobs j JOIN bookings b ON b.id = j.booking_id
                      WHERE b.subscription_id = s.id AND b.status <> 'cancelled' AND j.status = 'scheduled' AND j.scheduled_start > :now2) AS next_start
               FROM subscriptions s
               JOIN customers c ON c.id = s.customer_id
              WHERE s.status = 'active' AND c.anonymized_at IS NULL AND c.email LIKE '%_@_%' AND c.email NOT LIKE '%@demo.invalid'" . ClientMute::sql($db, 's') . "
                " . ($customerId !== null ? 'AND s.customer_id = :c' : '')
                . ($all ? '' : " AND NOT EXISTS (SELECT 1 FROM notifications_log l WHERE l.subscription_id = s.id AND l.channel = 'email'
                                       AND " . self::RECEIVED . " AND l.event_key = 'subscription_welcome')") . '
              ORDER BY next_start IS NULL, next_start, s.id',
            ['now' => $n = Clock::nowUtc()->format('Y-m-d H:i:s'), 'now2' => $n] + ($customerId !== null ? ['c' => $customerId] : []),
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['customer_id']][] = $r;
        }

        return $out;
    }

    /**
     * Ce que l'e-mail doit contenir pour un client. Null : plus rien à annoncer.
     *
     * @return array{event:string, visits:list<array<string,mixed>>, subscriptions:list<array<string,mixed>>}|null
     */
    public static function contentFor(Database $db, int $customerId, bool $all = false): ?array
    {
        return self::shape(
            self::visits($db, $customerId, $all)[$customerId] ?? [],
            self::subscriptions($db, $customerId, $all)[$customerId] ?? [],
        );
    }

    /**
     * @param list<array<string,mixed>> $visits
     * @param list<array<string,mixed>> $subs
     * @return array{event:string, visits:list<array<string,mixed>>, subscriptions:list<array<string,mixed>>}|null
     */
    private static function shape(array $visits, array $subs): ?array
    {
        if ($visits === [] && $subs === []) {
            return null;
        }

        return [
            'event' => $subs !== [] ? self::SUBSCRIPTION : (count($visits) === 1 ? self::ONE : self::SEVERAL),
            'visits' => $visits,
            'subscriptions' => $subs,
        ];
    }

    /**
     * La liste de la page : ceux qui le recevront (ou décochés), puis, une fois
     * l'envoi fait, ceux qui l'ont reçu.
     *
     * @return list<array{id:int, name:string, detail:string, event:string, status:string, error:string, sent_at:?string}>
     *         status : new | skipped | queued | sending | sent | failed
     */
    public function recipients(): array
    {
        if (!self::enabled($this->db)) {
            return [];
        }
        $visits = self::visits($this->db);
        $subs = self::subscriptions($this->db);
        $known = [];
        foreach ($this->db->select('SELECT * FROM launch_recipients') as $r) {
            $known[(int) $r['customer_id']] = $r;
        }
        $ids = array_values(array_unique([...array_keys($visits), ...array_keys($subs), ...array_keys($known)]));
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach ($this->db->select('SELECT id, first_name, last_name, company_name FROM customers WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')') as $c) {
            $person = trim($c['first_name'] . ' ' . $c['last_name']);
            $company = trim((string) $c['company_name']);
            $names[(int) $c['id']] = $company !== '' ? $company . ($person !== '' && $person !== $company ? ' (' . $person . ')' : '') : ($person ?: 'Client n° ' . $c['id']);
        }
        $out = [];
        foreach ($ids as $id) {
            $content = self::shape($visits[$id] ?? [], $subs[$id] ?? []);
            $row = $known[$id] ?? null;
            if (!isset($names[$id]) || ($content === null && ($row === null || $row['status'] === 'skipped'))) {
                continue; // supprimé, ou décoché puis plus rien à annoncer
            }
            $first = $content !== null ? min(array_filter([
                $content['visits'][0]['scheduled_start'] ?? null, $content['subscriptions'][0]['next_start'] ?? null,
            ]) ?: ['9999']) : '0000';
            $out[] = [
                'id' => $id,
                'name' => $names[$id],
                'detail' => $row !== null && $row['status'] !== 'skipped' ? (string) $row['detail'] : ($content !== null ? self::detail($content) : ''),
                'event' => $row !== null && $row['status'] !== 'skipped' ? (string) $row['event_key'] : (string) ($content['event'] ?? ''),
                'status' => (string) ($row['status'] ?? 'new'),
                'error' => (string) ($row['error'] ?? ''),
                'sent_at' => $row['sent_at'] ?? null,
                'first' => $first,
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['status'] === 'sent', $a['first'], $a['name']] <=> [$b['status'] === 'sent', $b['first'], $b['name']]);

        return array_map(static function (array $r): array {
            unset($r['first']);

            return $r;
        }, $out);
    }

    /** « 3 rendez-vous, premier le lundi 18 janvier » */
    private static function detail(array $content): string
    {
        $day = static fn (string $utc): string => self::day(Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC'))));
        $parts = [];
        foreach ($content['subscriptions'] as $s) {
            $n = (int) $s['passages'];
            $parts[] = 'Abonnement' . ($n > 0 ? ', ' . $n . ' passage' . ($n > 1 ? 's' : '') . ', prochain le ' . $day((string) $s['next_start']) : ', aucun passage planifié');
        }
        $n = count($content['visits']);
        if ($n > 0) {
            $parts[] = $n . ' rendez-vous, ' . ($n > 1 ? 'premier ' : '') . 'le ' . $day((string) $content['visits'][0]['scheduled_start']);
        }

        return implode(' · ', $parts);
    }

    /** « lundi 18 janvier », avec l'année seulement si la date est lointaine (plus de dix mois). */
    public static function day(\DateTimeImmutable $local): string
    {
        return DateFmt::long($local->format('Y-m-d'), abs($local->getTimestamp() - Clock::nowUtc()->getTimestamp()) > 300 * 86400);
    }

    /** « Lundi 18 janvier, à 8 h 30 » (ou « …, à 14 h, à l'atelier »). */
    public static function when(string $utc, string $mode): string
    {
        $local = Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
        $day = self::day($local);

        return mb_strtoupper(mb_substr($day, 0, 1)) . mb_substr($day, 1) . ', à ' . SeriesService::hour($local->format('H:i'))
            . ($mode === 'workshop' ? ', à l\'atelier' : '');
    }

    /** Coche ou décoche un client. Sans effet une fois l'e-mail parti. */
    public function choose(int $customerId, bool $keep): bool
    {
        if ($keep) {
            return $this->db->run("DELETE FROM launch_recipients WHERE customer_id = :c AND status = 'skipped'", ['c' => $customerId])->rowCount() > 0;
        }
        if (self::contentFor($this->db, $customerId) === null) {
            return false;
        }

        return $this->db->run("INSERT IGNORE INTO launch_recipients (customer_id, status) VALUES (:c, 'skipped')", ['c' => $customerId])->rowCount() > 0;
    }

    /**
     * Met en file tous les clients cochés, puis envoie aussitôt. Ce qui ne passe
     * pas dans le temps imparti part avec la tâche planifiée.
     *
     * @return int nombre de clients mis en file
     */
    public function send(int $seconds = 20): int
    {
        $n = 0;
        foreach ($this->recipients() as $r) {
            if ($r['status'] !== 'new') {
                continue;
            }
            $n += $this->db->run(
                "INSERT IGNORE INTO launch_recipients (customer_id, status, event_key, detail) VALUES (:c, 'queued', :e, :d)",
                ['c' => $r['id'], 'e' => $r['event'], 'd' => mb_substr($r['detail'], 0, 190)],
            )->rowCount();
        }
        if ($n > 0) {
            $this->db->run(
                "INSERT INTO settings (`key`, `value`, value_type, `group`, label) VALUES (:k, :v, 'string', 'messages', 'E-mail de bienvenue : envoi')
                 ON DUPLICATE KEY UPDATE `value` = IF(`value` IS NULL OR `value` = '', VALUES(`value`), `value`)",
                ['k' => self::SENT_KEY, 'v' => Clock::nowUtc()->format('Y-m-d H:i:s')],
            );
        }
        $this->process($seconds);

        return $n;
    }

    /** Remet en file les envois en échec. */
    public function retry(int $seconds = 20): int
    {
        $n = $this->db->run("UPDATE launch_recipients SET status = 'queued', error = NULL WHERE status = 'failed'")->rowCount();
        $this->process($seconds);

        return $n;
    }

    /** Envoie ce qui attend. Renvoie le nombre d'e-mails partis. */
    public function process(int $seconds = 40): int
    {
        if (!self::enabled($this->db)) {
            return 0;
        }
        $this->recoverStuck();
        $until = microtime(true) + $seconds;
        $sent = 0;
        while (microtime(true) < $until) {
            $row = $this->db->selectOne("SELECT customer_id FROM launch_recipients WHERE status = 'queued' ORDER BY created_at, customer_id LIMIT 1");
            if ($row === null) {
                break;
            }
            $id = (int) $row['customer_id'];
            // Réservé avant l'envoi : deux passages en même temps n'écrivent pas deux fois.
            if ($this->db->run("UPDATE launch_recipients SET status = 'sending', sent_at = :t WHERE customer_id = :c AND status = 'queued'",
                ['t' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'c' => $id])->rowCount() !== 1) {
                continue;
            }
            $sent += $this->sendOne($id) ? 1 : 0;
        }

        return $sent;
    }

    private function sendOne(int $customerId): bool
    {
        // Relu au dernier moment : le client a pu annuler ou ajouter un rendez-vous.
        $content = self::contentFor($this->db, $customerId);
        if ($content === null) {
            $this->db->run('DELETE FROM launch_recipients WHERE customer_id = :c', ['c' => $customerId]);

            return false; // plus rien à annoncer
        }
        try {
            $n = $this->notifications->triggerEntity('launch', $content['event'], $customerId);
            $log = $n > 0 ? $this->lastLog($customerId) : null;
            $ok = ($log['status'] ?? '') === 'sent';
            $error = $n === 0 ? 'Message désactivé dans Messages aux clients' : (string) ($log['error'] ?? 'Envoi refusé');
        } catch (\Throwable $e) {
            $ok = false;
            $error = $e->getMessage();
        }
        $this->db->run('UPDATE launch_recipients SET event_key = :e, detail = :d WHERE customer_id = :c', [
            'e' => $content['event'], 'd' => mb_substr(self::detail($content), 0, 190), 'c' => $customerId,
        ]);
        $this->mark($customerId, $ok ? 'sent' : 'failed', $ok ? null : $error);

        return $ok;
    }

    private function mark(int $customerId, string $status, ?string $error): void
    {
        $this->db->run('UPDATE launch_recipients SET status = :s, error = :e WHERE customer_id = :c', [
            's' => $status, 'e' => $error !== null ? mb_substr($error, 0, 255) : null, 'c' => $customerId,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function lastLog(int $customerId): ?array
    {
        return $this->db->selectOne(
            "SELECT status, error FROM notifications_log WHERE customer_id = :c AND event_key LIKE 'launch\\_%' ORDER BY id DESC LIMIT 1",
            ['c' => $customerId],
        );
    }

    /** Envoi interrompu au milieu : l'historique dit s'il est parti. */
    private function recoverStuck(): void
    {
        foreach ($this->db->select(
            "SELECT customer_id FROM launch_recipients WHERE status = 'sending' AND sent_at < :t",
            ['t' => Clock::nowUtc()->modify('-' . self::STUCK_MINUTES . ' minutes')->format('Y-m-d H:i:s')],
        ) as $r) {
            $sent = ($this->lastLog((int) $r['customer_id'])['status'] ?? '') === 'sent';
            $this->mark((int) $r['customer_id'], $sent ? 'sent' : 'failed', $sent ? null : 'Envoi interrompu');
        }
    }

    /** Date du premier envoi (UTC), ou null. */
    public static function sentAt(Database $db): ?string
    {
        $v = trim((string) $db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => self::SENT_KEY]));

        return $v !== '' ? $v : null;
    }

    /**
     * L'e-mail de bienvenue doit-il encore partir ? Un abonnement repris de
     * l'ancien outil attend alors cet e-mail au lieu de recevoir « Bienvenue »
     * tout de suite.
     */
    public static function pending(Database $db): bool
    {
        return self::enabled($db) && self::sentAt($db) === null;
    }

    /**
     * Exemples pour l'aperçu et l'e-mail de test : de vrais clients concernés
     * par cette version du message.
     *
     * @return list<array{id:int, label:string}>
     */
    public static function samples(Database $db, string $event): array
    {
        if (!self::enabled($db)) {
            return [];
        }
        $visits = self::visits($db, null, true);
        $subs = self::subscriptions($db, null, true);
        $out = [];
        foreach (array_unique([...array_keys($visits), ...array_keys($subs)]) as $id) {
            $content = self::shape($visits[$id] ?? [], $subs[$id] ?? []);
            if ($content === null || $content['event'] !== $event) {
                continue;
            }
            $c = $db->selectOne('SELECT first_name, company_name FROM customers WHERE id = :id', ['id' => $id]) ?? [];
            $out[] = ['id' => $id, 'label' => trim(($c['first_name'] ?? '') ?: (string) ($c['company_name'] ?? '')) . ' · ' . self::detail($content)];
            if (count($out) === 6) {
                break;
            }
        }

        return $out;
    }
}
