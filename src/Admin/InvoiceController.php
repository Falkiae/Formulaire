<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Invoice\AccountableBridge;
use Keepnew\Invoice\InvoiceDispatcher;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\FullInvoiceRule;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Invoice\JournalExporter;
use Keepnew\Invoice\MonthlyPdfArchive;
use Keepnew\Invoice\TicketRecap;
use Keepnew\Invoice\UblGenerator;
use Keepnew\Notification\NotificationService;
use Keepnew\Receipts\ReceiptJournal;
use Keepnew\Support\Clock;

/**
 * Factures : brouillons à relire, à facturer, factures émises et leur
 * paiement, PDF (envoyé au client par e-mail à l'émission), export UBL (Peppol) et journal des
 * recettes pour le comptable.
 */
final class InvoiceController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly InvoiceService $invoices,
        private readonly UblGenerator $ubl,
        private readonly JournalExporter $journal,
        private readonly FinanceService $finance,
        private readonly InvoicePdf $pdf,
        private readonly NotificationService $notifications,
        private readonly AccountableBridge $accountable,
        private readonly InvoiceDispatcher $dispatcher,
        private readonly ?\Keepnew\Invoice\PaymentCorrection $paymentFix = null,
    ) {
    }

    public function index(Request $request): Response
    {
        // Même piège que la liste clients : un LIMIT muet laissait croire que
        // tout était affiché. On pagine, et on dit combien il y en a.
        $perPage = 25;
        $q = trim($request->string('q'));
        $filter = $request->string('filtre');
        $filter = FinanceService::FILTER_ALIASES[$filter] ?? $filter;
        if (!array_key_exists($filter, FinanceService::FILTERS)) {
            $filter = 'toutes';
        }
        $type = $request->string('type');
        if (!array_key_exists($type, FinanceService::TYPES)) {
            $type = '';
        }
        $page = max(1, $request->int('page', 1));
        $list = $this->finance->invoices($q, $filter, $perPage, ($page - 1) * $perPage, $type);
        $pages = max(1, (int) ceil($list['total'] / $perPage));
        if ($page > $pages) {
            $page = $pages;
            $list = $this->finance->invoices($q, $filter, $perPage, ($page - 1) * $perPage, $type);
        }

        $receiptsStart = ReceiptJournal::startDate($this->db);
        $months = [];
        $cursor = Clock::toDisplay(Clock::nowUtc())->modify('first day of this month');
        for ($i = 0; $i < 13; $i++) {
            $months[] = $cursor->format('Y-m');
            $cursor = $cursor->modify('-1 month');
        }

        return $this->view->render('admin/invoice/index', [
            'cash_holders' => \Keepnew\Cash\CashService::holderChoices($this->db),
            'csrf' => $this->csrf->field(),
            'kpis' => $this->finance->invoiceKpis(),
            'to_invoice' => $this->finance->toInvoice(),
            'drafts' => $this->finance->drafts(),
            'invoices' => $list['rows'],
            'counts' => $list['counts'],
            'months' => $list['months'],
            'total' => $list['total'],
            'per_page' => $perPage,
            'type' => $type,
            'q' => $q,
            'filter' => $filter,
            'page' => $page,
            'pages' => $pages,
            'export_months' => $months,
            // Récap mensuel : seulement les mois d'avant « Recettes ».
            'recap_months' => array_values(array_filter($months, static fn (string $ym): bool => $receiptsStart === null || $ym . '-01' < $receiptsStart)),
            'receipts_start' => $receiptsStart,
            'address_missing' => trim((string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'company.address'") ?? '')) === '',
            'accountable_on' => InvoiceService::accountableEnabled($this->db),
            'user_name' => $this->session->get('user_name'),
            'flash' => $this->session->pullFlash('inv_ok'),
            'error' => $this->session->pullFlash('inv_error'),
        ]);
    }

    /**
     * POST /admin/factures/commande/{bookingId} — prépare le brouillon de
     * facture d'une prestation terminée et l'ouvre.
     */
    public function generate(Request $request): Response
    {
        $bookingId = (int) $request->attribute('bookingId');
        $status = $this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($status !== 'completed') {
            $this->session->flash('inv_error', 'Seule une prestation terminée peut être facturée.');

            return Response::redirect('/admin/factures');
        }
        $invoice = $this->invoices->draftFromBooking($bookingId);
        if ($invoice['status'] === InvoiceService::NOT_NEEDED) {
            $this->session->flash('inv_ok', 'Passage inclus dans l\'abonnement : rien à facturer.');

            return Response::redirect('/admin/factures');
        }
        if ($invoice['status'] !== 'draft') {
            $this->session->flash('inv_ok', 'Facture ' . $invoice['number'] . ' déjà émise.');

            return Response::redirect('/admin/factures');
        }

        return Response::redirect('/admin/factures/' . (int) $invoice['id'] . '/brouillon');
    }

    /**
     * GET /admin/factures/{id}/brouillon — relire et modifier la facture
     * avant de l'émettre : « Facturé à », lignes, TVA, mention, aperçu PDF.
     */
    public function draft(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $invoice = $this->invoices->find($id);
        if ($invoice === null) {
            throw new NotFoundException('Facture introuvable.');
        }
        if ($invoice['status'] !== 'draft') {
            $this->session->flash('inv_ok', 'La facture ' . $invoice['number'] . ' est émise : elle ne se modifie plus (corrigez-la par une note de crédit).');

            return Response::redirect('/admin/factures');
        }
        $bookingId = $invoice['booking_id'] !== null ? (int) $invoice['booking_id'] : 0;
        $customer = $this->db->selectOne('SELECT id, first_name, last_name, company_name, email FROM customers WHERE id = :id', ['id' => (int) $invoice['customer_id']]) ?? [];
        $payment = $bookingId > 0
            ? $this->db->selectOne("SELECT method, status, amount_cents FROM payments WHERE booking_id = :b AND status IN ('paid', 'pending') ORDER BY status = 'paid' DESC, id DESC LIMIT 1", ['b' => $bookingId])
            : null;
        $kind = InvoiceService::kindFor($this->db, $invoice);
        $accountableOn = InvoiceService::accountableEnabled($this->db);
        $clientEmail = trim((string) ($invoice['bill_email'] ?? '')) !== '' ? (string) $invoice['bill_email'] : (string) ($customer['email'] ?? '');

        return $this->view->render('admin/invoice/draft', [
            'csrf' => $this->csrf->field(),
            'invoice' => $invoice,
            'lines' => $this->invoices->lines($id),
            'customer' => $customer,
            'job_id' => $bookingId > 0 ? $this->db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b', ['b' => $bookingId]) : null,
            'booking' => $bookingId > 0 ? $this->db->selectOne('SELECT reference, total_cents FROM bookings WHERE id = :id', ['id' => $bookingId]) : null,
            'service_date' => $bookingId > 0 ? $this->db->scalar('SELECT MIN(scheduled_start) FROM jobs WHERE booking_id = :b', ['b' => $bookingId]) : null,
            'payment' => $payment,
            'kind' => $kind,
            'next_numbers' => ['F' => InvoiceService::peekNumber($this->db, 'F'), 'T' => InvoiceService::peekNumber($this->db, 'T')],
            'threshold' => InvoiceService::threshold($this->db),
            'always_invoice' => FullInvoiceRule::forBooking($this->db, $bookingId),
            'accountable_on' => $accountableOn,
            'client_email' => $clientEmail,
            'vat_rates' => InvoiceService::VAT_RATES,
            'form' => $this->session->pullFlash('draft_form'),
            'user_name' => $this->session->get('user_name'),
            'flash' => $this->session->pullFlash('inv_ok'),
            'error' => $this->session->pullFlash('inv_error'),
        ]);
    }

    /**
     * POST /admin/factures/{id}/brouillon — enregistre le brouillon ; selon
     * `action` : « emettre » l'émet et l'envoie, « reprendre » repart de la
     * prestation.
     */
    public function saveDraft(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $invoice = $this->invoices->find($id);
        if ($invoice === null) {
            throw new NotFoundException('Facture introuvable.');
        }
        $back = '/admin/factures/' . $id . '/brouillon';
        $action = $request->string('action');
        if ($action === 'reprendre') {
            $this->invoices->refreshDraft($id);
            $this->session->flash('inv_ok', 'Lignes, montants et « Facturé à » repris de la prestation.');

            return Response::redirect($back);
        }

        $in = [];
        foreach (['bill_kind', 'bill_name', 'bill_contact', 'bill_vat', 'bill_address', 'bill_email', 'bill_full', 'note', 'vat_rate_bp'] as $k) {
            $in[$k] = $request->string($k);
        }
        $lines = [];
        $desc = $request->array('line_description');
        $qty = $request->array('line_quantity');
        $price = $request->array('line_price');
        foreach ($desc as $i => $d) {
            $lines[] = ['description' => (string) $d, 'quantity' => (string) ($qty[$i] ?? ''), 'unit_ttc' => (string) ($price[$i] ?? '')];
        }
        $in['lines'] = $lines;

        $error = $this->invoices->updateDraft($id, $in);
        if ($error !== null) {
            $this->session->flash('inv_error', $error);
            // Ce qui a été tapé est gardé : rien n'est perdu.
            $this->session->flash('draft_form', $in);

            return Response::redirect($back);
        }
        if ($action === 'apercu') {
            // « Aperçu PDF » s'ouvre dans un nouvel onglet : enregistrer, puis
            // montrer le PDF du brouillon tel qu'il vient d'être enregistré.
            return Response::redirect('/admin/factures/' . $id . '?v=' . time());
        }
        if ($action !== 'emettre') {
            $this->session->flash('inv_ok', 'Brouillon enregistré.');

            return Response::redirect($back);
        }
        if (InvoiceService::lacksVat($this->invoices->find($id) ?? []) && !$request->bool('no_vat')) {
            $this->session->flash('inv_error', 'Facture pas encore émise : il manque le n° de TVA de l\'entreprise. Ajoutez-le, ou cochez « Ce client n\'a pas de n° de TVA ».');

            return Response::redirect($back);
        }

        try {
            $issued = $this->invoices->issue($id);
        } catch (\DomainException $e) {
            $this->session->flash('inv_error', $e->getMessage());

            return Response::redirect($back);
        }
        $this->session->flash('inv_ok', empty($issued['just_created'])
            ? 'Facture ' . $issued['number'] . ' déjà émise.'
            : $this->dispatcher->afterIssue($issued, $request->bool('email_client')));
        $jobId = $issued['booking_id'] !== null ? $this->db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b', ['b' => (int) $issued['booking_id']]) : null;
        $to = $request->string('back');

        return Response::redirect($to === 'job' && $jobId !== null ? '/admin/job/' . (int) $jobId : '/admin/factures');
    }

    /**
     * POST /admin/factures/{id}/brouillon/supprimer — supprime le brouillon ;
     * la prestation revient dans « À émettre ».
     */
    public function deleteDraft(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $this->session->flash('inv_ok', $this->invoices->deleteDraft($id)
            ? 'Brouillon supprimé : la prestation attend dans « À émettre ».'
            : 'Cette facture est émise : elle ne se supprime pas.');

        return Response::redirect('/admin/factures');
    }

    /**
     * POST /admin/factures/{id}/payee — le bureau pointe un paiement reçu.
     */
    public function markPaid(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $method = $request->string('method');
        $number = (string) ($this->db->scalar('SELECT number FROM invoices WHERE id = :id', ['id' => $id]) ?? '');
        if ($this->finance->markPaid($id, $method, $this->session->userId(), $request->int('cash_holder') > 0 ? $request->int('cash_holder') : null)) {
            $label = FinanceService::MARK_METHODS[$method] ?? 'Virement';
            $this->session->flash('inv_ok', 'Facture ' . $number . ' marquée payée (' . ($method === 'qr' ? $label : mb_strtolower($label)) . ').');
        } else {
            $this->session->flash('inv_error', 'Cette facture ne peut pas être marquée payée.');
        }
        $back = $request->string('back');

        return Response::redirect(str_starts_with($back, '/admin/factures') ? $back : '/admin/factures');
    }

    /** GET /admin/factures/{id}/paiement — la fenêtre « Corriger le paiement ». */
    public function paymentFixForm(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = $this->paymentFix?->bookingOf($id);
        $fix = $this->paymentFix?->screen($bookingId, $bookingId === null ? $id : null);
        if ($fix === null) {
            throw new NotFoundException('Aucun paiement à corriger.');
        }

        return Response::html($this->view->capture('admin/_payment_fix', [
            'fix' => $fix, 'action' => "/admin/factures/{$id}/paiement", 'back' => $request->string('back'), 'csrf' => $this->csrf->field(),
        ]));
    }

    /** POST /admin/factures/{id}/paiement */
    public function paymentFix(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        if ($this->paymentFix === null) {
            throw new NotFoundException('Facture introuvable.');
        }
        $bookingId = $this->paymentFix->bookingOf($id);
        try {
            $r = $this->paymentFix->apply($bookingId, $bookingId === null ? $id : null, \Keepnew\Invoice\PaymentCorrection::read($request), $this->session->userId());
            $this->session->flash('inv_ok', $r['message']);
        } catch (\DomainException $e) {
            $this->session->flash('inv_error', $e->getMessage());
        }
        $back = $request->string('back');

        return Response::redirect(str_starts_with($back, '/admin/factures') ? $back : '/admin/factures');
    }

    /**
     * POST /admin/factures/{id}/envoyer — renvoie la facture (PDF joint) au client.
     */
    public function resend(Request $request): Response
    {
        $invoice = $this->invoices->find((int) $request->attribute('id'));
        if ($invoice === null || $invoice['booking_id'] === null) {
            throw new NotFoundException('Facture introuvable.');
        }
        if ($invoice['status'] === 'draft') {
            return Response::redirect('/admin/factures/' . (int) $invoice['id'] . '/brouillon');
        }
        $isCredit = $invoice['invoice_type'] === 'credit_note';
        if (!$isCredit && in_array($invoice['status'], ['credited', 'cancelled'], true)) {
            $this->session->flash('inv_error', 'La facture ' . $invoice['number'] . ' est annulée : elle ne se renvoie plus.');

            return Response::redirect('/admin/factures');
        }
        $what = $isCredit ? 'Note de crédit ' : 'Facture ';
        if ((int) ($invoice['client_via_accountable'] ?? 0) === 1) {
            $this->session->flash('inv_error', $what . $invoice['number'] . ' : elle s\'envoie au client depuis Accountable.');

            return Response::redirect('/admin/factures');
        }
        $outcome = $this->dispatcher->sendToClient((int) $invoice['booking_id'], $isCredit ? NotificationService::CREDIT_NOTE_ISSUED : NotificationService::INVOICE_ISSUED);
        if ($outcome['status'] === 'sent') {
            $this->session->flash('inv_ok', $what . $invoice['number'] . ' envoyée à ' . $outcome['recipient'] . '.');
        } else {
            $this->session->flash('inv_error', $what . $invoice['number'] . ' non envoyée'
                . ($outcome['error'] !== '' ? ' : ' . $outcome['error'] : '.'));
        }
        $back = $request->string('back');

        return Response::redirect(str_starts_with($back, '/admin/factures') ? $back : '/admin/factures');
    }

    /**
     * POST /admin/factures/{id}/accountable — (r)envoie le PDF à Accountable.
     */
    public function creditAlone(Request $request): Response
    {
        $invoice = $this->invoices->find((int) $request->attribute('id'));
        if ($invoice === null || $invoice['booking_id'] !== null) {
            // Avec une prestation, la note de crédit se fait depuis sa fiche.
            throw new NotFoundException('Facture introuvable.');
        }
        try {
            $credit = $this->invoices->creditNote((int) $invoice['id'], 'Émise par erreur');
            $this->session->flash('inv_ok', 'Note de crédit ' . $credit['number'] . ' créée : ' . $invoice['number'] . ' est annulée.' . $this->accountable->afterIssue($credit));
        } catch (\DomainException $e) {
            $this->session->flash('inv_error', $e->getMessage());
        }
        $back = $request->string('back');

        return Response::redirect(str_starts_with($back, '/admin/factures') ? $back : '/admin/factures');
    }

    public function pushAccountable(Request $request): Response
    {
        $invoice = $this->invoices->find((int) $request->attribute('id'));
        if ($invoice === null) {
            throw new NotFoundException('Facture introuvable.');
        }
        $result = $this->accountable->push((int) $invoice['id']);
        $what = ($invoice['invoice_type'] === 'credit_note' ? 'Note de crédit ' : 'Facture ') . $invoice['number'];
        $this->session->flash($result['ok'] ? 'inv_ok' : 'inv_error', $what . ($result['ok']
            ? ' envoyée à Accountable (« Factures à valider » dans quelques minutes).'
            : ' non envoyée à Accountable : ' . $result['message']));
        $back = $request->string('back');

        return Response::redirect(str_starts_with($back, '/admin/factures') ? $back : '/admin/factures');
    }

    /**
     * GET /admin/factures/{id} — le PDF de la facture, tel que le client le reçoit.
     */
    public function show(Request $request): Response
    {
        $pdf = $this->pdf->render((int) $request->attribute('id'));
        if ($pdf === null) {
            throw new NotFoundException('Facture introuvable.');
        }

        return Response::html($pdf['content'])
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="' . $pdf['name'] . '"')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * GET /admin/factures/{id}/ubl — télécharge l'UBL BIS 3.0 (B2B / Peppol).
     */
    public function ubl(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $invoice = $this->invoices->find($id);
        if ($invoice === null) {
            throw new NotFoundException('Facture introuvable.');
        }
        $customer = $this->db->selectOne('SELECT * FROM customers WHERE id = :id', ['id' => (int) $invoice['customer_id']]);

        $supplier = [
            'name' => (string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key`='company.name'") ?? 'Keepnew SRL'),
            'vat' => (string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key`='company.vat'") ?? 'BE1009875116'),
        ];
        // La copie « Facturé à » de la facture fait foi ; la fiche client
        // seulement pour les factures émises avant qu'elle existe.
        $customerParty = !empty($invoice['bill_name'])
            ? ['name' => (string) $invoice['bill_name'], 'vat' => (string) ($invoice['bill_vat'] ?? '')]
            : [
                'name' => $customer['company_name'] ?: trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')),
                'vat' => $customer['vat_number'] ?? '',
            ];

        if ($invoice['invoice_type'] === 'credit_note' && $invoice['credits_invoice_id'] !== null) {
            $invoice['credits_number'] = $this->db->scalar('SELECT number FROM invoices WHERE id = :id', ['id' => (int) $invoice['credits_invoice_id']]);
        }
        $xml = $this->ubl->generate($invoice, $supplier, $customerParty, $this->invoices->lines($id));

        // Marque l'export Peppol comme envoyé (le hook d'access point serait ici).
        $this->db->run("UPDATE invoices SET peppol_status = CASE WHEN peppol_status='pending' THEN 'sent' ELSE peppol_status END, peppol_sent_at = UTC_TIMESTAMP() WHERE id = :id", ['id' => $id]);

        return Response::html($xml)
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . ($invoice['invoice_type'] === 'credit_note' ? 'note-de-credit-' : 'facture-') . InvoiceService::fileSafe((string) $invoice['number']) . '.xml"');
    }

    /**
     * GET /admin/factures/recap-tickets?mois=AAAA-MM&format=pdf|csv — récap
     * mensuel des tickets, pour les mois d'avant « Recettes ».
     */
    public function ticketRecap(Request $request): Response
    {
        $month = $request->string('mois');
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw new NotFoundException('Mois invalide.');
        }
        $recap = new TicketRecap($this->db);
        if ($request->string('format') === 'csv') {
            return Response::html($recap->csv($month))
                ->withHeader('Content-Type', 'text/csv; charset=utf-8')
                ->withHeader('Content-Disposition', 'attachment; filename="recap-tickets-' . $month . '.csv"');
        }

        return Response::html($recap->pdf($month))
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="recap-tickets-' . $month . '.pdf"')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * GET /admin/factures/pdf-du-mois?mois=AAAA-MM&serie=F|T|NC — les PDF des
     * factures émises dans le mois, dans un ZIP (un dossier par série).
     */
    public function monthlyPdfs(Request $request): Response
    {
        $month = $request->string('mois');
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw new NotFoundException('Mois invalide.');
        }
        $series = $request->string('serie');
        $series = array_key_exists($series, MonthlyPdfArchive::SERIES) ? $series : '';
        $archive = new MonthlyPdfArchive($this->db, $this->pdf);
        try {
            $zip = $archive->build($month, $series);
        } catch (\RuntimeException $e) {
            $this->session->flash('inv_error', 'Téléchargement impossible : ' . $e->getMessage());

            return Response::redirect('/admin/factures');
        }
        if ($zip === null) {
            $this->session->flash('inv_error', 'Aucune facture émise en ' . TicketRecap::monthLabel($month) . ($series !== '' ? ' dans « ' . MonthlyPdfArchive::SERIES[$series][1] . ' »' : '') . '.');

            return Response::redirect('/admin/factures');
        }
        $content = (string) file_get_contents($zip['path']);
        @unlink($zip['path']);

        return Response::html($content)
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $zip['name'] . '"')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * GET /admin/factures/journal?from=&to= — liste des factures et tickets (CSV).
     */
    public function journal(Request $request): Response
    {
        $month = $request->string('mois');
        if (preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            $first = new \DateTimeImmutable($month . '-01');
            $from = $first->format('Y-m-d');
            $to = $first->modify('last day of this month')->format('Y-m-d');
        } else {
            $from = $request->string('from') ?: Clock::format(Clock::nowUtc()->modify('-1 month'), 'Y-m-d');
            $to = $request->string('to') ?: Clock::format(Clock::nowUtc(), 'Y-m-d');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1) {
            throw new NotFoundException('Période invalide.');
        }
        $series = $request->string('serie');
        $series = array_key_exists($series, InvoiceService::SERIES) ? $series : '';
        $csv = $this->journal->csv($from, $to, $series);

        return Response::html($csv)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="factures-et-tickets-' . ($series !== '' ? $series . '-' : '') . $from . '_' . $to . '.csv"');
    }

}
