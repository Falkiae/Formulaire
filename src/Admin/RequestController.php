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
use Keepnew\Request\QuotePdf;
use Keepnew\Request\QuoteService;
use Keepnew\Request\RequestService;

/**
 * Demandes (devis, terrasses, rappels) : liste par onglets, fiche avec suivi,
 * préparation et envoi du devis, demande prise par téléphone, planification.
 */
final class RequestController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly RequestService $requests,
        private readonly QuoteService $quotes,
        private readonly QuotePdf $pdf,
        private readonly NotificationService $notifications,
    ) {
    }

    /** GET /admin/demandes */
    public function index(Request $request): Response
    {
        if (!RequestService::enabled($this->db)) {
            return $this->missing();
        }
        $tab = $request->string('onglet', 'todo');
        if (!isset(RequestService::TABS[$tab])) {
            $tab = 'todo';
        }
        $kind = $request->string('type');
        if (!isset(RequestService::KINDS[$kind])) {
            $kind = '';
        }
        $q = $request->string('q');

        return $this->view->render('admin/requests', [
            'rows' => $this->requests->list($tab, $kind, $q),
            'tab' => $tab,
            'kind' => $kind,
            'q' => $q,
            'counts' => $this->requests->counts(),
            'can_edit' => $this->canEdit(),
            'flash' => $this->session->pullFlash('req_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** GET /admin/demande/{id} */
    public function show(Request $request): Response
    {
        if (!RequestService::enabled($this->db)) {
            return $this->missing();
        }
        $id = (int) $request->attribute('id');
        $r = $this->requests->find($id);
        if ($r === null) {
            throw new NotFoundException('Demande introuvable.');
        }
        $quotes = $this->quotes->allFor($id);
        $draft = null;
        foreach ($quotes as $q) {
            if ($q['status'] === 'draft') {
                $draft = $this->quotes->find((int) $q['id']);
                break;
            }
        }
        $latestFull = null;
        foreach ($quotes as $q) {
            if ($q['status'] !== 'draft') {
                $latestFull = $this->quotes->find((int) $q['id']);
                break;
            }
        }
        $booking = null;
        if ($r['booking_id'] !== null) {
            $booking = $this->db->selectOne(
                'SELECT b.id, b.reference, b.status, j.id AS job_id, j.scheduled_start, j.status AS job_status
                   FROM bookings b LEFT JOIN jobs j ON j.booking_id = b.id WHERE b.id = :id ORDER BY j.id LIMIT 1',
                ['id' => (int) $r['booking_id']],
            );
        }
        $services = $this->db->select('SELECT id, name FROM services WHERE is_active = 1 ORDER BY name');

        return $this->view->render('admin/request', [
            'r' => $r,
            'details' => RequestService::details($r),
            'photos' => $this->requests->photos($id),
            'events' => $this->requests->events($id),
            'history' => $r['customer_id'] !== null ? $this->requests->customerHistory((int) $r['customer_id'], $id) : null,
            'quotes' => $quotes,
            'draft' => $draft,
            'latest' => $latestFull,
            'booking' => $booking,
            'services' => $services,
            'valid_days' => $this->quotes->validDays(),
            'helper' => \Keepnew\Request\QuoteHelper::build($this->db, $r),
            'vat_bp' => $this->quotes->vatBp(),
            'v2' => QuoteService::v2($this->db),
            'log' => $this->notifications->entityLog('request', $id),
            'can_edit' => $this->canEdit(),
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('req_ok'),
            'error' => $this->session->pullFlash('req_error'),
            'old' => $this->session->pullFlash('req_old') ?? [],
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** GET /admin/demandes/nouvelle */
    public function createForm(Request $request): Response
    {
        if (!RequestService::enabled($this->db)) {
            return $this->missing();
        }
        $customer = null;
        $cid = $request->int('client');
        if ($cid > 0) {
            $customer = $this->db->selectOne(
                'SELECT id, first_name, last_name, company_name, email, phone FROM customers WHERE id = :id AND anonymized_at IS NULL',
                ['id' => $cid],
            );
        }

        return $this->view->render('admin/request-new', [
            'services' => $this->db->select('SELECT id, name FROM services WHERE is_active = 1 ORDER BY name'),
            'customer' => $customer,
            'csrf' => $this->csrf->field(),
            'errors' => $this->session->pullFlash('req_errors') ?? [],
            'old' => $this->session->pullFlash('req_old') ?? [],
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** POST /admin/demandes */
    public function create(Request $request): Response
    {
        $in = [
            'kind' => $request->string('kind', 'quote'),
            'service_id' => $request->int('service_id'),
            'title' => $request->string('title'),
            'message' => $request->string('message'),
            'estimate_cents' => $request->string('estimate') !== '' ? QuoteService::parseEuros($request->string('estimate')) : null,
            'source' => 'phone',
            'customer_id' => $request->int('customer_id'),
            'customer' => [
                'first_name' => $request->string('first_name'),
                'last_name' => $request->string('last_name'),
                'company_name' => $request->string('company_name'),
                'vat_number' => $request->string('vat_number'),
                'email' => $request->string('email'),
                'phone' => $request->string('phone'),
            ],
            'city' => $request->string('city'),
        ];
        if ($request->string('street') !== '' || $request->string('postal_code') !== '') {
            $in['address'] = [
                'street' => $request->string('street'),
                'number' => $request->string('number'),
                'postal_code' => $request->string('postal_code'),
                'city' => $request->string('city'),
            ];
        }
        $files = [];
        foreach ($this->uploadedPhotos($request) as $tmp) {
            $files[] = $tmp;
        }
        try {
            $id = $this->requests->create($in, $this->session->userId(), $files);
        } catch (ValidationException $e) {
            $this->session->flash('req_errors', $e->errors());
            $this->session->flash('req_old', $request->all());

            return Response::redirect('/admin/demandes/nouvelle');
        }
        // E-mail « demande bien reçue » seulement si l'équipe le souhaite.
        if ($request->bool('notify')) {
            $this->notifications->triggerEntity('request', 'request_received', $id);
        }
        $this->session->flash('req_ok', 'Demande enregistrée.');

        return Response::redirect('/admin/demande/' . $id);
    }

    /** POST /admin/demande/{id}/devis — prépare (ou rouvre) le brouillon. */
    public function draft(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $this->quotes->draftFor($id, $this->session->userId());

        return Response::redirect('/admin/demande/' . $id . '#devis');
    }

    /** POST /admin/demande/{id}/devis/{quote} — enregistre, aperçu ou envoi. */
    public function saveQuote(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $quoteId = (int) $request->attribute('quote');
        $quote = $this->quotes->find($quoteId);
        if ($quote === null || (int) $quote['request_id'] !== $id) {
            throw new NotFoundException('Devis introuvable.');
        }
        $labels = $request->array('label');
        $qty = $request->array('qty');
        $price = $request->array('price');
        $option = $request->array('option');
        $lines = [];
        foreach ($labels as $i => $label) {
            $lines[] = [
                'label' => is_scalar($label) ? (string) $label : '',
                'quantity' => is_scalar($qty[$i] ?? null) ? (string) $qty[$i] : '1',
                'price' => is_scalar($price[$i] ?? null) ? (string) $price[$i] : '',
                'option' => is_scalar($option[$i] ?? null) ? (int) $option[$i] : 0,
            ];
        }
        $optLabels = $request->string('opt_on') === '1'
            ? array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', array_slice($request->array('opt_label'), 0, 2))
            : [];
        $action = $request->string('action', 'save');
        try {
            $this->quotes->saveDraft(
                $quoteId,
                $lines,
                $this->minutes($request->string('duration')),
                $request->string('note'),
                $request->string('valid_until') ?: null,
                ['prices_ht' => $request->string('prices_ht') === '1', 'options' => $optLabels, 'recommended' => (int) $request->string('opt_rec')],
            );
            if ($action === 'send') {
                $number = $this->quotes->send($quoteId, $this->notifications, $this->session->userId());
                $this->session->flash('req_ok', 'Devis ' . $number . ' envoyé au client.');

                return Response::redirect('/admin/demande/' . $id);
            }
        } catch (ValidationException $e) {
            $this->session->flash('req_error', $e->getMessage());

            return Response::redirect('/admin/demande/' . $id . '#devis');
        }
        if ($action === 'preview') {
            return Response::redirect('/admin/demande/' . $id . '/devis/' . $quoteId . '/pdf');
        }
        $this->session->flash('req_ok', 'Brouillon enregistré.');

        return Response::redirect('/admin/demande/' . $id . '#devis');
    }

    /** POST /admin/demande/{id}/devis/{quote}/reviser */
    public function revise(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $quote = $this->quotes->find((int) $request->attribute('quote'));
        if ($quote === null || (int) $quote['request_id'] !== $id) {
            throw new NotFoundException('Devis introuvable.');
        }
        $this->quotes->revise((int) $quote['id'], $this->session->userId());
        $this->session->flash('req_ok', 'Nouveau brouillon préparé à partir du devis ' . $quote['number'] . '.');

        return Response::redirect('/admin/demande/' . $id . '#devis');
    }

    /** GET /admin/demande/{id}/devis/{quote}/pdf */
    public function pdf(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $quote = $this->quotes->find((int) $request->attribute('quote'));
        if ($quote === null || (int) $quote['request_id'] !== $id) {
            throw new NotFoundException('Devis introuvable.');
        }
        $file = $this->pdf->render((int) $quote['id']);
        if ($file === null) {
            throw new NotFoundException('Devis introuvable.');
        }

        return Response::html($file['content'])
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="' . $file['name'] . '"');
    }

    /** POST /admin/demande/{id}/appel */
    public function call(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $this->requests->logCall($id, $request->string('note'), $this->session->userId());
        if ($request->string('status') === 'to_schedule') {
            $this->requests->setStatus($id, 'to_schedule');
        }
        $this->session->flash('req_ok', 'Appel noté.');

        return Response::redirect('/admin/demande/' . $id);
    }

    /** POST /admin/demande/{id}/note */
    public function note(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $this->requests->setNote($id, $request->string('internal_note'));
        $this->session->flash('req_ok', 'Note enregistrée.');

        return Response::redirect('/admin/demande/' . $id);
    }

    /** POST /admin/demande/{id}/classer */
    public function close(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $this->requests->close($id, $request->string('reason'), $this->session->userId());
        $this->session->flash('req_ok', 'Demande classée sans suite.');

        return Response::redirect('/admin/demandes');
    }

    /** POST /admin/demande/{id}/rouvrir */
    public function reopen(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $this->requests->reopen($id, $this->session->userId());
        $this->session->flash('req_ok', 'Demande rouverte.');

        return Response::redirect('/admin/demande/' . $id);
    }

    /** POST /admin/demande/{id}/repondre — réponse par e-mail à un message. */
    public function reply(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $r = (array) $this->requests->find($id);
        if (trim((string) $r['email']) === '') {
            $this->session->flash('req_error', 'Ce client n\'a pas d\'adresse e-mail : appelez-le ou ajoutez l\'e-mail sur sa fiche.');

            return Response::redirect('/admin/demande/' . $id);
        }
        try {
            $this->requests->saveReply($id, $request->string('reply'), $this->session->userId());
        } catch (ValidationException $e) {
            $this->session->flash('req_error', $e->getMessage());

            return Response::redirect('/admin/demande/' . $id);
        }
        $this->notifications->triggerEntity('request', 'request_reply', $id);
        $last = $this->notifications->entityLog('request', $id)[0] ?? null;
        $sent = $last !== null && $last['event_key'] === 'request_reply' && $last['status'] === 'sent';
        if (!$sent) {
            $why = $last !== null && $last['event_key'] === 'request_reply' ? (string) ($last['error'] ?? '') : 'le message « Demande : réponse de l\'équipe » est désactivé ou absent (migration 024)';
            $this->session->flash('req_error', 'La réponse n\'est pas partie' . ($why !== '' ? ' : ' . $why : '') . '. Le texte est gardé dans le suivi.');

            return Response::redirect('/admin/demande/' . $id);
        }
        if ($request->string('mark_handled') === '1') {
            $this->requests->setMessageStatus($id, 'handled', $this->session->userId());
        }
        $this->session->flash('req_ok', 'Réponse envoyée à ' . $r['email'] . '.');

        return Response::redirect('/admin/demande/' . $id);
    }

    /** POST /admin/demande/{id}/statut — À traiter, Traité, Archivé (messages). */
    public function messageStatus(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $status = $request->string('status');
        $this->requests->setMessageStatus($id, $status, $this->session->userId());
        $this->session->flash('req_ok', 'Message : ' . (RequestService::MESSAGE_STATUSES[$status] ?? 'statut inchangé') . '.');

        return Response::redirect($status === 'new' ? '/admin/demande/' . $id : '/admin/demandes');
    }

    /** POST /admin/demande/{id}/transformer — le message devient une demande de devis. */
    public function convert(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $this->requests->convertToQuote($id, $this->session->userId());
        $this->quotes->draftFor($id, $this->session->userId());
        $this->session->flash('req_ok', 'Le message est devenu une demande de devis : complétez le brouillon ci-dessous.');

        return Response::redirect('/admin/demande/' . $id . '#devis');
    }

    /** POST /admin/demande/{id}/planifier — crée la prestation, date fixée ensuite. */
    public function schedule(Request $request): Response
    {
        $id = $this->requireRequest($request);
        $r = $this->requests->find($id);
        $serviceId = $request->int('service_id') ?: (int) ($r['service_id'] ?? 0);
        $quote = null;
        foreach ($this->quotes->allFor($id) as $q) {
            if ($q['status'] === 'accepted') {
                $quote = $this->quotes->find((int) $q['id']);
                break;
            }
        }
        try {
            $res = $this->requests->schedule($id, $serviceId, $quote, $this->session->userId(), [
                'street' => $request->string('street'),
                'number' => $request->string('number'),
                'postal_code' => $request->string('postal_code'),
                'city' => $request->string('city'),
            ]);
        } catch (ValidationException $e) {
            $this->session->flash('req_error', $e->getMessage());

            return Response::redirect('/admin/demande/' . $id);
        }
        $this->session->flash('job_ok', 'Prestation créée depuis la demande : choisissez la date convenue par téléphone.');

        return Response::redirect('/admin/job/' . (int) $res['job_id']);
    }

    /** GET /admin/demande/photo/{id} */
    public function photo(Request $request): Response
    {
        $p = $this->requests->photo((int) $request->attribute('id'));
        $root = dirname(__DIR__, 2) . '/storage/uploads/';
        $path = $p !== null ? realpath($root . $p['path']) : false;
        if ($path === false || !str_starts_with($path, realpath($root) . '/') || !is_file($path)) {
            throw new NotFoundException('Photo introuvable.');
        }

        return Response::html((string) file_get_contents($path))
            ->withHeader('Content-Type', 'image/jpeg')
            ->withHeader('Cache-Control', 'private, max-age=86400');
    }

    // ---------------------------------------------------------------------------

    private function requireRequest(Request $request): int
    {
        $id = (int) $request->attribute('id');
        if ($this->requests->find($id) === null) {
            throw new NotFoundException('Demande introuvable.');
        }

        return $id;
    }

    /** « 1 h 30 », « 90 », « 1h30 » → minutes. */
    private function minutes(string $raw): int
    {
        $raw = strtolower(str_replace(' ', '', $raw));
        if ($raw === '') {
            return 0;
        }
        if (preg_match('/^(\d+)h(\d{0,2})/', $raw, $m)) {
            return (int) $m[1] * 60 + (int) ($m[2] ?: 0);
        }

        return max(0, (int) $raw);
    }

    /** @return list<string> fichiers temporaires valides (photos jointes) */
    private function uploadedPhotos(Request $request): array
    {
        $out = [];
        for ($i = 1; $i <= 5; $i++) {
            $f = $request->file('photo' . $i);
            if ($f !== null && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
                $out[] = (string) $f['tmp_name'];
            }
        }

        return $out;
    }

    private function canEdit(): bool
    {
        return in_array((string) $this->session->get('user_role', ''), ['admin', 'dispatcher'], true);
    }

    private function missing(): Response
    {
        return $this->view->render('admin/requests', [
            'missing' => true,
            'rows' => [], 'tab' => 'todo', 'kind' => '', 'q' => '', 'counts' => [], 'can_edit' => false,
            'flash' => null, 'user_name' => $this->session->get('user_name'),
        ]);
    }
}
