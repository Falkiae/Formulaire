<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Tech\AgendaService;
use Keepnew\Technician\Leave;

/**
 * Page d'accueil de l'admin (« Aujourd'hui ») : les chiffres du jour, ce qui
 * demande une action, et où en est chaque technicien.
 *
 * Tout est calculé à la volée, sans état « vu » à stocker : une ligne quitte
 * « À traiter » quand la situation qui l'a fait naître est réglée (prestation
 * planifiée, clôturée…), ou après 48 h pour une simple information
 * (annulation).
 */
final class HomeService
{
    /** Au-delà, une prestation à planifier « attend depuis longtemps ». */
    private const WAITING_DAYS = 2;

    /**
     * Lignes affichées par sorte dans « À traiter » : une seule sorte ne doit
     * pas noyer les autres (une semaine sans clôture remplirait la liste).
     */
    private const TODO_CAPS = ['schedule' => 6, 'close' => 4, 'absent' => 5, 'edited' => 3, 'awaiting' => 3, 'cancelled' => 3];

    public function __construct(
        private readonly Database $db,
        private readonly ?\Keepnew\Rug\RugFollowUp $rugs = null,
    ) {
    }

    /** Envois aux clients en pause (Réglages → Messages) : bandeau dans tout l'admin. */
    public function sendingPaused(): bool
    {
        return \Keepnew\Notification\SendingPause::isPaused($this->db);
    }

    /** Les trois étapes de Réglages → Lancement sont faites. */
    public function launchDone(): bool
    {
        return LaunchController::finished($this->db);
    }

    /** Mode test : adresse qui reçoit tous les e-mails, ou null s'il est coupé. */
    public function testMode(): ?string
    {
        return \Keepnew\Notification\TestMode::isActive($this->db) ? \Keepnew\Notification\TestMode::email($this->db) : null;
    }

    /**
     * @return array{
     *   today:string,
     *   kpis:array{jobs:int, minutes:int, technicians:int, revenue_cents:int, to_schedule:int, to_schedule_old:int, awaiting:int},
     *   todo:list<array<string,mixed>>, todo_total:int, todo_more:array<string,int>,
     *   route:list<array<string,mixed>>
     * }
     */
    public function dashboard(): array
    {
        $nowUtc = Clock::nowUtc();
        $today = Clock::toDisplay($nowUtc)->format('Y-m-d');
        $from = Clock::fromDisplay($today . ' 00:00:00')->format('Y-m-d H:i:s');
        $to = Clock::fromDisplay($today . ' 23:59:59')->format('Y-m-d H:i:s');
        $now = $nowUtc->format('Y-m-d H:i:s');

        $day = $this->db->selectOne(
            "SELECT COUNT(*) AS jobs,
                    COALESCE(SUM(j.active_duration_min), 0) AS minutes,
                    COUNT(DISTINCT j.technician_id) AS technicians
               FROM jobs j
              WHERE j.scheduled_start BETWEEN :from AND :to
                AND j.status NOT IN ('cancelled','no_show','unscheduled')",
            ['from' => $from, 'to' => $to],
        ) ?? [];

        // Une commande peut compter plusieurs interventions le même jour :
        // son total n'est compté qu'une fois.
        $revenue = (int) ($this->db->selectOne(
            "SELECT COALESCE(SUM(b.total_cents), 0) AS cents
               FROM bookings b
              WHERE b.status NOT IN ('cancelled','no_show','draft')
                AND EXISTS (SELECT 1 FROM jobs j
                             WHERE j.booking_id = b.id
                               AND j.scheduled_start BETWEEN :from AND :to
                               AND j.status NOT IN ('cancelled','no_show','unscheduled'))",
            ['from' => $from, 'to' => $to],
        )['cents'] ?? 0);

        $queue = $this->db->selectOne(
            "SELECT COALESCE(SUM(b.link_sent_at IS NULL), 0) AS to_schedule,
                    COALESCE(SUM(b.link_sent_at IS NULL AND j.created_at < :old), 0) AS to_schedule_old,
                    COALESCE(SUM(b.link_sent_at IS NOT NULL), 0) AS awaiting
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
              WHERE j.status = 'unscheduled' AND b.status NOT IN ('cancelled','draft')",
            ['old' => $nowUtc->modify('-' . self::WAITING_DAYS . ' days')->format('Y-m-d H:i:s')],
        ) ?? [];

        [$todo, $todoTotal, $todoMore] = $this->todo($now, $nowUtc);
        // Abonnements : le client a cliqué « Je renouvelle ».
        if (\Keepnew\Subscription\SubscriptionService::enabled($this->db)) {
            $renewals = $this->db->select(
                "SELECT s.id, s.label, s.total_cleanings, s.renewal_requested_at, c.first_name, c.last_name, c.company_name
                   FROM subscriptions s JOIN customers c ON c.id = s.customer_id
                  WHERE s.renewal_requested_at IS NOT NULL AND s.renewed_to_id IS NULL AND s.status <> 'cancelled'
                  ORDER BY s.renewal_requested_at",
            );
            foreach (array_reverse($renewals) as $r) {
                array_unshift($todo, [
                    'kind' => 'renew', 'variant' => 'todo', 'label' => 'Renouvellement',
                    'title' => \Keepnew\Subscription\SubscriptionService::customerName($r),
                    'detail' => 'Veut renouveler son abonnement de ' . (int) $r['total_cleanings'] . ' nettoyages (' . $r['label'] . ')',
                    'action' => 'Préparer', 'href' => '/admin/abonnements/nouveau?renouveler=' . (int) $r['id'],
                    'job_id' => 0, 'phone' => '',
                ]);
                $todoTotal++;
            }
        }
        // Rendez-vous récurrents : le dernier de la série est fait.
        foreach (array_reverse(\Keepnew\Booking\SeriesService::finished($this->db)) as $r) {
            array_unshift($todo, [
                'kind' => 'series', 'variant' => 'todo', 'label' => 'Récurrent',
                'title' => \Keepnew\Subscription\SubscriptionService::customerName($r),
                'detail' => 'Série terminée : prolonger ? (' . $r['label'] . ')',
                'action' => 'Voir', 'href' => '/admin/serie/' . (int) $r['id'],
                'job_id' => 0, 'phone' => '',
            ]);
            $todoTotal++;
        }
        // Pointage : journées à vérifier et heures hors contrat sur le trimestre.
        if (\Keepnew\TimeClock\WorkDayService::enabled($this->db)) {
            $workDays = new \Keepnew\TimeClock\WorkDayService($this->db);
            $stats = new \Keepnew\TimeClock\TimeClockStats($this->db, $workDays);
            foreach (array_reverse($stats->quarterAlerts()) as $a) {
                $over = $a['diff'] > 0;
                array_unshift($todo, [
                    'kind' => 'hours', 'variant' => 'todo', 'label' => 'Heures',
                    'title' => trim($a['tech']['first_name'] . ' ' . $a['tech']['last_name']),
                    'detail' => ($over ? 'Au-dessus' : 'En dessous') . ' du contrat ce trimestre : '
                        . \Keepnew\TimeClock\WorkDayCalculator::hm((int) $a['diff'], true)
                        . ' (' . ($over ? '+' : '−') . number_format(abs($a['pct']), 0, ',', ' ') . ' %)',
                    'action' => 'Voir', 'href' => '/admin/statistiques?periode=trimestre&tech=' . (int) $a['tech']['id'],
                    'job_id' => 0, 'phone' => '',
                ]);
                $todoTotal++;
            }
            foreach (array_reverse($workDays->toReview()) as $r) {
                array_unshift($todo, [
                    'kind' => 'clock', 'variant' => 'todo', 'label' => 'Pointage',
                    'title' => $r['name'],
                    'detail' => ($r['status'] === 'review' ? "N'a pas dépointé " : "N'a pas pointé sa journée ")
                        . \Keepnew\Support\DateFmt::long($r['date'], false),
                    'action' => 'Vérifier', 'href' => '/admin/pointages?jour=' . $r['date'] . '&tech=' . (int) $r['technician_id'],
                    'job_id' => 0, 'phone' => '',
                ]);
                $todoTotal++;
            }
        }
        // « Un souci » noté par un technicien : le client à rappeler, en premier.
        foreach (array_reverse(\Keepnew\Review\SatisfactionService::openIssues($this->db)) as $i) {
            array_unshift($todo, [
                'kind' => 'unhappy', 'variant' => 'late', 'label' => 'À rappeler',
                'title' => $i['title'], 'detail' => $i['problem'], 'more' => $i['by'],
                'action' => 'Appeler', 'job_id' => $i['job_id'], 'phone' => $i['phone'], 'booking_id' => $i['booking_id'],
            ]);
            $todoTotal++;
        }

        return [
            'today' => $today,
            'kpis' => [
                'jobs' => (int) ($day['jobs'] ?? 0),
                'minutes' => (int) ($day['minutes'] ?? 0),
                'technicians' => (int) ($day['technicians'] ?? 0),
                'revenue_cents' => $revenue,
                'to_schedule' => (int) ($queue['to_schedule'] ?? 0),
                'to_schedule_old' => (int) ($queue['to_schedule_old'] ?? 0),
                'awaiting' => (int) ($queue['awaiting'] ?? 0),
            ],
            'todo' => $todo,
            'todo_total' => $todoTotal,
            'todo_more' => $todoMore,
            'route' => $this->route($from, $to, $nowUtc),
            'moved' => AgendaService::changes($this->db),
            // Rendez-vous pris avant la question « eau et électricité ».
            'utilities' => (new \Keepnew\Booking\Utilities($this->db))->toCheck(),
            'payments_fixed' => \Keepnew\Invoice\PaymentCorrection::recent($this->db),
        ];
    }

    /** Pastille du menu « Demandes » : nouvelles, acceptées, à planifier. */
    public function requestsCount(): int
    {
        return \Keepnew\Request\RequestService::enabled($this->db)
            ? (int) $this->db->scalar("SELECT COUNT(*) FROM requests WHERE status IN ('new','accepted','to_schedule')")
            : 0;
    }

    /** Pastille du menu « Tapis » : le nombre de lignes de « À faire ». */
    public function rugsCount(): int
    {
        return $this->rugs?->count() ?? 0;
    }

    /** Pastille du menu « Prestations » : ce qui reste à planifier. */
    public function toScheduleCount(): int
    {
        return (int) ($this->db->selectOne(
            "SELECT COUNT(*) AS n FROM jobs j JOIN bookings b ON b.id = j.booking_id
              WHERE j.status = 'unscheduled' AND b.status NOT IN ('cancelled','draft') AND b.link_sent_at IS NULL",
        )['n'] ?? 0);
    }

    /**
     * Ce qui demande une action, du plus urgent au moins urgent :
     * 1. les prestations à planifier (la plus ancienne d'abord) ;
     * 2. les prestations passées pas encore clôturées ;
     *    et les clients absents depuis 7 jours, à recontacter ;
     * 3. les clients qui n'ont pas choisi de date malgré le lien ;
     * 4. les annulations récentes d'un rendez-vous à venir (information) ;
     * 5. les prestations modifiées sur place par un technicien depuis 48 h
     *    (information : le total et le planning ont changé).
     *
     * @return array{0:list<array<string,mixed>>, 1:int, 2:array<string,int>}
     */
    private function todo(string $now, \DateTimeImmutable $nowUtc): array
    {
        $tracked = \Keepnew\Support\SchemaStatus::hasColumn($this->db, 'jobs', 'field_edit_before');
        $edited = $tracked ? 'j.field_edit_before, j.field_edited_at,' : 'NULL AS field_edit_before, NULL AS field_edited_at,';
        $base = "SELECT j.id, j.status, j.mode, j.scheduled_start, j.created_at, j.updated_at,
                        " . (\Keepnew\Booking\Utilities::enabled($this->db) ? 'b.utilities_by' : 'NULL AS utilities_by') . ",
                        b.reference, b.total_cents, b.link_sent_at, b.link_reminded_at,
                        c.first_name, c.last_name, c.company_name, c.phone,
                        a.street, a.number, a.city, l.name AS location_name,
                        {$edited}
                        t.first_name AS tech_first_name, t.last_name AS tech_last_name,
                        (SELECT GROUP_CONCAT(COALESCE(bi.label_snapshot, s.name) ORDER BY bi.id SEPARATOR ' · ')
                           FROM booking_items bi LEFT JOIN services s ON s.id = bi.service_id
                          WHERE bi.job_id = j.id OR (bi.job_id IS NULL AND bi.booking_id = b.id AND bi.mode = j.mode)
                        ) AS services_label,
                        EXISTS (SELECT 1 FROM booking_items bi2 JOIN services s2 ON s2.id = bi2.service_id
                                 WHERE bi2.booking_id = b.id AND s2.booking_mode = 'request') AS is_quote
                   FROM jobs j
                   JOIN bookings b ON b.id = j.booking_id
                   JOIN customers c ON c.id = b.customer_id
                   LEFT JOIN addresses a ON a.id = j.address_id
                   LEFT JOIN locations l ON l.id = j.location_id
                   LEFT JOIN technicians t ON t.id = j.technician_id
                  WHERE ";

        $groups = [
            'schedule' => [
                "j.status = 'unscheduled' AND b.status NOT IN ('cancelled','draft') AND b.link_sent_at IS NULL",
                'j.created_at ASC',
                [],
            ],
            'close' => [
                "j.status = 'scheduled' AND j.scheduled_start < :now AND b.status NOT IN ('cancelled','draft')",
                'j.scheduled_start ASC',
                ['now' => $now],
            ],
            'absent' => [
                "j.status = 'no_show' AND j.updated_at >= :since AND b.status NOT IN ('cancelled','completed')",
                'j.updated_at DESC',
                ['since' => $nowUtc->modify('-7 days')->format('Y-m-d H:i:s')],
            ],
            'awaiting' => [
                "j.status = 'unscheduled' AND b.status NOT IN ('cancelled','draft') AND b.link_sent_at IS NOT NULL",
                'b.link_sent_at ASC',
                [],
            ],
            'cancelled' => [
                "j.status = 'cancelled' AND j.updated_at >= :since AND j.scheduled_start >= :now",
                'j.updated_at DESC',
                ['now' => $now, 'since' => $nowUtc->modify('-48 hours')->format('Y-m-d H:i:s')],
            ],
        ];
        if ($tracked) {
            $groups = array_slice($groups, 0, 2, true) + ['edited' => [
                "j.field_edited_at >= :since AND j.status <> 'cancelled'",
                'j.field_edited_at DESC',
                ['since' => $nowUtc->modify('-48 hours')->format('Y-m-d H:i:s')],
            ]] + array_slice($groups, 2, null, true);
        }

        $items = [];
        $total = 0;
        $more = [];
        foreach ($groups as $kind => [$where, $order, $params]) {
            $n = (int) ($this->db->selectOne(
                'SELECT COUNT(*) AS n FROM jobs j JOIN bookings b ON b.id = j.booking_id WHERE ' . $where,
                $params,
            )['n'] ?? 0);
            $total += $n;
            $cap = self::TODO_CAPS[$kind];
            if ($n > $cap) {
                $more[$kind] = $n - $cap;
            }
            if ($n === 0) {
                continue;
            }
            foreach ($this->db->select($base . $where . ' ORDER BY ' . $order . ' LIMIT ' . $cap, $params) as $row) {
                $items[] = $this->todoItem($kind, $row);
            }
        }

        return [$items, $total, $more];
    }

    /** @param array<string,mixed> $r */
    private function todoItem(string $kind, array $r): array
    {
        $customer = trim((string) ($r['company_name'] ?? '')) !== ''
            ? (string) $r['company_name']
            : trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
        $services = (string) ($r['services_label'] ?? '');
        $place = $r['mode'] === 'workshop'
            ? (($r['location_name'] ?? '') === '' ? 'Atelier' : (stripos((string) $r['location_name'], 'atelier') === 0 ? (string) $r['location_name'] : 'Atelier de ' . $r['location_name']))
            : trim(trim(($r['street'] ?? '') . ' ' . ($r['number'] ?? '')) . ($r['city'] ? ', ' . $r['city'] : ''), ', ');
        $date = static fn (?string $utc, string $f): string => $utc !== null && $utc !== ''
            ? Clock::format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')), $f) : '';
        $tech = trim(($r['tech_first_name'] ?? '') . ' ' . mb_substr((string) ($r['tech_last_name'] ?? ''), 0, 1) . (($r['tech_last_name'] ?? '') !== '' ? '.' : ''));
        $isQuote = (bool) $r['is_quote'] && (int) $r['total_cents'] === 0;

        $item = [
            'kind' => $kind,
            'job_id' => (int) $r['id'],
            'title' => $customer . ($services !== '' ? ' · ' . $services : ''),
            'phone' => $r['phone'] ?? null,
        ];

        return $item + match ($kind) {
            'close' => [
                'label' => 'À clôturer',
                'variant' => 'late',
                'detail' => 'Prévue le ' . $date($r['scheduled_start'], 'd/m à H:i') . ($tech !== '' ? ' avec ' . $tech : '') . ' · pas encore marquée terminée',
                'action' => 'Clôturer',
            ],
            'schedule' => [
                'label' => 'À planifier',
                'variant' => 'todo',
                'detail' => 'Demandé le ' . $date($r['created_at'], 'd/m') . ($place !== '' ? ' · ' . $place : '') . ($isQuote ? ' · prix à fixer avant de planifier' : ''),
                'action' => $isQuote ? 'Chiffrer' : 'Planifier',
            ],
            'absent' => ($r['utilities_by'] ?? '') === 'missing' ? [
                'label' => 'À décider',
                'variant' => 'late',
                'detail' => 'Rendez-vous du ' . $date($r['scheduled_start'], 'd/m à H:i') . ($tech !== '' ? ' avec ' . $tech : '') . ' · pas d\'eau ou pas d\'électricité · atelier ou annulation',
                'action' => 'Décider',
            ] : [
                'label' => 'Client absent',
                'variant' => 'late',
                'detail' => 'Rendez-vous du ' . $date($r['scheduled_start'], 'd/m à H:i') . ($tech !== '' ? ' avec ' . $tech : '') . $this->absentReason((int) $r['id']) . ' · à recontacter',
                'action' => ($r['phone'] ?? '') !== '' ? 'Appeler' : 'Voir',
            ],
            'edited' => [
                'label' => 'Modifiée sur place',
                'variant' => 'info',
                'detail' => $this->editedDetail($r, $tech, $date),
                'action' => 'Voir',
            ],
            'awaiting' => [
                'label' => 'En attente du client',
                'variant' => 'info',
                'detail' => 'Lien envoyé le ' . $date($r['link_sent_at'], 'd/m')
                    . ($r['link_reminded_at'] !== null ? ', relance partie le ' . $date($r['link_reminded_at'], 'd/m') : ', pas encore de date choisie'),
                'action' => ($r['phone'] ?? '') !== '' ? 'Appeler' : 'Voir',
            ],
            default => [
                'label' => 'Annulée',
                'variant' => 'off',
                'detail' => 'Rendez-vous du ' . $date($r['scheduled_start'], 'd/m à H:i') . ' libéré' . ($tech !== '' ? ' (' . $tech . ')' : ''),
                'action' => 'Voir',
            ],
        };
    }

    /** Raison donnée par le technicien (« Client absent : … »). */
    private function absentReason(int $jobId): string
    {
        $note = (string) ($this->db->scalar(
            "SELECT note FROM booking_status_history WHERE job_id = :j AND new_status = 'no_show' ORDER BY id DESC LIMIT 1",
            ['j' => $jobId],
        ) ?? '');

        return str_starts_with($note, 'Client absent : ') ? ' · ' . substr($note, strlen('Client absent : ')) : '';
    }

    /**
     * « par Sofia M. le 17/12 à 13:58 · 110 € → 240 € ».
     *
     * @param array<string,mixed> $r
     */
    private function editedDetail(array $r, string $tech, callable $date): string
    {
        $eur = static fn (int $c): string => str_replace(',00', '', number_format($c / 100, 2, ',', ' ')) . ' €';
        $before = json_decode((string) ($r['field_edit_before'] ?? ''), true);
        $was = is_array($before) && isset($before['total']) ? (int) $before['total'] : null;
        $now = (int) $r['total_cents'];

        return 'Par ' . ($tech !== '' ? $tech : 'le technicien') . ' le ' . $date($r['field_edited_at'], 'd/m à H:i')
            . ($was !== null && $was !== $now ? ' · ' . $eur($was) . ' → ' . $eur($now) : ' · total inchangé');
    }

    /**
     * Où en est chaque technicien actif aujourd'hui.
     *
     * @return list<array<string,mixed>>
     */
    private function route(string $from, string $to, \DateTimeImmutable $nowUtc): array
    {
        $techs = $this->db->select('SELECT id, first_name, last_name FROM technicians WHERE is_active = 1 ORDER BY first_name, last_name');
        if ($techs === []) {
            return [];
        }
        $jobs = $this->db->select(
            "SELECT j.technician_id, j.status, j.scheduled_start, j.scheduled_end,
                    c.first_name, c.last_name, c.company_name, a.city, l.name AS location_name, j.mode
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN addresses a ON a.id = j.address_id
               LEFT JOIN locations l ON l.id = j.location_id
              WHERE j.scheduled_start BETWEEN :from AND :to
                AND j.technician_id IS NOT NULL
                AND j.status NOT IN ('cancelled','unscheduled')
              ORDER BY j.scheduled_start",
            ['from' => $from, 'to' => $to],
        );
        $byTech = [];
        foreach ($jobs as $j) {
            $byTech[(int) $j['technician_id']][] = $j;
        }
        $today = Clock::format($nowUtc, 'Y-m-d');
        $leave = (new Leave($this->db))->days($today, $today);

        $out = [];
        foreach ($techs as $t) {
            $off = $leave[(int) $t['id']][$today] ?? null;
            $list = $byTech[(int) $t['id']] ?? [];
            $name = trim($t['first_name'] . ' ' . mb_substr((string) $t['last_name'], 0, 1) . ($t['last_name'] !== '' ? '.' : ''));
            $initials = mb_strtoupper(mb_substr((string) $t['first_name'], 0, 1) . mb_substr((string) $t['last_name'], 0, 1));
            $count = count(array_filter($list, static fn (array $j): bool => $j['status'] !== 'no_show'));
            $who = static function (array $j): string {
                $c = trim((string) ($j['company_name'] ?? '')) !== '' ? (string) $j['company_name'] : trim(($j['first_name'] ?? '') . ' ' . ($j['last_name'] ?? ''));
                $where = $j['mode'] === 'workshop' ? 'atelier' : (string) ($j['city'] ?? '');

                return $c . ($where !== '' ? ', ' . $where : '');
            };
            $hm = static fn (?string $utc): string => $utc ? Clock::format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')), 'H:i') : '';
            $rdv = $count . ' rendez-vous';

            $current = null;
            foreach ($list as $j) {
                if (in_array($j['status'], ['en_route', 'in_progress'], true)) {
                    $current = $j;
                }
            }
            $next = null;
            $overdue = 0;
            foreach ($list as $j) {
                if ($j['status'] !== 'scheduled') {
                    continue;
                }
                $start = new \DateTimeImmutable((string) $j['scheduled_start'], new \DateTimeZone('UTC'));
                if ($start >= $nowUtc->modify('-30 minutes')) {
                    $next ??= $j;
                } else {
                    $overdue++;
                }
            }

            if ($current !== null && $current['status'] === 'en_route') {
                [$state, $variant, $detail] = ['En route', 'info', 'Vers ' . $who($current) . ' · ' . $rdv];
            } elseif ($current !== null) {
                [$state, $variant, $detail] = ['En cours', 'info', 'Chez ' . $who($current) . ($current['scheduled_end'] ? ' · fin vers ' . $hm($current['scheduled_end']) : '')];
            } elseif ($off !== null && $off['full']) {
                // En congé : rien n'est en retard. Ce qui reste est à confier.
                $left = count(array_filter($list, static fn (array $j): bool => $j['status'] === 'scheduled'));
                [$state, $variant, $detail] = ['En congé', $left > 0 ? 'late' : 'off', $left > 0 ? $left . ' rendez-vous à confier à quelqu\'un' : ucfirst(Leave::label($off, $today))];
            } elseif ($next !== null) {
                [$state, $variant, $detail] = ['Prochain ' . $hm($next['scheduled_start']), 'scheduled', $who($next) . ' · ' . $rdv];
            } elseif ($overdue > 0) {
                // L'heure est passée mais rien n'a été pointé : le planning
                // n'est pas à jour, on ne prétend pas que la journée est finie.
                [$state, $variant, $detail] = ['Pas à jour', 'late', $overdue . ' rendez-vous ' . ($overdue > 1 ? 'passés' : 'passé') . ' sans clôture' . ($overdue < $count ? ' sur ' . $count : '')];
            } elseif ($count > 0) {
                [$state, $variant, $detail] = ['Journée finie', 'complete', $rdv . ' aujourd\'hui'];
            } else {
                [$state, $variant, $detail] = ['Pas de rendez-vous', 'off', 'Rien de prévu aujourd\'hui'];
            }

            $out[] = ['id' => (int) $t['id'], 'name' => $name, 'initials' => $initials, 'state' => $state, 'variant' => $variant, 'detail' => $detail, 'jobs' => $count];
        }

        // Ceux qui travaillent aujourd'hui d'abord.
        usort($out, static fn (array $a, array $b): int => ($b['jobs'] > 0) <=> ($a['jobs'] > 0));

        return $out;
    }
}
