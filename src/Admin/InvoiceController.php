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
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Invoice\JournalExporter;
use Keepnew\Invoice\TicketRecap;
use Keepnew\Invoice\UblGenerator;
use Keepnew\Notification\NotificationService;
use Keepnew\Support\Clock;

/**
 * Factures : à facturer, factures émises et leur paiement, PDF (envoyé au
 * client par e-mail dès sa création), export UBL (Peppol) et journal des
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
    ) {
    }

    public function index(Request $request): Response
    {
        // Même piège que la liste clients : un LIMIT muet laissait croire que
        // tout était affiché. On pagine, et on dit combien il y en a.
        $perPage = 50;
        $q = trim($request->string('q'));
        $filter = $request->string('filtre');
        if (!array_key_exists($filter, FinanceService::FILTERS)) {
            $filter = 'toutes';
        }
        $page = max(1, $request->int('page', 1));
        $list = $this->finance->invoices($q, $filter, $perPage, ($page - 1) * $perPage);
        $pages = max(1, (int) ceil($list['total'] / $perPage));
        if ($page > $pages) {
            $page = $pages;
            $list = $this->finance->invoices($q, $filter, $perPage, ($page - 1) * $perPage);
        }

        $months = [];
        $cursor = Clock::toDisplay(Clock::nowUtc())->modify('first day of this month');
        for ($i = 0; $i < 13; $i++) {
            $months[] = $cursor->format('Y-m');
            $cursor = $cursor->modify('-1 month');
        }

        return $this->view->render('admin/invoice/index', [
            'csrf' => $this->csrf->field(),
            'kpis' => $this->finance->invoiceKpis(),
            'to_invoice' => $this->finance->toInvoice(),
            'invoices' => $list['rows'],
            'counts' => $list['counts'],
            'total' => $list['total'],
            'q' => $q,
            'filter' => $filter,
            'page' => $page,
            'pages' => $pages,
            'export_months' => $months,
            'address_missing' => trim((string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'company.address'") ?? '')) === '',
            'accountable_on' => InvoiceService::accountableEnabled($this->db),
            'delay_hours' => (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'invoice.auto_delay_hours'") ?? 24),
            'user_name' => $this->session->get('user_name'),
            'flash' => $this->session->pullFlash('inv_ok'),
            'error' => $this->session->pullFlash('inv_error'),
        ]);
    }

    public function generate(Request $request): Response
    {
        $bookingId = (int) $request->attribute('bookingId');
        $status = $this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($status !== 'completed') {
            $this->session->flash('inv_error', 'Seule une prestation terminée peut être facturée.');

            return Response::redirect('/admin/factures');
        }
        $invoice = $this->invoices->createFromBooking($bookingId);
        $sent = $this->sendIfNew($invoice);
        $this->session->flash('inv_ok', 'Facture ' . ($invoice['number'] ?? '') . ' créée'
            . ($sent ? ' et envoyée au client par e-mail.' : '.')
            . (!empty($invoice['just_created']) ? $this->accountable->afterIssue($invoice) : ''));

        return Response::redirect('/admin/factures');
    }

    /**
     * POST /admin/factures/tout — facture toutes les prestations terminées en attente.
     */
    public function generateAll(Request $request): Response
    {
        $done = 0;
        foreach ($this->finance->toInvoice(200) as $row) {
            $invoice = $this->invoices->createFromBooking((int) $row['id']);
            $this->sendIfNew($invoice);
            if (!empty($invoice['just_created'])) {
                $this->accountable->afterIssue($invoice);
            }
            $done++;
        }
        $this->session->flash('inv_ok', $done === 0
            ? 'Rien à facturer.'
            : ($done === 1 ? '1 facture créée.' : $done . ' factures créées.'));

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
        if ($this->finance->markPaid($id, $method, $this->session->userId())) {
            $label = FinanceService::MARK_METHODS[$method] ?? 'Virement';
            $this->session->flash('inv_ok', 'Facture ' . $number . ' marquée payée (' . ($method === 'qr' ? $label : mb_strtolower($label)) . ').');
        } else {
            $this->session->flash('inv_error', 'Cette facture ne peut pas être marquée payée.');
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
        $outcome = $this->send((int) $invoice['booking_id'], $isCredit ? NotificationService::CREDIT_NOTE_ISSUED : NotificationService::INVOICE_ISSUED);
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
     * Facture qui vient d'être créée : elle part au client.
     *
     * @param array<string, mixed> $invoice
     */
    private function sendIfNew(array $invoice): bool
    {
        if (empty($invoice['just_created']) || $invoice['booking_id'] === null
            || (int) ($invoice['client_via_accountable'] ?? 0) === 1) {
            return false;
        }

        return $this->send((int) $invoice['booking_id'])['status'] === 'sent';
    }

    /**
     * @return array{status: string, recipient: string, error: string}
     */
    private function send(int $bookingId, string $event = NotificationService::INVOICE_ISSUED): array
    {
        $before = (int) ($this->db->scalar('SELECT COALESCE(MAX(id), 0) FROM notifications_log') ?? 0);
        $this->notifications->trigger($event, $bookingId);
        $log = $this->db->selectOne(
            "SELECT status, recipient, error FROM notifications_log
              WHERE id > :before AND booking_id = :b AND event_key = :k AND channel = 'email'
              ORDER BY id DESC LIMIT 1",
            ['before' => $before, 'b' => $bookingId, 'k' => $event],
        );
        if ($log === null) {
            return ['status' => 'none', 'recipient' => '', 'error' => 'message coupé dans Messages aux clients, ou client sans e-mail'];
        }

        return ['status' => (string) $log['status'], 'recipient' => (string) $log['recipient'], 'error' => (string) ($log['error'] ?? '')];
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
     * mensuel des tickets simplifiés, à reporter dans Accountable.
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
     * GET /admin/factures/journal?from=&to= — export CSV du journal des recettes.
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
            ->withHeader('Content-Disposition', 'attachment; filename="journal-recettes-' . ($series !== '' ? $series . '-' : '') . $from . '_' . $to . '.csv"');
    }

}
