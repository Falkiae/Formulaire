<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * Réglages → Messages envoyés : combien d'e-mails et de SMS sont partis vers
 * les clients, lesquels, et s'ils sont arrivés. Tout vient de
 * notifications_log ; rien n'est enregistré en plus.
 *
 * Pas comptés : les envois du mode test (référence « test:… ») et les
 * événements publicitaires (destinataire « meta_capi »).
 */
final class SentMessages
{
    public const PERIODS = ['7j' => '7 jours', 'mois' => 'Ce mois', 'mois-dernier' => 'Mois dernier', 'annee' => 'Cette année'];
    public const DEFAULT_PERIOD = 'mois';
    public const PAGE = 30;

    /** Retours de Brevo (voir BrevoWebhook::DELIVERY). */
    private const OPENED = ['ouvert', 'cliqué', 'désinscrit'];
    private const ARRIVED = ['délivré', 'signalé comme spam', 'ouvert', 'cliqué', 'désinscrit'];
    private const LOST = [
        'rebond définitif' => 'L\'adresse e-mail n\'existe pas',
        'adresse invalide' => 'L\'adresse e-mail n\'est pas valable',
        'rebond temporaire' => 'Sa boîte est pleine ou ne répond pas',
        'bloqué' => 'Adresse bloquée dans Brevo',
        'erreur' => 'Brevo a refusé l\'envoi',
        'refusé' => 'Brevo a refusé l\'envoi',
    ];

    private const MONTHS = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    private const MONTHS_SHORT = ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    private const DAYS = ['', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];

    /** Moment du message : envoi, sinon heure prévue, sinon création. */
    private const AT = 'COALESCE(l.sent_at, l.scheduled_at, l.created_at)';
    private const REAL = "l.recipient <> 'meta_capi' AND (l.provider_ref IS NULL OR l.provider_ref NOT LIKE 'test:%')";

    public function __construct(private readonly Database $db, private readonly ?\DateTimeImmutable $now = null)
    {
    }

    public static function period(string $asked): string
    {
        return isset(self::PERIODS[$asked]) ? $asked : self::DEFAULT_PERIOD;
    }

    /** Le message est-il perdu (jamais parti, ou refusé à l'arrivée) ? */
    public static function lost(string $status, ?string $delivery): bool
    {
        return $status === 'failed' || isset(self::LOST[(string) $delivery]);
    }

    /**
     * @return array{
     *   email: array{sent:int, arrived:int, opened:int, unknown:int, not_sent:int},
     *   sms: array{sent:int, not_sent:int},
     *   rows: list<array{key:string, label:string, email:int, sms:int}>,
     *   problems: list<array{customer_id:?int, name:string, channel:string, label:string, reason:string, detail:string, count:int, not_sent:bool}>,
     *   problem_count: int,
     *   bars: list<array{short:string, long:string, email:int, sms:int, future:bool}>,
     *   by_month: bool
     * }
     */
    public function overview(string $period): array
    {
        [$from, $to] = $this->bounds($period);
        $email = ['sent' => 0, 'arrived' => 0, 'opened' => 0, 'unknown' => 0, 'not_sent' => 0];
        $sms = ['sent' => 0, 'not_sent' => 0];
        $rows = [];
        foreach ($this->db->select(
            'SELECT l.event_key, l.channel, MAX(e.label) AS label, COUNT(*) AS n,
                    SUM(COALESCE(l.delivery_status, \'\') IN (' . self::in(self::ARRIVED) . ')) AS arrived,
                    SUM(COALESCE(l.delivery_status, \'\') IN (' . self::in(self::OPENED) . ')) AS opened,
                    SUM(COALESCE(l.delivery_status, \'\') IN (' . self::in(array_keys(self::LOST)) . ')) AS lost
               FROM notifications_log l
               LEFT JOIN notification_events e ON e.event_key = l.event_key
              WHERE l.status = \'sent\' AND ' . self::REAL . ' AND ' . self::AT . ' >= :from AND ' . self::AT . ' < :to
              GROUP BY l.event_key, l.channel',
            ['from' => self::sql($from), 'to' => self::sql($to)],
        ) as $r) {
            $key = (string) $r['event_key'];
            $n = (int) $r['n'];
            $rows[$key] ??= ['key' => $key, 'label' => self::label($r['label']), 'email' => 0, 'sms' => 0];
            if ($r['channel'] === 'sms') {
                $rows[$key]['sms'] += $n;
                $sms['sent'] += $n;
                continue;
            }
            $rows[$key]['email'] += $n;
            $email['sent'] += $n;
            $email['arrived'] += (int) $r['arrived'];
            $email['opened'] += (int) $r['opened'];
            $email['unknown'] += $n - (int) $r['arrived'] - (int) $r['lost'];
        }
        usort($rows, static fn (array $a, array $b): int => ($b['email'] + $b['sms'] <=> $a['email'] + $a['sms']) ?: strcmp($a['label'], $b['label']));

        $problems = $this->problems($from, $to);
        $count = 0;
        foreach ($problems as $p) {
            $count += $p['count'];
            if ($p['not_sent']) {
                ${$p['channel']}['not_sent'] += $p['count'];
            }
        }

        return [
            'email' => $email,
            'sms' => $sms,
            'rows' => $rows,
            'problems' => $problems,
            'problem_count' => $count,
            'bars' => $this->bars($period, $from, $to),
            'by_month' => $period === 'annee',
        ];
    }

    /**
     * Un message, client par client, du plus récent au plus ancien.
     *
     * @return array{label:string, words:string, email:int, sms:int, next:?int, people:list<array{customer_id:?int, name:string, when:string, channel:string, state:string, tone:string}>}|null
     */
    public function detail(string $period, string $eventKey, int $offset = 0): ?array
    {
        [$from, $to] = $this->bounds($period);
        $params = ['from' => self::sql($from), 'to' => self::sql($to), 'k' => $eventKey];
        $where = 'l.event_key = :k AND ' . self::REAL . ' AND ' . self::AT . ' >= :from AND ' . self::AT . ' < :to';
        $sent = $this->db->selectOne(
            "SELECT COUNT(*) AS n, SUM(l.channel = 'sms') AS sms, (SELECT e.label FROM notification_events e WHERE e.event_key = :k2 LIMIT 1) AS label
               FROM notifications_log l WHERE l.status = 'sent' AND " . $where,
            $params + ['k2' => $eventKey],
        );
        if ($sent === null || (int) $sent['n'] === 0) {
            return null;
        }
        $offset = max(0, $offset);
        $list = $this->db->select(
            'SELECT l.channel, l.status, l.delivery_status, ' . self::AT . ' AS at, ' . self::WHO . '
               FROM notifications_log l ' . self::CLIENT . '
              WHERE (l.status IN (\'sent\', \'failed\') OR (l.status = \'skipped\' AND l.error = :foreign)) AND ' . $where . '
              ORDER BY at DESC, l.id DESC LIMIT ' . (self::PAGE + 1) . ' OFFSET ' . $offset,
            $params + ['foreign' => NotificationService::SMS_NOT_BELGIAN],
        );
        $people = [];
        foreach (array_slice($list, 0, self::PAGE) as $r) {
            [$state, $tone] = self::state($r);
            $people[] = [
                'customer_id' => $r['customer_id'] !== null ? (int) $r['customer_id'] : null,
                'name' => self::name($r),
                'when' => self::when((string) $r['at']),
                'channel' => (string) $r['channel'],
                'state' => $state,
                'tone' => $tone,
            ];
        }
        $local = Clock::toDisplay($from);

        return [
            'label' => self::label($sent['label']),
            'words' => match ($period) {
                '7j' => 'ces 7 derniers jours',
                'annee' => 'en ' . $local->format('Y'),
                default => 'en ' . self::MONTHS[(int) $local->format('n')],
            },
            'email' => (int) $sent['n'] - (int) $sent['sms'],
            'sms' => (int) $sent['sms'],
            'next' => count($list) > self::PAGE ? $offset + self::PAGE : null,
            'people' => $people,
        ];
    }

    /** Le client, quel que soit ce à quoi le message est rattaché. */
    private const CLIENT = 'LEFT JOIN bookings b ON b.id = l.booking_id
               LEFT JOIN customer_followups fo ON fo.id = l.followup_id
               LEFT JOIN subscriptions su ON su.id = l.subscription_id
               LEFT JOIN booking_series se ON se.id = l.series_id
               LEFT JOIN requests rq ON rq.id = l.request_id
               LEFT JOIN rug_orders ro ON ro.id = l.rug_order_id
               LEFT JOIN carts ca ON ca.id = l.cart_id
               LEFT JOIN customers c ON c.id = COALESCE(l.customer_id, b.customer_id, fo.customer_id, su.customer_id, se.customer_id, rq.customer_id, ro.customer_id, ca.customer_id)';
    private const WHO = 'c.id AS customer_id, c.first_name, c.last_name, c.company_name, ca.first_name AS cart_name, l.recipient';

    /**
     * Messages jamais partis ou pas arrivés, un client par ligne. Un message
     * renvoyé avec succès depuis n'est plus un problème.
     *
     * @return list<array{customer_id:?int, name:string, channel:string, label:string, reason:string, detail:string, count:int, not_sent:bool}>
     */
    private function problems(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $lost = self::in(array_keys(self::LOST));
        $same = implode(' AND ', array_map(
            static fn (string $col): string => 'o.' . $col . ' <=> l.' . $col,
            ['booking_id', 'cart_id', 'followup_id', 'subscription_id', 'series_id', 'request_id', 'rug_order_id', 'customer_id'],
        ));
        $out = [];
        foreach ($this->db->select(
            'SELECT l.channel, l.status, l.delivery_status, l.error, e.label, ' . self::WHO . '
               FROM notifications_log l ' . self::CLIENT . '
               LEFT JOIN notification_events e ON e.event_key = l.event_key
              WHERE (l.status = \'failed\' OR (l.status = \'skipped\' AND l.error = :foreign) OR (l.status = \'sent\' AND l.delivery_status IN (' . $lost . ')))
                AND ' . self::REAL . ' AND ' . self::AT . ' >= :from AND ' . self::AT . ' < :to
                AND NOT EXISTS (SELECT 1 FROM notifications_log o
                                 WHERE o.id > l.id AND o.event_key = l.event_key AND o.channel = l.channel AND o.status = \'sent\'
                                   AND COALESCE(o.delivery_status, \'\') NOT IN (' . $lost . ') AND ' . $same . ')
              ORDER BY ' . self::AT . ' DESC, l.id DESC',
            ['foreign' => NotificationService::SMS_NOT_BELGIAN, 'from' => self::sql($from), 'to' => self::sql($to)],
        ) as $r) {
            $failed = $r['status'] === 'failed';
            $reason = match (true) {
                $failed => 'L\'envoi a échoué',
                $r['status'] === 'skipped' => 'Le numéro n\'est pas un mobile belge',
                default => self::LOST[(string) $r['delivery_status']] ?? 'Pas arrivé',
            };
            $key = ($r['customer_id'] ?? $r['recipient']) . '|' . $r['channel'] . '|' . $reason;
            if (isset($out[$key])) {
                $out[$key]['count']++;
                continue;
            }
            $out[$key] = [
                'customer_id' => $r['customer_id'] !== null ? (int) $r['customer_id'] : null,
                'name' => self::name($r),
                'channel' => (string) $r['channel'],
                'label' => self::label($r['label']),
                'reason' => $reason,
                'detail' => $failed ? trim((string) $r['error']) : '',
                'count' => 1,
                'not_sent' => $r['status'] !== 'sent',
            ];
        }

        return array_values($out);
    }

    /**
     * Un jour (ou un mois) par barre, heure de Bruxelles.
     *
     * @return list<array{short:string, long:string, email:int, sms:int, future:bool}>
     */
    private function bars(string $period, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $year = $period === 'annee';
        $today = $this->today();
        $bars = [];
        for ($d = Clock::toDisplay($from), $end = Clock::toDisplay($to); $d < $end; $d = $d->modify($year ? '+1 month' : '+1 day')) {
            $n = (int) $d->format('j');
            $day = self::DAYS[(int) $d->format('N')];
            $month = self::MONTHS[(int) $d->format('n')];
            $bars[$d->format($year ? 'Y-m' : 'Y-m-d')] = [
                'short' => match (true) {
                    $year => self::MONTHS_SHORT[(int) $d->format('n')],
                    $period === '7j' => mb_substr($day, 0, 3) . '. ' . $n,
                    default => $n === 1 || $n % 5 === 0 ? (string) $n : '',
                },
                'long' => $year ? $month : $day . ' ' . ($n === 1 ? '1er' : $n) . ' ' . $month,
                'email' => 0,
                'sms' => 0,
                'future' => $d > $today,
            ];
        }
        // Par heure en base, puis au bon jour ici : le passage à l'heure d'été
        // ne dépend pas des fuseaux installés sur le serveur.
        foreach ($this->db->select(
            'SELECT DATE_FORMAT(' . self::AT . ', \'%Y-%m-%d %H:00:00\') AS h, l.channel, COUNT(*) AS n
               FROM notifications_log l
              WHERE l.status = \'sent\' AND ' . self::REAL . ' AND ' . self::AT . ' >= :from AND ' . self::AT . ' < :to
              GROUP BY h, l.channel',
            ['from' => self::sql($from), 'to' => self::sql($to)],
        ) as $r) {
            $key = Clock::toDisplay(new \DateTimeImmutable((string) $r['h'], new \DateTimeZone('UTC')))->format($year ? 'Y-m' : 'Y-m-d');
            if (isset($bars[$key])) {
                $bars[$key][$r['channel'] === 'sms' ? 'sms' : 'email'] += (int) $r['n'];
            }
        }

        return array_values($bars);
    }

    /** @return array{0:\DateTimeImmutable, 1:\DateTimeImmutable} début et fin (exclue), en UTC */
    private function bounds(string $period): array
    {
        $today = $this->today();
        $month = $today->modify('first day of this month');
        [$from, $to] = match (self::period($period)) {
            '7j' => [$today->modify('-6 days'), $today->modify('+1 day')],
            'mois-dernier' => [$month->modify('-1 month'), $month],
            'annee' => [$today->setDate((int) $today->format('Y'), 1, 1), $today->setDate((int) $today->format('Y') + 1, 1, 1)],
            default => [$month, $month->modify('+1 month')],
        };

        return [Clock::toUtc($from), Clock::toUtc($to)];
    }

    /** Aujourd'hui à minuit, heure de Bruxelles. */
    private function today(): \DateTimeImmutable
    {
        return Clock::toDisplay($this->now ?? Clock::nowUtc())->setTime(0, 0);
    }

    /**
     * @param array<string, mixed> $r
     * @return array{0:string, 1:string} état affiché et couleur (ok, ko, neutre)
     */
    private static function state(array $r): array
    {
        $delivery = (string) ($r['delivery_status'] ?? '');

        return match (true) {
            $r['status'] !== 'sent' => ['Pas parti', 'ko'],
            isset(self::LOST[$delivery]) => ['Pas arrivé', 'ko'],
            $delivery === 'signalé comme spam' => ['Mis en spam', 'ko'],
            in_array($delivery, self::OPENED, true) => ['Ouvert', 'ok'],
            in_array($delivery, self::ARRIVED, true) => ['Arrivé', 'ok'],
            default => ['Parti', 'neutre'],
        };
    }

    /** « Mardi 5 janvier à 9:12 » */
    private static function when(string $utc): string
    {
        $d = Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));

        return ucfirst(self::DAYS[(int) $d->format('N')]) . ' ' . ($d->format('j') === '1' ? '1er' : $d->format('j')) . ' '
            . self::MONTHS[(int) $d->format('n')] . ' à ' . $d->format('G:i');
    }

    /** @param array<string, mixed> $r */
    private static function name(array $r): string
    {
        $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));

        return $name ?: (trim((string) ($r['company_name'] ?? '')) ?: (trim((string) ($r['cart_name'] ?? '')) ?: ((string) $r['recipient'] ?: 'Client supprimé')));
    }

    private static function label(mixed $label): string
    {
        return trim((string) $label) ?: 'Autre message';
    }

    private static function sql(\DateTimeImmutable $utc): string
    {
        return $utc->format('Y-m-d H:i:s');
    }

    /** @param list<string> $values constantes de cette classe seulement */
    private static function in(array $values): string
    {
        return "'" . implode("','", $values) . "'";
    }
}
