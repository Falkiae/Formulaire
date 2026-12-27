<?php

declare(strict_types=1);

namespace Keepnew\Tests\Invoice;

use Keepnew\Core\Config;
use Keepnew\Invoice\AccountableBridge;
use Keepnew\Invoice\InvoiceDispatcher;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Notification\AttachmentMailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SmsProviderInterface;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Tests\Rug\RugTestCase;

/**
 * Fin d'une prestation : ticket TVA créé et envoyé tout de suite, ou facture
 * complète en brouillon pour le bureau.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class SettleTest extends RugTestCase
{
    private InvoiceDispatcher $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->pdo()->beginTransaction();
        $this->db->run("DELETE FROM settings WHERE `key` LIKE 'sending.%'");
        // La facture part avec son PDF : il faut un expéditeur qui joint des fichiers.
        $mailer = $this->createMock(AttachmentMailerInterface::class);
        $mailer->method('sendWithAttachments')->willReturnCallback(function (string $to, string $subject, string $html, array $files): string {
            $this->sent[] = ['channel' => 'email', 'to' => $to, 'subject' => $subject, 'body' => $html, 'file' => (string) ($files[0]['name'] ?? '')];

            return 'test';
        });
        $pdf = new InvoicePdf($this->db);
        $notifications = new NotificationService($this->db, new TemplateRenderer(), $mailer, $this->createMock(SmsProviderInterface::class), new Config(['app' => ['url' => 'https://booking.test']]));
        $notifications->setInvoicePdf($pdf);
        $this->dispatcher = new InvoiceDispatcher($this->db, $notifications, new AccountableBridge($this->db, $mailer, $pdf));
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /** @param array<string, mixed> $o */
    private function booking(int $ht, string $method = 'cash', array $o = []): int
    {
        $tag = bin2hex(random_bytes(4));
        $c = $this->db->insert('customers', [
            'type' => isset($o['company']) ? 'b2b' : 'b2c', 'first_name' => 'Zoé', 'last_name' => 'T' . $tag,
            'email' => $o['email'] ?? 'settle-' . $tag . '@example.test', 'company_name' => $o['company'] ?? null, 'vat_number' => isset($o['company']) ? 'BE0417497106' : null,
        ]);
        $a = $this->db->insert('addresses', ['customer_id' => $c, 'street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé', 'country' => 'BE']);
        $vat = (int) round($ht * 0.21);
        $b = $this->db->insert('bookings', [
            'reference' => 'ST-' . strtoupper($tag), 'customer_id' => $c, 'address_id' => $a, 'status' => $o['status'] ?? 'completed',
            'subtotal_cents' => $ht, 'vat_rate_bp' => 2100, 'vat_cents' => $vat, 'total_cents' => $ht + $vat, 'bill_full' => $o['full'] ?? 0,
        ]);
        $this->db->insert('booking_items', ['booking_id' => $b, 'mode' => 'onsite', 'label_snapshot' => 'Canapé 2-3 places', 'quantity' => 1, 'unit_price_cents' => $ht, 'line_total_cents' => $ht]);
        $this->db->insert('payments', ['booking_id' => $b, 'method' => $method, 'status' => in_array($method, ['cash', 'qr'], true) ? 'paid' : 'pending', 'amount_cents' => $ht + $vat, 'paid_at' => gmdate('Y-m-d H:i:s')]);

        return $b;
    }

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
