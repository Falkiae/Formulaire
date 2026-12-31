<?php

declare(strict_types=1);

namespace Keepnew\Tests\Booking;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Booking\SeriesService;
use Keepnew\Booking\Utilities;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Form\FormRepository;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/**
 * Prestation sur mesure : un nom, un prix et une durée pour une seule commande,
 * jamais enregistrés dans le catalogue. Demande KN_TEST_DSN.
 */
final class CustomLineTest extends TestCase
{
    use Sandbox;

    private Database $db;
    private BookingService $bookings;
    private BookingEditService $edits;
    private SeriesService $series;
    private Utilities $utilities;

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $this->bookings = new BookingService($this->db, new CartService($this->db, $catalog, $resolver, $calc, $pricing), $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $notifications);
        $this->edits = new BookingEditService($this->db, $catalog);
        $this->series = new SeriesService($this->db, $this->bookings, new SubscriptionService($this->db, $catalog, $this->edits), $notifications);
        $this->utilities = new Utilities($this->db);
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    /** @param list<array<string, mixed>> $lines */
    private function book(array $lines, string $mode = 'onsite'): array
    {
        return $this->bookings->createByAdmin(null, [
            'first_name' => 'Alex', 'last_name' => 'Mesure', 'email' => 'mesure-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00',
        ], $mode, null, ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé'], $lines);
    }

    /** @return array<string, mixed> */
    private static function own(array $over = []): array
    {
        return $over + ['custom' => 1, 'label' => '12 chaises de bureau', 'price_tvac_cents' => 18000, 'duration_min' => 150, 'quantity' => 1];
    }

    private function job(int $id): array
    {
        return $this->db->selectOne('SELECT * FROM jobs WHERE id = :id', ['id' => $id]) ?? [];
    }

    private function total(int $booking): int
    {
        return (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :id', ['id' => $booking]);
    }

    public function testAloneAtHomeAndAtTheWorkshop(): void
    {
        $services = (int) $this->db->scalar('SELECT COUNT(*) FROM services');
        foreach (['onsite', 'workshop'] as $mode) {
            $r = $this->book([self::own(['quantity' => 2])], $mode);
            $job = $this->job($r['job_id']);
            self::assertSame($mode, $job['mode']);
            self::assertSame(300, (int) $job['active_duration_min']);
            self::assertSame(36000, $this->total($r['booking_id']));
            self::assertFalse($this->utilities->bookingNeeds($r['booking_id']));
            self::assertSame('12 chaises de bureau', $this->db->scalar('SELECT label_snapshot FROM booking_items WHERE booking_id = :b', ['b' => $r['booking_id']]));
        }
        self::assertSame($services, (int) $this->db->scalar('SELECT COUNT(*) FROM services'), 'Rien ne s\'ajoute au catalogue.');
    }

    public function testWithCatalogueLines(): void
    {
        $sofa = $this->book([['service_id' => $this->sofa, 'quantity' => 1]]);
        $both = $this->book([['service_id' => $this->sofa, 'quantity' => 1], self::own()]);
        self::assertSame($this->total($sofa['booking_id']) + 18000, $this->total($both['booking_id']));
        self::assertSame((int) $this->job($sofa['job_id'])['active_duration_min'] + 150, (int) $this->job($both['job_id'])['active_duration_min']);
        self::assertSame(150, $this->bookings->workOf([self::own()], 'onsite')['active']);
    }

    public function testNameAndDurationAreRequired(): void
    {
        foreach ([['label' => '  '], ['duration_min' => 0]] as $bad) {
            try {
                $this->book([self::own($bad)]);
                self::fail('Refus attendu.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('lines', $e->errors());
            }
        }
    }

    public function testVehicleNeedsWaterAtHomeOnly(): void
    {
        $slot = ['onsite' => ['start_utc' => '2031-03-10 09:00:00', 'technician_id' => $this->tech['karim']]];
        $home = $this->book([self::own(['label' => 'Tracteur', 'utilities' => 1])]);
        self::assertTrue($this->utilities->waiting($home['booking_id']));
        try {
            $this->bookings->schedule($home['manage_token'], $slot);
            self::fail('Refus attendu.');
        } catch (HttpException $e) {
            self::assertSame(422, $e->statusCode());
        }
        $this->utilities->confirm($home['booking_id'], 'office');
        $this->bookings->schedule($home['manage_token'], $slot);
        self::assertSame('scheduled', $this->job($home['job_id'])['status']);

        self::assertFalse($this->utilities->bookingNeeds($this->book([self::own(['utilities' => 1])], 'workshop')['booking_id']));

        // Ajouté à un rendez-vous déjà daté : « Oui » d'abord.
        $dated = $this->book([['service_id' => $this->sofa, 'quantity' => 1]]);
        $this->bookings->schedule($dated['manage_token'], ['onsite' => ['start_utc' => '2031-03-10 13:00:00', 'technician_id' => $this->tech['karim']]]);
        try {
            $this->edits->addCustomLine($dated['booking_id'], $dated['job_id'], 'Tracteur', 10000, 1, 60, true);
            self::fail('Refus attendu.');
        } catch (HttpException $e) {
            self::assertSame(422, $e->statusCode());
        }
        self::assertGreaterThan(0, $this->edits->addCustomLine($dated['booking_id'], $dated['job_id'], 'Chaises', 10000, 1, 60));
    }

    public function testEveryDateOfASeriesKeepsIt(): void
    {
        $rule = $this->series->validate([
            'every_n' => 1, 'every_unit' => 'month', 'month_mode' => 'nth', 'first_date' => '2031-03-10', 'arrival_time' => '09:00',
            'technician_id' => $this->tech['karim'], 'end_mode' => 'count', 'count' => 3,
        ]);
        $r = $this->book([self::own()]);
        $s = $this->series->createFrom($r['booking_id'], $rule, SeriesService::rowsFrom('', SeriesService::datesFor($rule)), null);
        $rows = $this->db->select('SELECT j.active_duration_min AS d, b.total_cents AS t, i.label_snapshot AS l FROM bookings b JOIN jobs j ON j.booking_id = b.id JOIN booking_items i ON i.booking_id = b.id WHERE b.series_id = :s', ['s' => $s['id']]);
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            self::assertSame([150, 18000, '12 chaises de bureau'], [(int) $row['d'], (int) $row['t'], $row['l']]);
        }
    }

    public function testCorrectedOnTheSheet(): void
    {
        $r = $this->book([self::own(), ['service_id' => $this->sofa, 'quantity' => 1]]);
        $before = (int) $this->job($r['job_id'])['active_duration_min'];
        $items = array_column($this->db->select('SELECT id, service_id FROM booking_items WHERE booking_id = :b', ['b' => $r['booking_id']]), 'id', 'service_id');
        $this->edits->updateLine($r['booking_id'], (int) $items[''], 10000, 2, '14 chaises', 120);
        self::assertSame($before - 150 + 240, (int) $this->job($r['job_id'])['active_duration_min']);
        self::assertSame(240, $this->edits->lineMinutes((int) $items['']));
        self::assertSame('14 chaises', $this->db->scalar('SELECT label_snapshot FROM booking_items WHERE id = :i', ['i' => $items['']]));

        // Une ligne du catalogue garde son nom et sa durée.
        $minutes = $this->edits->lineMinutes((int) $items[$this->sofa]);
        $this->edits->updateLine($r['booking_id'], (int) $items[$this->sofa], 5000, 1, 'Autre nom', 5);
        self::assertSame($minutes, $this->edits->lineMinutes((int) $items[$this->sofa]));
        self::assertNotSame('Autre nom', $this->db->scalar('SELECT label_snapshot FROM booking_items WHERE id = :i', ['i' => $items[$this->sofa]]));

        $this->edits->removeLine($r['booking_id'], (int) $items['']);
        self::assertSame($before - 150, (int) $this->job($r['job_id'])['active_duration_min']);
    }
}
