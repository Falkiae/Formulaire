<?php

declare(strict_types=1);

namespace Keepnew\Tests\Invoice;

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
