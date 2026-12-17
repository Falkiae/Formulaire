<?php

declare(strict_types=1);

namespace Keepnew\Tests\Invoice;

use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Notification\AttachmentMailerInterface;
use Keepnew\Notification\MailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SmsProviderInterface;
use Keepnew\Notification\TemplateRenderer;
use PHPUnit\Framework\TestCase;

/**
 * Facture : ticket simplifié ou facture complète, PDF, et e-mail au client
 * avec le PDF en pièce jointe.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class InvoiceEmailTest extends TestCase
{
    private Database $db;
    private string $tag;

    protected function setUp(): void
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        try {
            $pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }
        $this->db = new Database($pdo);
        $this->tag = bin2hex(random_bytes(4));
    }

    /**
     * Commande terminée avec une ligne de prestation.
     *
     * @param array<string, mixed> $customer
     */
    private function completedBooking(int $totalCents, array $customer = []): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $customerId = $this->db->insert('customers', $customer + [
            'type' => 'b2c', 'first_name' => 'Léa', 'last_name' => 'Facture' . $this->tag,
            'email' => 'inv-' . $this->tag . '-' . random_int(1, 99999) . '@example.test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $ht = (int) round($totalCents / 1.21);
        $booking = $this->db->insert('bookings', [
            'reference' => 'KN-I-' . strtoupper(bin2hex(random_bytes(4))), 'customer_id' => $customerId, 'status' => 'completed',
            'subtotal_cents' => $ht, 'vat_cents' => $totalCents - $ht, 'total_cents' => $totalCents,
            'manage_token' => bin2hex(random_bytes(16)), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->insert('booking_items', [
            'booking_id' => $booking, 'label_snapshot' => 'Nettoyage canapé 3 places', 'quantity' => 1,
            'unit_price_cents' => $ht, 'line_total_cents' => $ht,
        ]);
        $this->db->insert('jobs', [
            'booking_id' => $booking, 'mode' => 'onsite', 'status' => 'completed',
            'scheduled_start' => gmdate('Y-m-d H:i:s', time() - 86400), 'scheduled_end' => gmdate('Y-m-d H:i:s', time() - 79200),
        ]);

        return $booking;
    }

    public function testTicketOnlyForPrivateCustomerWithoutVatUnderThreshold(): void
    {
        $service = new InvoiceService($this->db);

        $ticket = $service->createFromBooking($this->completedBooking(12100));
        self::assertSame('simplified', $ticket['invoice_type']);
        self::assertTrue($ticket['just_created']);

        $withVat = $service->createFromBooking($this->completedBooking(12100, ['vat_number' => 'BE0123456789']));
        self::assertSame('full', $withVat['invoice_type'], 'Un client avec numéro de TVA reçoit une facture complète.');

        $company = $service->createFromBooking($this->completedBooking(12100, ['type' => 'b2b', 'company_name' => 'ACME ' . $this->tag]));
        self::assertSame('full', $company['invoice_type'], 'Une entreprise reçoit une facture complète.');

        $big = $service->createFromBooking($this->completedBooking(30000));
        self::assertSame('full', $big['invoice_type'], 'Au-delà de 250 €, facture complète.');

        // Deuxième appel : la même facture, pas « nouvelle ».
        $again = $service->createFromBooking((int) $ticket['booking_id']);
        self::assertSame($ticket['id'], $again['id']);
        self::assertArrayNotHasKey('just_created', $again);

        $pdf = new InvoicePdf($this->db);
        foreach ([$ticket, $big] as $invoice) {
            $file = $pdf->render((int) $invoice['id']);
            self::assertNotNull($file);
            self::assertStringStartsWith('%PDF-', $file['content']);
            self::assertSame('Facture-' . InvoiceService::fileSafe((string) $invoice['number']) . '.pdf', $file['name']);
            self::assertStringNotContainsString('/', $file['name']);
        }
    }

    public function testInvoiceEmailCarriesThePdf(): void
    {
        $sent = [];
        $mailer = new class ($sent) implements MailerInterface, AttachmentMailerInterface {
            /** @param list<array<string, mixed>> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(string $to, string $subject, string $htmlBody): string
            {
                return $this->sendWithAttachments($to, $subject, $htmlBody, []);
            }

            public function sendWithAttachments(string $to, string $subject, string $htmlBody, array $attachments, ?string $fromAddress = null): string
            {
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $htmlBody, 'attachments' => $attachments, 'from' => $fromAddress];

                return 'test-' . count($this->sent);
            }

            public function name(): string
            {
                return 'test';
            }
        };
        $sms = new class () implements SmsProviderInterface {
            public function send(string $to, string $message): string
            {
                return 'sms';
            }

            public function name(): string
            {
                return 'test';
            }
        };
        $notifications = new NotificationService($this->db, new TemplateRenderer(), $mailer, $sms, new Config(['app' => ['url' => 'https://booking.test']]));
        $notifications->setInvoicePdf(new InvoicePdf($this->db));

        $booking = $this->completedBooking(12100);
        $invoice = (new InvoiceService($this->db))->createFromBooking($booking);
        $notifications->trigger(NotificationService::INVOICE_ISSUED, $booking);

        self::assertCount(1, $sent);
        self::assertStringContainsString((string) $invoice['number'], $sent[0]['subject']);
        self::assertStringContainsString('121,00 €', $sent[0]['body']);
        self::assertCount(1, $sent[0]['attachments']);
        self::assertSame('Facture-' . $invoice['number'] . '.pdf', $sent[0]['attachments'][0]['name']);
        self::assertStringStartsWith('%PDF-', $sent[0]['attachments'][0]['content']);

        $status = $this->db->scalar(
            "SELECT status FROM notifications_log WHERE booking_id = :b AND event_key = 'invoice_issued' ORDER BY id DESC LIMIT 1",
            ['b' => $booking],
        );
        self::assertSame('sent', $status);

        // Sans facture : rien ne part.
        $sent = [];
        $other = $this->completedBooking(5000);
        $notifications->trigger(NotificationService::INVOICE_ISSUED, $other);
        self::assertSame([], $sent);
    }
}
