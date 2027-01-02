<?php

declare(strict_types=1);

namespace Keepnew\Tests\Invoice;

use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Customer\BillingProfile;
use Keepnew\Invoice\AccountableBridge;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Invoice\TicketRecap;
use Keepnew\Notification\AttachmentMailerInterface;
use Keepnew\Notification\MailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SmsProviderInterface;
use Keepnew\Notification\TemplateRenderer;
use PHPUnit\Framework\TestCase;

/**
 * Accountable : format des numéros, facture complète à la demande, envoi des
 * factures complètes vers Accountable (et pas d'e-mail au client quand
 * Accountable l'envoie), récap mensuel des tickets.
 *
 * Tests d'intégration MySQL (sauf le format) : ignorés sans KN_TEST_DSN.
 */
final class AccountableTest extends TestCase
{
    private ?Database $db = null;
    private string $tag;
    /** @var array<string, ?string> réglages à remettre en place */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->tag = bin2hex(random_bytes(4));
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            return;
        }
        try {
            $pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException) {
            return;
        }
        $this->db = new Database($pdo);
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            if ($value === null) {
                $this->db?->run('DELETE FROM settings WHERE `key` = :k', ['k' => $key]);
            } else {
                $this->db?->run('UPDATE settings SET `value` = :v WHERE `key` = :k', ['v' => $value, 'k' => $key]);
            }
        }
    }

    private function db(): Database
    {
        if ($this->db === null) {
            self::markTestSkipped('KN_TEST_DSN non défini ou base indisponible : test d\'intégration ignoré.');
        }

        return $this->db;
    }

    private function setting(string $key, string $value): void
    {
        $db = $this->db();
        if (!array_key_exists($key, $this->saved)) {
            $current = $db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]);
            $this->saved[$key] = $current === null ? null : (string) $current;
        }
        $db->run(
            "INSERT INTO settings (`key`, `value`, value_type, `group`) VALUES (:k, :v, 'string', 'test')
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['k' => $key, 'v' => $value],
        );
    }

    /** @param array<string, mixed> $customer */
    private function completedBooking(int $totalCents, array $customer = [], ?string $paidBy = null): int
    {
        $db = $this->db();
        $now = gmdate('Y-m-d H:i:s');
        $customerId = $db->insert('customers', $customer + [
            'type' => 'b2c', 'first_name' => 'Léa', 'last_name' => 'Acc' . $this->tag,
            'email' => 'acc-' . $this->tag . '-' . random_int(1, 99999) . '@example.test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $addressId = $db->insert('addresses', [
            'customer_id' => $customerId, 'street' => 'Rue Haute', 'number' => '3',
            'postal_code' => '4000', 'city' => 'Liège', 'country' => 'BE',
        ]);
        $ht = (int) round($totalCents / 1.21);
        $booking = $db->insert('bookings', [
            'reference' => 'KN-A-' . strtoupper(bin2hex(random_bytes(4))), 'customer_id' => $customerId, 'status' => 'completed',
            'address_id' => $addressId,
            'subtotal_cents' => $ht, 'vat_cents' => $totalCents - $ht, 'total_cents' => $totalCents,
            'manage_token' => bin2hex(random_bytes(16)), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->insert('booking_items', [
            'booking_id' => $booking, 'label_snapshot' => 'Nettoyage matelas', 'quantity' => 1,
            'unit_price_cents' => $ht, 'line_total_cents' => $ht,
        ]);
        if ($paidBy !== null) {
            $db->insert('payments', [
                'booking_id' => $booking, 'gateway' => 'null', 'method' => $paidBy, 'amount_cents' => $totalCents,
                'status' => 'paid', 'paid_at' => $now,
            ]);
        }

        return $booking;
    }

    /**
     * @param list<array<string, mixed>> $sent
     */
    private function mailer(array &$sent): AttachmentMailerInterface
    {
        return new class ($sent) implements MailerInterface, AttachmentMailerInterface {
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
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'attachments' => $attachments, 'from' => $fromAddress];

                return 'test-' . count($this->sent);
            }

            public function name(): string
            {
                return 'test';
            }
        };
    }

    public function testNumberFormat(): void
    {
        self::assertSame('INV / 2027 / 00001', InvoiceService::applyFormat('INV / {AAAA} / {00000}', 2027, 1));
        self::assertSame('T2027-0042', InvoiceService::applyFormat('T{AAAA}-{0000}', 2027, 42));
        self::assertNull(InvoiceService::formatError('INV / {AAAA} / {00000}'));
        self::assertNotNull(InvoiceService::formatError('INV-{00000}'), 'Sans l\'année, les numéros se répéteraient.');
        self::assertNotNull(InvoiceService::formatError('INV-{AAAA}'), 'Sans numéro, tout serait identique.');
        self::assertNotNull(InvoiceService::formatError('INV<{AAAA}>{00000}'));
        self::assertSame('INV-2027-00001', InvoiceService::fileSafe('INV / 2027 / 00001'));
    }

    public function testPrivateCustomerCanAskForAFullInvoice(): void
    {
        $db = $this->db();
        $booking = $this->completedBooking(1500);
        $billing = new BillingProfile($db);
        $form = static fn (string $full): array => [
            'bill_edit' => '1', 'bill_kind' => 'particulier', 'bill_company' => '', 'bill_vat' => '',
            'bill_street' => 'Rue Haute', 'bill_number' => '3', 'bill_postal' => '4000', 'bill_city' => 'Liège',
            'bill_email' => '', 'bill_full' => $full,
        ];
        self::assertFalse($billing->changed($booking, $form('')));
        self::assertTrue($billing->changed($booking, $form('1')));
        self::assertNull($billing->save($booking, $form('1')));
        self::assertTrue($billing->forBooking($booking)['full']);

        $invoice = (new InvoiceService($db))->createFromBooking($booking);
        self::assertSame('F', $invoice['series'], '15 € pour un particulier, mais facture complète demandée.');
        self::assertSame('full', $invoice['invoice_type']);
    }

    public function testFullInvoicesGoToAccountableAndAccountableSendsUnpaidOnes(): void
    {
        $db = $this->db();
        $this->setting('accountable.enabled', '1');
        $this->setting('accountable.address', 'revenue@accountable.test');
        $this->setting('accountable.from', 'info@keepnew.test');
        $service = new InvoiceService($db);

        // Entreprise, « sur facture » (pas encore payée) : vers Accountable, qui l'envoie au client.
        $unpaid = $service->createFromBooking($this->completedBooking(12100, ['type' => 'b2b', 'company_name' => 'ACME ' . $this->tag]));
        self::assertSame(1, (int) $unpaid['to_accountable']);
        self::assertSame(1, (int) $unpaid['client_via_accountable']);
        // Payée sur place : vers Accountable aussi, mais Keepnew l'envoie au client.
        $paidBooking = $this->completedBooking(30000, [], 'cash');
        $paid = $service->createFromBooking($paidBooking);
        self::assertSame('F', $paid['series']);
        self::assertSame(1, (int) $paid['to_accountable']);
        self::assertSame(0, (int) $paid['client_via_accountable']);
        // Ticket : reste dans Keepnew.
        $ticket = $service->createFromBooking($this->completedBooking(4000, [], 'cash'));
        self::assertSame('T', $ticket['series']);
        self::assertSame(0, (int) $ticket['to_accountable']);

        $sent = [];
        $mailer = $this->mailer($sent);
        $bridge = new AccountableBridge($db, $mailer, new InvoicePdf($db));
        self::assertStringContainsString('Transmise à Accountable', $bridge->afterIssue($unpaid));
        self::assertCount(1, $sent);
        self::assertSame('revenue@accountable.test', $sent[0]['to']);
        self::assertSame('info@keepnew.test', $sent[0]['from']);
        self::assertSame('Facture-' . InvoiceService::fileSafe((string) $unpaid['number']) . '.pdf', $sent[0]['attachments'][0]['name']);
        self::assertNotNull($db->scalar('SELECT accountable_sent_at FROM invoices WHERE id = :id', ['id' => (int) $unpaid['id']]));
        self::assertSame('', $bridge->afterIssue($ticket), 'Un ticket ne part pas vers Accountable.');

        // Le reste part avec la tâche planifiée.
        self::assertGreaterThanOrEqual(1, $bridge->pushPending());
        self::assertNotNull($db->scalar('SELECT accountable_sent_at FROM invoices WHERE id = :id', ['id' => (int) $paid['id']]));

        // Le client ne reçoit rien de Keepnew pour la facture « sur facture »…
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
        $clientMails = [];
        $notifications = new NotificationService($db, new TemplateRenderer(), $this->mailer($clientMails), $sms, new Config(['app' => ['url' => 'https://booking.test']]));
        $notifications->setInvoicePdf(new InvoicePdf($db));
        $notifications->trigger(NotificationService::INVOICE_ISSUED, (int) $unpaid['booking_id']);
        self::assertSame([], $clientMails);
        self::assertSame('skipped', $db->scalar(
            "SELECT status FROM notifications_log WHERE booking_id = :b AND event_key = 'invoice_issued' ORDER BY id DESC LIMIT 1",
            ['b' => (int) $unpaid['booking_id']],
        ));
        // … mais reçoit celle payée sur place.
        $notifications->trigger(NotificationService::INVOICE_ISSUED, $paidBooking);
        self::assertCount(1, $clientMails);

        // La note de crédit suit la facture qu'elle annule.
        $credit = $service->creditNote((int) $unpaid['id'], 'Erreur');
        self::assertSame(1, (int) $credit['to_accountable']);
        self::assertSame(1, (int) $credit['client_via_accountable']);
    }

    /** Entre assujettis belges, Peppol est dû même quand la facture est déjà payée. */
    public function testCompanyPaidOnSiteIsSentByAccountableThroughPeppol(): void
    {
        $db = $this->db();
        $this->setting('accountable.enabled', '1');
        $service = new InvoiceService($db);
        $issue = fn (?string $vat, string $company): array => $service->createFromBooking(
            $this->completedBooking(12100, ['type' => 'b2b', 'company_name' => $company . ' ' . $this->tag, 'vat_number' => $vat], 'cash'),
        );

        $belgian = $issue('BE0417497106', 'Belge');
        self::assertSame('paid', $belgian['status']);
        self::assertSame(1, (int) $belgian['client_via_accountable'], 'Elle part au client par Peppol, depuis Accountable.');
        self::assertSame('pending', $belgian['peppol_status']);
        $sent = [];
        $bridge = new AccountableBridge($db, $this->mailer($sent), new InvoicePdf($db));
        $said = $bridge->afterIssue($belgian);
        self::assertStringContainsString('par Peppol depuis Accountable', $said);
        self::assertStringContainsString('déjà payée', $said);

        // Hors de Belgique, ou sans n° de TVA : pas de Peppol, Keepnew envoie le PDF.
        self::assertSame(0, (int) $issue('LU26375245', 'Voisine')['client_via_accountable']);
        $noVat = $issue(null, 'Association');
        self::assertSame(0, (int) $noVat['client_via_accountable']);
        self::assertSame('not_applicable', $noVat['peppol_status']);
        self::assertTrue(InvoiceService::lacksVat($noVat));
        self::assertFalse(InvoiceService::lacksVat($belgian));
        self::assertFalse(InvoiceService::lacksVat(['bill_company' => 0, 'bill_vat' => null]), 'Un particulier n\'a pas de n° de TVA.');
        $bridge->pushPending(); // rien ne reste en attente pour les autres tests
    }

    public function testNothingGoesToAccountableWhenItIsOff(): void
    {
        $db = $this->db();
        $this->setting('accountable.enabled', '0');
        $invoice = (new InvoiceService($db))->createFromBooking($this->completedBooking(12100, ['type' => 'b2b', 'company_name' => 'Off ' . $this->tag]));
        self::assertSame(0, (int) $invoice['to_accountable']);
        self::assertSame(0, (int) $invoice['client_via_accountable']);
    }

    public function testMonthlyTicketRecap(): void
    {
        $db = $this->db();
        $this->setting('accountable.enabled', '0');
        // Le journal des recettes prend le relais du récap à sa date de début.
        $this->setting(\Keepnew\Receipts\ReceiptJournal::START_KEY, '2099-01-01');
        $service = new InvoiceService($db);
        $month = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Brussels')))->format('Y-m');
        $before = (new TicketRecap($db))->data($month);

        $cash = $service->createFromBooking($this->completedBooking(6050, ['last_name' => 'Recap' . $this->tag], 'cash'));
        $service->createFromBooking($this->completedBooking(12100, [], 'qr'));
        $service->createFromBooking($this->completedBooking(40000, [], 'cash')); // facture complète : pas dans le récap
        $service->creditNote((int) $cash['id'], 'Annulé');

        $after = (new TicketRecap($db))->data($month);
        // + 60,50 + 121,00 − 60,50 = + 121,00 TVAC
        self::assertSame($before['total']['ttc'] + 12100, $after['total']['ttc']);
        self::assertSame($before['total']['count'] + 2, $after['total']['count']);
        $numbers = array_column($after['rows'], 'number');
        self::assertContains((string) $cash['number'], $numbers);
        $creditRows = array_filter($after['rows'], static fn (array $r): bool => $r['credit_of'] === $cash['number']);
        self::assertCount(1, $creditRows);
        self::assertSame(-6050, array_values($creditRows)[0]['ttc']);

        $csv = (new TicketRecap($db))->csv($month);
        self::assertStringContainsString((string) $cash['number'], $csv);
        self::assertStringStartsWith('%PDF-', (new TicketRecap($db))->pdf($month));
    }
}
