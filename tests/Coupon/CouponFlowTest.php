<?php

declare(strict_types=1);

namespace Keepnew\Tests\Coupon;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Coupon\BookingCouponService;
use Keepnew\Coupon\CouponService;
use Keepnew\Form\FormRepository;
use Keepnew\Geo\HaversineGeoProvider;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Request\RequestService;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugSettings;
use Keepnew\Rug\RugTourService;
use Keepnew\Support\ImageUpload;
use Keepnew\Support\Money;
use PHPUnit\Framework\TestCase;

/**
 * Codes promo (formulaire et admin) et tapis emportés pendant un passage :
 * cumul avec la remise « prestations suivantes », montants TVAC, limite par
 * client, application depuis l'admin (forcée, changée, retirée), commande de
 * tapis liée au rendez-vous et annulation en cascade.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class CouponFlowTest extends TestCase
{
    private Database $db;
    private CartService $cart;
    private BookingService $bookings;
    private CouponService $coupons;
    private BookingCouponService $bookingCoupons;
    private RugService $rugs;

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
        if (!CouponService::enabled($this->db) || !RugService::enabled($this->db)) {
            self::markTestSkipped('Migration 027 non appliquée.');
        }
        // Les rendez-vous des lancements précédents libèrent leurs créneaux.
        $this->db->run(
            "UPDATE jobs j JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id
                SET j.status = 'cancelled', b.status = 'cancelled'
              WHERE c.email LIKE '%@coupon.test' AND j.status IN ('scheduled','en_route','in_progress')",
        );
        $this->db->run("UPDATE coupons SET is_active = 0 WHERE code LIKE 'T\\_%'");

        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $this->cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);
        $notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $this->bookings = new BookingService($this->db, $this->cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $notifications);
        $edits = new BookingEditService($this->db, $catalog);
        $requests = new RequestService($this->db, $this->bookings, $edits, new ImageUpload(sys_get_temp_dir() . '/kn-test-uploads'));
        $settings = new RugSettings($this->db);
        $this->rugs = new RugService($this->db, $settings, new RugTourService($this->db, $settings, new HaversineGeoProvider()), $requests);
        $this->bookings->setRugs($this->rugs);
        $this->coupons = new CouponService($this->db);
        $this->bookingCoupons = new BookingCouponService($this->db, $this->coupons, $edits, $this->rugs);
    }

    /** @param array<string, mixed> $in */
    private function coupon(array $in): array
    {
        $code = 'T_' . strtoupper(bin2hex(random_bytes(3)));
        $id = $this->coupons->save(null, $in + ['code' => $code, 'is_active' => '1', 'per_customer_limit' => '1']);

        return $this->coupons->find($id);
    }

    /** @return array<string, string> */
    private function customer(): array
    {
        return ['first_name' => 'Test', 'last_name' => 'Code', 'email' => 'c-' . bin2hex(random_bytes(4)) . '@coupon.test', 'phone' => '+32 470 12 34 56'];
    }

    /** @return array<string, mixed> */
    private function address(): array
    {
        return ['street' => 'Rue Test', 'number' => '12', 'postal_code' => '4000', 'city' => 'Liège', 'lat' => 50.64, 'lng' => 5.57];
    }

    /** Créneau libre : un jour et une heure tirés au hasard, loin des autres tests. */
    private function slot(): array
    {
        // Tiré au hasard, puis vérifié : aucun rendez-vous actif du technicien
        // 4 ce jour-là (les autres tests laissent des rendez-vous en base).
        do {
            $day = random_int(40, 900);
            $hour = random_int(7, 12);
            $start = (new \DateTimeImmutable("+{$day} days {$hour}:00", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $busy = $this->db->scalar(
                "SELECT id FROM jobs WHERE technician_id = 4 AND DATE(scheduled_start) = DATE(:s) AND status NOT IN ('cancelled') LIMIT 1",
                ['s' => $start],
            );
        } while ($busy !== null);

        return ['onsite' => ['start_utc' => $start, 'technician_id' => 4]];
    }

    /** @param array<string, string> $customer */
    private function book(string $token, array $customer): int
    {
        return (int) $this->bookings->createFromCart($token, $customer, $this->address(), $this->slot())['booking_id'];
    }

    private function redemptions(int $couponId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = :c AND released_at IS NULL', ['c' => $couponId]);
    }

    public function testFormCouponStacksAfterMultiDiscountAndIsReleasedOnCancel(): void
    {
        $c = $this->coupon(['discount_type' => 'percent', 'value' => '10']);
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        self::assertNull($this->cart->setCoupon($token, strtolower((string) $c['code'])));
        self::assertSame($c['code'], $this->cart->snapshot($token)['coupon_code']);

        $customer = $this->customer();
        $id = $this->book($token, $customer);
        $b = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $id]);
        $sub = (int) $b['subtotal_cents'];
        $cumul = (int) $b['discount_cents'] - (int) $b['coupon_discount_cents'];
        // −10 % sur le 2e canapé, puis le code sur ce qui reste.
        self::assertSame(Money::percentOf(intdiv($sub, 2), 1000), $cumul);
        self::assertSame(Money::percentOf($sub - $cumul, 1000), (int) $b['coupon_discount_cents']);
        self::assertSame((int) $c['id'], (int) $b['coupon_id']);
        self::assertSame(1, $this->redemptions((int) $c['id']));
        $r = $this->db->selectOne('SELECT * FROM coupon_redemptions WHERE booking_id = :b', ['b' => $id]);
        self::assertSame(Money::addVat((int) $b['coupon_discount_cents'], (int) $b['vat_rate_bp']), (int) $r['discount_cents']);
        self::assertSame($customer['email'], $r['email']);

        // Une fois par client : refusé au même e-mail.
        self::assertNotNull($this->coupons->refusal($this->coupons->find((int) $c['id']), 'form', strtoupper($customer['email'])));

        $this->bookings->cancelById($id, 1);
        self::assertSame(0, $this->redemptions((int) $c['id']));
        self::assertNull($this->coupons->refusal($this->coupons->find((int) $c['id']), 'form', $customer['email']));
    }

    public function testFixedValueAndMinimumAreTvac(): void
    {
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        $line = $this->db->selectOne('SELECT ci.unit_price_cents * ci.quantity AS line_total_cents FROM cart_items ci JOIN carts c ON c.id = ci.cart_id WHERE c.token = :t', ['t' => $token]);
        $vat = (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'vat.rate_bp'") ?? 2100);
        $tvac = Money::addVat((int) ($line['line_total_cents'] ?? 0), $vat);
        self::assertGreaterThan(2000, $tvac);

        // Minimum juste au-dessus du prix TVAC : refusé.
        $tooHigh = $this->coupon(['discount_type' => 'fixed', 'value' => '15', 'min_order' => number_format(($tvac + 1) / 100, 2, ',', '')]);
        self::assertNotNull($this->cart->setCoupon($token, (string) $tooHigh['code']));
        // Minimum égal au prix TVAC : accepté, 15 € TVAC de remise.
        $ok = $this->coupon(['discount_type' => 'fixed', 'value' => '15', 'min_order' => number_format($tvac / 100, 2, ',', '')]);
        self::assertNull($this->cart->setCoupon($token, (string) $ok['code']));

        $id = $this->book($token, $this->customer());
        $b = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $id]);
        self::assertSame(Money::removeVat(1500, (int) $b['vat_rate_bp']), (int) $b['coupon_discount_cents']);
        self::assertSame(1500, (int) $this->db->scalar('SELECT discount_cents FROM coupon_redemptions WHERE booking_id = :b', ['b' => $id]));
    }

    public function testAdminOnlyCodeIsUnknownInTheForm(): void
    {
        $c = $this->coupon(['discount_type' => 'percent', 'value' => '20', 'channel' => 'admin']);
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        $reason = $this->cart->setCoupon($token, (string) $c['code']);
        self::assertNotNull($reason);
        self::assertSame($reason, $this->cart->setCoupon($token, 'T_INEXISTANT'));
        self::assertNull($this->coupons->refusal($c, 'admin', 'x@coupon.test'));
    }

    public function testCategoryRestrictionOnlyDiscountsEligibleLines(): void
    {
        $sofaCat = (int) $this->db->scalar('SELECT category_id FROM services WHERE id = 4');
        $mattressCat = (int) $this->db->scalar('SELECT category_id FROM services WHERE id = 5');
        $c = $this->coupon(['discount_type' => 'percent', 'value' => '50', 'scope' => 'categories', 'category_ids' => [$mattressCat]]);
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        // Code « matelas » sur un panier de canapés : refusé.
        self::assertNotNull($this->cart->setCoupon($token, (string) $c['code']));
        self::assertNotSame($sofaCat, $mattressCat);
    }

    public function testAdminAppliesForcesChangesAndRemovesACode(): void
    {
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        $id = $this->book($token, $this->customer());
        $before = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $id]);
        $cumul = (int) $before['discount_cents'];
        self::assertGreaterThan(0, $cumul);

        // Code expiré : refusé, mais l'admin peut forcer.
        $expired = $this->coupon(['discount_type' => 'percent', 'value' => '10', 'ends_on' => '2020-01-31']);
        $p = $this->bookingCoupons->preview($id, (string) $expired['code']);
        self::assertFalse($p['ok']);
        self::assertTrue($p['forceable']);
        try {
            $this->bookingCoupons->apply($id, (string) $expired['code'], false, 1);
            self::fail('Un code expiré ne s\'applique pas sans forcer.');
        } catch (HttpException) {
        }
        $this->bookingCoupons->apply($id, (string) $expired['code'], true, 1);
        $b = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $id]);
        self::assertSame((int) $expired['id'], (int) $b['coupon_id']);
        self::assertSame($cumul + (int) $b['coupon_discount_cents'], (int) $b['discount_cents']);
        self::assertSame(1, (int) $this->db->scalar('SELECT forced FROM coupon_redemptions WHERE booking_id = :b AND released_at IS NULL', ['b' => $id]));
        self::assertStringContainsString('forcé', (string) $this->db->scalar('SELECT note FROM booking_status_history WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $id]));

        // Changement de code : l'ancien rend son utilisation.
        $fixed = $this->coupon(['discount_type' => 'fixed', 'value' => '20']);
        $p = $this->bookingCoupons->apply($id, (string) $fixed['code'], false, 1);
        self::assertSame(2000, $p['coupon_cents']);
        self::assertSame(0, $this->redemptions((int) $expired['id']));
        self::assertSame(1, $this->redemptions((int) $fixed['id']));
        $b = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $id]);
        self::assertSame($cumul + Money::removeVat(2000, (int) $b['vat_rate_bp']), (int) $b['discount_cents']);

        // Retrait : retour à la seule remise « prestations suivantes ».
        $this->bookingCoupons->remove($id, 1);
        $b = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $id]);
        self::assertNull($b['coupon_id']);
        self::assertSame($cumul, (int) $b['discount_cents']);
        self::assertSame((int) $before['total_cents'], (int) $b['total_cents']);
        self::assertSame(0, $this->redemptions((int) $fixed['id']));
    }

    public function testRugsInTheCartCreateALinkedOrderCancelledWithTheVisit(): void
    {
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        $this->cart->setRugs($token, [[300, 200], [150, 100]]);
        $snap = $this->cart->snapshot($token);
        self::assertNotNull($snap['rugs']);
        // Avec une prestation payée au passage, elle garde le plein tarif :
        // les deux tapis prennent −10 % (prestations suivantes).
        $pricing = (new RugSettings($this->db))->pricing();
        $big = $pricing->rugPrice(300, 200);
        $small = $pricing->rugPrice(150, 100);
        $expected = $big + $small - Money::percentOf($big, 1000) - Money::percentOf($small, 1000);
        self::assertSame($expected, (int) $snap['rugs']['estimate_cents']);

        $id = $this->book($token, $this->customer());
        $order = $this->db->selectOne('SELECT * FROM rug_orders WHERE visit_booking_id = :b', ['b' => $id]);
        self::assertNotNull($order);
        self::assertSame(2, (int) $this->db->scalar("SELECT COUNT(*) FROM rugs WHERE order_id = :o AND status <> 'cancelled'", ['o' => (int) $order['id']]));
        // La ligne tapis ne compte pas dans le montant du rendez-vous : payée au retour.
        self::assertSame(0, (int) $this->db->scalar(
            "SELECT COUNT(*) FROM booking_items bi JOIN services s ON s.id = bi.service_id WHERE bi.booking_id = :b AND s.kind = 'rug'",
            ['b' => $id],
        ));

        $this->bookings->cancelById($id, 1);
        self::assertSame('cancelled', $this->db->scalar('SELECT status FROM rug_orders WHERE id = :o', ['o' => (int) $order['id']]));
    }

    public function testAdminCodeOnAVisitWithRugsSplitsTheDiscount(): void
    {
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        $this->cart->setRugs($token, [[300, 200]]);
        $id = $this->book($token, $this->customer());
        $order = (int) $this->db->scalar('SELECT id FROM rug_orders WHERE visit_booking_id = :b', ['b' => $id]);
        $rugBefore = (int) $this->db->scalar('SELECT total_cents FROM rug_orders WHERE id = :o', ['o' => $order]);

        $c = $this->coupon(['discount_type' => 'percent', 'value' => '10']);
        $p = $this->bookingCoupons->apply($id, (string) $c['code'], false, 1);
        self::assertSame($order, $p['rug_order_id']);
        self::assertGreaterThan(0, $p['rug_coupon']);
        $rug = $this->db->selectOne('SELECT * FROM rug_orders WHERE id = :o', ['o' => $order]);
        self::assertSame('percent', $rug['coupon_type']);
        self::assertSame($rugBefore - Money::percentOf($rugBefore, 1000), (int) $rug['total_cents']);

        $this->bookingCoupons->remove($id, 1);
        self::assertSame($rugBefore, (int) $this->db->scalar('SELECT total_cents FROM rug_orders WHERE id = :o', ['o' => $order]));
    }
}
