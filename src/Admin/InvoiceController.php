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
use Keepnew\Invoice\InvoiceService;
use Keepnew\Invoice\JournalExporter;
use Keepnew\Invoice\UblGenerator;
use Keepnew\Support\Clock;

/**
 * Factures : à facturer, factures émises et leur paiement, impression,
 * export UBL (Peppol) et journal des recettes pour le comptable.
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
        $this->session->flash('inv_ok', 'Facture ' . ($invoice['number'] ?? '') . ' créée.');

        return Response::redirect('/admin/factures');
    }

    /**
     * POST /admin/factures/tout — facture toutes les prestations terminées en attente.
     */
    public function generateAll(Request $request): Response
    {
        $done = 0;
        foreach ($this->finance->toInvoice(200) as $row) {
            $this->invoices->createFromBooking((int) $row['id']);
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
     * GET /admin/factures/{id} — la facture, prête à imprimer ou à enregistrer en PDF.
     */
    public function show(Request $request): Response
    {
        $data = $this->finance->invoiceForPrint((int) $request->attribute('id'));
        if ($data === null) {
            throw new NotFoundException('Facture introuvable.');
        }

        return $this->view->render('admin/invoice/show', $data);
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
        $customerParty = [
            'name' => $customer['company_name'] ?: trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')),
            'vat' => $customer['vat_number'] ?? '',
        ];

        $xml = $this->ubl->generate($invoice, $supplier, $customerParty, $this->invoices->lines($id));

        // Marque l'export Peppol comme envoyé (le hook d'access point serait ici).
        $this->db->run("UPDATE invoices SET peppol_status = CASE WHEN peppol_status='pending' THEN 'sent' ELSE peppol_status END, peppol_sent_at = UTC_TIMESTAMP() WHERE id = :id", ['id' => $id]);

        return Response::html($xml)
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="facture-' . $invoice['number'] . '.xml"');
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
        $csv = $this->journal->csv($from, $to);

        return Response::html($csv)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="journal-recettes-' . $from . '_' . $to . '.csv"');
    }

}
