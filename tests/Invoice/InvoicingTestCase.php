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
 * Base des tests ticket / facture : le vrai moteur sur la base de test, des
 * e-mails capturés avec leur PDF, et une commande prête à facturer.
 */
abstract class InvoicingTestCase extends RugTestCase
{
    protected InvoiceDispatcher $dispatcher;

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
    protected function booking(int $ht, string $method = 'cash', array $o = []): int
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
}
