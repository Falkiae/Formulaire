<?php

declare(strict_types=1);

namespace Keepnew\Tests\Invoice;

use Keepnew\Invoice\FullInvoiceRule;
use Keepnew\Invoice\InvoiceService;

/**
 * Fin d'une prestation : ticket TVA créé et envoyé tout de suite, ou facture
 * complète en brouillon pour le bureau.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class SettleTest extends InvoicingTestCase
{
    public function testSmallPrivateJobSendsATicketOnce(): void
    {
        $b = $this->booking(9091);
        $r = $this->dispatcher->settle($b);
        self::assertSame('ticket', $r['kind']);
        self::assertStringStartsWith('T', $r['number']);
        self::assertSame('sent', $r['status'], $r['error']);
        self::assertCount(1, $this->sent);
        self::assertStringEndsWith('.pdf', $this->sent[0]['file']);

        // Deuxième appel (double clic, réouverture) : ni nouveau numéro, ni nouvel e-mail.
        $again = $this->dispatcher->settle($b);
        self::assertSame('issued', $again['kind']);
        self::assertSame($r['number'], $again['number']);
        self::assertCount(1, $this->sent);
    }

    public function testInvoicesWaitForTheOffice(): void
    {
        $cases = [
            '250 € ou plus' => $this->booking(20662),
            'facture demandée' => $this->booking(9091, 'cash', ['full' => 1]),
            'sur facture' => $this->booking(9091, 'invoice'),
            'entreprise' => $this->booking(9091, 'transfer', ['company' => 'Exemple SRL']),
        ];
        foreach ($cases as $label => $b) {
            self::assertSame('draft', $this->dispatcher->settle($b)['kind'], $label);
            self::assertNull($this->db->scalar('SELECT number FROM invoices WHERE booking_id = :b', ['b' => $b]), $label);
        }
        self::assertSame([], $this->sent);
    }

    public function testSomeServicesAlwaysGiveAnInvoice(): void
    {
        if (!FullInvoiceRule::enabled($this->db)) {
            self::markTestSkipped('Migration 037 non importée.');
        }
        // Deux services quelconques : le catalogue de départ (seed.sql) n'a pas de terrasse.
        [$sofa, $terrace] = array_map('intval', array_column($this->db->select("SELECT id FROM services WHERE is_active = 1 AND kind = 'standard' ORDER BY id LIMIT 2"), 'id'));
        $this->db->run('UPDATE services SET always_invoice = (id = :t)', ['t' => $terrace]);

        // Un canapé et une terrasse : la terrasse suffit, même pour 110 €.
        $b = $this->booking(9091);
        $this->db->run('UPDATE booking_items SET service_id = :s WHERE booking_id = :b', ['s' => $sofa, 'b' => $b]);
        self::assertNull(FullInvoiceRule::forBooking($this->db, $b));
        $this->db->insert('booking_items', ['booking_id' => $b, 'service_id' => $terrace, 'mode' => 'onsite', 'label_snapshot' => 'Terrasse', 'quantity' => 1, 'unit_price_cents' => 0, 'line_total_cents' => 0]);
        self::assertNotNull(FullInvoiceRule::forBooking($this->db, $b));
        self::assertSame('draft', $this->dispatcher->settle($b)['kind']);
        self::assertSame([], $this->sent);
        $id = (int) $this->db->scalar('SELECT id FROM invoices WHERE booking_id = :b', ['b' => $b]);
        (new InvoiceService($this->db))->issue($id);
        self::assertSame('full', $this->db->scalar('SELECT invoice_type FROM invoices WHERE id = :i', ['i' => $id]));

        // Décochée dans les réglages : ticket.
        FullInvoiceRule::save($this->db, [$terrace, $sofa], [$sofa]);
        $c = $this->booking(9091);
        $this->db->run('UPDATE booking_items SET service_id = :s WHERE booking_id = :b', ['s' => $terrace, 'b' => $c]);
        self::assertSame('ticket', $this->dispatcher->settle($c)['kind']);
    }

    public function testNoEmailStillGivesANumberedTicket(): void
    {
        $r = $this->dispatcher->settle($this->booking(7438, 'cash', ['email' => '']));
        self::assertSame('ticket', $r['kind']);
        self::assertNotSame('', $r['number']);
        self::assertNotSame('sent', $r['status']);
        self::assertSame([], $this->sent);
    }

    public function testZeroAndUnfinishedJobsSendNothing(): void
    {
        self::assertNotSame('ticket', $this->dispatcher->settle($this->booking(0))['kind']);
        self::assertSame('later', $this->dispatcher->settle($this->booking(9091, 'cash', ['status' => 'in_progress']))['kind']);
        self::assertSame([], $this->sent);
    }
}
