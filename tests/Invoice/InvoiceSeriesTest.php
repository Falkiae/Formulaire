<?php

declare(strict_types=1);

namespace Keepnew\Tests\Invoice;

use Keepnew\Core\Database;
use Keepnew\Customer\BillingProfile;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Invoice\JournalExporter;
use Keepnew\Invoice\UblGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Séries de numérotation distinctes (T = tickets, F = factures complètes),
 * « Facturer à » et facture figée une fois émise.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class InvoiceSeriesTest extends TestCase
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

    /** @param array<string, mixed> $customer */
    private function completedBooking(int $totalCents, array $customer = []): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $customerId = $this->db->insert('customers', $customer + [
            'type' => 'b2c', 'first_name' => 'Léa', 'last_name' => 'Serie' . $this->tag,
            'email' => 'serie-' . $this->tag . '-' . random_int(1, 99999) . '@example.test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $addressId = $this->db->insert('addresses', [
            'customer_id' => $customerId, 'street' => 'Rue Haute', 'number' => '3',
            'postal_code' => '4000', 'city' => 'Liège', 'country' => 'BE',
        ]);
        $ht = (int) round($totalCents / 1.21);
        $booking = $this->db->insert('bookings', [
            'reference' => 'KN-S-' . strtoupper(bin2hex(random_bytes(4))), 'customer_id' => $customerId, 'status' => 'completed',
            'address_id' => $addressId,
            'subtotal_cents' => $ht, 'vat_cents' => $totalCents - $ht, 'total_cents' => $totalCents,
            'manage_token' => bin2hex(random_bytes(16)), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->insert('booking_items', [
            'booking_id' => $booking, 'label_snapshot' => 'Nettoyage matelas', 'quantity' => 1,
            'unit_price_cents' => $ht, 'line_total_cents' => $ht,
        ]);

        return $booking;
    }

    public function testTicketsAndFullInvoicesHaveTheirOwnGaplessSeries(): void
    {
        $service = new InvoiceService($this->db);
        $year = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Brussels')))->format('Y');

        $t1 = $service->createFromBooking($this->completedBooking(9000));
        $f1 = $service->createFromBooking($this->completedBooking(9000, ['type' => 'b2b', 'company_name' => 'ACME ' . $this->tag]));
        $t2 = $service->createFromBooking($this->completedBooking(9000));
        $f2 = $service->createFromBooking($this->completedBooking(40000));

        self::assertSame('T', $t1['series']);
        self::assertSame('F', $f1['series']);
        self::assertSame('F', $f2['series'], 'Un particulier au-delà du seuil reçoit une facture complète, série F.');
        self::assertMatchesRegularExpression('/^T' . $year . '-\d{5}$/', (string) $t1['number']);
        self::assertMatchesRegularExpression('#^INV / ' . $year . ' / \d{5}$#', (string) $f1['number'], 'Format d\'Accountable par défaut.');

        $seq = static fn (array $i): int => (int) substr((string) $i['number'], -5);
        self::assertSame($seq($t1) + 1, $seq($t2), 'Les tickets se suivent sans trou, même avec des factures F entre eux.');
        self::assertSame($seq($f1) + 1, $seq($f2));
    }

    public function testInvoiceKeepsTheBillingDetailsOfTheDayItWasIssued(): void
    {
        $booking = $this->completedBooking(12100);
        $billing = new BillingProfile($this->db);

        $error = $billing->save($booking, [
            'bill_edit' => '1', 'bill_kind' => 'entreprise', 'bill_company' => 'Garage ' . $this->tag,
            'bill_vat' => 'be 0417.497.106', 'bill_street' => 'Rue de Fragnée', 'bill_number' => '12',
            'bill_postal' => '4020', 'bill_city' => 'Liège', 'bill_email' => 'compta-' . $this->tag . '@example.test',
        ]);
        self::assertNull($error);

        $invoice = (new InvoiceService($this->db))->createFromBooking($booking);
        self::assertSame('F', $invoice['series']);
        self::assertSame('Garage ' . $this->tag, $invoice['bill_name']);
        self::assertSame('BE0417497106', $invoice['bill_vat']);
        self::assertSame("Rue de Fragnée 12\n4020 Liège", $invoice['bill_address']);
        self::assertSame('compta-' . $this->tag . '@example.test', $invoice['bill_email']);

        // Autre rue de facturation : l'ancienne position ne la suit pas.
        $customerId = (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $booking]);
        $address = (int) $this->db->scalar('SELECT billing_address_id FROM customers WHERE id = :c', ['c' => $customerId]);
        $this->db->run('UPDATE addresses SET lat = 50.62, lng = 5.58 WHERE id = :a', ['a' => $address]);
        $bill = ['bill_edit' => '1', 'bill_kind' => 'entreprise', 'bill_company' => 'Garage ' . $this->tag, 'bill_vat' => 'BE0417497106', 'bill_number' => '12', 'bill_postal' => '4020', 'bill_city' => 'Liège'];
        self::assertNull($billing->save($booking, ['bill_street' => 'Rue de Fragnée'] + $bill));
        self::assertEqualsWithDelta(50.62, (float) $this->db->scalar('SELECT lat FROM addresses WHERE id = :a', ['a' => $address]), 0.0001);
        self::assertNull($billing->save($booking, ['bill_street' => 'Rue Neuve'] + $bill));
        self::assertSame(['lat' => null, 'lng' => null], $this->db->selectOne('SELECT lat, lng FROM addresses WHERE id = :a', ['a' => $address]));

        // Le client change ensuite : la facture émise ne bouge pas.
        $this->db->run("UPDATE customers SET company_name = 'Autre nom' WHERE id = :id", ['id' => $customerId]);
        $stored = $this->db->selectOne('SELECT bill_name FROM invoices WHERE id = :id', ['id' => (int) $invoice['id']]);
        self::assertSame('Garage ' . $this->tag, $stored['bill_name']);
    }

    public function testBillingFormRejectsBadInputWithoutSavingAnything(): void
    {
        $booking = $this->completedBooking(12100);
        $billing = new BillingProfile($this->db);
        $base = ['bill_edit' => '1', 'bill_kind' => 'entreprise', 'bill_company' => 'ACME', 'bill_vat' => '',
            'bill_street' => '', 'bill_number' => '', 'bill_postal' => '', 'bill_city' => '', 'bill_email' => ''];

        self::assertNotNull($billing->save($booking, ['bill_company' => ''] + $base), 'Entreprise sans nom.');
        self::assertNotNull($billing->save($booking, ['bill_vat' => 'BE0417497107'] + $base), 'Clé de contrôle fausse.');
        self::assertNotNull($billing->save($booking, ['bill_email' => 'pas-un-email'] + $base));
        self::assertNotNull($billing->save($booking, ['bill_street' => 'Rue X'] + $base), 'Adresse incomplète.');

        self::assertSame('particulier', $billing->forBooking($booking)['kind'], 'Rien n\'a été enregistré.');
        self::assertFalse($billing->changed($booking, ['bill_edit' => ''] + $base), 'Bloc non ouvert : rien à enregistrer.');
    }

    public function testVatNumbersAreNormalizedAndChecked(): void
    {
        self::assertSame('BE0417497106', BillingProfile::normalizeVat('BE 0417.497.106'));
        self::assertSame('BE0417497106', BillingProfile::normalizeVat('0417497106'));
        self::assertSame('BE0203201340', BillingProfile::normalizeVat('be0203.201.340'));
        self::assertNull(BillingProfile::normalizeVat('BE0123456789'));
        self::assertNull(BillingProfile::normalizeVat('BE2417497106'));
        self::assertSame('FR12345678901', BillingProfile::normalizeVat('FR 12345678901'));
        self::assertSame('BE 0417.497.106', BillingProfile::formatVat('BE0417497106'));
    }

    public function testCreditNoteCancelsTheInvoiceAndLetsTheBookingBeInvoicedAgain(): void
    {
        $service = new InvoiceService($this->db);
        $booking = $this->completedBooking(12100, ['type' => 'b2b', 'company_name' => 'Old ' . $this->tag]);
        $this->db->insert('payments', [
            'booking_id' => $booking, 'gateway' => 'null', 'method' => 'cash', 'amount_cents' => 12100,
            'status' => 'paid', 'paid_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $first = $service->createFromBooking($booking);
        self::assertSame('paid', $first['status'], 'Commande déjà payée : la facture naît payée.');

        $credit = $service->creditNote((int) $first['id'], '  Erreur   de raison sociale ');
        self::assertSame('NC', $credit['series']);
        self::assertMatchesRegularExpression('/^NC\d{4}-\d{5}$/', (string) $credit['number']);
        self::assertSame('credit_note', $credit['invoice_type']);
        self::assertSame((int) $first['id'], (int) $credit['credits_invoice_id']);
        self::assertSame('Erreur de raison sociale', $credit['note']);
        self::assertSame(12100, (int) $credit['total_cents']);
        self::assertSame('Old ' . $this->tag, $credit['bill_name'], 'La note reprend le « Facturé à » de la facture annulée.');
        self::assertCount(1, $service->lines((int) $credit['id']));
        self::assertSame('credited', $this->db->scalar('SELECT status FROM invoices WHERE id = :id', ['id' => (int) $first['id']]));

        // Deux fois la même facture, ou une note de crédit : refusé.
        foreach ([(int) $first['id'], (int) $credit['id']] as $id) {
            try {
                $service->creditNote($id);
                self::fail('Une facture déjà annulée ou une note de crédit ne s\'annule pas.');
            } catch (\DomainException) {
            }
        }

        // La commande se refacture : nouvelle facture F, payée, et le paiement la suit.
        $customerId = (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $booking]);
        $this->db->run('UPDATE customers SET company_name = :n WHERE id = :id', ['n' => 'New ' . $this->tag, 'id' => $customerId]);
        $second = $service->createFromBooking($booking);
        self::assertTrue($second['just_created']);
        self::assertNotSame($first['id'], $second['id']);
        self::assertSame('F', $second['series']);
        self::assertSame('New ' . $this->tag, $second['bill_name']);
        self::assertSame('paid', $second['status']);
        self::assertSame((int) $second['id'], (int) $this->db->scalar('SELECT invoice_id FROM payments WHERE booking_id = :b', ['b' => $booking]));

        // PDF et UBL de la note de crédit.
        $pdf = (new InvoicePdf($this->db))->render((int) $credit['id']);
        self::assertNotNull($pdf);
        self::assertSame('Note-de-credit-' . $credit['number'] . '.pdf', $pdf['name']);
        $xml = (new UblGenerator())->generate($credit + ['credits_number' => $first['number']], ['name' => 'K', 'vat' => 'BE1009875116'], ['name' => 'C', 'vat' => ''], $service->lines((int) $credit['id']));
        self::assertStringContainsString('<CreditNote ', $xml);
        self::assertStringContainsString('<cbc:CreditNoteTypeCode>381</cbc:CreditNoteTypeCode>', $xml);
        self::assertStringContainsString('<cbc:ID>' . $first['number'] . '</cbc:ID>', $xml);
        self::assertStringContainsString('<cac:CreditNoteLine>', $xml);

        // Journal : la note de crédit en négatif, la facture annulée reste.
        $day = substr((string) $credit['issued_at'], 0, 10);
        $csv = (new JournalExporter($this->db))->csv($day, $day, 'NC');
        self::assertStringContainsString((string) $credit['number'], $csv);
        self::assertStringContainsString('Note de crédit (annule ' . $first['number'] . ')', $csv);
        self::assertStringContainsString(';-121,00', $csv);
    }
}
