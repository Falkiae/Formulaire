<?php

declare(strict_types=1);

namespace Keepnew\Tests\Invoice;

use Keepnew\Core\Database;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\InvoiceService;
use PHPUnit\Framework\TestCase;

/**
 * Brouillon de facture : relu et modifié avant d'être émis.
 * Un brouillon n'a pas de numéro, ne bloque pas la prestation et suit
 * ses changements tant qu'on ne l'a pas modifié à la main.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class InvoiceDraftTest extends TestCase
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

    private function completedBooking(int $totalCents): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $customerId = $this->db->insert('customers', [
            'type' => 'b2c', 'first_name' => 'Léa', 'last_name' => 'Brouillon' . $this->tag,
            'email' => 'draft-' . $this->tag . '-' . random_int(1, 99999) . '@example.test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $addressId = $this->db->insert('addresses', [
            'customer_id' => $customerId, 'street' => 'Rue Haute', 'number' => '3',
            'postal_code' => '4000', 'city' => 'Liège', 'country' => 'BE',
        ]);
        $ht = (int) round($totalCents / 1.21);
        $booking = $this->db->insert('bookings', [
            'reference' => 'KN-D-' . strtoupper(bin2hex(random_bytes(4))), 'customer_id' => $customerId, 'status' => 'completed',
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

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        return (array) $this->db->selectOne('SELECT * FROM invoices WHERE id = ?', [$id]);
    }

    public function testDraftHasNoNumberAndMatchesTheBooking(): void
    {
        $service = new InvoiceService($this->db);
        $booking = $this->completedBooking(9000);
        $draft = $service->draftFromBooking($booking);

        self::assertSame('draft', $draft['status']);
        self::assertNull($draft['number']);
        self::assertSame(9000, (int) $draft['total_cents']);
        self::assertSame('Nettoyage matelas', $this->db->scalar('SELECT description FROM invoice_lines WHERE invoice_id = ?', [(int) $draft['id']]));

        // Appelé deux fois : on retrouve le même brouillon.
        self::assertSame((int) $draft['id'], (int) $service->draftFromBooking($booking)['id']);
    }

    public function testEditedDraftTotalIsTheSumOfTvacLines(): void
    {
        $service = new InvoiceService($this->db);
        $id = (int) $service->draftFromBooking($this->completedBooking(9000))['id'];

        self::assertNull($service->updateDraft($id, [
            'bill_kind' => 'particulier', 'bill_name' => 'Léa', 'vat_rate_bp' => 2100,
            'lines' => [
                ['description' => 'Canapé 4 à 5 places', 'quantity' => '1', 'unit_ttc' => '150'],
                ['description' => 'Matelas 1 personne', 'quantity' => '2', 'unit_ttc' => '90'],
                ['description' => 'Coussin', 'quantity' => '1', 'unit_ttc' => '15'],
            ],
        ]));

        $row = $this->row($id);
        self::assertSame(34500, (int) $row['total_cents'], 'Et non 345,01 €.');
        self::assertSame((int) $row['total_cents'], (int) $row['subtotal_cents'] + (int) $row['vat_cents']);
        $lines = $this->db->select('SELECT description, line_total_cents FROM invoice_lines WHERE invoice_id = ? ORDER BY sort_order', [$id]);
        self::assertSame((int) $row['subtotal_cents'], array_sum(array_map('intval', array_column($lines, 'line_total_cents'))), 'Les lignes HTVA tombent sur la base.');
        self::assertSame(InvoiceService::ROUNDING_LABEL, end($lines)['description']);

        // Ré-enregistré avec la ligne d'arrondi renvoyée : elle n'est pas doublée.
        self::assertNull($service->updateDraft($id, [
            'bill_kind' => 'particulier', 'bill_name' => 'Léa', 'vat_rate_bp' => 2100,
            'lines' => [
                ['description' => 'Canapé 4 à 5 places', 'quantity' => '1', 'unit_ttc' => '150'],
                ['description' => 'Matelas 1 personne', 'quantity' => '2', 'unit_ttc' => '90'],
                ['description' => 'Coussin', 'quantity' => '1', 'unit_ttc' => '15'],
                ['description' => InvoiceService::ROUNDING_LABEL, 'quantity' => '1', 'unit_ttc' => '-0,01'],
            ],
        ]));
        self::assertSame(34500, (int) $this->row($id)['total_cents']);
        self::assertSame(4, (int) $this->db->scalar('SELECT COUNT(*) FROM invoice_lines WHERE invoice_id = ?', [$id]));
    }

    public function testEditedDraftIsIssuedWithItsChanges(): void
    {
        $service = new InvoiceService($this->db);
        $id = (int) $service->draftFromBooking($this->completedBooking(9000))['id'];

        $error = $service->updateDraft($id, [
            'bill_kind' => 'entreprise', 'bill_name' => 'ACME ' . $this->tag, 'bill_contact' => 'Léa',
            'bill_vat' => 'BE 0417.497.106', 'bill_address' => "Rue Haute 3\n\n4000 Liège", 'bill_email' => '',
            'vat_rate_bp' => 2100, 'note' => 'Bon de commande 42',
            'lines' => [
                ['description' => 'Nettoyage matelas 2 places (chambre parents)', 'quantity' => '1', 'unit_ttc' => '121'],
                ['description' => '', 'quantity' => '', 'unit_ttc' => ''],
                ['description' => 'Geste commercial', 'quantity' => '1', 'unit_ttc' => '-12,10'],
            ],
        ]);
        self::assertNull($error);

        $row = $this->row($id);
        self::assertSame(1, (int) $row['bill_company']);
        self::assertSame('BE0417497106', $row['bill_vat']);
        self::assertSame("Rue Haute 3\n4000 Liège", $row['bill_address']);
        self::assertSame(9000, (int) $row['subtotal_cents']);
        self::assertSame(1890, (int) $row['vat_cents']);
        self::assertSame(10890, (int) $row['total_cents']);
        self::assertNotNull($row['edited_at']);
        self::assertSame(2, (int) $this->db->scalar('SELECT COUNT(*) FROM invoice_lines WHERE invoice_id = ?', [$id]));

        $issued = $service->issue($id);
        self::assertSame('issued', $issued['status']);
        self::assertSame('F', $issued['series']);
        self::assertMatchesRegularExpression('#^INV / \d{4} / \d{5}$#', (string) $issued['number']);
        self::assertSame(10890, (int) $issued['total_cents']);
        self::assertSame('Nettoyage matelas 2 places (chambre parents)', $this->db->scalar(
            'SELECT description FROM invoice_lines WHERE invoice_id = ? ORDER BY sort_order LIMIT 1', [$id]
        ));

        // Une fois émise, plus de modification possible.
        self::assertNotNull($service->updateDraft($id, ['bill_name' => 'Autre', 'lines' => [['description' => 'x', 'quantity' => '1', 'unit_ttc' => '1']]]));
    }

    public function testInvalidDraftInputIsRefused(): void
    {
        $service = new InvoiceService($this->db);
        $id = (int) $service->draftFromBooking($this->completedBooking(9000))['id'];
        $base = ['bill_name' => 'Léa', 'vat_rate_bp' => 2100, 'lines' => [['description' => 'A', 'quantity' => '1', 'unit_ttc' => '10']]];

        self::assertNotNull($service->updateDraft($id, ['bill_kind' => 'entreprise', 'bill_vat' => 'BE123'] + $base));
        self::assertNotNull($service->updateDraft($id, ['bill_email' => 'pas-un-email'] + $base));
        self::assertNotNull($service->updateDraft($id, ['lines' => []] + $base));
        self::assertNotNull($service->updateDraft($id, ['lines' => [['description' => 'A', 'quantity' => '1', 'unit_ttc' => '-5']]] + $base));
        self::assertNotNull($service->updateDraft($id, ['lines' => [['description' => '', 'quantity' => '1', 'unit_ttc' => '5']]] + $base));
        self::assertNull($this->row($id)['edited_at']);
    }

    public function testDraftFollowsTheBookingUntilEdited(): void
    {
        $service = new InvoiceService($this->db);
        $booking = $this->completedBooking(9000);
        $id = (int) $service->draftFromBooking($booking)['id'];

        $this->db->run("UPDATE booking_items SET label_snapshot = 'Nettoyage canapé' WHERE booking_id = ?", [$booking]);
        $service->syncDraft($booking);
        self::assertSame('Nettoyage canapé', $this->db->scalar('SELECT description FROM invoice_lines WHERE invoice_id = ?', [$id]));

        $service->updateDraft($id, ['bill_name' => 'Léa', 'vat_rate_bp' => 2100,
            'lines' => [['description' => 'Intitulé du client', 'quantity' => '1', 'unit_ttc' => '90']]]);
        $this->db->run("UPDATE booking_items SET label_snapshot = 'Autre chose' WHERE booking_id = ?", [$booking]);
        $service->syncDraft($booking);
        self::assertSame('Intitulé du client', $this->db->scalar('SELECT description FROM invoice_lines WHERE invoice_id = ?', [$id]));

        // « Reprendre depuis la prestation » annule les modifications.
        $service->refreshDraft($id);
        self::assertSame('Autre chose', $this->db->scalar('SELECT description FROM invoice_lines WHERE invoice_id = ?', [$id]));
        self::assertNull($this->row($id)['edited_at']);
    }

    public function testDraftNeitherCountsNorLocksNorCredits(): void
    {
        $service = new InvoiceService($this->db);
        $booking = $this->completedBooking(9000);
        $id = (int) $service->draftFromBooking($booking)['id'];

        self::assertSame(0, (int) $this->db->scalar(
            'SELECT COUNT(*) FROM invoices WHERE booking_id = ? AND ' . InvoiceService::ISSUED, [$booking]
        ));
        try {
            $service->creditNote($id, 'Erreur');
            self::fail('Un brouillon ne doit pas pouvoir être annulé par une note de crédit.');
        } catch (\DomainException) {
        }

        $pdf = (new InvoicePdf($this->db))->render($id);
        self::assertIsArray($pdf);
        self::assertStringStartsWith('%PDF', $pdf['content']);
        self::assertStringContainsString('BROUILLON', $pdf['name']);

        self::assertTrue($service->deleteDraft($id));
        self::assertFalse((bool) $this->db->selectOne('SELECT id FROM invoices WHERE id = ?', [$id]));

        // Une facture émise ne se supprime pas.
        $issued = $service->createFromBooking($booking);
        self::assertFalse($service->deleteDraft((int) $issued['id']));
    }
}
