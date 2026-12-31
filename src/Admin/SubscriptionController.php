<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Booking\SeriesService;
use Keepnew\Booking\Utilities;
use Keepnew\Booking\VisitPlanner;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Launch\Welcome;
use Keepnew\Notification\ClientMute;
use Keepnew\Notification\NotificationService;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Money;

/**
 * Abonnements auto prépayés : liste, création (avec aperçu des dates et des
 * techniciens), fiche (solde, passages, historique) et actions de l'équipe.
 */
final class SubscriptionController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly SubscriptionService $subs,
        private readonly NotificationService $notifications,
    ) {
    }

    public function index(Request $request): Response
    {
        if (!SubscriptionService::enabled($this->db)) {
            return $this->missing();
        }
        $filter = $request->string('filtre', 'active');
        if (!in_array($filter, ['active', 'finished', 'cancelled', 'all'], true)) {
            $filter = 'active';
        }
        $q = $request->string('q');
        $counts = [];
        foreach ($this->db->select('SELECT status, COUNT(*) AS n FROM subscriptions GROUP BY status') as $r) {
            $counts[(string) $r['status']] = (int) $r['n'];
        }

        return $this->view->render('admin/subscriptions', [
            'rows' => $this->subs->all($filter, $q),
            'filter' => $filter,
            'q' => $q,
            'counts' => $counts,
            'threshold' => $this->subs->lowThreshold(),
            'can_edit' => $this->canEdit(),
            'flash' => $this->session->pullFlash('sub_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** GET /admin/abonnements/nouveau (?client=ID, ?renouveler=ID) */
    public function createForm(Request $request): Response
    {
        if (!SubscriptionService::enabled($this->db)) {
            return $this->missing();
        }
        $old = [];
        $renews = null;
        $renewId = $request->int('renouveler');
        if ($renewId > 0) {
            $renews = $this->subs->find($renewId);
            if ($renews !== null) {
                $last = $this->db->scalar(
                    "SELECT MAX(j.scheduled_start) FROM jobs j JOIN bookings b ON b.id = j.booking_id
                      WHERE b.subscription_id = :s AND j.status <> 'cancelled'",
                    ['s' => $renewId],
                );
                $start = $last !== null
                    ? Clock::toDisplay(new \DateTimeImmutable((string) $last . ' UTC'))->modify('+1 month')->format('Y-m-d')
                    : Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
                $old = [
                    'kind' => 'new',
                    'customer_id' => (int) $renews['customer_id'],
                    'address_id' => (int) $renews['address_id'],
                    'service' => $renews['service_id'] . ($renews['variant_id'] !== null ? '-' . $renews['variant_id'] : ''),
                    'total_cleanings' => (int) $renews['total_cleanings'],
                    'price' => number_format((int) $renews['price_cents'] / 100, 2, ',', ''),
                    'start_date' => $start,
                    'first_date' => $start,
                    'rhythm' => (string) $renews['rhythm'],
                    'cars_per_passage' => (int) $renews['cars_per_passage'],
                    'arrival_from' => substr((string) $renews['arrival_from'], 0, 5),
                    'arrival_to' => substr((string) $renews['arrival_to'], 0, 5),
                    'technician_id' => (int) $renews['technician_id'],
                    'renews_id' => $renewId,
                ];
            }
        } elseif ($request->int('client') > 0) {
            $old['customer_id'] = $request->int('client');
            $old += $this->fromRequest($request->int('demande'), $request->int('client'));
        }

        return $this->renderForm($old, [], $renews);
    }

    /**
     * Préremplissage depuis une demande d'abonnement (calculateur flotte du
     * site) dont le devis est accepté : nombre de nettoyages, prix TVAC du
     * devis, rythme et voitures par passage.
     *
     * @return array<string, mixed>
     */
    private function fromRequest(int $requestId, int $customerId): array
    {
        if ($requestId <= 0) {
            return [];
        }
        $r = $this->db->selectOne('SELECT * FROM requests WHERE id = :id AND customer_id = :c', ['id' => $requestId, 'c' => $customerId]);
        $p = $r !== null ? \Keepnew\Request\RequestService::pricing($r) : null;
        if ($p === null) {
            return [];
        }
        $count = array_sum(array_map(static fn (array $v): int => (int) $v['qty'], $p['vehicles']));
        $out = [
            'total_cleanings' => $count * (int) $p['per_month'] * (int) $p['months'],
            'cars_per_passage' => $count,
            'rhythm' => match (true) {
                (int) $p['per_month'] >= 4 => 'weekly',
                (int) $p['per_month'] === 2 => 'biweekly',
                default => 'monthly_nth',
            },
            'note' => 'Abonnement flotte · demande n° ' . $requestId,
        ];
        if ($r['address_id'] !== null) {
            $out['address_id'] = (int) $r['address_id'];
        }
        if ($r['service_id'] !== null) {
            $out['service'] = (string) $r['service_id'];
        }
        $q = $this->db->selectOne(
            "SELECT number, total_cents, subtotal_cents FROM quotes WHERE request_id = :r AND status = 'accepted' ORDER BY id DESC LIMIT 1",
            ['r' => $requestId],
        );
        if ($q !== null) {
            // Le prix de l'abonnement est saisi TVAC ; la note rappelle le montant HTVA du devis.
            $out['price'] = number_format((int) $q['total_cents'] / 100, 2, ',', '');
            $out['note'] .= ' · devis ' . $q['number'] . ' : ' . Money::format((int) $q['subtotal_cents']) . ' HTVA';
        }

        return $out;
    }

    /** POST /admin/abonnements/apercu — dates du nouvel abonnement, calculées en direct. */
    public function preview(Request $request): Response
    {
        $in = $this->input($request);
        $balance = (int) $in['total_cleanings'] - ($in['kind'] === 'reprise' ? max(0, (int) $in['used_before']) : 0);
        if ($in['service_id'] <= 0 || $balance <= 0) {
            return Response::json(['hint' => 'Choisissez la prestation incluse et le nombre de nettoyages : les dates s\'affichent ici.']);
        }
        $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
        $first = VisitPlanner::isoDate($in['first_date']);
        if ($first === null || $first < $today) {
            return Response::json(['errors' => ['first_date' => $first === null ? 'Indiquez la date du premier passage.' : 'Le premier passage est dans le passé.']], 422);
        }
        try {
            [, $unit] = $this->subs->unit($in['service_id'], $in['variant_id'] ?: null);
        } catch (\Throwable) {
            return Response::json(['errors' => ['service_id' => 'Cette prestation n\'est pas proposée à domicile.']], 422);
        }
        $v = [
            'rhythm' => $in['rhythm'], 'first_date' => $first, 'passages' => max(0, (int) $in['passages']), 'cars_per_passage' => max(1, min(50, (int) $in['cars_per_passage'])),
            'balance' => $balance, 'limit_date' => VisitPlanner::isoDate($in['limit_date']), 'arrival_from' => $in['arrival_from'] ?: '08:30',
            'unit_duration' => $unit, 'technician_id' => (int) $in['technician_id'] ?: null,
        ];
        $plan = $this->subs->planNew($v, $request->string('rows_json'));
        $planned = array_sum(array_column($plan, 'cars'));
        $left = $balance - $planned;

        return $this->previewJson($v, $plan, null, SubscriptionService::countLabel($plan) . ($plan !== [] ? ' à partir du ' . DateFmt::long($plan[0]['date'], false) : '')
            . ' : ' . $planned . ' nettoyage' . ($planned > 1 ? 's planifiés' : ' planifié') . ($left > 0 ? ', ' . $left . ' à planifier plus tard' : '') . '.');
    }

    /**
     * Réponse commune des deux aperçus (nouvel abonnement, modification).
     *
     * @param array<string, mixed> $v rhythm, first_date, arrival_from, technician_id
     * @param list<array<string, mixed>> $plan
     * @param list<string>|null $was
     */
    private function previewJson(array $v, array $plan, ?array $was, string $text, string $info = ''): Response
    {
        $rule = SubscriptionService::ruleOf($v['rhythm'], $v['first_date']);

        return Response::json([
            'rows' => SeriesController::previewRows($plan, $was, true),
            'days' => SeriesController::monthDays($rule),
            'warn' => (new VisitPlanner($this->db))->dayWarning($plan, $v['first_date'], $v['arrival_from'], $v['technician_id']),
            'say' => ['title' => SeriesController::sentence($rule, $v['arrival_from']), 'text' => $text],
            'info' => $info,
        ]);
    }

    /** POST /admin/abonnements */
    public function create(Request $request): Response
    {
        $in = $this->input($request);
        try {
            $v = $this->subs->validate($in);
        } catch (ValidationException $e) {
            return $this->renderForm($in, $e->errors(), null, 422);
        }
        $plan = $this->subs->planNew($v, $request->string('rows_json'));
        $renewsId = (int) ($in['renews_id'] ?? 0) ?: null;
        $id = $this->subs->create($v, $plan, $this->session->userId(), $renewsId);
        $muted = ClientMute::subscription($this->db, $id);
        // Repris de l'ancien outil avant l'e-mail de bienvenue (Réglages →
        // Lancement) : c'est lui qui annoncera l'abonnement, pas deux e-mails.
        $later = !$muted && $v['kind'] === 'reprise' && Welcome::pending($this->db);
        if (!$muted && !$later) {
            $this->notifications->triggerSubscription(NotificationService::SUB_WELCOME, $id);
        }

        $passages = count($plan);
        $msg = 'Abonnement créé : ' . $passages . ' passage' . ($passages > 1 ? 's' : '') . ' au planning';
        $msg .= $v['kind'] === 'new' ? ', brouillon de facture à valider dans Finances' : '';
        $this->session->flash('sub_ok', $msg . match (true) {
            $muted => '. Le client n\'est pas prévenu (notifications coupées).',
            $later => '. Le client recevra l\'e-mail de bienvenue depuis Réglages → Lancement.',
            default => ', e-mail de bienvenue envoyé au client.',
        } . SeriesController::adapted(self::adapted($plan)));

        return Response::redirect('/admin/abonnement/' . $id);
    }

    /** @param list<array<string, mixed>> $plan */
    private static function adapted(array $plan): int
    {
        return count(array_filter($plan, static fn (array $r): bool => in_array($r['state'], ['adapted', 'none'], true)));
    }

    // --- Modifier tous les passages d'un coup ----------------------------------------

    /** GET /admin/abonnement/{id}/modifier */
    public function editForm(Request $request): Response
    {
        $id = $this->idOrFail($request);
        $s = $this->subs->summary($id);
        $first = self::firstToMove($s);
        if ($first === null || $s['sub']['status'] === 'cancelled') {
            $this->session->flash('sub_err', 'Aucun passage à venir à modifier. Utilisez « + Planifier des passages ».');

            return Response::redirect('/admin/abonnement/' . $id);
        }
        $sub = $s['sub'];

        return $this->renderEdit($s, [
            'rhythm' => (string) $sub['rhythm'],
            'first_date' => $first,
            'arrival_from' => substr((string) $sub['arrival_from'], 0, 5),
            'arrival_to' => substr((string) $sub['arrival_to'], 0, 5),
            'technician_id' => (int) $sub['technician_id'],
            'cars_per_passage' => (int) $sub['cars_per_passage'],
            'address_id' => (int) $sub['address_id'],
        ], []);
    }

    /** POST /admin/abonnement/{id}/apercu */
    public function previewEdit(Request $request): Response
    {
        $id = $this->idOrFail($request);
        $sub = $this->subs->find($id) ?? throw new NotFoundException('Abonnement introuvable.');
        try {
            $v = $this->subs->validateReplan($sub, $this->input($request));
        } catch (ValidationException $e) {
            return Response::json(['errors' => $e->errors()], 422);
        }
        $r = $this->subs->planReplan($sub, $v, $request->string('rows_json'));
        $planned = array_sum(array_column($r['rows'], 'cars'));
        $removed = $r['total'] - $planned;
        $balance = $this->subs->balance($id);
        $info = [];
        if ($r['keep'] !== []) {
            $info[] = (count($r['keep']) > 1 ? 'Ne bougent pas : ' : 'Ne bouge pas : ')
                . implode(', ', array_map(static fn (array $p): string => mb_strtolower((string) $p['short_date']), $r['keep'])) . '.';
        }
        $limit = (string) ($sub['limit_date'] ?? '');
        $late = $limit !== '' ? count(array_filter($r['rows'], static fn (array $p): bool => $p['date'] > $limit)) : 0;
        if ($late > 0) {
            $info[] = ($late > 1 ? $late . ' dates dépassent' : 'Une date dépasse') . ' la date limite de l\'abonnement (' . (new \DateTimeImmutable($limit))->format('d/m/Y') . ').';
        }

        return $this->previewJson(
            $v,
            $r['rows'],
            $r['was'],
            SubscriptionService::countLabel($r['rows']) . ($r['rows'] !== [] ? ' à partir du ' . DateFmt::long($r['rows'][0]['date'], false) : '') . '. '
                . ($removed > 0
                    ? $removed . ' nettoyage' . ($removed > 1 ? 's redeviennent' : ' redevient') . ' à planifier.'
                    : 'Le solde ne change pas : ' . $balance . ' nettoyage' . ($balance > 1 ? 's' : '') . '.'),
            implode(' ', $info),
        );
    }

    /** POST /admin/abonnement/{id}/modifier */
    public function update(Request $request): Response
    {
        $id = $this->idOrFail($request);
        $sub = $this->subs->find($id) ?? throw new NotFoundException('Abonnement introuvable.');
        $in = $this->input($request);
        $utilities = new Utilities($this->db);
        try {
            $v = $this->subs->validateReplan($sub, $in);
            if ($utilities->subscriptionWaiting($sub)) {
                if ($request->string('utilities') !== 'yes') {
                    throw new ValidationException(['utilities' => Utilities::refusal()], Utilities::refusal());
                }
                $utilities->confirmAll('subscriptions', $id);
            }
        } catch (ValidationException $e) {
            return $this->renderEdit($this->subs->summary($id), $in, $e->errors(), 422);
        }
        $r = $this->subs->replan($id, $v, $this->subs->planReplan($sub, $v, $request->string('rows_json'))['rows'], $this->session->userId());
        foreach ($r['touched'] as $bookingId) {
            $this->notifications->reconcileReminders($bookingId);
        }
        $msg = $r['count'] . ' passage' . ($r['count'] > 1 ? 's' : '') . ' modifié' . ($r['count'] > 1 ? 's' : '') . '.'
            . ($r['cancelled'] > 0 ? ' ' . $r['cancelled'] . ' retiré' . ($r['cancelled'] > 1 ? 's' : '') . ' du planning.' : '')
            . SeriesController::adapted($r['adapted']);
        if (ClientMute::subscription($this->db, $id)) {
            $msg .= ' Le client n\'est pas prévenu (notifications coupées).';
        } elseif ($request->bool('send_email')) {
            $msg .= $this->notifications->triggerSubscription(NotificationService::SUB_UPDATED, $id) > 0
                ? ' Le client reçoit un seul e-mail.'
                : ' Aucun e-mail n\'est parti (pas d\'adresse, ou message désactivé) : prévenez le client par téléphone.';
        } else {
            $msg .= ' Le client n\'a rien reçu.';
        }
        $this->session->flash('sub_ok', $msg);

        return Response::redirect('/admin/abonnement/' . $id . '#passages');
    }

    /** Premier passage à venir qui peut bouger (à partir de demain), ou null. */
    public static function firstToMove(array $summary): ?string
    {
        $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
        $undated = null;
        foreach ($summary['passages'] as $p) {
            if (!in_array($p['status'], ['unscheduled', 'scheduled'], true) || !$p['upcoming']) {
                continue;
            }
            if ($p['start'] === null) {
                $undated = (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
                continue;
            }
            $day = Clock::format($p['start'], 'Y-m-d');
            if ($day > $today) {
                return $day;
            }
        }

        return $undated;
    }

    /** @param array<string, mixed> $s summary() @param array<string, mixed> $old @param array<string, string> $errors */
    private function renderEdit(array $s, array $old, array $errors, int $status = 200): Response
    {
        $sub = $s['sub'];

        return $this->view->render('admin/subscription/edit', [
            'csrf' => $this->csrf->field(),
            's' => $s,
            'old' => $old,
            'errors' => $errors,
            'now' => SubscriptionService::rhythmLabel((string) $sub['rhythm'], SubscriptionService::anchorOf($sub, $s['next']['start'] ?? null))
                . ' à ' . SeriesService::hour((string) $sub['arrival_from']),
            'addresses' => $this->addresses((int) $sub['customer_id']),
            'asks_utilities' => (new Utilities($this->db))->subscriptionWaiting($sub),
            'muted' => ClientMute::subscription($this->db, (int) $sub['id']),
            'technicians' => $this->technicians(),
            'user_name' => $this->session->get('user_name'),
        ], $status);
    }

    /** POST /admin/abonnement/{id}/notifications : couper ou réactiver les messages au client. */
    public function notifications(Request $request): Response
    {
        $id = $this->idOrFail($request);
        $notify = $request->string('notify') === '1';
        $this->notifications->clientMuteChanged(ClientMute::setAll($this->db, 'subscriptions', $id, $notify), $notify, null, $id);
        $this->session->flash('sub_ok', $notify ? 'Notifications au client réactivées.' : 'Notifications au client coupées pour tout l\'abonnement.');

        return Response::redirect('/admin/abonnement/' . $id . '#messages');
    }

    public function show(Request $request): Response
    {
        if (!SubscriptionService::enabled($this->db)) {
            return $this->missing();
        }
        $id = (int) $request->attribute('id');
        $s = $this->subs->summary($id);
        $messages = $this->db->select(
            "SELECT l.event_key, l.channel, l.status, l.sent_at, l.scheduled_at, l.created_at
               FROM notifications_log l
              WHERE l.subscription_id = :s
                 OR l.booking_id IN (SELECT id FROM bookings WHERE subscription_id = :s2)
              ORDER BY COALESCE(l.sent_at, l.scheduled_at, l.created_at) DESC
              LIMIT 12",
            ['s' => $id, 's2' => $id],
        );

        return $this->view->render('admin/subscription', [
            'csrf' => $this->csrf->field(),
            's' => $s,
            'asks_utilities' => ($sub = $this->subs->find($id)) !== null && (new Utilities($this->db))->subscriptionWaiting($sub),
            'messages' => $messages,
            'can_mute' => ClientMute::enabled($this->db),
            'muted' => ClientMute::subscription($this->db, $id),
            'can_change' => self::firstToMove($s) !== null,
            'technicians' => $this->technicians(),
            'can_edit' => $this->canEdit(),
            'flash' => $this->session->pullFlash('sub_ok'),
            'error' => $this->session->pullFlash('sub_err'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** POST /admin/abonnement/{id}/solde */
    public function adjust(Request $request): Response
    {
        $id = $this->idOrFail($request);
        $sign = $request->string('sens') === 'moins' ? -1 : 1;
        $err = $this->subs->adjust($id, $sign * abs($request->int('nombre')), $request->string('raison'), $this->session->userId());
        $err !== null
            ? $this->session->flash('sub_err', $err)
            : $this->session->flash('sub_ok', 'Solde corrigé.');

        return Response::redirect('/admin/abonnement/' . $id);
    }

    /** POST /admin/abonnement/{id}/passages : planifie de nouveaux passages. */
    public function addPassages(Request $request): Response
    {
        $id = $this->idOrFail($request);
        $sub = $this->subs->find($id) ?? throw new NotFoundException('Abonnement introuvable.');
        $utilities = new Utilities($this->db);
        if ($utilities->subscriptionWaiting($sub)) {
            if ($request->string('utilities') !== 'yes') {
                $this->session->flash('sub_err', Utilities::refusal());

                return Response::redirect('/admin/abonnement/' . $id);
            }
            $utilities->confirmAll('subscriptions', $id);
        }
        $count = max(1, min(60, $request->int('nombre')));
        $cars = max(1, min(50, $request->int('voitures', (int) $sub['cars_per_passage'])));
        $first = $request->string('premiere');
        if (VisitPlanner::isoDate($first) === null) {
            $this->session->flash('sub_err', 'Choisissez la date du premier passage.');

            return Response::redirect('/admin/abonnement/' . $id);
        }
        $rhythm = SubscriptionService::isRhythm($request->string('rythme')) ? $request->string('rythme') : (string) $sub['rhythm'];
        $techId = $request->int('technicien') ?: ($sub['technician_id'] !== null ? (int) $sub['technician_id'] : null);
        [, $unit] = $this->subs->unit((int) $sub['service_id'], $sub['variant_id'] !== null ? (int) $sub['variant_id'] : null);
        // Juste assez de passages pour le solde : le dernier prend ce qui reste.
        $toPlan = (int) $this->subs->summary($id)['to_plan'];
        $share = SubscriptionService::share($toPlan, $cars);
        $share = count($share) === $count ? $share : [];
        $plan = $this->subs->plan(
            VisitPlanner::rowsFrom('', SubscriptionService::dates($rhythm, $first, $count, $sub['limit_date'] !== null ? (string) $sub['limit_date'] : null), $count, $share),
            substr((string) $sub['arrival_from'], 0, 5),
            $unit,
            $techId,
            $cars,
            [],
            SeriesService::keepsDay(SubscriptionService::ruleOf($rhythm, $first)),
        );
        $this->subs->addPassages($id, $plan, $cars);
        $notes = array_values(array_filter(array_map(
            static fn (array $p): string => $p['note'] !== '' ? DateFmt::long($p['date'], false) . ' : ' . $p['note']
                : ($p['state'] === 'off' ? DateFmt::long($p['date'], false) . ' : hors des horaires habituels' : ''),
            $plan,
        )));
        $msg = count($plan) . ' passage' . (count($plan) > 1 ? 's' : '') . ' ajouté' . (count($plan) > 1 ? 's' : '') . ' au planning.';
        if ($notes !== []) {
            $msg .= ' À vérifier : ' . implode(' ; ', $notes) . '.';
        }
        $this->session->flash('sub_ok', $msg);

        return Response::redirect('/admin/abonnement/' . $id);
    }

    /** POST /admin/abonnement/{id}/passage/{booking}/voitures */
    public function passageCars(Request $request): Response
    {
        $id = $this->idOrFail($request);
        $err = $this->subs->setPassageCars((int) $request->attribute('booking'), $request->int('voitures'));
        $err !== null
            ? $this->session->flash('sub_err', $err)
            : $this->session->flash('sub_ok', 'Nombre de voitures mis à jour.');

        return Response::redirect('/admin/abonnement/' . $id . '#passages');
    }

    /** POST /admin/abonnement/{id}/arreter */
    public function stop(Request $request): Response
    {
        $id = $this->idOrFail($request);
        $cancelled = $this->subs->stop($id, $this->session->userId());
        $n = count($cancelled);
        $this->session->flash('sub_ok', 'Abonnement arrêté' . ($n > 0 ? ' : ' . $n . ' passage' . ($n > 1 ? 's' : '') . ' à venir annulé' . ($n > 1 ? 's' : '') : '') . '.');

        return Response::redirect('/admin/abonnement/' . $id);
    }

    // --- Outils ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $keys = ['kind', 'customer_id', 'address_id', 'service', 'total_cleanings', 'price', 'used_before',
            'start_date', 'limit_date', 'rhythm', 'cars_per_passage', 'arrival_from', 'arrival_to',
            'technician_id', 'first_date', 'passages', 'note', 'renews_id', 'utilities', 'notify', 'rows_json'];
        $in = [];
        foreach ($keys as $k) {
            $in[$k] = $request->string($k);
        }
        [$sid, $vid] = array_pad(explode('-', (string) $in['service'], 2), 2, '');
        $in['service_id'] = (int) $sid;
        $in['variant_id'] = (int) $vid;
        if ($in['first_date'] === '') {
            $in['first_date'] = $in['start_date'];
        }
        // Fréquence choisie à l'écran (boutons, « Autre ») → code du rythme.
        if ($request->string('freq') !== '') {
            $rule = SeriesController::ruleInput($request);
            $in['rhythm'] = SubscriptionService::rhythmCode((int) $rule['every_n'], (string) $rule['every_unit'], (string) $rule['month_mode']);
        }

        return $in;
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, string> $errors
     * @param array<string, mixed>|null $renews
     */
    private function renderForm(array $old, array $errors, ?array $renews, int $status = 200): Response
    {
        if ($renews === null && (int) ($old['renews_id'] ?? 0) > 0) {
            $renews = $this->subs->find((int) $old['renews_id']);
        }
        $customer = null;
        if ((int) ($old['customer_id'] ?? 0) > 0) {
            $c = $this->db->selectOne('SELECT * FROM customers WHERE id = :id AND anonymized_at IS NULL', ['id' => (int) $old['customer_id']]);
            if ($c !== null) {
                $customer = [
                    'id' => (int) $c['id'],
                    'name' => SubscriptionService::customerName($c),
                    'email' => (string) $c['email'],
                    'addresses' => $this->addresses((int) $c['id']),
                ];
            }
        }

        return $this->view->render('admin/subscription/new', [
            'csrf' => $this->csrf->field(),
            'old' => $old,
            'errors' => $errors,
            'welcome_later' => Welcome::pending($this->db),
            'renews' => $renews,
            'customer' => $customer,
            'services' => $this->services(),
            'utility_ids' => (new Utilities($this->db))->serviceIds(),
            'technicians' => $this->technicians(),
            'can_mute' => ClientMute::enabled($this->db),
            'user_name' => $this->session->get('user_name'),
        ], $status);
    }

    /**
     * Prestations proposées à domicile, avec leurs variantes.
     *
     * @return list<array{category:string, options:list<array{value:string,label:string,price:int}>}>
     */
    private function services(): array
    {
        $rows = $this->db->select(
            "SELECT s.id, s.name, s.base_price_cents, c.name AS category, m.price_cents AS mode_price
               FROM services s
               JOIN service_categories c ON c.id = s.category_id
               JOIN service_delivery_modes m ON m.service_id = s.id AND m.mode = 'onsite'
              WHERE s.is_active = 1
              ORDER BY c.sort_order, c.name, s.sort_order, s.name",
        );
        $groups = [];
        foreach ($rows as $s) {
            $base = $s['mode_price'] !== null ? (int) $s['mode_price'] : (int) $s['base_price_cents'];
            $variants = $this->db->select(
                'SELECT id, label, price_delta_cents, price_override_cents FROM service_variants WHERE service_id = :s AND is_active = 1 ORDER BY sort_order, id',
                ['s' => (int) $s['id']],
            );
            $cat = (string) $s['category'];
            if ($variants === []) {
                $groups[$cat][] = ['value' => (string) $s['id'], 'label' => (string) $s['name'], 'price' => $base];
                continue;
            }
            foreach ($variants as $v) {
                $price = $v['price_override_cents'] !== null ? (int) $v['price_override_cents'] : $base + (int) $v['price_delta_cents'];
                $groups[$cat][] = ['value' => $s['id'] . '-' . $v['id'], 'label' => $s['name'] . ' — ' . $v['label'], 'price' => $price];
            }
        }
        $out = [];
        foreach ($groups as $cat => $options) {
            $out[] = ['category' => $cat, 'options' => $options];
        }

        return $out;
    }

    /** @return list<array{id:int, label:string}> */
    private function addresses(int $customerId): array
    {
        return array_map(static fn (array $a): array => [
            'id' => (int) $a['id'],
            'label' => SubscriptionService::addressLine($a),
        ], $this->db->select('SELECT * FROM addresses WHERE customer_id = :c ORDER BY id DESC', ['c' => $customerId]));
    }

    /** @return list<array{id:int, name:string}> */
    private function technicians(): array
    {
        return array_map(static fn (array $t): array => [
            'id' => (int) $t['id'],
            'name' => trim($t['first_name'] . ' ' . mb_substr((string) ($t['last_name'] ?? ''), 0, 1) . ((string) ($t['last_name'] ?? '') !== '' ? '.' : '')),
        ], $this->db->select('SELECT id, first_name, last_name FROM technicians WHERE is_active = 1 ORDER BY first_name'));
    }

    private function idOrFail(Request $request): int
    {
        $id = (int) $request->attribute('id');
        if ($this->subs->find($id) === null) {
            throw new NotFoundException('Abonnement introuvable.');
        }

        return $id;
    }

    private function canEdit(): bool
    {
        return in_array((string) $this->session->get('user_role', ''), ['admin', 'dispatcher'], true);
    }

    private function missing(): Response
    {
        return $this->view->render('admin/subscriptions', [
            'missing' => true,
            'rows' => [], 'filter' => 'active', 'q' => '', 'counts' => [], 'threshold' => 4, 'can_edit' => false,
            'flash' => null, 'user_name' => $this->session->get('user_name'),
        ]);
    }
}
