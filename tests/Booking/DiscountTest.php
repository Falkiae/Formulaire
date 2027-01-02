<?php

declare(strict_types=1);

namespace Keepnew\Tests\Booking;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\DiscountInput;
use Keepnew\Booking\HoldService;
use Keepnew\Booking\SeriesService;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Form\FormRepository;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Money;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/**
 * Remise du bureau, à la création d'une prestation ou sur sa fiche : en prix
 * client, au centime près. Demande KN_TEST_DSN.
 */
final class DiscountTest extends TestCase
{
    use Sandbox;

    private Database $db;
    private BookingService $bookings;
    private BookingEditService $edits;
    private SeriesService $series;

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
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    /** @param list<int> $prices prix TVAC de prestations sur mesure */
    private function book(array $prices): array
    {
        return $this->bookings->createByAdmin(null, [
            'first_name' => 'Alex', 'last_name' => 'Remise', 'email' => 'remise-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00',
        ], 'workshop', null, [], array_map(static fn (int $c): array => [
            'custom' => 1, 'label' => 'Travail à ' . $c, 'price_tvac_cents' => $c, 'duration_min' => 60, 'quantity' => 1,
        ], $prices));
    }

    private function booking(int $id): array
    {
        return $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $id]) ?? [];
    }

    public function testRoundAmountsStayRound(): void
    {
        foreach ([2100, 1200, 600, 0] as $rate) {
            for ($t = 5; $t <= 60000; $t += 5) {
                self::assertSame($t, Money::discountTvac(Money::removeVat($t, $rate), $rate));
            }
        }
        // Le prix d'une ligne, lui, ne change pas.
        self::assertSame(999, Money::lineTvac(826, 2100));
        self::assertSame(-1000, Money::lineTvac(-826, 2100));
    }

    public function testReadsWhatTheOfficeTypes(): void
    {
        self::assertSame(1000, DiscountInput::tvac('10', 'amount', 18000));
        self::assertSame(1250, DiscountInput::tvac(' 12,50 € ', 'amount', 18000));
        self::assertSame(2700, DiscountInput::tvac('15 %', 'percent', 18000));
        self::assertSame(0, DiscountInput::tvac('', 'amount', 18000));
        self::assertSame(18000, DiscountInput::tvac('180', 'amount', 18000));
        foreach ([['dix', 'amount'], ['-5', 'amount'], ['101', 'percent'], ['181', 'amount'], ['1e3', 'amount']] as [$v, $u]) {
            try {
                DiscountInput::tvac($v, $u, 18000);
                self::fail($v . ' accepté');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('discount', $e->errors());
            }
        }
    }

    public function testTenEurosOffGivesARoundTotalUpToTheInvoice(): void
    {
        $b = $this->book([18000]);
        $this->edits->setDiscountTvac($b['booking_id'], 1000);
        self::assertSame(17000, (int) $this->booking($b['booking_id'])['total_cents']);

        $invoices = new InvoiceService($this->db);
        $id = (int) $invoices->draftFromBooking($b['booking_id'])['id'];
        $inv = $this->db->selectOne('SELECT * FROM invoices WHERE id = :i', ['i' => $id]);
        self::assertSame(17000, (int) $inv['total_cents']);
        self::assertSame((int) $inv['subtotal_cents'], (int) $this->db->scalar('SELECT SUM(line_total_cents) FROM invoice_lines WHERE invoice_id = :i', ['i' => $id]));

        // La remise suivante remplace la première, et le brouillon suit.
        $this->edits->setDiscountTvac($b['booking_id'], 2500);
        self::assertSame(15500, (int) $this->booking($b['booking_id'])['total_cents']);
        self::assertSame(15500, (int) $this->db->scalar('SELECT total_cents FROM invoices WHERE id = :i', ['i' => $id]));
        $this->edits->setDiscountTvac($b['booking_id'], 0);
        self::assertSame(18000, (int) $this->booking($b['booking_id'])['total_cents']);
    }

    public function testOnTopOfTheGroupDiscountAndForFree(): void
    {
        $b = $this->book([15000, 9000, 4500]);
        $total = (int) $this->booking($b['booking_id'])['total_cents'];
        self::assertSame($total, $b['total_cents']);
        $this->edits->setDiscountTvac($b['booking_id'], 2850); // remise groupée
        $this->edits->setDiscountTvac($b['booking_id'], 1000, true);
        self::assertSame($total - 3850, (int) $this->booking($b['booking_id'])['total_cents']);

        // Tout offert : pas un centime d'arrondi ne reste.
        $this->edits->setDiscountTvac($b['booking_id'], $this->edits->subtotalTvac($b['booking_id']));
        $row = $this->booking($b['booking_id']);
        self::assertSame([0, 0], [(int) $row['total_cents'], (int) $row['vat_cents']]);
    }

    public function testEveryRecurringDateGetsTheDiscount(): void
    {
        $b = $this->book([18000]);
        $this->edits->setDiscountTvac($b['booking_id'], 1000, true);
        $tpl = $this->series->snapshot($b['booking_id']);
        self::assertSame(17000, SeriesService::totals($tpl)['total']);
        $tech = (int) $this->db->scalar('SELECT id FROM technicians WHERE is_active = 1 ORDER BY id LIMIT 1');
        $rule = $this->series->validate([
            'every_n' => '1', 'every_unit' => 'month', 'month_mode' => 'nth', 'first_date' => '2031-01-14', 'arrival_time' => '09:00', 'technician_id' => (string) $tech,
            'end_mode' => 'count', 'count' => '3',
        ]);
        $s = $this->series->createFrom($b['booking_id'], $rule, SeriesService::rowsFrom('', SeriesService::datesFor($rule)), null);
        $totals = array_column($this->db->select('SELECT total_cents FROM bookings WHERE series_id = :s', ['s' => $s['id']]), 'total_cents');
        self::assertSame([17000, 17000, 17000], array_map('intval', $totals));
    }
}
