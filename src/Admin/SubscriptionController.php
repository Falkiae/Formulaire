<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Booking\Utilities;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Launch\Welcome;
use Keepnew\Notification\NotificationService;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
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

        return $this->renderForm($old, [], null, $renews);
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

    /** POST /admin/abonnements/apercu : vérifie les dates et les techniciens. */
    public function preview(Request $request): Response
    {
        $in = $this->input($request);
        try {
            $v = $this->subs->validate($in);
        } catch (ValidationException $e) {
            return $this->renderForm($in, $e->errors(), null, null, 422);
        }

        return $this->renderForm($in, [], $this->planFor($v, $request), null);
    }

    /** POST /admin/abonnements */
    public function create(Request $request): Response
    {
        $in = $this->input($request);
        try {
            $v = $this->subs->validate($in);
        } catch (ValidationException $e) {
            return $this->renderForm($in, $e->errors(), null, null, 422);
        }
        $plan = $this->postedPlan($request, $v) ?? $this->planFor($v, $request);
        $renewsId = (int) ($in['renews_id'] ?? 0) ?: null;
        $id = $this->subs->create($v, $plan, $this->session->userId(), $renewsId);
        // Repris de l'ancien outil avant l'e-mail de bienvenue (Réglages →
        // Lancement) : c'est lui qui annoncera l'abonnement, pas deux e-mails.
        $later = $v['kind'] === 'reprise' && Welcome::pending($this->db);
        if (!$later) {
            $this->notifications->triggerSubscription(NotificationService::SUB_WELCOME, $id);
        }

        $passages = count($plan);
        $msg = 'Abonnement créé : ' . $passages . ' passage' . ($passages > 1 ? 's' : '') . ' au planning';
        $msg .= $v['kind'] === 'new' ? ', brouillon de facture à valider dans Finances' : '';
        $this->session->flash('sub_ok', $msg . ($later ? '. Le client recevra l\'e-mail de bienvenue depuis Réglages → Lancement.' : ', e-mail de bienvenue envoyé au client.'));

        return Response::redirect('/admin/abonnement/' . $id);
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
        if (\DateTimeImmutable::createFromFormat('!Y-m-d', $first) === false) {
            $this->session->flash('sub_err', 'Choisissez la date du premier passage.');

            return Response::redirect('/admin/abonnement/' . $id);
        }
        $rhythm = array_key_exists($request->string('rythme'), SubscriptionService::RHYTHMS) ? $request->string('rythme') : (string) $sub['rhythm'];
        $techId = $request->int('technicien') ?: ($sub['technician_id'] !== null ? (int) $sub['technician_id'] : null);
        [, $unit] = $this->subs->unit((int) $sub['service_id'], $sub['variant_id'] !== null ? (int) $sub['variant_id'] : null);
        $plan = $this->subs->plan(
            SubscriptionService::dates($rhythm, $first, $count, $sub['limit_date'] !== null ? (string) $sub['limit_date'] : null),
            substr((string) $sub['arrival_from'], 0, 5),
            $unit * $cars,
            $techId,
        );
        $this->subs->addPassages($id, $plan, $cars);
        $notes = array_values(array_filter(array_map(
            static fn (array $p): string => $p['note'] !== '' ? $p['date'] . ' : ' . $p['note'] : '',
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
            'technician_id', 'first_date', 'passages', 'note', 'renews_id', 'utilities'];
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

        return $in;
    }

    /**
     * Prépare les passages. Si l'équipe a déplacé des dates dans l'aperçu, on
     * repart de ses dates.
     *
     * @param array<string, mixed> $v
     * @return list<array<string, mixed>>
     */
    private function planFor(array $v, Request $request): array
    {
        $posted = $request->array('plan_date');
        $dates = $posted !== [] && $request->string('reverifier') === '1'
            ? array_values(array_filter(array_map('strval', $posted), static fn (string $d): bool => \DateTimeImmutable::createFromFormat('!Y-m-d', $d) !== false))
            : SubscriptionService::dates($v['rhythm'], $v['first_date'], (int) $v['passages'], $v['limit_date']);
        sort($dates);

        return $this->subs->plan($dates, $v['arrival_from'], $v['unit_duration'] * $v['cars_per_passage'], $v['technician_id']);
    }

    /**
     * Lignes validées dans l'aperçu (date + technicien), telles quelles.
     *
     * @param array<string, mixed> $v
     * @return list<array<string, mixed>>|null
     */
    private function postedPlan(Request $request, array $v): ?array
    {
        $dates = $request->array('plan_date');
        $techs = $request->array('plan_tech');
        if (!is_array($dates) || $dates === [] || $request->string('confirme') !== '1') {
            return null;
        }
        $out = [];
        foreach (array_values($dates) as $i => $d) {
            if (\DateTimeImmutable::createFromFormat('!Y-m-d', (string) $d) === false) {
                continue;
            }
            $tech = is_array($techs) ? (int) (array_values($techs)[$i] ?? 0) : 0;
            $out[] = [
                'date' => (string) $d,
                'start_utc' => Clock::fromDisplay($d . ' ' . $v['arrival_from'])->format('Y-m-d H:i:s'),
                'tech_id' => $tech > 0 ? $tech : null,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['start_utc'], $b['start_utc']));

        return $out !== [] ? $out : null;
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, string> $errors
     * @param list<array<string, mixed>>|null $plan
     * @param array<string, mixed>|null $renews
     */
    private function renderForm(array $old, array $errors, ?array $plan, ?array $renews, int $status = 200): Response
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
                    'addresses' => array_map(static fn (array $a): array => [
                        'id' => (int) $a['id'],
                        'label' => SubscriptionService::addressLine($a),
                    ], $this->db->select('SELECT * FROM addresses WHERE customer_id = :c ORDER BY id DESC', ['c' => (int) $c['id']])),
                ];
            }
        }

        return $this->view->render('admin/subscription/new', [
            'csrf' => $this->csrf->field(),
            'old' => $old,
            'errors' => $errors,
            'welcome_later' => Welcome::pending($this->db),
            'plan' => $plan,
            'renews' => $renews,
            'customer' => $customer,
            'services' => $this->services(),
            'utility_ids' => (new Utilities($this->db))->serviceIds(),
            'technicians' => $this->technicians(),
            'rhythms' => SubscriptionService::RHYTHMS,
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
