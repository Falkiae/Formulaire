<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Notification\NotificationService;
use Keepnew\Request\QuoteService;
use Keepnew\Rug\RugFollowUp;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugSettings;
use Keepnew\Rug\RugSheet;
use Keepnew\Rug\RugTourService;
use Keepnew\Rug\RugWords;
use Keepnew\Support\Clock;
use Keepnew\Technician\Leave;

/**
 * Tapis : suivi (à faire, puis une étape à la fois), fiche client dans un
 * panneau, tournées et atelier, passage du partenaire, réglages. Les fenêtres
 * qui posent une question sont dans RugDialogController.
 */
final class RugController
{
    /** Écrans tapis où l'on peut revenir après une action. */
    private const BACK = '~^/admin/tapis(?:/(?:tournees|partenaire|tournee/\d+|commande/\d+))?(?:\?[\w=&%.+\-]*)?(?:#[\w-]*)?$~';

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly RugService $rugs,
        private readonly RugTourService $tours,
        private readonly RugSettings $settings,
        private readonly NotificationService $notifications,
        private readonly \Keepnew\Invoice\InvoiceDispatcher $dispatcher,
        private readonly RugFollowUp $follow,
        private readonly RugSheet $sheet,
    ) {
    }

    /** Page tapis d'où vient la demande, ou celle par défaut. */
    public static function back(string $from, string $default): string
    {
        return preg_match(self::BACK, $from) === 1 ? $from : $default;
    }

    // --- Suivi --------------------------------------------------------------------

    /** GET /admin/tapis */
    public function index(Request $request): Response
    {
        if (!RugService::enabled($this->db)) {
            return $this->missing('Tapis');
        }
        $this->tours->ensureTours();
        $this->tours->closeDue();
        $q = trim($request->string('q'));
        $step = $request->string('etape');
        $step = isset(RugFollowUp::STEPS[$step]) || $step === 'rendus' ? $step : '';
        $tasks = $this->follow->tasks();

        return $this->render('admin/rugs/index', [
            'q' => $q,
            'step' => $q !== '' ? 'recherche' : $step,
            'tasks' => $tasks,
            'counts' => $this->follow->counts(),
            'rows' => match (true) {
                $q !== '' => $this->follow->search($q),
                $step === 'rendus' => $this->follow->returned(),
                $step !== '' => $this->follow->rows($step),
                default => [],
            },
            'passage' => $step === 'partenaire' && $q === '' ? $this->follow->passage() : null,
            'today' => $this->follow->today(),
        ], $request);
    }

    /** GET /admin/tapis/nouvelle */
    public function createForm(Request $request): Response
    {
        if (!RugService::enabled($this->db)) {
            return $this->missing('Nouvelle demande tapis');
        }
        $this->tours->ensureTours();
        $this->tours->closeDue();

        return $this->render('admin/rugs/new', [
            'tours' => array_values(array_filter($this->tours->upcoming(null, 35), static fn (array $t): bool => $t['status'] === 'open')),
            'dropoffs' => $this->tours->atelierSlots('dropoff', null, 8, false),
            'pricing' => $this->settings->pricing(),
            'errors' => $this->session->pullFlash('rug_errors') ?? [],
            'old' => $this->session->pullFlash('rug_old') ?? [],
            'customer' => $request->int('client') > 0
                ? $this->db->selectOne('SELECT id, first_name, last_name, company_name, email, phone FROM customers WHERE id = :id AND anonymized_at IS NULL', ['id' => $request->int('client')])
                : null,
        ]);
    }

    /** POST /admin/tapis */
    public function create(Request $request): Response
    {
        $rugs = [];
        $lengths = (array) $request->array('length', []);
        $widths = (array) $request->array('width', []);
        $notes = (array) $request->array('note', []);
        foreach ($lengths as $i => $l) {
            $rugs[] = ['length' => (int) $l, 'width' => (int) ($widths[$i] ?? 0), 'note' => (string) ($notes[$i] ?? '')];
        }
        $mode = $request->string('mode') === 'atelier' ? 'atelier' : 'home';
        $slot = [];
        if ($mode === 'atelier' && $request->string('dropoff') !== '') {
            [$d, $f, $t] = array_pad(explode('|', $request->string('dropoff')), 3, '');
            $slot = ['date' => $d, 'from' => $f, 'to' => $t];
        }
        $in = [
            'mode' => $mode,
            'rugs' => $rugs,
            'customer_id' => $request->int('customer_id'),
            'customer' => [
                'first_name' => $request->string('first_name'),
                'last_name' => $request->string('last_name'),
                'company_name' => $request->string('company_name'),
                'email' => $request->string('email'),
                'phone' => $request->string('phone'),
            ],
            'address' => [
                'street' => $request->string('street'),
                'number' => $request->string('number'),
                'postal_code' => $request->string('postal_code'),
                'city' => $request->string('city'),
            ],
            'tour_id' => $mode === 'home' ? $request->int('tour_id') : 0,
            'slot' => $slot,
            'notes' => $request->string('notes'),
            'source' => 'phone',
        ];
        try {
            $id = $this->rugs->create($in, $this->session->userId(), $request->bool('force'));
        } catch (ValidationException $e) {
            $this->session->flash('rug_errors', $e->errors());
            $this->session->flash('rug_old', $request->all());

            return Response::redirect('/admin/tapis/nouvelle');
        }
        $this->session->flash('rug_ok', 'Demande tapis enregistrée. Le client a reçu le récapitulatif par e-mail.');

        return Response::redirect('/admin/tapis/commande/' . $id);
    }

    /** GET /admin/tapis/commande/{id} */
    public function show(Request $request): Response
    {
        if (!RugService::enabled($this->db)) {
            return $this->missing('Tapis');
        }
        $sheet = $this->sheetOf((int) $this->order($request)['id']);
        if ($request->bool('partial')) {
            return $this->view->render('admin/rugs/_sheet', ['sheet' => $sheet, 'csrf' => $this->csrf->field(), 'can_edit' => $this->canEdit(), 'is_admin' => $this->isAdmin()]);
        }

        return $this->render('admin/rugs/order', ['sheet' => $sheet]);
    }

    /**
     * Tout ce que montre la fiche d'un client (panneau ou page entière).
     *
     * @return array<string, mixed>|null
     */
    private function sheetOf(int $id): ?array
    {
        $o = $this->follow->order($id);
        $full = $o !== null ? $this->rugs->find($id) : null;
        if ($o === null || $full === null) {
            return null;
        }
        $o += $full;
        $rugs = $this->rugs->rugs($id, true);
        $photos = [];
        foreach ($rugs as $r) {
            $photos[(int) $r['id']] = $this->rugs->photos((int) $r['id']);
        }
        $events = $this->rugs->events($id);
        $detail = $this->rugs->priceDetail($id);
        $bookingId = (int) ($o['booking_id'] ?? 0);

        return [
            'o' => $o,
            'rugs' => $rugs,
            'photos' => $photos,
            'summary' => RugSheet::summary($o['status'] === 'cancelled' ? ['rugs' => $rugs] + $o : $o),
            'steps' => $this->sheet->steps($o, $events),
            'step' => RugFollowUp::stepOf($o),
            'next' => $this->sheet->next($o),
            'detail' => $detail,
            'price_lines' => RugSheet::priceLines($detail, $o),
            'history' => RugSheet::history($events, $this->notifications->entityLog('rug', $id)),
            'booking' => $bookingId > 0 ? $this->db->selectOne('SELECT b.id, b.reference, (SELECT j.id FROM jobs j WHERE j.booking_id = b.id ORDER BY j.id LIMIT 1) AS job_id FROM bookings b WHERE b.id = :id', ['id' => $bookingId]) : null,
            'invoice' => $bookingId > 0 ? $this->db->selectOne('SELECT id, number, status FROM invoices WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bookingId]) : null,
        ];
    }

    /** POST /admin/tapis/commande/{id}/collecter : réception à l'atelier (ou correction). */
    public function collect(Request $request): Response
    {
        $o = $this->order($request);
        $rugs = [];
        foreach ((array) $request->array('rug', []) as $rid => $in) {
            $rugs[(int) $rid] = (array) $in;
        }
        $photos = [];
        foreach (array_keys($rugs) as $rid) {
            $tmp = self::upload($request, 'photo_' . $rid);
            if ($tmp !== null) {
                $photos[$rid] = [$tmp];
            }
        }

        return $this->act($o, $request, function () use ($o, $rugs, $photos): string {
            $r = $this->rugs->collect((int) $o['id'], $rugs, [], $photos, $this->session->userId());
            $n = count($r['numbers']);

            return $n > 0
                ? RugService::customerName($o) . ' : ' . $n . ' tapis reçu' . ($n > 1 ? 's' : '') . '. Écrivez ' . ($n > 1 ? 'les numéros' : 'le numéro') . ' sur l\'étiquette : ' . RugWords::numbers($r['numbers']) . '.'
                : 'Tapis enregistrés.';
        });
    }

    /** POST /admin/tapis/commande/{id}/planifier : quand on se voit (tournée ou créneau à l'atelier). */
    public function schedule(Request $request): Response
    {
        $o = $this->order($request);
        $kind = $request->string('kind') === 'return' ? 'return' : 'pickup';
        // « 12! » : cette tournée-là, même complète ou déjà fermée.
        $tour = $request->string('tour_id');
        $force = $request->bool('force') || str_ends_with($tour, '!');

        return $this->act($o, $request, function () use ($o, $kind, $force, $tour, $request): string {
            $uid = $this->session->userId();
            if ($o['mode'] === 'home') {
                $tourId = (int) $tour;
                if ($tourId <= 0) {
                    throw new ValidationException(['tour' => 'Choisissez une date.'], 'Choisissez une date.');
                }
                $kind === 'return'
                    ? $this->rugs->scheduleReturn((int) $o['id'], $tourId, $uid, $force)
                    : $this->rugs->schedulePickup((int) $o['id'], $tourId, $uid, $force);

                $t = $this->tours->find($tourId) ?? [];

                return RugService::customerName($o) . ' : passage prévu ' . RugWords::date((string) ($t['tour_date'] ?? ''), null, true) . '.';
            }
            [$d, $f, $t] = array_pad(explode('|', $request->string('slot')), 3, '');
            if ($kind === 'return') {
                $this->rugs->chooseReturn((int) $o['id'], null, ['date' => $d, 'from' => $f, 'to' => $t], $uid, true);
            } else {
                $from = RugSettings::hhmm($f);
                $to = RugSettings::hhmm($t);
                if ($from === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1) {
                    throw new ValidationException(['slot' => 'Créneau invalide.'], 'Choisissez un créneau.');
                }
                $this->db->run('UPDATE rug_orders SET dropoff_on = :d, dropoff_from = :f, dropoff_to = :t WHERE id = :id', ['d' => $d, 'f' => $from . ':00', 't' => ($to ?? $from) . ':00', 'id' => (int) $o['id']]);
                $this->rugs->addEvent((int) $o['id'], null, 'pickup_planned', 'Dépôt à l\'atelier : ' . RugTourService::whenLabel($d, $from, $to ?? $from), $uid);
            }

            return RugService::customerName($o) . ' : attendu à l\'atelier ' . RugWords::date($d, null, true) . ', ' . RugWords::between($f, $t) . '.';
        });
    }

    /** POST /admin/tapis/commande/{id}/rendu */
    public function complete(Request $request): Response
    {
        $o = $this->order($request);

        return $this->act($o, $request, function () use ($o, $request): string {
            $holder = $request->int('cash_holder');
            $bookingId = $this->rugs->completeReturn((int) $o['id'], $request->string('method'), $this->session->userId(), null, [], null, $holder > 0 ? $holder : null);
            $doc = $bookingId !== null ? $this->dispatcher->settle($bookingId) : ['kind' => 'none'];

            return trim('Tapis rendus. ' . ($doc['kind'] === 'draft'
                ? 'Le brouillon de facture est prêt dans Finances → Factures : relisez-le, puis émettez-le.'
                : \Keepnew\Invoice\InvoiceDispatcher::officeSentence($doc)));
        });
    }

    /** POST /admin/tapis/commande/{id}/absence */
    public function absence(Request $request): Response
    {
        $o = $this->order($request);

        return $this->act($o, $request, function () use ($o, $request): string {
            $bill = $request->string('decision') === 'bill';
            $this->rugs->decideAbsence((int) $o['id'], $bill, $this->session->userId());

            return $bill ? 'Déplacement ajouté au montant à encaisser. Il reste à rappeler le client.' : 'Pas de frais. Il reste à rappeler le client.';
        });
    }

    /** POST /admin/tapis/commande/{id}/annuler */
    public function cancel(Request $request): Response
    {
        $o = $this->order($request);

        return $this->act($o, $request, function () use ($o, $request): string {
            $this->rugs->cancel((int) $o['id'], $request->string('reason'), $this->session->userId());

            return 'Demande annulée.';
        });
    }

    /** POST /admin/tapis/commande/{id}/note */
    public function note(Request $request): Response
    {
        $o = $this->order($request);

        return $this->act($o, $request, function () use ($o, $request): string {
            $this->rugs->setNote((int) $o['id'], $request->string('notes'));

            return 'Note enregistrée.';
        });
    }

    /** POST /admin/tapis/commande/{id}/deposer : tous ses tapis sortent de la camionnette. */
    public function deposit(Request $request): Response
    {
        $o = $this->order($request);

        return $this->act($o, $request, function () use ($o): string {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->rugsIn((int) $o['id'], ['taken']));
            if ($ids !== []) {
                $this->rugs->deposit($ids, $this->session->userId(), null, true);
            }

            return RugService::customerName($o) . ' : ' . count($ids) . ' tapis à l\'atelier.';
        });
    }

    /** POST /admin/tapis/commande/{id}/controler : tous ses tapis revenus sont OK. */
    public function check(Request $request): Response
    {
        $o = $this->order($request);

        return $this->act($o, $request, function () use ($o): string {
            $in = [];
            foreach ($this->rugsIn((int) $o['id'], ['control']) as $r) {
                if (trim((string) $r['anomaly']) === '') {
                    $in[(int) $r['id']] = ['result' => 'ok'];
                }
            }

            return self::backSentence($this->rugs->partnerBack($in, $this->session->userId()));
        });
    }

    /** POST /admin/tapis/commande/{id}/probleme : problème sur un de ses tapis. */
    public function problem(Request $request): Response
    {
        $o = $this->order($request);

        return $this->act($o, $request, function () use ($o, $request): string {
            $rug = $this->rugs->rug($request->int('rug_id'));
            if ($rug === null || (int) $rug['order_id'] !== (int) $o['id']) {
                throw new ValidationException(['rug_id' => 'Choisissez le tapis.'], 'Choisissez le tapis.');
            }
            $text = trim($request->string('anomaly'));
            if ($text === '') {
                throw new ValidationException(['anomaly' => 'Problème à décrire.'], 'Décrivez le problème en quelques mots.');
            }
            $this->rugs->setAnomaly((int) $rug['id'], $text, $this->session->userId());
            $tmp = self::upload($request, 'photo');
            if ($tmp !== null) {
                $this->rugs->attachPhoto((int) $rug['id'], $tmp, $rug['status'] === 'control' ? 'control' : 'other');
            }

            return 'Problème noté : il est dans « À faire ».';
        });
    }

    /** POST /admin/tapis/commande/{id}/retirer-arret */
    public function removeStop(Request $request): Response
    {
        $o = $this->order($request);

        return $this->act($o, $request, function () use ($o, $request): string {
            $this->rugs->removeStop($request->int('stop_id'), $this->session->userId());

            return 'Client retiré de la tournée : il est dans « À faire », à rappeler.';
        });
    }

    /** POST /admin/tapis/tapis/{rug}/{action} : modifier, controle, anomalie, regler, renvoyer, deposer, etape. */
    public function rugAction(Request $request): Response
    {
        $rug = $this->rugs->rug((int) $request->attribute('rug'));
        if ($rug === null) {
            throw new NotFoundException('Tapis introuvable.');
        }
        $o = $this->rugs->find((int) $rug['order_id']);
        $action = (string) $request->attribute('action');

        return $this->act($o ?? [], $request, function () use ($rug, $action, $request): string {
            $uid = $this->session->userId();
            $rid = (int) $rug['id'];
            switch ($action) {
                case 'modifier':
                    $this->rugs->updateRug($rid, $request->int('length'), $request->int('width'), $request->string('material'), $request->string('defects'), $uid);
                    $tmp = self::upload($request, 'photo');
                    if ($tmp !== null) {
                        $this->rugs->attachPhoto($rid, $tmp, 'other');
                    }

                    return 'Tapis mis à jour.';
                case 'controle':
                    $tmp = self::upload($request, 'photo');
                    $this->rugs->controlOk($rid, $uid, $tmp !== null ? [$tmp] : []);

                    return 'Contrôle OK : ' . ($rug['number'] ?: 'tapis') . ' est prêt à rendre.';
                case 'anomalie':
                    $this->rugs->setAnomaly($rid, $request->string('anomaly'), $uid);

                    return $request->string('anomaly') !== '' ? 'Problème noté.' : 'Problème réglé.';
                case 'regler':
                    $this->rugs->solve($rid, $uid);

                    return 'Problème réglé : ' . ($rug['number'] ?: 'le tapis') . ' est prêt à rendre.';
                case 'renvoyer':
                    $this->rugs->sendBack($rid, $uid);

                    return ($rug['number'] ?: 'Le tapis') . ' repart au prochain passage du partenaire.';
                case 'deposer':
                    $this->rugs->deposit([$rid], $uid, null, true);

                    return ($rug['number'] ?: 'Tapis') . ' est à l\'atelier.';
                case 'etape':
                    $this->rugs->setStatus($rid, $request->string('status'), $uid);

                    return 'Étape corrigée.';
            }
            throw new NotFoundException('Action inconnue.');
        });
    }

    /** GET /admin/tapis/photo/{id} */
    public function photo(Request $request): Response
    {
        $p = $this->rugs->photo((int) $request->attribute('id'));
        $root = dirname(__DIR__, 2) . '/storage/uploads/';
        $path = $p !== null ? realpath($root . $p['path']) : false;
        if ($path === false || !str_starts_with($path, (string) realpath($root) . '/') || !is_file($path)) {
            throw new NotFoundException('Photo introuvable.');
        }

        return Response::html((string) file_get_contents($path))
            ->withHeader('Content-Type', 'image/jpeg')
            ->withHeader('Cache-Control', 'private, max-age=86400');
    }

    // --- Tournées -----------------------------------------------------------------

    /** GET /admin/tapis/tournees */
    public function tours(Request $request): Response
    {
        if (!RugService::enabled($this->db)) {
            return $this->missing('Tournées tapis');
        }
        $this->tours->ensureTours();
        $this->tours->closeDue();
        $rows = $this->tours->upcoming(Clock::toDisplay(Clock::nowUtc())->modify('-7 days')->format('Y-m-d'), 42);
        foreach ($rows as &$t) {
            $t['summary'] = ((int) $t['pickups'] + (int) $t['returns']) > 0 ? $this->tours->summary((int) $t['id']) : null;
            $t['window'] = RugTourService::windowMinutes($t);
            $t['off_rules'] = $t['status'] !== 'done' && !$this->tours->matchesRules($t);
            $t['deletable'] = $this->tours->deleteBlocker($t) === null;
        }
        unset($t);

        $today = $this->follow->today();
        $late = $empty = $full = $past = [];
        foreach ($rows as $t) {
            $busy = (int) $t['pickups'] + (int) $t['returns'] > 0;
            $t['stops'] = $busy ? $this->tours->stops((int) $t['id']) : [];
            $left = array_filter($t['stops'], static fn (array $x): bool => $x['status'] === 'planned') !== [];
            if ($t['tour_date'] < $today) {
                if ($left && $t['status'] !== 'done') {
                    $late[] = $t; // passée, mais des clients sont sans réponse
                } elseif ($busy) {
                    $past[] = $t;
                }
            } elseif ($busy) {
                $t['changed'] = $t['status'] === 'validated' ? count($this->tours->changedSlots((int) $t['id'])) : 0;
                $full[] = $t;
            } else {
                $empty[] = $t;
            }
        }
        $expected = $this->follow->expected();
        $slots = ['wait' => [], 'free' => [], 'hidden' => [], 'closed' => []];
        foreach ($this->tours->presenceReport(21) as $p) {
            $key = $p['date'] . ' ' . substr((string) $p['from'], 0, 5);
            $wanted = array_values(array_filter($expected[$key]['clients'] ?? [], static fn (array $c): bool => ($c['leg'] === 'return') === ($p['kind'] === 'pickup')));
            if ($wanted !== []) {
                $slots['wait'][$key] ??= ['clients' => []] + $p;
                array_push($slots['wait'][$key]['clients'], ...$wanted);
            } elseif ($p['closed']) {
                $slots['closed'][] = $p;
            } else {
                $slots[$p['who'] !== [] ? 'free' : 'hidden'][] = $p;
            }
        }
        // Clients attendus à une heure qui n'est plus dans les réglages.
        foreach ($expected as $key => $x) {
            $seen = array_map(static fn (array $c): int => $c['order']['id'], $slots['wait'][$key]['clients'] ?? []);
            $left = array_values(array_filter($x['clients'], static fn (array $c): bool => !in_array($c['order']['id'], $seen, true)));
            if ($left !== []) {
                $slots['wait'][$key] ??= ['clients' => [], 'date' => $x['on'], 'from' => substr($x['from'], 0, 5), 'to' => substr($x['to'], 0, 5), 'closed' => false, 'partial' => [], 'who' => $this->tours->presence($x['on'], $x['from'], $x['to'])];
                array_push($slots['wait'][$key]['clients'], ...$left);
            }
        }
        ksort($slots['wait']);
        $late = array_merge($late, $full);

        return $this->render('admin/rugs/tours', [
            'tours' => $late,
            'empty' => $empty,
            'past' => array_reverse($past),
            'slots' => $slots,
            'atelier' => $this->tours->atelier(),
            'technicians' => $this->technicians(),
            'stop_minutes' => $this->settings->int('rug.stop_minutes', 10),
            'today' => $today,
        ], $request);
    }

    /** POST /admin/tapis/tournees/extra */
    public function addExtra(Request $request): Response
    {
        try {
            $id = $this->tours->addExtra($request->string('date'), $request->string('from'), $request->string('to'), $request->int('technician_id') ?: null);
        } catch (\InvalidArgumentException $e) {
            $this->session->flash('rug_error', $e->getMessage());

            return Response::redirect('/admin/tapis/tournees');
        }
        $this->session->flash('rug_ok', 'Tournée ajoutée : les clients peuvent la choisir en ligne.');

        return Response::redirect('/admin/tapis/tournee/' . $id);
    }

    /** POST /admin/tapis/tournees/supprimer : suppression de plusieurs tournées cochées. */
    public function deleteTours(Request $request): Response
    {
        if (!$this->canEdit()) {
            throw new NotFoundException('Action non autorisée.');
        }
        $done = 0;
        $clients = 0;
        $kept = 0;
        foreach (array_unique(array_map('intval', (array) $request->array('tour', []))) as $id) {
            try {
                $clients += $this->rugs->deleteTour($id, $this->session->userId());
                $done++;
            } catch (\RuntimeException) {
                $kept++;
            }
        }
        $msg = $done . ' tournée' . ($done > 1 ? 's' : '') . ' supprimée' . ($done > 1 ? 's' : '') . '.';
        if ($clients > 0) {
            $msg .= ' ' . $clients . ' client' . ($clients > 1 ? 's' : '') . ' à rappeler : ' . ($clients > 1 ? 'ils sont' : 'il est') . ' dans « À faire ».';
        }
        if ($kept > 0) {
            $msg .= ' ' . $kept . ' gardée' . ($kept > 1 ? 's' : '') . ' : des clients y ont déjà été vus.';
        }
        $this->session->flash('rug_ok', $msg);

        return Response::redirect('/admin/tapis/tournees');
    }

    /** GET /admin/tapis/tournee/{id} */
    public function tour(Request $request): Response
    {
        if (!RugService::enabled($this->db)) {
            return $this->missing('Tournée tapis');
        }
        $tour = $this->requireTour($request);
        $id = (int) $tour['id'];
        $stops = $this->tours->stops($id);
        $changed = $tour['status'] === 'validated' ? $this->tours->changedSlots($id) : [];

        return $this->render('admin/rugs/tour', [
            'tour' => $tour,
            'stops' => $stops,
            // Pris ou rendus avant le jour de la tournée.
            'early' => array_values(array_filter($this->tours->stops($id, true), static fn (array $s): bool => RugService::wasEarly($s))),
            'summary' => $this->tours->summary($id),
            'changed' => $changed,
            'delete_blocker' => $this->tours->deleteBlocker($tour),
            'off_rules' => $tour['status'] !== 'done' && !$this->tours->matchesRules($tour),
            'to_notify' => $tour['status'] === 'validated' ? count($changed) : count(array_filter($stops, static fn (array $s): bool => $s['status'] === 'planned')),
            'technicians' => array_map(
                fn (array $t): array => $t + ['off' => $this->tours->onLeave($t['id'], (string) $tour['tour_date'], (string) $tour['window_from'], (string) $tour['window_to'])],
                $this->technicians(),
            ),
            'today' => $this->follow->today(),
            'detail' => array_combine(
                array_map(static fn (array $s): int => (int) $s['id'], $stops),
                array_map(fn (array $s): array => $this->rugs->priceDetail((int) $s['order_id']), $stops),
            ) ?: [],
        ], $request);
    }

    /** POST /admin/tapis/tournee/{id}/{action} : ordre, optimiser, valider, technicien, ouvrir, fermer, prevenir. */
    public function tourAction(Request $request): Response
    {
        $tour = $this->requireTour($request);
        $id = (int) $tour['id'];
        $action = (string) $request->attribute('action');
        $back = self::back($request->string('back'), '/admin/tapis/tournee/' . $id);
        $msg = '';
        switch ($action) {
            case 'ordre':
                $ids = array_map('intval', explode(',', $request->string('order')));
                $this->tours->reorder($id, $ids, false);
                $msg = 'Ordre enregistré.';
                break;
            case 'optimiser':
                $this->tours->optimize($id, false);
                $msg = 'Voici l\'ordre le plus court.';
                break;
            case 'valider':
                $off = $this->tours->onLeave((int) $tour['technician_id'] ?: null, (string) $tour['tour_date'], (string) $tour['window_from'], (string) $tour['window_to']);
                if ($off !== null) {
                    $this->session->flash('rug_error', Leave::sentence($off) . ' : choisissez d\'abord quelqu\'un d\'autre. Aucun SMS n\'est parti.');

                    return Response::redirect($back);
                }
                $n = $this->rugs->validateTour($id, $this->session->userId());
                $msg = 'Tournée validée : ' . $n . ' client' . ($n > 1 ? 's' : '') . ' prévenu' . ($n > 1 ? 's' : '') . ' par SMS.';
                break;
            case 'prevenir':
                $n = $this->rugs->notifyChanged($this->tours->changedSlots($id));
                $msg = $n . ' client' . ($n > 1 ? 's' : '') . ' prévenu' . ($n > 1 ? 's' : '') . ' de ' . ($n > 1 ? 'leur' : 'sa') . ' nouvelle heure.';
                break;
            case 'technicien':
                try {
                    $this->tours->setTechnician($id, $request->int('technician_id') ?: null);
                } catch (\InvalidArgumentException $ex) {
                    $this->session->flash('rug_error', $ex->getMessage());

                    return Response::redirect($back);
                }
                $msg = 'Technicien enregistré.';
                break;
            case 'ouvrir':
            case 'fermer':
                $this->tours->setOpen($id, $action === 'ouvrir');
                $msg = $action === 'ouvrir' ? 'Tournée rouverte à la réservation.' : 'Tournée fermée à la réservation.';
                break;
            case 'supprimer':
                try {
                    $n = $this->rugs->deleteTour($id, $this->session->userId());
                } catch (\RuntimeException $ex) {
                    $this->session->flash('rug_error', $ex->getMessage());

                    return Response::redirect($back);
                }
                $this->session->flash('rug_ok', 'Tournée supprimée.' . ($n > 0 ? ' ' . $n . ' client' . ($n > 1 ? 's' : '') . ' à rappeler : ' . ($n > 1 ? 'ils sont' : 'il est') . ' dans « À faire ».' : ''));

                return Response::redirect('/admin/tapis/tournees');
            case 'retirer':
                try {
                    $this->rugs->removeStop($request->int('stop_id'), $this->session->userId());
                } catch (ValidationException $ex) {
                    $this->session->flash('rug_error', $ex->getMessage());

                    return Response::redirect($back);
                }
                $msg = 'Client retiré : il est dans « À faire », à rappeler.';
                break;
            default:
                throw new NotFoundException('Action inconnue.');
        }
        $this->session->flash('rug_ok', $msg);

        return Response::redirect($back);
    }

    // --- Partenaire -----------------------------------------------------------------

    /** GET /admin/tapis/partenaire */
    public function partner(Request $request): Response
    {
        if (!RugService::enabled($this->db)) {
            return $this->missing('Partenaire');
        }

        $p = $this->follow->passage();
        // Clients dont un autre tapis n'est pas prêt, et pas dans ce retour :
        // ils seront prévenus plus tard.
        $here = array_column(array_merge($p['back'], $p['control']), 'id');
        $waiting = [];
        foreach ($this->follow->orders() as $id => $o) {
            $waiting[$id] = count(array_filter($o['rugs'], static fn (array $r): bool => $r['status'] !== 'ready' && !in_array($r['id'], $here, true)));
        }

        return $this->render('admin/rugs/partner', [
            'p' => $p,
            'waiting' => array_filter($waiting),
            'lots' => array_map(fn (array $l): array => $l + ['back_on' => $this->follow->backOn($l['expected_return'] !== null ? (string) $l['expected_return'] : null)], $this->rugs->lots(20)),
            'rate' => $this->settings->partnerNetPerM2Cents(),
            'today' => $this->follow->today(),
        ], $request);
    }

    /** POST /admin/tapis/partenaire/depart */
    public function partnerSend(Request $request): Response
    {
        $ids = array_map('intval', (array) $request->array('rugs', []));
        try {
            $this->rugs->sendToPartner($ids, $this->session->userId(), $request->string('note'));
            $this->session->flash('rug_ok', count($ids) . ' tapis parti' . (count($ids) > 1 ? 's' : '') . ' chez le partenaire.');
        } catch (ValidationException $e) {
            $this->session->flash('rug_error', $e->getMessage());
        }

        return Response::redirect('/admin/tapis/partenaire');
    }

    /** POST /admin/tapis/partenaire/retour : ce que le partenaire rapporte, tapis par tapis. */
    public function partnerBack(Request $request): Response
    {
        $later = $request->bool('later');
        $texts = (array) $request->array('pb', []);
        $in = [];
        foreach ((array) $request->array('r', []) as $id => $result) {
            if (!in_array($result, ['ok', 'pb'], true)) {
                continue;
            }
            $in[(int) $id] = [
                'result' => $result === 'ok' ? 'ok' : 'problem',
                'problem' => (string) ($texts[$id] ?? ''),
                'photo' => $result === 'pb' ? self::upload($request, 'photo_' . (int) $id) : null,
            ];
        }
        if ($later) {
            foreach ((array) $request->array('all', []) as $id) {
                $in[(int) $id] ??= ['result' => 'later'];
            }
        }
        if ($in === []) {
            $this->session->flash('rug_error', 'Touchez « OK » ou « Problème » pour chaque tapis revenu.');

            return Response::redirect('/admin/tapis/partenaire#rapporte');
        }
        try {
            $this->session->flash('rug_ok', self::backSentence($this->rugs->partnerBack($in, $this->session->userId())));
        } catch (ValidationException $e) {
            $this->session->flash('rug_error', $e->getMessage());
        }

        return Response::redirect('/admin/tapis/partenaire');
    }

    /** @param array{ok:int, problem:int, later:int, told:list<string>} $r */
    private static function backSentence(array $r): string
    {
        $parts = [];
        if ($r['ok'] > 0) {
            $parts[] = $r['ok'] . ' tapis OK';
        }
        if ($r['problem'] > 0) {
            $parts[] = RugWords::count($r['problem'], 'problème') . ' à régler (dans « À faire »)';
        }
        if ($r['later'] > 0) {
            $parts[] = $r['later'] . ' tapis à contrôler plus tard';
        }

        return $parts === [] ? 'Déjà enregistré.' : ucfirst(implode(', ', $parts)) . '.'
            . ($r['told'] !== [] ? ' Prévenu' . (count($r['told']) > 1 ? 's' : '') . ' : ' . RugWords::join($r['told']) . '.' : '');
    }

    /** POST /admin/tapis/lot/{id}/retour */
    public function lotReturn(Request $request): Response
    {
        $n = $this->rugs->lotReturn((int) $request->attribute('id'), array_map('intval', (array) $request->array('rugs', [])), $this->session->userId());
        $this->session->flash('rug_ok', $n > 0 ? $n . ' tapis revenu' . ($n > 1 ? 's' : '') . ', à contrôler.' : 'Cochez les tapis revenus.');

        return Response::redirect('/admin/tapis/partenaire');
    }

    /** POST /admin/tapis/lot/{id}/facture */
    public function lotInvoice(Request $request): Response
    {
        $raw = $request->string('invoice');
        $this->rugs->setLotInvoice((int) $request->attribute('id'), $raw !== '' ? QuoteService::parseEuros($raw) : null, $request->string('note'));
        $this->session->flash('rug_ok', 'Facture du partenaire enregistrée.');

        return Response::redirect('/admin/tapis/partenaire');
    }

    // --- Réglages -----------------------------------------------------------------

    /** GET /admin/tapis/reglages */
    public function settingsForm(Request $request): Response
    {
        if (!RugService::enabled($this->db)) {
            return $this->missing('Réglages tapis');
        }

        return $this->render('admin/rugs/settings', [
            'tour_rules' => $this->settings->tourRules(),
            'atelier_rules' => $this->settings->atelierRules(),
            'closed' => $this->settings->closedDates(),
            'tiers' => $this->settings->priceTiers(),
            'site_status' => $this->tours->siteStatus(),
            's' => $this->settings,
            'technicians' => $this->technicians(),
            'errors' => $this->session->pullFlash('rug_errors') ?? [],
            // Liaison avec le site : visible des seuls administrateurs.
            'site_key' => (string) $this->session->get('user_role', '') === 'admin' ? $this->settings->string('site.api_secret', '') : '',
            'api_base' => ($request->isSecure() ? 'https://' : 'http://') . preg_replace('/[^A-Za-z0-9.:\-]/', '', (string) $request->header('host', '')) . '/api/site',
        ]);
    }

    /** POST /admin/tapis/reglages/cle — nouvelle clé partagée avec le site. */
    public function rotateSiteKey(Request $request): Response
    {
        if ((string) $this->session->get('user_role', '') !== 'admin') {
            throw new \Keepnew\Core\Exception\HttpException(403, 'Seul un administrateur peut changer la clé du site.');
        }
        $this->db->run(
            "INSERT INTO settings (`key`, `value`, value_type, `group`, label, is_secret)
             VALUES ('site.api_secret', :v, 'string', 'integrations', 'Clé partagée avec le site keepnew.be (demandes et tapis)', 1)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['v' => bin2hex(random_bytes(32))],
        );
        $this->settings->reset();
        $this->session->flash('rug_ok', 'Nouvelle clé créée : remplacez-la aussi dans la configuration du site, sinon ses demandes seront refusées.');

        return Response::redirect('/admin/tapis/reglages');
    }

    /** POST /admin/tapis/reglages */
    public function settingsSave(Request $request): Response
    {
        if ((string) $this->session->get('user_role', '') !== 'admin') {
            throw new \Keepnew\Core\Exception\HttpException(403, 'Seul un administrateur peut modifier les réglages des tapis.');
        }
        $days = static fn (string $k) => array_map(static fn ($v): int => trim((string) $v) === '' ? -1 : (int) $v, (array) $request->array($k, []));
        // Tournées : jour, de, à, technicien.
        $tourRules = [];
        $td = $days('tour_day');
        $tf = (array) $request->array('tour_from', []);
        $tt = (array) $request->array('tour_to', []);
        $ttech = (array) $request->array('tour_tech', []);
        foreach ($td as $i => $d) {
            $f = RugSettings::hhmm($tf[$i] ?? '');
            $t = RugSettings::hhmm($tt[$i] ?? '');
            if ($f !== null && $t !== null && $t > $f && $d >= 0 && $d <= 6) {
                $tourRules[] = ['day' => $d, 'from' => $f, 'to' => $t, 'technician_id' => (int) ($ttech[$i] ?? 0) ?: null];
            }
        }
        $atelierRules = [];
        $ad = $days('atelier_day');
        $ak = (array) $request->array('atelier_kind', []);
        $af = (array) $request->array('atelier_from', []);
        $at = (array) $request->array('atelier_to', []);
        foreach ($ad as $i => $d) {
            $f = RugSettings::hhmm($af[$i] ?? '');
            $t = RugSettings::hhmm($at[$i] ?? '');
            if ($f !== null && $t !== null && $t > $f && $d >= 0 && $d <= 6) {
                $atelierRules[] = ['day' => $d, 'kind' => ($ak[$i] ?? '') === 'pickup' ? 'pickup' : 'dropoff', 'from' => $f, 'to' => $t];
            }
        }
        $closed = [];
        foreach (preg_split('/\R/', $request->string('closed_dates')) ?: [] as $line) {
            if (preg_match('/^\s*(\d{1,2})\/(\d{1,2})\/(\d{4})\s*(.*)$/', $line, $m) === 1) {
                $closed[] = ['date' => sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]), 'label' => trim(ltrim(trim($m[4]), '-–:'))];
            } elseif (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s*(.*)$/', $line, $m) === 1) {
                $closed[] = ['date' => $m[1], 'label' => trim(ltrim(trim($m[2]), '-–:'))];
            }
        }
        $tiers = [];
        $tierTo = (array) $request->array('tier_to', []);
        $tierRate = (array) $request->array('tier_rate', []);
        foreach ($tierRate as $i => $rate) {
            $cents = QuoteService::parseEuros((string) $rate);
            if ($cents <= 0) {
                continue;
            }
            $to = trim(str_replace(',', '.', (string) ($tierTo[$i] ?? '')));
            $tiers[] = ['to' => $to !== '' && (float) $to > 0 ? (float) $to : null, 'rate' => $cents];
        }
        $euros = static fn (string $k): string => (string) max(0, QuoteService::parseEuros($request->string($k)));
        $this->settings->save([
            'rug.tour_rules' => json_encode($tourRules, JSON_UNESCAPED_UNICODE),
            'rug.atelier_rules' => json_encode($atelierRules, JSON_UNESCAPED_UNICODE),
            'rug.closed_dates' => json_encode($closed, JSON_UNESCAPED_UNICODE),
            'rug.price_tiers' => json_encode($tiers, JSON_UNESCAPED_UNICODE),
            'rug.min_rug_cents' => $euros('min_rug'),
            'rug.min_order_cents' => $euros('min_order'),
            'rug.atelier_discount_cents' => $euros('atelier_discount'),
            'rug.absent_fee_cents' => $euros('absent_fee'),
            'rug.partner_price_cents' => $euros('partner_price'),
            'rug.partner_discount_pct' => (string) max(0, min(100, $request->int('partner_discount_pct'))),
            'rug.partner_day' => (string) max(0, min(6, $request->int('partner_day'))),
            'rug.partner_days' => (string) max(1, $request->int('partner_days')),
            'rug.stop_minutes' => (string) max(0, $request->int('stop_minutes')),
            'rug.close_days' => (string) max(0, $request->int('close_days')),
            'rug.weeks_ahead' => (string) max(1, min(12, $request->int('weeks_ahead'))),
            'rug.return_reminder_days' => (string) max(1, $request->int('return_reminder_days')),
            'rug.van_max_rugs' => $request->int('van_max_rugs') > 0 ? (string) $request->int('van_max_rugs') : '',
            'rug.van_max_m2' => $request->string('van_max_m2') !== '' && (float) str_replace(',', '.', $request->string('van_max_m2')) > 0 ? str_replace(',', '.', $request->string('van_max_m2')) : '',
            'rug.zone' => $request->string('zone'),
        ]);
        $this->settings->reset();
        $this->tours->ensureTours();
        $this->session->flash('rug_ok', 'Réglages tapis enregistrés.');

        return Response::redirect('/admin/tapis/reglages');
    }

    // ---------------------------------------------------------------------------

    /**
     * Page tapis. Avec ?fiche=12 dans l'adresse, la fiche de ce client s'ouvre
     * dans le panneau de droite.
     *
     * @param array<string, mixed> $data
     */
    private function render(string $view, array $data, ?Request $request = null): Response
    {
        $id = $request?->int('fiche') ?? 0;

        return $this->view->render($view, $data + [
            'sheet' => $id > 0 ? $this->sheetOf($id) : null,
            'here' => $request !== null ? self::here($request) : '',
            'can_edit' => $this->canEdit(),
            'is_admin' => $this->isAdmin(),
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('rug_ok'),
            'error' => $this->session->pullFlash('rug_error'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** Adresse de la page, sans la fiche ouverte. */
    private static function here(Request $request): string
    {
        $q = array_filter($request->queryParams(), static fn (mixed $v, string|int $k): bool => is_string($v) && $v !== '' && $k !== 'fiche', ARRAY_FILTER_USE_BOTH);

        return $request->path() . ($q !== [] ? '?' . http_build_query($q) : '');
    }

    /** Exécute une action sur une commande puis revient d'où l'on vient, avec un message. */
    private function act(array $o, Request $request, callable $fn): Response
    {
        $back = self::back($request->string('back'), isset($o['id']) ? '/admin/tapis/commande/' . (int) $o['id'] : '/admin/tapis');
        try {
            $this->session->flash('rug_ok', (string) $fn());
        } catch (ValidationException $e) {
            $this->session->flash('rug_error', $e->getMessage());
        }

        return Response::redirect($back);
    }

    /** Photo reçue dans un formulaire (chemin temporaire), ou null. */
    private static function upload(Request $request, string $field): ?string
    {
        $f = $request->file($field);

        return $f !== null && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name']) ? (string) $f['tmp_name'] : null;
    }

    /** @param list<string> $statuses @return list<array<string, mixed>> */
    private function rugsIn(int $orderId, array $statuses): array
    {
        return array_values(array_filter($this->rugs->rugs($orderId), static fn (array $r): bool => in_array($r['status'], $statuses, true)));
    }

    /** @return array<string, mixed> */
    private function order(Request $request): array
    {
        $o = $this->rugs->find((int) $request->attribute('id'));
        if ($o === null) {
            throw new NotFoundException('Demande tapis introuvable.');
        }

        return $o;
    }

    /** @return array<string, mixed> */
    private function requireTour(Request $request): array
    {
        $t = $this->tours->find((int) $request->attribute('id'));
        if ($t === null) {
            throw new NotFoundException('Tournée introuvable.');
        }

        return $t;
    }

    /** @return list<array{id:int, name:string}> */
    private function technicians(): array
    {
        return array_map(
            static fn (array $t): array => ['id' => (int) $t['id'], 'name' => trim($t['first_name'] . ' ' . $t['last_name'])],
            $this->db->select('SELECT id, first_name, last_name FROM technicians WHERE is_active = 1 ORDER BY first_name'),
        );
    }

    private function canEdit(): bool
    {
        return in_array((string) $this->session->get('user_role', ''), ['admin', 'dispatcher'], true);
    }

    private function isAdmin(): bool
    {
        return $this->session->get('user_role') === 'admin';
    }

    private function missing(string $title): Response
    {
        return $this->view->render('admin/rugs/index', [
            'missing' => true, 'title' => $title,
            'can_edit' => false, 'is_admin' => false, 'csrf' => '',
            'flash' => null, 'error' => null, 'user_name' => $this->session->get('user_name'),
        ]);
    }
}
