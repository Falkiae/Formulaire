<?php

declare(strict_types=1);

namespace Keepnew\Tests\Booking;

use Keepnew\Admin\DispatchService;
use Keepnew\Availability\EngineConfig;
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
 * Eau et électricité : un véhicule ne se réserve à domicile qu'après « Oui ».
 *
 * « seats » joue le véhicule (domicile 121 €, atelier 96,80 € TVAC), « sofa »
 * le canapé, qui ne se fait qu'à domicile. Demande KN_TEST_DSN.
 */
final class UtilitiesTest extends TestCase
{
    use Sandbox;

    private const MONDAY = '2031-03-10';

    private Database $db;
    private CartService $cart;
    private BookingService $bookings;
    private BookingEditService $edits;
    private NotificationService $notifications;
    private SubscriptionService $subs;
    private SeriesService $series;
    private Utilities $utilities;

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        $this->db->run('UPDATE services SET needs_utilities = (id = :s)', ['s' => $this->seats]);
        $this->db->run("UPDATE service_delivery_modes SET price_cents = 10000 WHERE service_id = :s AND mode = 'onsite'", ['s' => $this->seats]);
        $this->db->run("UPDATE service_delivery_modes SET price_cents = 8000, active_duration_min = 60, occupancy_duration_min = 60 WHERE service_id = :s AND mode = 'workshop'", ['s' => $this->seats]);
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $this->cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);
        $this->notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $this->bookings = new BookingService($this->db, $this->cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $this->notifications);
        $this->edits = new BookingEditService($this->db, $catalog);
        $this->subs = new SubscriptionService($this->db, $catalog, $this->edits);
        $this->series = new SeriesService($this->db, $this->bookings, $this->subs, $this->notifications);
        $this->utilities = new Utilities($this->db);
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    /** @return array<string, mixed> */
    private function book(array $services = [], string $mode = 'onsite'): array
    {
        return $this->bookings->createByAdmin(null, [
            'first_name' => 'Alex', 'last_name' => 'Eau', 'email' => 'eau-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00',
        ], $mode, null, ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé'], array_map(
            static fn (int $s): array => ['service_id' => $s, 'quantity' => 1],
            $services === [] ? [$this->seats] : $services,
        ));
    }

    /** @return array{onsite:array{start_utc:string, technician_id:int}} */
    private function slot(string $hour = '09:00', string $who = 'karim'): array
    {
        return ['onsite' => ['start_utc' => self::MONDAY . ' ' . $hour . ':00', 'technician_id' => $this->tech[$who]]];
    }

    private function dispatch(): DispatchService
    {
        return new DispatchService($this->db, new \Keepnew\Geo\HaversineGeoProvider(), new EngineConfig());
    }

    private function booking(int $id): array
    {
        return $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $id]) ?? [];
    }

    private function refused(int $code, callable $do): void
    {
        try {
            $do();
            self::fail('Refus attendu.');
        } catch (HttpException $e) {
            self::assertSame($code, $e->statusCode(), $e->getMessage());
        }
    }

    public function testNoDateAtHomeWithoutYes(): void
    {
        $r = $this->book();
        self::assertTrue($this->utilities->waiting($r['booking_id']));
        self::assertSame(['status' => 'unknown', 'detail' => ''], $this->utilities->state($r['booking_id']));
        $this->refused(422, fn () => $this->bookings->schedule($r['manage_token'], $this->slot()));
        self::assertSame('unscheduled', $this->db->scalar('SELECT status FROM jobs WHERE id = :j', ['j' => $r['job_id']]));

        $this->utilities->confirm($r['booking_id'], 'client');
        $this->bookings->schedule($r['manage_token'], $this->slot());
        self::assertSame('scheduled', $this->db->scalar('SELECT status FROM jobs WHERE id = :j', ['j' => $r['job_id']]));
        self::assertSame('yes', $this->utilities->state($r['booking_id'])['status']);
    }

    public function testPlanningRefusesThenPlaces(): void
    {
        $r = $this->book();
        $at = self::MONDAY . 'T09:00:00+00:00';
        $refused = $this->dispatch()->reassign($r['job_id'], $this->tech['karim'], $at, null, true);
        self::assertFalse($refused['ok']);
        self::assertTrue($refused['utilities']);

        // La réponse et le placement vont ensemble : si le placement échoue,
        // la réponse n'est pas gardée.
        $d = $this->dispatch();
        $lost = $d->orNothing(fn () => $this->utilities->confirm($r['booking_id'], 'office'), static fn (): array => ['ok' => false, 'conflict' => true]);
        self::assertTrue($lost['conflict']);
        self::assertTrue($this->utilities->waiting($r['booking_id']));

        $placed = $d->orNothing(
            fn () => $this->utilities->confirm($r['booking_id'], 'office'),
            fn (): array => $d->reassign($r['job_id'], $this->tech['karim'], $at, null, true),
        );
        self::assertTrue($placed['ok']);
        self::assertFalse($this->utilities->waiting($r['booking_id']));
    }

    public function testOtherServicesAndTheWorkshopAskNothing(): void
    {
        $sofa = $this->book([$this->sofa]);
        self::assertNull($this->utilities->state($sofa['booking_id']));
        $this->bookings->schedule($sofa['manage_token'], $this->slot());

        $shop = $this->book([], 'workshop');
        self::assertFalse($this->utilities->waiting($shop['booking_id']));
        // Revenir à domicile repose la question.
        self::assertTrue($this->utilities->waiting($shop['booking_id'], 'onsite'));
    }

    public function testOnlineCartNeedsTheAnswer(): void
    {
        $customer = ['first_name' => 'Alex', 'last_name' => 'Eau', 'email' => 'eau-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00'];
        $address = ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé', 'lat' => 50.73, 'lng' => 5.69];
        $token = $this->cart->create();
        $this->cart->addItem($token, $this->seats, 'onsite', null, [], 1);
        $this->refused(422, fn () => $this->bookings->createFromCart($token, $customer, $address, $this->slot(), []));

        $this->cart->confirmUtilities($token);
        $r = $this->bookings->createFromCart($token, $customer, $address, $this->slot(), []);
        self::assertSame('client', $this->booking($r['booking_id'])['utilities_by']);
        self::assertCount(1, $r['bookings']);
    }

    public function testVehicleToTheWorkshopMakesTwoBookings(): void
    {
        $customer = ['first_name' => 'Alex', 'last_name' => 'Eau', 'email' => 'eau-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00'];
        $address = ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé', 'lat' => 50.73, 'lng' => 5.69];
        $token = $this->cart->create();
        $this->cart->addItem($token, $this->sofa, 'onsite', null, [], 1);
        $this->cart->addItem($token, $this->seats, 'onsite', null, [], 1);
        $this->cart->vehiclesToWorkshop($token);
        $slots = $this->slot() + ['workshop' => ['start_utc' => self::MONDAY . ' 09:00:00', 'technician_id' => $this->tech['sofia'], 'bay_id' => $this->bay]];

        // Un seul rendez-vous choisi pour deux lieux : refusé.
        $this->refused(422, fn () => $this->bookings->createFromCart($token, $customer, $address, $this->slot(), []));
        $r = $this->bookings->createFromCart($token, $customer, $address, $slots, []);
        self::assertCount(2, $r['bookings']);
        // Chacun à son lieu : pas de remise « à partir de la 2ᵉ ».
        $totals = array_map(fn (array $b): int => (int) $this->booking($b['booking_id'])['total_cents'], $r['bookings']);
        self::assertSame([13310, 9680], $totals);
        self::assertSame(['onsite', 'workshop'], array_map(fn (array $b): string => (string) $this->db->scalar('SELECT mode FROM jobs WHERE booking_id = :b', ['b' => $b['booking_id']]), $r['bookings']));
    }

    public function testUndatedBookingMovesToTheWorkshopAtItsPrice(): void
    {
        $r = $this->book();
        self::assertSame(12100, (int) $this->booking($r['booking_id'])['total_cents']);
        $offer = $this->edits->workshopOffer($r['booking_id']);
        self::assertSame([true, 12100, 9680], [$offer['possible'], $offer['now_cents'], $offer['then_cents']]);

        $this->edits->moveUndatedToWorkshop($r['booking_id']);
        $job = $this->db->selectOne('SELECT mode, active_duration_min, location_id FROM jobs WHERE id = :j', ['j' => $r['job_id']]);
        self::assertSame(['workshop', 60, $this->location], [$job['mode'], (int) $job['active_duration_min'], (int) $job['location_id']]);
        self::assertSame(9680, (int) $this->booking($r['booking_id'])['total_cents']);

        // Avec un canapé, l'atelier n'est pas possible : la raison le dit.
        $both = $this->book([$this->seats, $this->sofa]);
        $offer = $this->edits->workshopOffer($both['booking_id']);
        self::assertFalse($offer['possible']);
        self::assertStringContainsString('Prestation sofa', $offer['reason']);
        $this->refused(422, fn () => $this->edits->moveUndatedToWorkshop($both['booking_id']));
    }

    public function testAPriceSetByHandDoesNotMove(): void
    {
        $r = $this->book();
        $item = (int) $this->db->scalar('SELECT id FROM booking_items WHERE booking_id = :b', ['b' => $r['booking_id']]);
        $this->edits->updateLine($r['booking_id'], $item, 7000, 1);
        self::assertSame(8470, $this->edits->workshopOffer($r['booking_id'])['then_cents']);
    }

    public function testMissingOnSiteThenYesAgain(): void
    {
        $r = $this->book();
        $this->utilities->confirm($r['booking_id'], 'client');
        $this->utilities->markMissing($r['booking_id']);
        self::assertTrue($this->utilities->missing($r['booking_id']));
        self::assertSame('missing', $this->utilities->state($r['booking_id'])['status']);
        self::assertTrue($this->utilities->waiting($r['booking_id']));
        $this->utilities->confirm($r['booking_id'], 'office');
        self::assertFalse($this->utilities->missing($r['booking_id']));
    }

    public function testVehicleAddedToADatedAppointment(): void
    {
        $r = $this->book([$this->sofa]);
        $this->bookings->schedule($r['manage_token'], $this->slot());
        $this->refused(422, fn () => $this->edits->addCatalogLine($r['booking_id'], $r['job_id'], $this->seats, null, 1));
        $this->utilities->confirm($r['booking_id'], 'tech');
        self::assertGreaterThan(0, $this->edits->addCatalogLine($r['booking_id'], $r['job_id'], $this->seats, null, 1));
    }

    public function testOneAnswerForTheWholeSeries(): void
    {
        $rule = $this->series->validate([
            'every_n' => 1, 'every_unit' => 'month', 'month_mode' => 'nth', 'first_date' => self::MONDAY, 'arrival_time' => '09:00',
            'technician_id' => $this->tech['karim'], 'end_mode' => 'count', 'count' => 3,
        ]);
        $r = $this->book();
        $rows = SeriesService::rowsFrom('', SeriesService::datesFor($rule));
        $this->refused(422, fn () => $this->series->createFrom($r['booking_id'], $rule, $rows, null));

        $this->utilities->confirm($r['booking_id'], 'office');
        $s = $this->series->createFrom($r['booking_id'], $rule, $rows, null);
        $row = fn (): array => $this->db->selectOne('SELECT * FROM booking_series WHERE id = :s', ['s' => $s['id']]) ?? [];
        self::assertFalse($this->utilities->seriesWaiting($row()));
        self::assertSame(3, (int) $this->db->scalar('SELECT COUNT(*) FROM bookings WHERE series_id = :s AND utilities_at IS NOT NULL', ['s' => $s['id']]));

        // Série d'avant la règle : une ligne à vérifier, une réponse pour tout.
        $this->db->run('UPDATE booking_series SET utilities_at = NULL WHERE id = :s', ['s' => $s['id']]);
        $this->db->run('UPDATE bookings SET utilities_at = NULL, utilities_by = NULL WHERE series_id = :s', ['s' => $s['id']]);
        self::assertTrue($this->utilities->seriesWaiting($row()));
        $check = array_values(array_filter($this->utilities->toCheck(), static fn (array $u): bool => $u['name'] === 'Alex Eau'));
        self::assertCount(1, $check);
        self::assertSame(3, $check[0]['count']);
        $this->utilities->confirm($check[0]['booking_id'], 'office');
        self::assertSame([], array_filter($this->utilities->toCheck(), static fn (array $u): bool => $u['name'] === 'Alex Eau'));
        self::assertFalse($this->utilities->seriesWaiting($row()));
    }

    public function testSubscriptionNeedsTheAnswer(): void
    {
        $c = $this->db->insert('customers', ['email' => 'eau-' . bin2hex(random_bytes(5)) . '@example.test', 'first_name' => 'Alex', 'last_name' => 'Eau']);
        $a = $this->db->insert('addresses', ['customer_id' => $c, 'street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé']);
        $in = [
            'kind' => 'new', 'customer_id' => $c, 'address_id' => $a, 'service_id' => $this->seats, 'total_cleanings' => 2, 'price' => '200',
            'start_date' => self::MONDAY, 'first_date' => self::MONDAY, 'rhythm' => 'monthly_nth', 'cars_per_passage' => 1,
            'arrival_from' => '09:00', 'arrival_to' => '10:00', 'technician_id' => $this->tech['karim'],
        ];
        foreach (['', 'no'] as $answer) {
            try {
                $this->subs->validate($in + ['utilities' => $answer]);
                self::fail('Refus attendu.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('utilities', $e->errors());
            }
        }
        self::assertTrue($this->subs->validate($in + ['utilities' => 'yes'])['utilities']);
        // Une prestation sans eau ni électricité ne pose pas la question.
        self::assertFalse($this->subs->validate(['service_id' => $this->sofa] + $in)['utilities']);
    }

    public function testTextsAndPreparationTip(): void
    {
        $this->utilities->saveTexts(['question' => 'Avez-vous l\'eau et l\'électricité ?', 'prep' => '']);
        self::assertSame('Avez-vous l\'eau et l\'électricité ?', $this->utilities->texts()['question']);
        self::assertSame(Utilities::TEXTS['prep'], $this->utilities->texts()['prep']);

        $r = $this->book();
        $tips = json_encode($this->notifications->context($r['booking_id'])['_prep_tips'], JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString(Utilities::TEXTS['prep'], (string) $tips);
        $shop = $this->book([], 'workshop');
        self::assertStringNotContainsString(Utilities::TEXTS['prep'], (string) json_encode($this->notifications->context($shop['booking_id'])['_prep_tips'], JSON_UNESCAPED_UNICODE));
    }
}
