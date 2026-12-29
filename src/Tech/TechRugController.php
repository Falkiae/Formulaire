<?php

declare(strict_types=1);

namespace Keepnew\Tech;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Invoice\FullInvoiceRule;
use Keepnew\Invoice\InvoiceDispatcher;
use Keepnew\Invoice\PaymentCorrection;
use Keepnew\Review\SatisfactionService;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugTourService;

/**
 * App technicien : tournée tapis (enlèvements et retours), réception sur
 * place avec mesures et photos, rendu avec encaissement, client absent.
 */
final class TechRugController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly RugService $rugs,
        private readonly RugTourService $tours,
        private readonly InvoiceDispatcher $dispatcher,
        private readonly \Keepnew\Customer\BillingProfile $billing,
        private readonly ?SatisfactionService $satisfaction = null,
    ) {
    }

    /** GET /tech/tapis/{id} : la tournée, arrêt par arrêt. */
    public function tour(Request $request): Response
    {
        $tech = $this->technician();
        $tour = $this->tours->find((int) $request->attribute('id'));
        if ($tour === null || ($tour['technician_id'] !== null && (int) $tour['technician_id'] !== (int) $tech['id'])) {
            throw new NotFoundException('Tournée introuvable.');
        }

        return $this->view->render('tech/rug-tour', [
            'tour' => $tour,
            'stops' => $this->tours->stops((int) $tour['id']),
            'locked' => self::lockReason((string) $tour['status'], (string) $tour['tour_date']),
            'rugs_taken' => $this->rugs->takenBy((int) $tech['id']),
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /** GET /tech/tapis/arret/{id} : enlèvement (mesures) ou retour (encaissement). */
    public function stop(Request $request): Response
    {
        $tech = $this->technician();
        $stop = $this->loadStop((int) $request->attribute('id'), (int) $tech['id']);
        $orderId = (int) $stop['order_id'];
        $order = $this->rugs->find($orderId);
        $rugs = $this->rugs->rugs($orderId);
        $photos = [];
        foreach ($rugs as $r) {
            $photos[(int) $r['id']] = $this->rugs->photos((int) $r['id']);
        }

        $next = null;
        foreach ($this->tours->stops((int) $stop['tour_id']) as $s) {
            if ($s['status'] === 'planned' && (int) $s['id'] !== (int) $stop['id']) {
                $next = $s;
                break;
            }
        }
        // Avant le jour de la tournée : « Prendre » ou « Rendre en avance »
        // (offer, ou waiting si les tapis à rendre ne sont pas prêts), les
        // mesures ou le paiement après confirmation (doing), puis done.
        $notReady = array_filter($rugs, static fn (array $r): bool => !in_array($r['status'], ['ready', 'cancelled'], true));
        $early = match (true) {
            RugService::isEarly($stop) && $stop['kind'] === 'return' && $notReady !== [] => 'waiting',
            RugService::isEarly($stop) => $request->string('avance') === '1' ? 'doing' : 'offer',
            RugService::wasEarly($stop) => 'done',
            default => null,
        };
        $returned = $stop['kind'] === 'return' && ($stop['status'] === 'done' || $early === 'done');
        $done = $this->session->pullFlash('tech_done');
        $payment = !empty($order['booking_id'])
            ? $this->db->selectOne('SELECT method, status, amount_cents FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $order['booking_id']])
            : null;
        // Tapis rendus par ce technicien : la commande qui en est née.
        $returnJob = $returned && !empty($order['booking_id'])
            ? $this->db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b AND technician_id = :t', ['b' => (int) $order['booking_id'], 't' => (int) $tech['id']])
            : null;

        return $this->view->render('tech/rug-stop', [
            'next' => $next,
            // Tapis rendus : le ticket ou la facture, et de quoi corriger le paiement.
            'document' => is_array($done) ? $done : (!empty($order['booking_id']) ? InvoiceDispatcher::document($this->db, (int) $order['booking_id']) : ['kind' => 'none', 'number' => '']),
            'doc' => $stop['kind'] === 'return' && $order !== null
                ? (new EndDocument($this->db, $this->billing))->view((int) $order['customer_id'], $order['address_id'] !== null ? (int) $order['address_id'] : null, false, FullInvoiceRule::forRugs($this->db))
                : null,
            'payment' => $payment,
            'payment_fix' => $returned && (int) ($stop['tour_technician_id'] ?? 0) === (int) $tech['id']
                ? PaymentCorrection::techOffer(
                    $this->db,
                    (int) $order['booking_id'],
                    $payment,
                    '/tech/tapis/arret/' . (int) $stop['id'] . '/paiement',
                    (int) $this->db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b', ['b' => (int) $order['booking_id']]),
                    TechPaymentController::isToday($stop['done_at']),
                    AgendaService::isManager((string) $this->session->get('user_role', '')),
                    (int) $this->session->userId(),
                )
                : null,
            'satisfaction' => $returnJob !== null ? $this->satisfaction?->techCard((int) $order['booking_id'], (int) $returnJob, 'arret-' . (int) $stop['id']) : null,
            'company' => $this->company(),
            'history' => SatisfactionService::history($this->db, (int) ($order['customer_id'] ?? 0), (int) ($order['booking_id'] ?? 0)),
            'old' => (array) $this->session->pullFlash('tech_old', []),
            'stop' => $stop,
            'locked' => $stop['status'] === 'planned' && $early !== 'doing' ? self::lockReason((string) $stop['tour_status'], (string) $stop['tour_date']) : null,
            'early' => $early,
            'order' => $order,
            'rugs' => $rugs,
            'photos' => $photos,
            'detail' => $this->rugs->priceDetail($orderId),
            'pricing' => $this->rugs->pricing(),
            'collected' => $request->string('ok') !== '' ? array_filter(explode(',', $request->string('ok'))) : [],
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /** GET /tech/tapis/prets : tapis prêts dont le retour n'a pas de date. */
    public function ready(Request $request): Response
    {
        $this->technician();

        return $this->view->render('tech/rug-ready', [
            'orders' => RugService::readyWithoutDate($this->db),
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /** GET /tech/tapis/commande/{id} : rendre des tapis prêts, sans tournée. */
    public function order(Request $request): Response
    {
        $tech = $this->technician();
        $orderId = (int) $request->attribute('id');
        $row = RugService::readyWithoutDate($this->db, $orderId)[0] ?? null;
        if ($row === null) {
            return $this->notUndated($orderId, (int) $tech['id']);
        }
        $order = $this->rugs->find($orderId);
        $doing = $request->string('maintenant') === '1';

        return $this->view->render('tech/rug-stop', [
            'next' => null,
            'document' => ['kind' => 'none', 'number' => ''],
            'doc' => (new EndDocument($this->db, $this->billing))->view((int) $order['customer_id'], $order['address_id'] !== null ? (int) $order['address_id'] : null, false, FullInvoiceRule::forRugs($this->db)),
            'payment' => null,
            'payment_fix' => null,
            'satisfaction' => null,
            'company' => $this->company(),
            'history' => SatisfactionService::history($this->db, (int) ($order['customer_id'] ?? 0), (int) ($order['booking_id'] ?? 0)),
            'old' => (array) $this->session->pullFlash('tech_old', []),
            // Même écran qu'un arrêt de retour, sans tournée derrière.
            'stop' => ['id' => null, 'tour_id' => null, 'tour_date' => null, 'order_id' => $orderId, 'kind' => 'return', 'status' => 'planned'] + $row,
            'locked' => $doing ? null : '',
            'early' => $doing ? 'doing' : 'offer',
            'order' => $order,
            'rugs' => $this->rugs->rugs($orderId),
            'photos' => [],
            'detail' => $this->rugs->priceDetail($orderId),
            'pricing' => $this->rugs->pricing(),
            'collected' => [],
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /** POST /tech/tapis/commande/{id}/rendre */
    public function giveBackOrder(Request $request): Response
    {
        $tech = $this->technician();
        $orderId = (int) $request->attribute('id');
        if (RugService::readyWithoutDate($this->db, $orderId) === []) {
            return $this->notUndated($orderId, (int) $tech['id']);
        }
        $r = $this->handBack($request, $orderId, (int) $tech['id'], '/tech/tapis/commande/' . $orderId . '?maintenant=1');
        if ($r instanceof Response) {
            return $r;
        }
        $job = $r !== null ? $this->db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b', ['b' => $r]) : null;

        // Le ticket ou la facture, le paiement à corriger et la satisfaction.
        return Response::redirect($job !== null ? '/tech/job/' . (int) $job . '/termine' : '/tech');
    }

    /** La commande a changé entre-temps : rendue, planifiée ou plus prête. */
    private function notUndated(int $orderId, int $techId): Response
    {
        $order = $this->rugs->find($orderId);
        if ($order === null) {
            throw new NotFoundException('Commande introuvable.');
        }
        $stop = $this->rugs->stop($orderId, 'return');
        if ($order['status'] === 'open' && $stop !== null && $stop['status'] === 'planned') {
            $this->session->flash('tech_error', 'Le retour a maintenant une date : ' . lcfirst(RugTourService::dayLabel((string) $stop['tour_date'])) . '.');
            if ($stop['technician_id'] === null || (int) $stop['technician_id'] === $techId) {
                return Response::redirect('/tech/tapis/arret/' . (int) $stop['id']);
            }

            return Response::redirect('/tech/tapis/prets');
        }
        $this->session->flash('tech_error', match (true) {
            $order['status'] === 'returned' => 'Ces tapis ont déjà été rendus.',
            $order['status'] !== 'open' => 'Cette commande est annulée.',
            $order['mode'] !== 'home' => 'Dépôt à l\'atelier : le client vient les reprendre, le bureau note le retour.',
            $order['absent_status'] === 'pending' => 'Client absent la dernière fois : le bureau doit d\'abord décider des frais.',
            default => 'Tous les tapis de cette commande ne sont pas prêts.',
        });

        return Response::redirect('/tech/tapis/prets');
    }

    /** @return array{name:string, iban:string, bic:string} */
    private function company(): array
    {
        $setting = fn (string $k): string => (string) ($this->db->scalar('SELECT value FROM settings WHERE `key` = :k', ['k' => $k]) ?? '');

        return ['name' => $setting('company.name') ?: 'Keepnew', 'iban' => $setting('company.iban'), 'bic' => $setting('company.bic')];
    }

    /** GET /tech/tapis/photo/{id} */
    public function photo(Request $request): Response
    {
        $this->technician();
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

    /** POST /tech/tapis/arret/{id}/collecter */
    public function collect(Request $request): Response
    {
        $tech = $this->technician();
        $stop = $this->loadStop((int) $request->attribute('id'), (int) $tech['id']);
        if ($stop['kind'] !== 'pickup') {
            throw new NotFoundException('Arrêt introuvable.');
        }
        // « Prendre en avance » : confirmé à l'écran, pour ce jour à venir.
        $early = $request->string('avance') === '1' && RugService::isEarly($stop);
        if (!$early && ($blocked = $this->guard($stop)) !== null) {
            return $blocked;
        }
        $rugs = [];
        $photos = [];
        foreach ((array) $request->array('rug', []) as $rid => $in) {
            $rugs[(int) $rid] = (array) $in;
            $f = $request->file('photo_' . (int) $rid);
            if ($f !== null && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
                $photos[(int) $rid] = [(string) $f['tmp_name']];
            }
        }
        $extra = [];
        foreach ((array) $request->array('extra', []) as $k => $in) {
            $extra[(int) $k] = (array) $in;
            $f = $request->file('photo_new' . (int) $k);
            if ($f !== null && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
                $photos['new' . (int) $k] = [(string) $f['tmp_name']];
            }
        }
        try {
            $r = $this->rugs->collect((int) $stop['order_id'], $rugs, $extra, $photos, $this->session->userId(), (int) $tech['id']);
        } catch (ValidationException $e) {
            $this->session->flash('tech_error', $e->getMessage());

            return Response::redirect('/tech/tapis/arret/' . (int) $stop['id'] . ($early ? '?avance=1' : ''));
        }
        $this->session->flash('tech_ok', ($r['old_total'] !== $r['new_total']
            ? 'Tapis pris. Le nouveau prix est envoyé au client par e-mail.'
            : 'Tapis pris. Écrivez les numéros sur les étiquettes.')
            . ' Ils sont dans votre camionnette : cochez « J\'ai déposé » en rentrant à l\'atelier.');

        return Response::redirect('/tech/tapis/arret/' . (int) $stop['id'] . '?ok=' . rawurlencode(implode(',', $r['numbers'])));
    }

    /** POST /tech/tapis/arret/{id}/rendre */
    public function giveBack(Request $request): Response
    {
        $tech = $this->technician();
        $stop = $this->loadStop((int) $request->attribute('id'), (int) $tech['id']);
        if ($stop['kind'] !== 'return') {
            throw new NotFoundException('Arrêt introuvable.');
        }
        // « Rendre en avance » : confirmé à l'écran, pour ce jour à venir.
        $early = $request->string('avance') === '1' && RugService::isEarly($stop);
        if (!$early && ($blocked = $this->guard($stop)) !== null) {
            return $blocked;
        }
        $back = '/tech/tapis/arret/' . (int) $stop['id'];
        $r = $this->handBack($request, (int) $stop['order_id'], (int) $tech['id'], $back . ($early ? '?avance=1' : ''));

        return $r instanceof Response ? $r : Response::redirect($back);
    }

    /**
     * Tapis rendus et encaissés, ticket envoyé ou facture préparée.
     *
     * @param string $form écran de paiement où revenir en cas de refus
     * @return Response|int|null refus, ou la commande (bookings.id) facturée
     */
    private function handBack(Request $request, int $orderId, int $techId, string $form): Response|int|null
    {
        $method = $request->string('method');
        $refuse = function (string $message) use ($request, $form): Response {
            $this->session->flash('tech_error', $message);
            $this->session->flash('tech_old', EndDocument::read($request) + ['method' => $request->string('method'), 'received' => $request->string('received')]);

            return Response::redirect($form);
        };
        $order = $this->rugs->find($orderId);
        $total = (int) $this->rugs->priceDetail($orderId)['due'];
        if (!isset(RugService::METHODS[$method])) {
            return $refuse('Choisissez comment le client a payé.');
        }
        // Même règle qu'un rendez-vous : ticket envoyé, ou facture au bureau.
        $document = new EndDocument($this->db, $this->billing);
        $view = $document->view((int) ($order['customer_id'] ?? 0), ($order['address_id'] ?? null) !== null ? (int) $order['address_id'] : null, false, FullInvoiceRule::forRugs($this->db));
        $in = EndDocument::read($request);
        $full = EndDocument::isFull($in, $view, $total, $method);
        $error = EndDocument::missing($in, $view, $full);
        if ($error !== null) {
            return $refuse($error);
        }
        $paid = $method === 'cash' || (in_array($method, ['qr', 'transfer'], true) && $request->string('received') === '1');
        try {
            $bookingId = $this->rugs->completeReturn($orderId, $method, $this->session->userId(), $techId, [], $paid, $techId);
        } catch (ValidationException $e) {
            return $refuse($e->getMessage());
        }
        if ($bookingId !== null) {
            $error = $document->save($bookingId, $in, $view, $full);
            // Les tapis sont rendus : une info refusée se corrige au bureau.
            $this->session->flash('tech_done', $this->dispatcher->settle($bookingId));
            if ($error !== null) {
                $this->session->flash('tech_error', $error . ' Prévenez le bureau : il corrigera la facture.');
            }
        }

        return $bookingId;
    }

    /** POST /tech/tapis/arret/{id}/absent */
    public function absent(Request $request): Response
    {
        $tech = $this->technician();
        $stop = $this->loadStop((int) $request->attribute('id'), (int) $tech['id']);
        if (($blocked = $this->guard($stop)) !== null) {
            return $blocked;
        }
        $reason = TechController::absentReason($request);
        if ($reason === null) {
            $this->session->flash('tech_error', 'Choisissez ce qui s\'est passé.');

            return Response::redirect('/tech/tapis/arret/' . (int) $stop['id']);
        }
        try {
            $this->rugs->markAbsent((int) $stop['id'], $this->session->userId(), (int) $tech['id'], $reason);
        } catch (ValidationException $e) {
            $this->session->flash('tech_error', $e->getMessage());

            return Response::redirect('/tech/tapis/arret/' . (int) $stop['id']);
        }
        $this->session->flash('tech_ok', 'Noté. Le bureau est prévenu et recontacte le client.');

        return Response::redirect('/tech/tapis/' . (int) $stop['tour_id']);
    }

    /** GET /tech/tapis/rdv/{job} : mesurer et emporter les tapis du rendez-vous. */
    public function visit(Request $request): Response
    {
        $tech = $this->technician();
        [$job, $order] = $this->loadVisit((int) $request->attribute('job'), (int) $tech['id']);
        $rugs = $this->rugs->rugs((int) $order['id']);

        return $this->view->render('tech/rug-visit', [
            'job' => $job,
            'order' => $order,
            'rugs' => $rugs,
            'pricing' => $this->rugs->pricing(),
            'collected' => $request->string('ok') !== '' ? explode(',', $request->string('ok')) : [],
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /** POST /tech/tapis/rdv/{job}/emporter */
    public function visitCollect(Request $request): Response
    {
        $tech = $this->technician();
        [$job, $order] = $this->loadVisit((int) $request->attribute('job'), (int) $tech['id']);
        $rugs = [];
        $photos = [];
        foreach ((array) $request->array('rug', []) as $rid => $in) {
            $rugs[(int) $rid] = (array) $in;
            $f = $request->file('photo_' . (int) $rid);
            if ($f !== null && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
                $photos[(int) $rid] = [(string) $f['tmp_name']];
            }
        }
        $extra = [];
        foreach ((array) $request->array('extra', []) as $k => $in) {
            $extra[(int) $k] = (array) $in;
            $f = $request->file('photo_new' . (int) $k);
            if ($f !== null && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
                $photos['new' . (int) $k] = [(string) $f['tmp_name']];
            }
        }
        try {
            $r = $this->rugs->collect((int) $order['id'], $rugs, $extra, $photos, $this->session->userId(), (int) $tech['id'], true);
        } catch (ValidationException $e) {
            $this->session->flash('tech_error', $e->getMessage());

            return Response::redirect('/tech/tapis/rdv/' . (int) $job['id']);
        }
        return Response::redirect('/tech/tapis/rdv/' . (int) $job['id'] . '?ok=' . rawurlencode(implode(',', $r['numbers'])));
    }

    /** POST /tech/tapis/rdv/{job}/pas-emporte */
    public function visitNotTaken(Request $request): Response
    {
        $tech = $this->technician();
        [$job, $order] = $this->loadVisit((int) $request->attribute('job'), (int) $tech['id']);
        $this->rugs->notTaken((int) $order['id'], $request->string('reason'), $request->string('detail'), $this->session->userId(), (int) $tech['id']);
        $this->session->flash('tech_ok', 'Noté : le bureau placera les tapis dans une tournée.');

        return Response::redirect('/tech/job/' . (int) $job['id']);
    }

    /** POST /tech/tapis/deposer : « J'ai déposé » les tapis cochés à l'atelier. */
    public function deposit(Request $request): Response
    {
        $tech = $this->technician();
        $ids = array_map('intval', (array) $request->array('rug_ids', []));
        $n = $ids === [] ? 0 : $this->rugs->deposit($ids, $this->session->userId(), (int) $tech['id']);
        if ($n === 0) {
            $this->session->flash('tech_error', 'Cochez les tapis que vous déposez.');
        } else {
            $this->session->flash('tech_ok', $n . ' tapis déposé' . ($n > 1 ? 's' : '') . ' à l\'atelier.');
        }
        $back = $request->string('back');

        return Response::redirect(str_starts_with($back, '/tech') && !str_starts_with($back, '//') ? $back : '/tech');
    }

    /**
     * Pourquoi le technicien ne peut pas encore agir sur une tournée : pas
     * validée par le bureau (les clients n'ont pas reçu leur heure) ou
     * prévue un autre jour. null : il peut agir.
     */
    public static function lockReason(string $tourStatus, string $tourDate, ?string $today = null): ?string
    {
        if (!in_array($tourStatus, ['validated', 'done'], true)) {
            return 'Tournée pas encore validée par le bureau : les clients n\'ont pas encore reçu leur heure de passage. '
                . 'Vous pourrez prendre et rendre les tapis dès qu\'elle sera validée.';
        }
        $today ??= \Keepnew\Support\Clock::toDisplay(\Keepnew\Support\Clock::nowUtc())->format('Y-m-d');
        if ($tourDate > $today) {
            return 'Cette tournée est prévue le ' . lcfirst(RugTourService::dayLabel($tourDate)) . ' : rien à noter avant ce jour-là.';
        }

        return null;
    }

    /** Action refusée (arrêt fait ou retiré, tournée pas validée) : retour à l'arrêt avec le motif. */
    private function guard(array $stop): ?Response
    {
        $why = $stop['status'] !== 'planned'
            ? ($stop['status'] === 'cancelled' && !RugService::wasEarly($stop) ? 'Ce client a été retiré de la tournée : ne passez pas chez lui.' : 'Cet arrêt est déjà terminé.')
            : self::lockReason((string) $stop['tour_status'], (string) $stop['tour_date']);
        if ($why === null) {
            return null;
        }
        $this->session->flash('tech_error', $why);

        return Response::redirect('/tech/tapis/arret/' . (int) $stop['id']);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function loadVisit(int $jobId, int $techId): array
    {
        $job = $this->db->selectOne(
            'SELECT j.*, c.first_name, c.last_name, c.company_name FROM jobs j
               JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id
              WHERE j.id = :id AND j.technician_id = :t',
            ['id' => $jobId, 't' => $techId],
        );
        $order = $job !== null ? $this->rugs->forVisit((int) $job['booking_id']) : null;
        if ($job === null || $order === null) {
            throw new NotFoundException('Rendez-vous introuvable.');
        }

        return [$job, $order];
    }

    /** @return array<string, mixed> */
    private function technician(): array
    {
        $userId = $this->session->userId();
        $tech = $userId !== null ? $this->db->selectOne('SELECT * FROM technicians WHERE user_id = :u', ['u' => $userId]) : null;
        if ($tech === null) {
            throw new HttpException(403, "Votre compte n'est rattaché à aucune fiche technicien.");
        }

        return $tech;
    }

    /** @return array<string, mixed> */
    private function loadStop(int $stopId, int $techId): array
    {
        $stop = $this->db->selectOne(
            'SELECT s.*, t.tour_date, t.window_from, t.window_to, t.status AS tour_status, t.technician_id AS tour_technician_id,
                    c.first_name, c.last_name, c.company_name, c.phone,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng, a.access_notes
               FROM rug_tour_stops s
               JOIN rug_tours t ON t.id = s.tour_id
               JOIN rug_orders o ON o.id = s.order_id
               JOIN customers c ON c.id = o.customer_id
               LEFT JOIN addresses a ON a.id = o.address_id
              WHERE s.id = :id',
            ['id' => $stopId],
        );
        if ($stop === null || ($stop['tour_technician_id'] !== null && (int) $stop['tour_technician_id'] !== $techId)) {
            throw new NotFoundException('Arrêt introuvable.');
        }

        return $stop;
    }
}
