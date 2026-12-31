<?php

declare(strict_types=1);

namespace Keepnew\Launch;

use Keepnew\Core\Database;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SendingPause;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * Relance des anciens clients au lancement de la plateforme : un seul e-mail
 * par client, étalé sur plusieurs jours (du lundi au samedi, entre 9 h et 19 h,
 * heure de Bruxelles).
 *
 *   - `winback`     : pas revenus depuis plus longtemps que le délai du message
 *                     « Client sans rendez-vous depuis longtemps » (18 mois),
 *                     avec l'offre de retour ;
 *   - `maintenance` : entretien conseillé dépassé.
 *
 * Jamais un client désinscrit, sans e-mail, avec un rendez-vous prévu, un
 * abonnement en cours, ou déjà relancé. Vérifié de nouveau à chaque envoi : un
 * ancien client qui réserve entre-temps sort de la liste.
 */
final class FormerClients
{
    /** Fin visée de la journée d'envoi : tout est parti vers 18 h. */
    private const DAY_MINUTES = 540;
    /** Au plus par passage de la tâche planifiée. */
    private const PER_RUN = 40;

    public function __construct(
        private readonly Database $db,
        private readonly NotificationService $notifications,
    ) {
    }

    /**
     * Clients à relancer, dans l'ordre d'envoi : les échéances d'entretien les
     * plus récentes d'abord, puis les absents de longue date.
     *
     * @return list<array{customer_id:int, kind:string, category_id:int, last_start:string}>
     */
    public function candidates(): array
    {
        if (!SchemaStatus::hasColumn($this->db, 'customer_followups', 'catchup')) {
            return [];
        }
        $before = SendingPause::activeSince($this->db) ?? Clock::nowUtc()->format('Y-m-d H:i:s');
        // Une relance normale partie depuis la reprise suffit : marge d'un jour
        // pour l'horloge de la base.
        $since = (new \DateTimeImmutable($before, new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d H:i:s');
        $who = "c.anonymized_at IS NULL AND c.unsubscribed_at IS NULL
                AND c.email LIKE '%_@_%' AND c.email NOT LIKE '%@demo.invalid'
                AND (c.email_status IS NULL OR c.email_status NOT IN ('hard_bounce', 'invalid', 'blocked', 'spam'))
                AND b.reference NOT LIKE 'KN-DEMO-%'
                AND NOT EXISTS (SELECT 1 FROM bookings bo WHERE bo.customer_id = c.id AND bo.status IN ('pending', 'confirmed', 'in_progress'))
                AND NOT EXISTS (SELECT 1 FROM subscriptions su WHERE su.customer_id = c.id AND su.status = 'active')
                AND NOT EXISTS (SELECT 1 FROM customer_followups f WHERE f.customer_id = c.id AND (f.catchup = 1 OR f.created_at >= :since))
                AND NOT EXISTS (SELECT 1 FROM customer_followups fe JOIN customers ce ON ce.id = fe.customer_id
                                 WHERE fe.catchup = 1 AND ce.email = c.email)";

        $gone = [];
        foreach ($this->db->select(
            "SELECT b.customer_id, LOWER(c.email) AS email, MAX(j.scheduled_start) AS last_start
               FROM jobs j JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id
              WHERE j.status = 'completed' AND {$who}
              GROUP BY b.customer_id, c.email
             HAVING MAX(j.scheduled_start) < :limit
              ORDER BY last_start DESC, b.customer_id",
            [
                'since' => $since,
                'limit' => (new \DateTimeImmutable($before, new \DateTimeZone('UTC')))->modify('-' . $this->awayDays() . ' days')->format('Y-m-d H:i:s'),
            ],
        ) as $r) {
            $gone[(int) $r['customer_id']] = $r;
        }
        $due = $this->db->select(
            "SELECT b.customer_id, LOWER(c.email) AS email, s.category_id, MAX(j.scheduled_start) AS last_start,
                    DATE_ADD(MAX(j.scheduled_start), INTERVAL sc.rebook_after_days DAY) AS due
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               JOIN booking_items bi ON bi.job_id = j.id
               JOIN services s ON s.id = bi.service_id
               JOIN service_categories sc ON sc.id = s.category_id
              WHERE j.status = 'completed' AND sc.rebook_after_days > 0 AND {$who}
              GROUP BY b.customer_id, c.email, s.category_id, sc.rebook_after_days
             HAVING due < :before
              ORDER BY due DESC, b.customer_id",
            ['before' => $before, 'since' => $since],
        );
        // Déjà relancé autrefois pour cette même prestation : jamais deux fois.
        $done = [];
        foreach ($this->db->select('SELECT customer_id, kind, category_id, last_service_on FROM customer_followups') as $f) {
            $done[$f['kind'] . ':' . $f['customer_id'] . ':' . $f['category_id'] . ':' . $f['last_service_on']] = true;
        }

        $out = [];
        $add = static function (array $r, string $kind, int $categoryId) use (&$out, $done): void {
            $id = (int) $r['customer_id'];
            // Deux fiches pour la même adresse : un seul e-mail.
            if (isset($out[$r['email']]) || isset($done[$kind . ':' . $id . ':' . $categoryId . ':' . substr((string) $r['last_start'], 0, 10)])) {
                return;
            }
            $out[$r['email']] = ['customer_id' => $id, 'kind' => $kind, 'category_id' => $categoryId, 'last_start' => (string) $r['last_start']];
        };
        foreach ($due as $r) {
            if (!isset($gone[(int) $r['customer_id']])) {
                $add($r, 'maintenance', (int) $r['category_id']);
            }
        }
        foreach ($gone as $r) {
            $add($r, 'winback', 0);
        }

        return array_values(array_filter($out, fn (array $r): bool => $this->messageActive($r['kind'])));
    }

    /** Un passage de la tâche planifiée. Renvoie le nombre d'e-mails partis. */
    public function run(?\DateTimeImmutable $now = null): int
    {
        $perDay = SendingPause::catchupPerDay($this->db);
        if ($perDay === 0 || SendingPause::isPaused($this->db) || !SchemaStatus::hasColumn($this->db, 'customer_followups', 'catchup')) {
            return 0;
        }
        $local = ($now ?? Clock::nowUtc())->setTimezone(new \DateTimeZone(Clock::DISPLAY_TZ));
        $from = SendingPause::catchupFrom($this->db);
        $hour = (int) $local->format('G');
        if (($from !== null && $local->format('Y-m-d') < $from) || (int) $local->format('N') === 7 || $hour < 9 || $hour >= 19) {
            return 0;
        }
        // À 9 h le premier, vers 18 h le dernier : au rythme de la journée, quelle
        // que soit la fréquence de la tâche planifiée.
        $elapsed = ($hour - 9) * 60 + (int) $local->format('i') + 1;
        $target = (int) ceil($perDay * min(1, $elapsed / self::DAY_MINUTES));
        $quota = min(self::PER_RUN, $target - $this->sentOn($local));
        if ($quota <= 0) {
            return 0;
        }

        $sent = 0;
        $list = $this->candidates();
        foreach ($list as $i => $c) {
            if ($quota <= 0) {
                break;
            }
            unset($list[$i]);
            $bookingId = $this->lastBooking($c['customer_id'], $c['category_id']);
            if ($bookingId === 0) {
                continue;
            }
            $ok = $this->notifications->relaunch($c['kind'], $c['customer_id'], $c['category_id'], substr($c['last_start'], 0, 10), $bookingId);
            if ($ok !== null) {
                $quota--; // un échec compte aussi : jamais plus que le rythme choisi
                $sent += $ok ? 1 : 0;
            }
        }
        if ($list === []) {
            SendingPause::finishCatchup($this->db);
        }

        return $sent;
    }

    /**
     * De quoi remplir la page : combien par message, combien déjà relancés, et
     * la date de fin au rythme donné.
     *
     * @return array{maintenance:int, winback:int, left:int, sent:int, per_day:int, from:?string, done:bool, start:string, end:?string, today:int}
     */
    public function state(?int $perDay = null, ?string $from = null): array
    {
        $count = ['maintenance' => 0, 'winback' => 0];
        foreach ($this->candidates() as $c) {
            $count[$c['kind']]++;
        }
        $planned = SendingPause::catchupPerDay($this->db);
        $left = array_sum($count);
        $now = Clock::toDisplay(Clock::nowUtc());
        $start = max($from ?? SendingPause::catchupFrom($this->db) ?? '', $now->format('Y-m-d'));
        $today = $planned > 0 ? $this->sentOn($now) : 0;

        return $count + [
            'left' => $left,
            'sent' => $this->sent(),
            'per_day' => $planned,
            'from' => SendingPause::catchupFrom($this->db),
            'done' => SendingPause::catchupDoneAt($this->db) !== null,
            'start' => $start,
            'end' => self::lastDay($left, $perDay ?? ($planned ?: SendingPause::CATCHUP_DEFAULT), $start, $start === $now->format('Y-m-d') ? $today : 0, $now),
            'today' => $today,
        ];
    }

    /** Le message de ce groupe est-il activé, en e-mail ? */
    public function messageActive(string $kind): bool
    {
        return $this->template($kind)['active'];
    }

    /**
     * @return array{event_id:int, template_id:int, label:string, active:bool}
     */
    public function template(string $kind): array
    {
        $t = $this->db->selectOne(
            "SELECT e.id AS event_id, e.label, e.is_active AS event_active, t.id AS template_id, t.is_active
               FROM notification_events e JOIN notification_templates t ON t.event_id = e.id AND t.channel = 'email'
              WHERE e.event_key = :k ORDER BY t.is_active DESC, t.id LIMIT 1",
            ['k' => $kind === 'winback' ? NotificationService::WINBACK : NotificationService::MAINTENANCE],
        );

        return [
            'event_id' => (int) ($t['event_id'] ?? 0),
            'template_id' => (int) ($t['template_id'] ?? 0),
            'label' => (string) ($t['label'] ?? ''),
            'active' => $t !== null && (int) $t['event_active'] === 1 && (int) $t['is_active'] === 1,
        ];
    }

    /** Délai « pas revenu depuis longtemps », en jours : celui du message. */
    public function awayDays(): int
    {
        $minutes = (int) $this->db->scalar(
            "SELECT MAX(t.offset_minutes) FROM notification_templates t JOIN notification_events e ON e.id = t.event_id
              WHERE e.event_key = :k AND t.channel = 'email'",
            ['k' => NotificationService::WINBACK],
        );

        return max(30, intdiv($minutes, 1440));
    }

    /** Clients relancés depuis la page Lancement. */
    public function sent(): int
    {
        return SchemaStatus::hasColumn($this->db, 'customer_followups', 'catchup') ? (int) $this->db->scalar(
            "SELECT COUNT(DISTINCT f.customer_id) FROM customer_followups f
               JOIN notifications_log l ON l.followup_id = f.id AND l.status = 'sent' WHERE f.catchup = 1",
        ) : 0;
    }

    /** Relances du jour (heure de Bruxelles), échecs compris. */
    private function sentOn(\DateTimeImmutable $local): int
    {
        return (int) $this->db->scalar(
            'SELECT COUNT(DISTINCT f.id) FROM customer_followups f JOIN notifications_log l ON l.followup_id = f.id
              WHERE f.catchup = 1 AND l.scheduled_at >= :d',
            ['d' => $local->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
    }

    private function lastBooking(int $customerId, int $categoryId): int
    {
        return (int) ($categoryId > 0 ? $this->db->scalar(
            "SELECT j.booking_id FROM jobs j
               JOIN bookings b ON b.id = j.booking_id JOIN booking_items bi ON bi.job_id = j.id JOIN services s ON s.id = bi.service_id
              WHERE b.customer_id = :c AND s.category_id = :k AND j.status = 'completed' ORDER BY j.scheduled_start DESC LIMIT 1",
            ['c' => $customerId, 'k' => $categoryId],
        ) : $this->db->scalar(
            "SELECT j.booking_id FROM jobs j JOIN bookings b ON b.id = j.booking_id
              WHERE b.customer_id = :c AND j.status = 'completed' ORDER BY j.scheduled_start DESC LIMIT 1",
            ['c' => $customerId],
        ));
    }

    /** Dernier jour d'envoi, dimanches exclus (AAAA-MM-JJ). Null s'il n'y a personne. */
    public static function lastDay(int $clients, int $perDay, string $start, int $doneThatDay, \DateTimeImmutable $now): ?string
    {
        if ($clients <= 0 || $perDay <= 0) {
            return null;
        }
        $day = new \DateTimeImmutable($start);
        // Journée d'envoi déjà finie : on commence demain.
        if ($start === $now->format('Y-m-d') && (int) $now->format('G') >= 19) {
            $day = $day->modify('+1 day');
            $doneThatDay = 0;
        }
        $left = $clients;
        for ($i = 0; $i < 4000; $i++) {
            if ((int) $day->format('N') !== 7) {
                $left -= max(0, $perDay - $doneThatDay);
                if ($left <= 0) {
                    break;
                }
            }
            $doneThatDay = 0;
            $day = $day->modify('+1 day');
        }

        return $day->format('Y-m-d');
    }
}
