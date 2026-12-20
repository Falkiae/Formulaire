<?php

declare(strict_types=1);

namespace Keepnew\Tech;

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
    ) {
    }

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

        $date = $request->string('date') ?: Clock::format(Clock::nowUtc(), 'Y-m-d');
        $window = \Keepnew\Availability\ScheduleBuilder::windowForDate($date, '00:00', '23:59');

        $jobs = $this->db->select(
            "SELECT j.id, j.mode, j.status, j.scheduled_start, j.scheduled_end, j.arrival_from,
                    b.reference, b.notes AS booking_notes, c.first_name, c.last_name, c.phone,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng, a.access_notes,
                    GROUP_CONCAT(bi.label_snapshot SEPARATOR ' + ') AS services
             FROM jobs j
             JOIN bookings b ON b.id = j.booking_id
             JOIN customers c ON c.id = b.customer_id
             LEFT JOIN addresses a ON a.id = j.address_id
             LEFT JOIN booking_items bi ON bi.job_id = j.id
             WHERE j.technician_id = :t AND j.status NOT IN ('cancelled')
               AND j.scheduled_start BETWEEN :from AND :to
             GROUP BY j.id ORDER BY j.scheduled_start",
            ['t' => (int) $tech['id'], 'from' => $window->start->format('Y-m-d H:i:s'), 'to' => $window->end->format('Y-m-d H:i:s')],
        );

        // Aperçu du lendemain : nombre de rendez-vous, heure et lieu du premier.
        $next = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $nextWindow = \Keepnew\Availability\ScheduleBuilder::windowForDate($next, '00:00', '23:59');
        $tomorrow = $this->db->select(
            "SELECT j.scheduled_start, a.city FROM jobs j LEFT JOIN addresses a ON a.id = j.address_id
             WHERE j.technician_id = :t AND j.status NOT IN ('cancelled','no_show')
               AND j.scheduled_start BETWEEN :from AND :to ORDER BY j.scheduled_start",
            ['t' => (int) $tech['id'], 'from' => $nextWindow->start->format('Y-m-d H:i:s'), 'to' => $nextWindow->end->format('Y-m-d H:i:s')],
        );

        return $this->view->render('tech/planning', [
            'csrf' => $this->csrf->field(),
            'tech' => $tech,
            'date' => $date,
            'is_today' => $date === Clock::format(Clock::nowUtc(), 'Y-m-d'),
            'jobs' => array_map(fn (array $j): array => $this->formatJob($j), $jobs),
            'tomorrow' => [
                'date' => $next,
                'count' => count($tomorrow),
                'first' => $tomorrow !== [] ? Clock::format(new \DateTimeImmutable((string) $tomorrow[0]['scheduled_start'], new \DateTimeZone('UTC')), 'H:i') : null,
                'city' => $tomorrow[0]['city'] ?? null,
            ],
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
            'user_name' => $this->session->get('user_name'),
            'rugs_taken' => \Keepnew\Support\SchemaStatus::hasColumn($this->db, 'rugs', 'taken_by') ? $this->db->select(
                "SELECT r.id, r.number, r.length_cm, r.width_cm, c.first_name, c.last_name, c.company_name
                   FROM rugs r JOIN rug_orders o ON o.id = r.order_id JOIN customers c ON c.id = o.customer_id
                  WHERE r.status = 'taken' AND r.taken_by = :t ORDER BY r.taken_at, r.id",
                ['t' => (int) $tech['id']],
            ) : [],
            'work_day' => $date === Clock::format(Clock::nowUtc(), 'Y-m-d') ? $this->workDays()?->day((int) $tech['id'], $date) : null,
            'now_ts' => Clock::nowUtc()->getTimestamp(),
            'rug_tours' => \Keepnew\Rug\RugService::enabled($this->db) ? $this->db->select(
                // Sa tournée apparaît même sans client (la plage lui est
                // réservée) ; une tournée sans technicien, dès qu'elle en a.
                "SELECT t.id, t.window_from, t.window_to, t.status, t.technician_id,
                        COALESCE(SUM(s.kind = 'pickup' AND s.status <> 'cancelled'), 0) AS pickups,
                        COALESCE(SUM(s.kind = 'return' AND s.status <> 'cancelled'), 0) AS returns_n,
                        COALESCE(SUM(s.status IN ('done', 'absent')), 0) AS done_n
                   FROM rug_tours t LEFT JOIN rug_tour_stops s ON s.tour_id = t.id
                  WHERE t.tour_date = :d AND (t.technician_id = :t OR t.technician_id IS NULL)
                  GROUP BY t.id, t.window_from, t.window_to, t.status, t.technician_id
                 HAVING t.technician_id IS NOT NULL OR COALESCE(SUM(s.status <> 'cancelled'), 0) > 0
                  ORDER BY t.window_from",
                ['d' => $date, 't' => (int) $tech['id']],
            ) : [],
            // Créneaux où il accueille les tapis à l'atelier.
            'rug_atelier' => $this->rugTours !== null && \Keepnew\Rug\RugService::enabled($this->db) ? array_values(array_filter(
                $this->rugTours->atelierAgenda($date, $date),
                static fn (array $s): bool => in_array((int) $tech['id'], array_column($s['who'], 'id'), true),
            )) : [],
        ]);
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
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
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

        $startedAt = $this->startedAt((int) $job['id']);

        return $this->view->render('tech/finish', [
            'csrf' => $this->csrf->field(),
            'job' => $job,
            'items' => $this->items((int) $job['id']),
            'changes' => $this->fieldEdits->changes($job),
            'passage' => $this->subscriptions?->passageInfo((int) $job['booking_id']),
            'locked' => $this->fieldEdits->lockReason((int) $job['booking_id']),
            'vat_bp' => (int) $this->db->scalar('SELECT vat_rate_bp FROM bookings WHERE id = :id', ['id' => (int) $job['booking_id']]),
            'ok' => $this->session->pullFlash('tech_ok'),
            'minutes_on_site' => $startedAt !== null ? max(0, (int) floor((Clock::nowUtc()->getTimestamp() - $startedAt->getTimestamp()) / 60)) : null,
            'paid' => $this->db->selectOne("SELECT method, amount_cents FROM payments WHERE booking_id = :b AND status = 'paid' ORDER BY id DESC LIMIT 1", ['b' => (int) $job['booking_id']]),
            'company' => [
                'name' => (string) ($this->setting('company.name') ?: 'Keepnew'),
                'iban' => (string) $this->setting('company.iban'),
                'bic' => (string) $this->setting('company.bic'),
            ],
            'bill' => $this->billing->forBooking((int) $job['booking_id']) + ['customer_email' => (string) ($job['email'] ?? '')],
            'error' => $this->session->pullFlash('tech_error'),
            'user_name' => $this->session->get('user_name'),
        ]);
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

        $alreadyPaid = $this->db->scalar("SELECT id FROM payments WHERE booking_id = :b AND status = 'paid' LIMIT 1", ['b' => $bookingId]) !== null;
        $method = $request->string('method');
        $methods = ['qr', 'transfer', 'cash', 'invoice'];
        // Passage d'abonnement : rien à encaisser, sauf les voitures au-delà
        // du solde, facturées au prix normal.
        $passage = $this->subscriptions?->passageInfo($bookingId);
        $cars = null;
        $needsPayment = !$alreadyPaid;
        if ($passage !== null) {
            $cars = max(0, min(50, $request->int('cars', $passage['planned'])));
            $needsPayment = !$alreadyPaid && $passage['debited'] === 0 && $cars > max(0, $passage['balance']);
        }
        if ($needsPayment && !in_array($method, $methods, true)) {
            $this->session->flash('tech_error', $passage !== null ? 'Choisissez comment le client a payé les voitures en plus.' : 'Choisissez comment le client a payé.');

            return Response::redirect('/tech/job/' . $jobId . '/fin');
        }

        // Le montant suit la commande : une option ajoutée ou une autre taille
        // passent par « Modifier la prestation », qui met tout à jour.
        $amount = (int) $job['total_cents'];

        // « Facturer à » : enregistré avant tout le reste ; une erreur (n° de
        // TVA mal tapé…) renvoie sur l'écran de fin sans rien clôturer.
        $bill = [];
        foreach (BillingProfile::FIELDS as $k) {
            $bill[$k] = $request->string($k);
        }
        if ($this->billing->changed($bookingId, $bill)) {
            $error = $this->billing->save($bookingId, $bill);
            if ($error !== null) {
                $this->session->flash('tech_error', $error);

                return Response::redirect('/tech/job/' . $jobId . '/fin');
            }
        }

        $signature = $this->storeSignature($request->string('signature'));

        // Décompte du solde AVANT la clôture : la commande porte alors le
        // bon total (0 €, ou les voitures en plus).
        $decompte = null;
        if ($passage !== null && $cars !== null) {
            $decompte = $this->subscriptions->recordPassage($bookingId, $cars, $this->session->userId());
            $amount = (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :id', ['id' => $bookingId]);
            if (!in_array($method, $methods, true)) {
                $alreadyPaid = true; // rien à encaisser
            }
        }

        $this->db->transaction(function (Database $db) use ($tech, $job, $jobId, $bookingId, $alreadyPaid, $method, $amount, $signature): void {
            if ($signature !== null) {
                $db->insert('booking_photos', [
                    'booking_id' => $bookingId, 'job_id' => $jobId, 'kind' => 'intake',
                    'file_path' => $signature, 'uploaded_by' => $this->session->userId(),
                ]);
            }

            if (!$alreadyPaid && $amount > 0) {
                // QR code et cash : l'argent est reçu devant le technicien.
                // Virement et facture : en attente, à pointer par la comptabilité.
                $paidNow = in_array($method, ['qr', 'cash'], true);
                $db->insert('payments', [
                    'booking_id' => $bookingId,
                    'gateway' => 'null',
                    'method' => $method,
                    'amount_cents' => $amount,
                    'status' => $paidNow ? 'paid' : 'pending',
                    'paid_at' => $paidNow ? Clock::nowUtc()->format('Y-m-d H:i:s') : null,
                    'collected_by' => $this->session->userId(),
                ]);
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
        // Commande terminée : son brouillon de facture attend le bureau, qui le
        // relit puis l'émet.
        if ($this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]) === 'completed') {
            (new \Keepnew\Invoice\InvoiceService($this->db))->draftFromBooking($bookingId);
        }

        $this->session->flash('tech_ok', 'Prestation de ' . trim($job['first_name'] . ' ' . $job['last_name']) . ' terminée.'
            . ($decompte !== null ? ' Solde de l\'abonnement : ' . (int) $decompte['balance_after'] . '.' : ''));

        return Response::redirect('/tech');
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
        // Un passage d'abonnement se termine par l'écran de fin (décompte).
        if ($status === 'completed' && $this->subscriptions?->passageInfo((int) $job['booking_id']) !== null) {
            return Response::redirect('/tech/job/' . (int) $job['id'] . '/fin');
        }

        // Le pointage suit le statut : arrivée = début, fin = arrêt. Le
        // technicien n'a plus de bouton de pointage séparé à penser.
        $last = $this->time->lastType((int) $job['id']);
        if ($status === 'in_progress' && $last !== 'start') {
            $this->time->punch((int) $tech['id'], (int) $job['id'], 'start', null, null);
        } elseif (in_array($status, ['completed', 'no_show'], true) && $last === 'start') {
            $this->time->punch((int) $tech['id'], (int) $job['id'], 'stop', null, null);
        }

        // Pas encore pointé ? « En route » ou « Je suis arrivé » commence la
        // journée à la même heure.
        $autoStarted = in_array($status, ['en_route', 'in_progress'], true)
            && ($this->workDays()?->ensureStarted((int) $tech['id'], $this->session->userId()) ?? false);

        $this->db->transaction(function (Database $db) use ($job, $status): void {
            $db->run('UPDATE jobs SET status = :s WHERE id = :id', ['s' => $status, 'id' => (int) $job['id']]);
            $db->insert('booking_status_history', [
                'booking_id' => (int) $job['booking_id'], 'job_id' => (int) $job['id'],
                'old_status' => $job['status'], 'new_status' => $status,
                'changed_by' => $this->session->userId(), 'note' => 'Mise à jour terrain',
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
        } elseif ($status === 'completed') {
            $this->notifications->trigger('job_completed', (int) $job['booking_id']);
        }

        // Le statut de la commande suit celui de ses rendez-vous : c'est le
        // technicien qui clôture sur le terrain, c'est donc ici que la commande
        // devient « terminée » et devient facturable.
        $this->bookings->syncStatusFromJobs((int) $job['booking_id'], $this->session->userId());

        if ($status === 'no_show') {
            $this->session->flash('tech_ok', 'Client absent noté. Le bureau est prévenu.');

            return Response::redirect('/tech');
        }

        return Response::redirect($request->string('back') === 'day' && $status === 'en_route' ? '/tech' : '/tech/job/' . (int) $job['id']);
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
                // Échec silencieux côté UX ; on pourrait flasher l'erreur.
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

        $booking = $this->db->selectOne('SELECT total_cents FROM bookings WHERE id = :id', ['id' => (int) $job['booking_id']]);

        $this->db->transaction(function (Database $db) use ($job, $booking, $method): void {
            $db->insert('payments', [
                'booking_id' => (int) $job['booking_id'],
                'gateway' => 'null',
                'method' => $method,
                'amount_cents' => (int) ($booking['total_cents'] ?? 0),
                'status' => 'paid',
                'paid_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
                'collected_by' => $this->session->userId(),
            ]);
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
                    c.first_name, c.last_name, c.phone, c.email,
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

        return [
            'id' => (int) $j['id'],
            'reference' => $j['reference'],
            'mode' => $j['mode'],
            'status' => $j['status'],
            'customer' => trim(($j['first_name'] ?? '') . ' ' . ($j['last_name'] ?? '')),
            'phone' => $j['phone'] ?? null,
            'services' => $j['services'] ?? '',
            'address' => trim(($j['street'] ?? '') . ' ' . ($j['number'] ?? '') . ', ' . ($j['postal_code'] ?? '') . ' ' . ($j['city'] ?? '')),
            'lat' => $j['lat'] ?? null,
            'lng' => $j['lng'] ?? null,
            'start_local' => $start !== null ? Clock::format($start, 'H:i') : null,
            'end_local' => !empty($j['scheduled_end']) ? Clock::format(new \DateTimeImmutable((string) $j['scheduled_end'], new \DateTimeZone('UTC')), 'H:i') : null,
            'city' => $j['city'] ?? null,
            'notes' => trim(implode(' · ', array_filter([(string) ($j['access_notes'] ?? ''), (string) ($j['booking_notes'] ?? '')], static fn (string $s): bool => trim($s) !== ''))),
        ];
    }
}
