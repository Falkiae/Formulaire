<?php

declare(strict_types=1);

namespace Keepnew\Tests\Tech;

use Keepnew\Booking\BookingEditService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Tech\FieldEditService;
use PHPUnit\Framework\TestCase;

/**
 * « Modifier la prestation » dans l'app technicien : autre taille, option,
 * prestation ajoutée ou retirée, ligne à prix libre. Total, durée du
 * rendez-vous et trace (ce qui était prévu) suivent.
 *
 * Catalogue du seed : service 4 « Nettoyage canapé », 3 places = 79 € HTVA et
 * 75 min, 4 places = +15 € et +15 min ; extra 7 « anti-taches » 29 € / 15 min ;
 * service 5 « matelas », 140 cm = 59 € / 45 min.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class FieldEditTest extends TestCase
{
    private Database $db;
    private FieldEditService $service;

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
        $catalog = new CatalogRepository($this->db);
        $this->service = new FieldEditService($this->db, new BookingEditService($this->db, $catalog), $catalog);
    }

    /**
     * Un canapé 3 places réservé depuis le formulaire public (durée de ligne à
     * 0 : elle est portée par le rendez-vous), en cours chez le client.
     *
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function job(string $bookingStatus = 'confirmed'): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $tag = bin2hex(random_bytes(4));
        $customerId = $this->db->insert('customers', [
            'type' => 'b2c', 'first_name' => 'Marc', 'last_name' => 'Terrain' . $tag,
            'email' => 'terrain-' . $tag . '@example.test', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $addressId = $this->db->insert('addresses', [
            'customer_id' => $customerId, 'street' => 'Rue Haute', 'number' => '3',
            'postal_code' => '4000', 'city' => 'Liège', 'country' => 'BE',
        ]);
        $bookingId = $this->db->insert('bookings', [
            'reference' => 'KN-T-' . strtoupper($tag), 'customer_id' => $customerId, 'status' => $bookingStatus,
            'address_id' => $addressId, 'vat_rate_bp' => 2100,
            'subtotal_cents' => 7900, 'vat_cents' => 1659, 'total_cents' => 9559, 'total_duration_min' => 75,
            'manage_token' => bin2hex(random_bytes(16)), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $jobId = $this->db->insert('jobs', [
            'booking_id' => $bookingId, 'mode' => 'onsite', 'status' => 'in_progress', 'address_id' => $addressId,
            'scheduled_start' => '2027-01-11 08:00:00', 'scheduled_end' => '2027-01-11 09:15:00',
            'active_duration_min' => 75, 'occupancy_duration_min' => 75,
        ]);
        $itemId = $this->db->insert('booking_items', [
            'booking_id' => $bookingId, 'job_id' => $jobId, 'service_id' => 4, 'variant_id' => 21, 'mode' => 'onsite',
            'label_snapshot' => 'Nettoyage canapé — 3 places', 'quantity' => 1,
            'unit_price_cents' => 7900, 'unit_duration_min' => 0, 'line_total_cents' => 7900,
        ]);

        return [$this->load($jobId), $itemId];
    }

    /** @return array<string, mixed> */
    private function load(int $jobId): array
    {
        return (array) $this->db->selectOne(
            'SELECT j.*, b.reference, b.customer_id, b.total_cents FROM jobs j JOIN bookings b ON b.id = j.booking_id WHERE j.id = ?',
            [$jobId],
        );
    }

    public function testSizeOptionAddedServiceAndFreeLineUpdateEverything(): void
    {
        [$job, $itemId] = $this->job();

        $result = $this->service->apply($job, [
            'items' => [$itemId => ['variant' => '22', 'qty' => '1', 'extras_sent' => '1', 'extras' => ['7']]],
            'add' => [['service_id' => '5', 'variant' => '26', 'qty' => '2']],
            'custom' => [['label' => 'Coussin', 'price' => '12,10', 'qty' => '1']],
        ], 0, 'Sofia M.');

        self::assertTrue($result['changed']);
        self::assertSame(9559, $result['before']);
        // (94 + 29) + 2 × 59 + 10 = 251 € HTVA, + 21 % = 303,71 €.
        self::assertSame(30371, $result['after']);
        self::assertSame(30371, (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = ?', [(int) $job['booking_id']]));

        $line = $this->db->selectOne('SELECT variant_id, unit_price_cents, line_total_cents, label_snapshot FROM booking_items WHERE id = ?', [$itemId]);
        self::assertSame(22, (int) $line['variant_id']);
        self::assertSame(12300, (int) $line['line_total_cents']);
        self::assertStringContainsString('4 places', (string) $line['label_snapshot']);

        // Durée : 75 + 15 (taille) + 15 (option) + 2 × 45 (matelas) = 195 min.
        $after = $this->load((int) $job['id']);
        self::assertSame(195, (int) $after['active_duration_min']);
        self::assertSame('2027-01-11 11:15:00', $after['scheduled_end']);

        // Trace : historique, note client, photo « avant ».
        $note = (string) $this->db->scalar('SELECT note FROM booking_status_history WHERE job_id = ? ORDER BY id DESC LIMIT 1', [(int) $job['id']]);
        self::assertStringContainsString('Modifiée sur place par Sofia M.', $note);
        self::assertStringContainsString('95,59 € → 303,71 €', $note);
        self::assertNotNull($after['field_edited_at']);

        $changes = $this->service->changes($after);
        self::assertNotNull($changes);
        self::assertSame(9559, $changes['total']);
        self::assertSame(['taille', 'options'], $changes['tags'][$itemId]);
        self::assertCount(3, $changes['tags']);
    }

    public function testSecondEditKeepsWhatWasPlannedAndShowsRemovedLines(): void
    {
        [$job, $itemId] = $this->job();
        $this->service->apply($job, ['add' => [['service_id' => '5', 'variant' => '26', 'qty' => '1']]], 0, '');
        $job = $this->load((int) $job['id']);

        // Le canapé prévu est retiré, le matelas ajouté reste.
        $this->service->apply($job, ['items' => [$itemId => ['remove' => '1']]], 0, '');
        $job = $this->load((int) $job['id']);

        $changes = $this->service->changes($job);
        self::assertSame(9559, $changes['total'], 'Le total prévu reste celui d\'avant la première modification.');
        self::assertCount(1, $changes['removed']);
        self::assertSame($itemId, $changes['removed'][0]['id']);
        self::assertSame(7139, (int) $job['total_cents']);
        self::assertSame(45, (int) $job['active_duration_min']);
    }

    public function testNothingChangedLeavesNoTrace(): void
    {
        [$job, $itemId] = $this->job();
        $result = $this->service->apply($job, ['items' => [$itemId => ['variant' => '21', 'qty' => '1', 'extras_sent' => '1']]], 0, '');

        self::assertFalse($result['changed']);
        self::assertNull($this->load((int) $job['id'])['field_edit_before']);
        self::assertNull($this->service->changes($this->load((int) $job['id'])));
    }

    public function testTheLastServiceCannotBeRemoved(): void
    {
        [$job, $itemId] = $this->job();

        $this->expectException(HttpException::class);
        $this->service->apply($job, ['items' => [$itemId => ['remove' => '1']]], 0, '');
    }

    public function testACancelledBookingIsLocked(): void
    {
        [$job] = $this->job('cancelled');

        self::assertNotNull($this->service->lockReason((int) $job['booking_id']));
        $this->expectException(HttpException::class);
        $this->service->apply($job, ['add' => [['service_id' => '5', 'qty' => '1']]], 0, '');
    }

    public function testFreeLineWithoutPriceIsRefusedAndNothingIsSaved(): void
    {
        [$job] = $this->job();
        try {
            $this->service->apply($job, [
                'add' => [['service_id' => '5', 'variant' => '26', 'qty' => '1']],
                'custom' => [['label' => 'Coussin', 'price' => '']],
            ], 0, '');
            self::fail('Une ligne « Autre » sans prix doit être refusée.');
        } catch (HttpException $e) {
            self::assertStringContainsString('prix', $e->getMessage());
        }
        // Tout ou rien : le matelas n'a pas été ajouté.
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM booking_items WHERE job_id = ?', [(int) $job['id']]));
    }
}
