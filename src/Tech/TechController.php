<?php

declare(strict_types=1);

namespace Keepnew\Tech;

use Keepnew\Cash\CashService;
use Keepnew\Customer\BillingProfile;
use Keepnew\Booking\BookingService;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Notification\NotificationService;
use Keepnew\Support\Clock;
use Keepnew\Support\ImageUpload;

/**
 * App technicien (PWA) : planning du jour, fiche job, pointage CP 121, statut,
 * photos avant/après, signature client, encaissement sur place.
 */
final class TechController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly TimeEntryService $time,
        private readonly NotificationService $notifications,
        private readonly ImageUpload $uploads,
        private readonly BookingService $bookings,
        private readonly BillingProfile $billing,
        private readonly FieldEditService $fieldEdits,
        private readonly ?\Keepnew\Subscription\SubscriptionService $subscriptions = null,
        private readonly ?\Keepnew\TimeClock\WorkDayService $workDays = null,
        private readonly ?\Keepnew\Rug\RugTourService $rugTours = null,
        private readonly ?\Keepnew\Invoice\InvoiceDispatcher $dispatcher = null,
        private readonly ?CashService $cash = null,
    ) {
    }

    /** Raisons de « Client absent ou problème » (la dernière demande une précision). */
    public const ABSENT_REASONS = ['Personne, j\'ai attendu 10 minutes', 'Accès impossible (parking, code…)', 'Le client annule sur place', 'Autre raison'];

    /** Pointage de la journée, si la migration 022 est passée. */
    private function workDays(): ?\Keepnew\TimeClock\WorkDayService
    {
        return $this->workDays !== null && \Keepnew\TimeClock\WorkDayService::enabled($this->db) ? $this->workDays : null;
    }

    /**
     * Fiche technicien rattachée au compte connecté, ou null si le lien
     * `technicians.user_id` n'a jamais été posé (compte créé sans fiche).
     *
     * @return array<string, mixed>|null
     */
    private function technicianOrNull(): ?array
    {
        $userId = $this->session->userId();

        return $userId !== null
            ? $this->db->selectOne('SELECT * FROM technicians WHERE user_id = :u', ['u' => $userId])
            : null;
    }

    /**
     * Résout le technicien lié à l'utilisateur connecté.
     *
     * @return array<string, mixed>
     */
    private function technician(): array
    {
        $tech = $this->technicianOrNull();
        if ($tech === null) {
            throw new HttpException(403, "Votre compte n'est rattaché à aucune fiche technicien.");
        }

        return $tech;
    }

    /**
     * GET /tech — planning du jour.
     */
    public function planning(Request $request): Response
    {
        $tech = $this->technicianOrNull();
        // Compte technicien orphelin : page explicite plutôt que l'erreur brute
        // du Kernel. Cas résiduel — le login refuse déjà ces comptes — qui
        // survient si le rattachement est retiré pendant une session ouverte.
        if ($tech === null) {
            return $this->view->render('tech/no-profile', [
                'user_name' => $this->session->get('user_name'),
            ], 403);
        }

        $today = Clock::format(Clock::nowUtc(), 'Y-m-d');
        $date = $request->string('date');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && \DateTimeImmutable::createFromFormat('!Y-m-d', $date) !== false ? $date : $today;
        $next = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $rugs = \Keepnew\Rug\RugService::enabled($this->db);

        return $this->view->render('tech/planning', [
            'csrf' => $this->csrf->field(),
            'tech' => $tech,
            'date' => $date,
            'is_today' => $date === $today,
            'stops' => $this->agenda((int) $tech['id'], $date),
            'tomorrow' => ['date' => $next, 'count' => count(array_filter($this->agenda((int) $tech['id'], $next), self::counts(...)))],
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
            'rugs_taken' => $this->rugsTaken((int) $tech['id']),
            'work_day' => $date === $today ? $this->workDays()?->day((int) $tech['id'], $date) : null,
            'now_ts' => Clock::nowUtc()->getTimestamp(),
            'cash' => $this->cashReady(),
            // Créneaux où il accueille les tapis à l'atelier.
            'rug_atelier' => $this->rugTours !== null && $rugs ? array_values(array_filter(
                $this->rugTours->atelierAgenda($date, $date),
                static fn (array $s): bool => in_array((int) $tech['id'], array_column($s['who'], 'id'), true),
            )) : [],
        ]);
    }

    /** Le suivi du cash est démarré (Finances → Cash) : « Mon cash » s'affiche. */
    private function cashReady(): bool
    {
        return $this->cash !== null && CashService::enabled($this->db) && $this->cash->startDate() !== null;
    }

    /**
     * Tapis emportés, pas encore déposés à l'atelier.
     *
     * @return list<array<string, mixed>>
     */
    private function rugsTaken(int $techId): array
    {
        return \Keepnew\Support\SchemaStatus::hasColumn($this->db, 'rugs', 'taken_by') ? $this->db->select(
            "SELECT r.id, r.number, r.length_cm, r.width_cm, c.first_name, c.last_name, c.company_name
               FROM rugs r JOIN rug_orders o ON o.id = r.order_id JOIN customers c ON c.id = o.customer_id
              WHERE r.status = 'taken' AND r.taken_by = :t ORDER BY r.taken_at, r.id",
            ['t' => $techId],
        ) : [];
    }

    /** @param array<string, mixed> $stop */
    private static function counts(array $stop): bool
    {
        return $stop['status'] !== 'no_show';
    }

    /**
     * Les arrêts d'une journée dans l'ordre : rendez-vous et tournées tapis.
     * Une tournée sans client n'y figure pas.
     *
     * @return list<array<string, mixed>>
     */
    private function agenda(int $techId, string $date): array
    {
        $window = \Keepnew\Availability\ScheduleBuilder::windowForDate($date, '00:00', '23:59');
        $sub = \Keepnew\Support\SchemaStatus::hasColumn($this->db, 'bookings', 'subscription_id') ? 'b.subscription_id' : 'NULL';
        $rugCount = \Keepnew\Support\SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id')
            ? "(SELECT COUNT(*) FROM rug_orders o JOIN rugs r ON r.order_id = o.id WHERE o.visit_booking_id = b.id AND o.status = 'open' AND r.status = 'to_collect')"
            : '0';
        $jobs = $this->db->select(
            "SELECT j.id, j.mode, j.status, j.scheduled_start, j.scheduled_end,
                    b.reference, b.total_cents, b.notes AS booking_notes, {$sub} AS subscription_id, {$rugCount} AS rugs_to_take,
                    EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND p.status = 'paid') AS is_paid,
                    c.first_name, c.last_name, c.company_name, c.phone,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng, a.access_notes,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.job_id = j.id) AS services
             FROM jobs j
             JOIN bookings b ON b.id = j.booking_id
             JOIN customers c ON c.id = b.customer_id
             LEFT JOIN addresses a ON a.id = j.address_id
             WHERE j.technician_id = :t AND j.status <> 'cancelled'
               AND j.scheduled_start BETWEEN :from AND :to
             ORDER BY j.scheduled_start, j.id",
            ['t' => $techId, 'from' => $window->start->format('Y-m-d H:i:s'), 'to' => $window->end->format('Y-m-d H:i:s')],
        );
        $stops = array_map(fn (array $j): array => $this->formatJob($j), $jobs);
        if (\Keepnew\Rug\RugService::enabled($this->db)) {
            $tours = $this->db->select(
                "SELECT t.id, t.window_from, t.window_to, t.status,
                        SUM(s.kind = 'pickup') AS pickups, SUM(s.kind = 'return') AS returns_n, SUM(s.status = 'planned') AS todo_n, COUNT(*) AS total_n
                   FROM rug_tours t JOIN rug_tour_stops s ON s.tour_id = t.id AND s.status <> 'cancelled'
                  WHERE t.tour_date = :d AND (t.technician_id = :t OR t.technician_id IS NULL)
                  GROUP BY t.id, t.window_from, t.window_to, t.status ORDER BY t.window_from",
                ['d' => $date, 't' => $techId],
            );
            foreach ($tours as $t) {
                $n = static fn (int $c, string $w): string => $c > 0 ? $c . ' ' . $w . ($c > 1 ? 's' : '') : '';
                $done = (int) $t['total_n'] - (int) $t['todo_n'];
                $stops[] = [
                    'id' => (int) $t['id'], 'type' => 'tap', 'href' => '/tech/tapis/' . (int) $t['id'],
                    // Pas encore validée : on la voit, sans pouvoir la commencer.
                    'locked' => in_array($t['status'], ['open', 'closed'], true),
                    'status' => (int) $t['todo_n'] === 0 ? 'completed' : ($done > 0 ? 'in_progress' : 'scheduled'),
                    'customer' => 'Tournée tapis',
                    'services' => implode(', ', array_filter([$n((int) $t['returns_n'], 'retour'), $n((int) $t['pickups'], 'enlèvement')]))
                        . ($done > 0 && (int) $t['todo_n'] > 0 ? ' · ' . $done . ' fait' . ($done > 1 ? 's' : '') : ''),
                    'place' => '', 'address' => '', 'phone' => null, 'due' => 0, 'rugs' => 0, 'notes' => '',
                    'start_local' => substr((string) $t['window_from'], 0, 5), 'end_local' => substr((string) $t['window_to'], 0, 5),
                ];
            }
        }
        usort($stops, static fn (array $a, array $b): int => ($a['start_local'] ?? '99') <=> ($b['start_local'] ?? '99'));

        return $stops;
    }

    /**
     * L'arrêt « maintenant » : celui en cours, sinon le prochain à faire.
     *
     * @param list<array<string, mixed>> $stops
     * @return array<string, mixed>|null
     */
    public static function currentStop(array $stops): ?array
    {
        $isTour = static fn (array $s): bool => $s['type'] === 'tap';
        $busy = static fn (array $s): bool => in_array($s['status'], ['en_route', 'in_progress'], true);
        foreach ([
            static fn (array $s): bool => $busy($s) && !$isTour($s),
            $busy,
            static fn (array $s): bool => $s['status'] === 'scheduled',
        ] as $wanted) {
            foreach ($stops as $s) {
                if (empty($s['locked']) && $wanted($s)) {
                    return $s;
                }
            }
        }

        return null;
    }

    /**
     * GET /tech/journee — « Terminer ma journée » (aperçu) ou résumé de la
     * journée terminée.
     */
    public function workDay(Request $request): Response
    {
        $tech = $this->technician();
        $service = $this->workDays();
        if ($service === null) {
            return Response::redirect('/tech');
        }
        $day = $service->previewEnd((int) $tech['id']);
        if ($day['state'] === 'none') {
            return Response::redirect('/tech');
        }
        $userId = $this->session->userId();
        $date = (string) $day['date'];
        $stops = $this->agenda((int) $tech['id'], $date);
        $running = $this->db->scalar(
            "SELECT COUNT(*) FROM jobs WHERE technician_id = :t AND status = 'in_progress'",
            ['t' => (int) $tech['id']],
        );

        return $this->view->render('tech/workday', [
            'csrf' => $this->csrf->field(),
            'tech' => $tech,
            'day' => $day,
            'min_break' => $service->setting('timeclock.min_break_min', 30),
            'running' => (int) $running,
            'stops_done' => count(array_filter($stops, static fn (array $s): bool => $s['status'] === 'completed')),
            'stops_open' => count(array_filter($stops, static fn (array $s): bool => !in_array($s['status'], ['completed', 'no_show'], true))),
            'documents' => $this->documentsOf((int) $tech['id'], $date),
            'rugs_taken' => $this->rugsTaken((int) $tech['id']),
            'cash_today' => CashService::receivedOn($this->db, (int) $tech['id'], $date, $userId),
            'cash' => $this->cashReady(),
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /**
     * Tickets partis et factures laissées au bureau pour les prestations
     * terminées ce jour-là.
     *
     * @return array{tickets:int, drafts:int}
     */
    private function documentsOf(int $techId, string $date): array
    {
        $w = \Keepnew\Availability\ScheduleBuilder::windowForDate($date, '00:00', '23:59');
        $row = $this->db->selectOne(
            "SELECT COALESCE(SUM(i.status <> 'draft' AND i.number LIKE 'T%'), 0) AS tickets, COALESCE(SUM(i.status = 'draft'), 0) AS drafts
               FROM invoices i
              WHERE i.booking_id IN (SELECT j.booking_id FROM jobs j WHERE j.technician_id = :t AND j.status = 'completed' AND j.scheduled_start BETWEEN :f AND :u)",
            ['t' => $techId, 'f' => $w->start->format('Y-m-d H:i:s'), 'u' => $w->end->format('Y-m-d H:i:s')],
        ) ?? [];

        return ['tickets' => (int) ($row['tickets'] ?? 0), 'drafts' => (int) ($row['drafts'] ?? 0)];
    }

    /**
     * GET /tech/cash — « Mon cash » : lecture seule, le bureau note les remises.
     */
    public function myCash(Request $request): Response
    {
        $tech = $this->technician();
        if (!$this->cashReady()) {
            return Response::redirect('/tech');
        }
        $id = (int) $tech['id'];
        $lines = [];
        $month = substr($this->cash->today(), 0, 7);
        // Les derniers mouvements, au besoin en remontant au mois précédent.
        for ($i = 0; $i < 3 && count($lines) < 8 && $month !== null; $i++) {
            $l = $this->cash->ledger($id, $month);
            $lines = array_merge($lines, array_values(array_filter($l['lines'], static fn (array $e): bool => !$e['cancelled'])));
            $month = $l['prev'];
        }
        $balance = $this->cash->balance($id);
        $float = $this->cash->floatOf($id);

        return $this->view->render('tech/cash', [
            'balance' => $balance, 'float' => $float, 'due' => $balance - $float,
            'lines' => array_slice($lines, 0, 8),
        ]);
    }

    /**
     * POST /tech/journee/{action} — commencer, pause, reprendre, terminer.
     */
    public function workDayPunch(Request $request): Response
    {
        $tech = $this->technician();
        $service = $this->workDays();
        if ($service === null) {
            return Response::redirect('/tech');
        }
        $action = (string) $request->attribute('action');
        $type = ['commencer' => 'day_start', 'pause' => 'pause_start', 'reprendre' => 'pause_end', 'terminer' => 'day_end'][$action] ?? null;
        if ($type === null) {
            throw new NotFoundException();
        }
        try {
            $service->punch((int) $tech['id'], $type, 'tech', $this->session->userId());
        } catch (\DomainException $e) {
            $this->session->flash('tech_error', $e->getMessage());

            return Response::redirect($type === 'day_end' ? '/tech/journee' : '/tech');
        }
        $time = Clock::format(Clock::nowUtc(), 'H:i');
        $this->session->flash('tech_ok', match ($type) {
            'day_start' => 'Journée commencée à ' . $time . '. Bonne journée !',
            'pause_start' => 'Pause commencée à ' . $time . '.',
            'pause_end' => 'Pause terminée à ' . $time . '.',
            default => 'Fin de journée enregistrée à ' . $time . '.',
        });

        return Response::redirect($type === 'day_end' ? '/tech/journee' : '/tech');
    }

    /**
     * GET /tech/job/{id}
     */
    public function job(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);

        $bookingId = (int) $job['booking_id'];

        return $this->view->render('tech/job', [
            'csrf' => $this->csrf->field(),
            'job' => $job,
            'items' => $this->items((int) $job['id']),
            'vat_bp' => (int) $this->db->scalar('SELECT vat_rate_bp FROM bookings WHERE id = :id', ['id' => $bookingId]),
            'is_abo' => $this->subscriptions?->passageInfo($bookingId) !== null,
            'en_route_sms' => $this->enRouteSms($bookingId),
            'document' => $job['status'] === 'completed' ? $this->documentFor($bookingId) : null,
            'flash_error' => $this->session->pullFlash('tech_error'),
            'started_at' => $this->startedAt((int) $job['id']),
            'answers' => $this->db->select('SELECT field_key, value_text FROM booking_answers WHERE booking_id = :b', ['b' => $bookingId]),
            // Les signatures partagent la table (kind « intake ») : on ne montre ici que les photos.
            'photos' => $this->db->select("SELECT id, kind FROM booking_photos WHERE job_id = :j AND kind IN ('before','after') ORDER BY id", ['j' => (int) $job['id']]),
            'payment' => $this->db->selectOne('SELECT status, method, amount_cents FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bookingId]),
            'visit_rank' => (int) $this->db->scalar(
                "SELECT COUNT(*) FROM jobs j2 JOIN bookings b2 ON b2.id = j2.booking_id
                 WHERE b2.customer_id = :c AND j2.status NOT IN ('cancelled','no_show')
                   AND (j2.scheduled_start < :s OR j2.id = :id)",
                ['c' => (int) $job['customer_id'], 's' => (string) ($job['scheduled_start'] ?? '9999-12-31'), 'id' => (int) $job['id']],
            ),
            'flash' => $this->session->pullFlash('tech_ok'),
            'rug_visit' => $this->rugVisit($bookingId),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** Heure du dernier SMS « en route » vraiment parti pour cette commande, ou null. */
    private function enRouteSms(int $bookingId): ?string
    {
        $at = $this->db->scalar(
            "SELECT COALESCE(sent_at, created_at) FROM notifications_log
              WHERE booking_id = :b AND event_key = 'technician_en_route' AND channel = 'sms' AND status = 'sent' ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId],
        );

        return $at !== null ? Clock::format(new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC')), 'H:i') : null;
    }

    /**
     * Le document d'une commande terminée, relu dans la base (écran rouvert
     * plus tard) : mêmes clés que InvoiceDispatcher::settle().
     *
     * @return array<string, mixed>
     */
    private function documentFor(int $bookingId): array
    {
        $out = ['kind' => 'none', 'number' => '', 'status' => '', 'recipient' => '', 'error' => ''];
        if ($this->db->scalar('SELECT status FROM bookings WHERE id = :b', ['b' => $bookingId]) !== 'completed') {
            return ['kind' => 'later'] + $out;
        }
        $i = $this->db->selectOne('SELECT number, status FROM invoices WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bookingId]);
        if ($i === null) {
            return $out;
        }
        if ($i['status'] === 'draft') {
            return ['kind' => 'draft'] + $out;
        }
        if (!str_starts_with((string) $i['number'], 'T')) {
            return ['kind' => 'issued', 'number' => (string) $i['number']] + $out;
        }
        $log = $this->db->selectOne(
            "SELECT status, recipient FROM notifications_log
              WHERE booking_id = :b AND event_key = :k AND channel = 'email' ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId, 'k' => NotificationService::INVOICE_ISSUED],
        );

        return ['kind' => 'ticket', 'number' => (string) $i['number'], 'status' => (string) ($log['status'] ?? 'none'), 'recipient' => (string) ($log['recipient'] ?? '')] + $out;
    }

    /** Tapis du rendez-vous ni mesurés, ni notés « pas emporté ». */
    private function rugsPending(int $bookingId): int
    {
        $v = $this->rugVisit($bookingId);

        return $v === null || $v['order']['status'] !== 'open' || !empty($v['order']['not_taken_reason']) ? 0
            : count(array_filter($v['rugs'], static fn (array $r): bool => $r['status'] === 'to_collect'));
    }

    /** Autres rendez-vous de la commande encore à faire : le document attend le dernier. */
    private function otherVisits(int $bookingId, int $jobId): int
    {
        return (int) $this->db->scalar(
            "SELECT COUNT(*) FROM jobs WHERE booking_id = :b AND id <> :j AND status NOT IN ('completed', 'cancelled', 'no_show')",
            ['b' => $bookingId, 'j' => $jobId],
        );
    }

    /**
     * Tapis à emporter pendant ce rendez-vous (null s'il n'y en a pas).
     *
     * @return array{order: array<string, mixed>, rugs: list<array<string, mixed>>, extra_min: int}|null
     */
    private function rugVisit(int $bookingId): ?array
    {
        if (!\Keepnew\Support\SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id')) {
            return null;
        }
        $order = $this->db->selectOne("SELECT * FROM rug_orders WHERE visit_booking_id = :b AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", ['b' => $bookingId]);
        if ($order === null) {
            return null;
        }

        return [
            'order' => $order,
            'rugs' => $this->db->select("SELECT * FROM rugs WHERE order_id = :o AND status <> 'cancelled' ORDER BY position", ['o' => (int) $order['id']]),
            'extra_min' => (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'rug.visit_extra_min'") ?? 10),
        ];
    }

    /**
     * GET /tech/job/{id}/fin — fin d'intervention : montant, paiement, signature.
     */
    public function finish(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        if (in_array($job['status'], ['completed', 'cancelled', 'no_show'], true)) {
            return Response::redirect('/tech/job/' . (int) $job['id']);
        }

        if (($n = $this->rugsPending((int) $job['booking_id'])) > 0) {
            $this->session->flash('tech_error', ($n > 1 ? $n . ' tapis restent' : 'Un tapis reste') . ' à mesurer : mesurez-le' . ($n > 1 ? 's' : '') . ', ou indiquez « pas emporté ».');

            return Response::redirect('/tech/job/' . (int) $job['id']);
        }

        return $this->view->render('tech/finish', [
            'csrf' => $this->csrf->field(),
            'job' => $job,
            'items' => $this->items((int) $job['id']),
            'changes' => $this->fieldEdits->changes($job),
            'passage' => $this->subscriptions?->passageInfo((int) $job['booking_id']),
            'locked' => $this->fieldEdits->lockReason((int) $job['booking_id']),
            'vat_bp' => (int) $this->db->scalar('SELECT vat_rate_bp FROM bookings WHERE id = :id', ['id' => (int) $job['booking_id']]),
            'ok' => $this->session->pullFlash('tech_ok'),
            'other_visits' => $this->otherVisits((int) $job['booking_id'], (int) $job['id']),
            'paid' => $this->db->selectOne("SELECT method, amount_cents FROM payments WHERE booking_id = :b AND status = 'paid' ORDER BY id DESC LIMIT 1", ['b' => (int) $job['booking_id']]),
            'company' => [
                'name' => (string) ($this->setting('company.name') ?: 'Keepnew'),
                'iban' => (string) $this->setting('company.iban'),
                'bic' => (string) $this->setting('company.bic'),
            ],
            'doc' => $this->documentView($job),
            'subscriber' => $this->billing->forBooking((int) $job['booking_id']),
            'error' => $this->session->pullFlash('tech_error'),
            'old' => (array) $this->session->pullFlash('tech_old', []),
        ]);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function documentView(array $job): array
    {
        $bill = $this->billing->forBooking((int) $job['booking_id']);
        $view = $this->endDocument()->view((int) $job['customer_id'], null, $bill['full']);

        // Adresse reprise du rendez-vous à défaut d'une adresse de facturation.
        return ['bill' => $bill] + $view;
    }

    private function endDocument(): EndDocument
    {
        return new EndDocument($this->db, $this->billing);
    }

    /**
     * POST /tech/job/{id}/terminer — clôture en une fois : signature, paiement
     * (QR code / virement / cash / sur facture), pointage de fin, statut.
     */
    public function complete(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        $jobId = (int) $job['id'];
        $bookingId = (int) $job['booking_id'];
        if (in_array($job['status'], ['completed', 'cancelled', 'no_show'], true)) {
            return Response::redirect('/tech/job/' . $jobId);
        }

        $back = '/tech/job/' . $jobId . '/fin';
        $refuse = function (string $message) use ($request, $back): Response {
            // Ce qui était rempli revient à l'écran.
            $old = EndDocument::read($request);
            foreach (['method', 'received', 'cars', 'cars_extra'] as $k) {
                $old[$k] = $request->string($k);
            }
            $this->session->flash('tech_error', $message);
            $this->session->flash('tech_old', $old);

            return Response::redirect($back);
        };
        if ($this->rugsPending($bookingId) > 0) {
            return Response::redirect($back);
        }

        $alreadyPaid = $this->db->scalar("SELECT id FROM payments WHERE booking_id = :b AND status = 'paid' LIMIT 1", ['b' => $bookingId]) !== null;
        $method = $request->string('method');
        $methods = ['qr', 'transfer', 'cash', 'invoice'];
        // Le montant suit la commande : une option ajoutée ou une autre taille
        // passent par « Modifier la prestation », qui met tout à jour.
        $amount = (int) $job['total_cents'];
        // Passage d'abonnement : rien à encaisser. Les voitures en plus (ou
        // au-delà du solde) partent sur une facture complète.
        $passage = $this->subscriptions?->passageInfo($bookingId);
        $cars = null;
        $outside = 0;
        if ($passage !== null) {
            $cars = max(0, min(50, $request->int('cars', $passage['planned'])));
            $outside = max(0, min(50, $request->int('cars_extra')));
            if ($cars + $outside === 0) {
                return $refuse('Indiquez au moins une voiture, ou « Client absent ».');
            }
            $method = 'invoice';
        } else {
            if (!$alreadyPaid && $amount > 0 && !in_array($method, $methods, true)) {
                return $refuse('Choisissez comment le client a payé.');
            }
            // Ticket ou facture : tout est vérifié et enregistré avant le
            // reste ; s'il manque une info, rien n'est clôturé.
            // Rien à payer : aucun document.
            $doc = $this->documentView($job);
            $in = EndDocument::read($request);
            $full = EndDocument::isFull($in, $doc, $amount, $alreadyPaid ? '' : $method);
            $error = $amount === 0 ? null : (EndDocument::missing($in, $doc, $full) ?? $this->endDocument()->save($bookingId, $in, $doc, $full));
            if ($error !== null) {
                return $refuse($error);
            }
        }
        // Cash : reçu en main. Sur facture : à payer. QR code et virement :
        // le technicien dit si l'argent est arrivé.
        $paidNow = $method === 'cash' || (in_array($method, ['qr', 'transfer'], true) && $request->string('received') === '1');

        $signature = $this->storeSignature($request->string('signature'));

        // Décompte du solde AVANT la clôture : la commande porte alors le
        // bon total (0 €, ou les voitures en plus).
        $decompte = null;
        if ($passage !== null && $cars !== null) {
            $decompte = $this->subscriptions->recordPassage($bookingId, $cars, $this->session->userId(), $outside);
            $amount = (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :id', ['id' => $bookingId]);
        }

        $this->db->transaction(function (Database $db) use ($tech, $job, $jobId, $bookingId, $alreadyPaid, $method, $amount, $signature, $paidNow): void {
            if ($signature !== null) {
                $db->insert('booking_photos', [
                    'booking_id' => $bookingId, 'job_id' => $jobId, 'kind' => 'intake',
                    'file_path' => $signature, 'uploaded_by' => $this->session->userId(),
                ]);
            }

            if (!$alreadyPaid && $amount > 0) {
                // Pas encore reçu : en attente, à pointer par la comptabilité.
                $db->insert('payments', [
                    'booking_id' => $bookingId,
                    'gateway' => 'null',
                    'method' => $method,
                    'amount_cents' => $amount,
                    'status' => $paidNow ? 'paid' : 'pending',
                    'paid_at' => $paidNow ? Clock::nowUtc()->format('Y-m-d H:i:s') : null,
                    'collected_by' => $this->session->userId(),
                ] + CashService::holderColumn($db, $method, (int) $tech['id']));
                $db->run('UPDATE bookings SET payment_status = :p WHERE id = :id', ['p' => $paidNow ? 'paid' : 'pending', 'id' => $bookingId]);
            }

            if ($this->time->lastType($jobId) === 'start') {
                $this->time->punch((int) $tech['id'], $jobId, 'stop', null, null);
            }

            $db->run("UPDATE jobs SET status = 'completed' WHERE id = :id", ['id' => $jobId]);
            $db->insert('booking_status_history', [
                'booking_id' => $bookingId, 'job_id' => $jobId,
                'old_status' => $job['status'], 'new_status' => 'completed',
                'changed_by' => $this->session->userId(), 'note' => 'Clôture terrain',
            ]);
        });

        $this->notifications->trigger('job_completed', $bookingId);
        $this->bookings->syncStatusFromJobs($bookingId, $this->session->userId());
        if ($decompte !== null) {
            $this->subscriptions->notifyAfterPassage($this->notifications, $bookingId);
        }
        // Ticket envoyé tout de suite, ou facture préparée pour le bureau.
        $this->session->flash('tech_done', $this->dispatcher?->settle($bookingId));

        return Response::redirect('/tech/job/' . $jobId . '/termine');
    }

    /**
     * GET /tech/job/{id}/termine — ce qui est parti, et le prochain arrêt.
     */
    public function done(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        if ($job['status'] !== 'completed') {
            return Response::redirect('/tech/job/' . (int) $job['id']);
        }
        $bookingId = (int) $job['booking_id'];
        $doc = $this->session->pullFlash('tech_done');
        $passage = $this->subscriptions?->passageInfo($bookingId);
        $stops = $this->agenda((int) $tech['id'], Clock::format(Clock::nowUtc(), 'Y-m-d'));

        return $this->view->render('tech/done', [
            'csrf' => $this->csrf->field(),
            'title' => $passage !== null ? 'Passage terminé' : 'Prestation terminée',
            'customer' => trim((string) ($job['company_name'] ?? '')) ?: trim($job['first_name'] . ' ' . $job['last_name']),
            'document' => is_array($doc) ? $doc : $this->documentFor($bookingId),
            'payment' => $this->db->selectOne('SELECT status, method, amount_cents FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bookingId]),
            'balance' => $passage !== null ? (int) $passage['balance'] : null,
            'next' => self::currentStop($stops),
            'next_label' => 'Prochain arrêt',
        ]);
    }

    /**
     * GET /tech/job/{id}/modifier — « Modifier la prestation » : taille,
     * nombre, options, prestation ajoutée ou retirée.
     */
    public function editForm(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        if (in_array($job['status'], ['completed', 'cancelled', 'no_show'], true)) {
            return Response::redirect('/tech/job/' . (int) $job['id']);
        }

        return $this->view->render('tech/edit', [
            'csrf' => $this->csrf->field(),
            'job' => $job,
            'screen' => $this->fieldEdits->screen($job),
            'back' => $request->string('depuis') === 'fin' ? 'fin' : 'job',
            'error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /**
     * POST /tech/job/{id}/modifier — applique les changements en une fois.
     */
    public function applyEdit(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        $jobId = (int) $job['id'];
        $back = $request->string('depuis') === 'fin' ? 'fin' : 'job';
        $backUrl = '/tech/job/' . $jobId . ($back === 'fin' ? '/fin' : '');
        if (in_array($job['status'], ['completed', 'cancelled', 'no_show'], true)) {
            return Response::redirect('/tech/job/' . $jobId);
        }

        try {
            $result = $this->fieldEdits->apply(
                $job,
                ['items' => $request->array('items'), 'add' => $request->array('add'), 'custom' => $request->array('custom')],
                (int) $this->session->userId(),
                trim((string) ($tech['first_name'] ?? '') . ' ' . mb_substr((string) ($tech['last_name'] ?? ''), 0, 1) . (($tech['last_name'] ?? '') !== '' ? '.' : '')),
            );
        } catch (HttpException | NotFoundException $e) {
            $this->session->flash('tech_error', $e->getMessage());

            return Response::redirect('/tech/job/' . $jobId . '/modifier' . ($back === 'fin' ? '?depuis=fin' : ''));
        }

        if (!$result['changed']) {
            $this->session->flash('tech_ok', 'Rien n\'a changé.');
        } else {
            $eur = static fn (int $c): string => str_replace(',00', '', number_format($c / 100, 2, ',', ' ')) . ' €';
            $this->session->flash('tech_ok', 'Prestation modifiée' . ($result['before'] !== $result['after']
                ? ' : ' . $eur($result['before']) . ' → ' . $eur($result['after']) . '.'
                : '.'));
        }

        return Response::redirect($backUrl);
    }

    /**
     * POST /tech/job/{id}/pointer — pointage start/stop.
     */
    public function punch(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        $type = $request->string('type') === 'stop' ? 'stop' : 'start';

        $this->time->punch(
            (int) $tech['id'],
            (int) $job['id'],
            $type,
            $request->has('lat') ? (float) $request->string('lat') : null,
            $request->has('lng') ? (float) $request->string('lng') : null,
        );

        return Response::redirect('/tech/job/' . (int) $job['id']);
    }

    /**
     * POST /tech/job/{id}/statut — en_route / in_progress / completed.
     */
    public function status(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        $status = $request->string('status');
        if (!in_array($status, ['en_route', 'in_progress', 'completed', 'no_show'], true)) {
            return Response::redirect('/tech/job/' . (int) $job['id']);
        }
        if (in_array($job['status'], ['completed', 'cancelled', 'no_show'], true)) {
            return Response::redirect('/tech/job/' . (int) $job['id']);
        }
        // La fin passe toujours par son écran : paiement, puis ticket ou facture.
        if ($status === 'completed') {
            return Response::redirect('/tech/job/' . (int) $job['id'] . '/fin');
        }

        $note = 'Mise à jour terrain';
        if ($status === 'no_show') {
            $reason = self::absentReason($request);
            if ($reason === null) {
                $this->session->flash('tech_error', 'Choisissez ce qui s\'est passé.');

                return Response::redirect('/tech/job/' . (int) $job['id']);
            }
            $note = 'Client absent : ' . $reason;
        }

        // Le pointage suit le statut : arrivée = début, fin = arrêt. Le
        // technicien n'a plus de bouton de pointage séparé à penser.
        $last = $this->time->lastType((int) $job['id']);
        if ($status === 'in_progress' && $last !== 'start') {
            $this->time->punch((int) $tech['id'], (int) $job['id'], 'start', null, null);
        } elseif ($status === 'no_show' && $last === 'start') {
            $this->time->punch((int) $tech['id'], (int) $job['id'], 'stop', null, null);
        }

        // Pas encore pointé ? « En route » ou « Je suis arrivé » commence la
        // journée à la même heure.
        $autoStarted = in_array($status, ['en_route', 'in_progress'], true)
            && ($this->workDays()?->ensureStarted((int) $tech['id'], $this->session->userId()) ?? false);

        $this->db->transaction(function (Database $db) use ($job, $status, $note): void {
            $db->run('UPDATE jobs SET status = :s WHERE id = :id', ['s' => $status, 'id' => (int) $job['id']]);
            $db->insert('booking_status_history', [
                'booking_id' => (int) $job['booking_id'], 'job_id' => (int) $job['id'],
                'old_status' => $job['status'], 'new_status' => $status,
                'changed_by' => $this->session->userId(), 'note' => $note,
                'created_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
            ]);
        });
        if ($autoStarted) {
            $this->session->flash('tech_ok', 'Journée pointée à ' . Clock::format(Clock::nowUtc(), 'H:i')
                . ' en même temps que « ' . ($status === 'en_route' ? 'Je pars' : 'Je suis arrivé') . ' ».');
        }

        // Notifications selon la transition.
        if ($status === 'en_route') {
            $this->notifications->trigger('technician_en_route', (int) $job['booking_id']);
        }

        // Le statut de la commande suit celui de ses rendez-vous : c'est le
        // technicien qui clôture sur le terrain, c'est donc ici que la commande
        // devient « terminée » et devient facturable.
        $this->bookings->syncStatusFromJobs((int) $job['booking_id'], $this->session->userId());

        if ($status === 'no_show') {
            // Dernier rendez-vous d'une commande déjà faite en partie : elle
            // est terminée, son ticket ou sa facture part maintenant.
            $this->dispatcher?->settle((int) $job['booking_id']);
            $this->session->flash('tech_ok', 'Noté. Le bureau est prévenu et recontacte le client.');

            return Response::redirect('/tech');
        }

        return Response::redirect('/tech/job/' . (int) $job['id']);
    }

    /** Raison choisie dans « Client absent ou problème », ou null. */
    public static function absentReason(Request $request): ?string
    {
        $reason = $request->string('reason');
        if (!in_array($reason, self::ABSENT_REASONS, true)) {
            return null;
        }
        $detail = mb_substr(trim($request->string('detail')), 0, 120);

        return $reason === 'Autre raison' && $detail !== '' ? $detail : $reason;
    }

    /**
     * POST /tech/job/{id}/photo — upload photo avant/après (sécurisé).
     */
    public function photo(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        $kind = in_array($request->string('kind'), ['before', 'after'], true) ? $request->string('kind') : 'after';

        $file = $request->file('photo');
        if ($file !== null) {
            try {
                $path = $this->uploads->store($file, 'photos');
                $this->db->insert('booking_photos', [
                    'booking_id' => (int) $job['booking_id'],
                    'job_id' => (int) $job['id'],
                    'kind' => $kind,
                    'file_path' => $path,
                    'uploaded_by' => $this->session->userId(),
                ]);
            } catch (\RuntimeException $e) {
                $this->session->flash('tech_error', 'Photo pas enregistrée : ' . $e->getMessage());
            }
        }

        return Response::redirect('/tech/job/' . (int) $job['id']);
    }

    /**
     * POST /tech/job/{id}/signature — signature client (data URL PNG).
     */
    public function signature(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        $rel = $this->storeSignature($request->string('signature'));
        if ($rel !== null) {
            $this->db->insert('booking_photos', [
                'booking_id' => (int) $job['booking_id'],
                'job_id' => (int) $job['id'],
                'kind' => 'intake', // réutilise l'enum ; distingué par le chemin
                'file_path' => $rel,
                'uploaded_by' => $this->session->userId(),
            ]);
        }

        return Response::redirect('/tech/job/' . (int) $job['id']);
    }

    /**
     * Enregistre une signature (data URL PNG) hors webroot ; chemin relatif ou null.
     */
    private function storeSignature(string $dataUrl): ?string
    {
        if (!str_starts_with($dataUrl, 'data:image/png;base64,')) {
            return null;
        }
        $binary = base64_decode(substr($dataUrl, strlen('data:image/png;base64,')), true);
        if ($binary === false || strlen($binary) >= 500_000 || !str_starts_with($binary, "\x89PNG")) {
            return null;
        }
        $dir = dirname(__DIR__, 2) . '/storage/uploads/signatures/' . date('Y/m');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $rel = 'signatures/' . date('Y/m') . '/' . bin2hex(random_bytes(12)) . '.png';

        return @file_put_contents(dirname(__DIR__, 2) . '/storage/uploads/' . $rel, $binary) !== false ? $rel : null;
    }

    /**
     * POST /tech/job/{id}/encaisser — encaissement sur place (espèces).
     */
    public function collect(Request $request): Response
    {
        $tech = $this->technician();
        $job = $this->loadJob((int) $request->attribute('id'), (int) $tech['id']);
        $method = in_array($request->string('method'), ['cash', 'bancontact', 'transfer', 'qr'], true) ? $request->string('method') : 'cash';

        $techId = (int) $tech['id'];
        $booking = $this->db->selectOne('SELECT total_cents FROM bookings WHERE id = :id', ['id' => (int) $job['booking_id']]);

        $this->db->transaction(function (Database $db) use ($job, $booking, $method, $techId): void {
            $db->insert('payments', [
                'booking_id' => (int) $job['booking_id'],
                'gateway' => 'null',
                'method' => $method,
                'amount_cents' => (int) ($booking['total_cents'] ?? 0),
                'status' => 'paid',
                'paid_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
                'collected_by' => $this->session->userId(),
            ] + CashService::holderColumn($db, $method, $techId));
            $db->run("UPDATE bookings SET payment_status = 'paid' WHERE id = :id", ['id' => (int) $job['booking_id']]);
        });

        return Response::redirect('/tech/job/' . (int) $job['id']);
    }

    /**
     * Lignes de prestation d'un rendez-vous.
     *
     * @return list<array<string, mixed>>
     */
    private function items(int $jobId): array
    {
        return $this->db->select(
            'SELECT id, label_snapshot, quantity, line_total_cents FROM booking_items WHERE job_id = :j ORDER BY id',
            ['j' => $jobId],
        );
    }

    /**
     * Heure d'arrivée (dernier pointage « start » encore ouvert), ou null.
     */
    private function startedAt(int $jobId): ?\DateTimeImmutable
    {
        $row = $this->db->selectOne("SELECT entry_type, occurred_at FROM time_entries WHERE job_id = :j ORDER BY id DESC LIMIT 1", ['j' => $jobId]);
        if ($row === null || $row['entry_type'] !== 'start') {
            $first = $this->db->scalar("SELECT MIN(occurred_at) FROM time_entries WHERE job_id = :j AND entry_type = 'start'", ['j' => $jobId]);

            return $first !== null ? new \DateTimeImmutable((string) $first, new \DateTimeZone('UTC')) : null;
        }

        return new \DateTimeImmutable((string) $row['occurred_at'], new \DateTimeZone('UTC'));
    }

    private function setting(string $key): ?string
    {
        $v = $this->db->scalar('SELECT value FROM settings WHERE `key` = :k', ['k' => $key]);

        return $v !== null ? (string) $v : null;
    }

    /**
     * GET /tech/photo/{id} — sert une photo stockée hors webroot (accès contrôlé).
     */
    public function servePhoto(Request $request): Response
    {
        $this->technician(); // exige un technicien authentifié
        $photo = $this->db->selectOne('SELECT file_path FROM booking_photos WHERE id = :id', ['id' => (int) $request->attribute('id')]);
        if ($photo === null) {
            throw new NotFoundException('Photo introuvable.');
        }
        $path = dirname(__DIR__, 2) . '/storage/uploads/' . $photo['file_path'];
        if (!is_file($path)) {
            throw new NotFoundException('Fichier absent.');
        }
        $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';

        return Response::html((string) file_get_contents($path))->withHeader('Content-Type', $mime);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJob(int $jobId, int $technicianId): array
    {
        $job = $this->db->selectOne(
            'SELECT j.*, b.reference, b.booking_mode, b.id AS booking_id, b.total_cents, b.payment_status,
                    b.customer_id, b.notes AS booking_notes,
                    c.first_name, c.last_name, c.company_name, c.phone, c.email,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng, a.access_notes
             FROM jobs j
             JOIN bookings b ON b.id = j.booking_id
             JOIN customers c ON c.id = b.customer_id
             LEFT JOIN addresses a ON a.id = j.address_id
             WHERE j.id = :id AND j.technician_id = :t',
            ['id' => $jobId, 't' => $technicianId],
        );
        if ($job === null) {
            throw new NotFoundException('Rendez-vous introuvable.');
        }
        $job['services'] = $this->db->scalar("SELECT GROUP_CONCAT(label_snapshot SEPARATOR ' + ') FROM booking_items WHERE job_id = :j", ['j' => $jobId]);

        return $job;
    }

    /**
     * @param array<string, mixed> $j
     * @return array<string, mixed>
     */
    private function formatJob(array $j): array
    {
        $start = $j['scheduled_start'] !== null ? new \DateTimeImmutable((string) $j['scheduled_start'], new \DateTimeZone('UTC')) : null;

        $abo = !empty($j['subscription_id']);
        $company = trim((string) ($j['company_name'] ?? ''));

        return [
            'id' => (int) $j['id'],
            'type' => $abo ? 'abo' : ($j['mode'] === 'workshop' ? 'atl' : 'dom'),
            'href' => '/tech/job/' . (int) $j['id'],
            'status' => $j['status'],
            'customer' => $abo && $company !== '' ? $company : trim(($j['first_name'] ?? '') . ' ' . ($j['last_name'] ?? '')),
            'phone' => $j['phone'] ?? null,
            'services' => trim((string) ($j['services'] ?? '')) ?: 'Prestation',
            'place' => $j['mode'] === 'workshop' ? 'Atelier' : (string) ($j['city'] ?? ''),
            'address' => trim(($j['street'] ?? '') . ' ' . ($j['number'] ?? '') . ', ' . ($j['postal_code'] ?? '') . ' ' . ($j['city'] ?? ''), ' ,'),
            'due' => $abo || !empty($j['is_paid']) ? 0 : (int) $j['total_cents'],
            'rugs' => (int) ($j['rugs_to_take'] ?? 0),
            'start_local' => $start !== null ? Clock::format($start, 'H:i') : null,
            'end_local' => !empty($j['scheduled_end']) ? Clock::format(new \DateTimeImmutable((string) $j['scheduled_end'], new \DateTimeZone('UTC')), 'H:i') : null,
            'notes' => trim(implode(' · ', array_filter([(string) ($j['access_notes'] ?? ''), (string) ($j['booking_notes'] ?? '')], static fn (string $s): bool => trim($s) !== ''))),
        ];
    }
}
