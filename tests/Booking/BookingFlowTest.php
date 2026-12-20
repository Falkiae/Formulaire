<?php

declare(strict_types=1);

namespace Keepnew\Tests\Booking;

use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Form\FormRepository;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Test d'intégration du flux de commande (panier → réservation → jobs).
 *
 * Nécessite une base chargée (schema + seed). Fournir le DSN via la variable
 * d'environnement KN_TEST_DSN (+ KN_TEST_USER / KN_TEST_PASSWORD). Le test est
 * ignoré proprement si la base n'est pas disponible — le flux complet est par
 * ailleurs validé en conditions réelles via le script de fumée HTTP.
 */
final class BookingFlowTest extends TestCase
{
    private ?Database $db = null;
    private BookingService $bookings;
    private CartService $cart;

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
        // Libère les créneaux pris par un passage précédent de ces tests
        // (clients « Test Intégration ») : le test reste rejouable.
        $this->db->run(
            "UPDATE jobs j JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id
                SET j.status = 'cancelled', b.status = 'cancelled'
              WHERE c.first_name = 'Test' AND c.last_name = 'Intégration' AND c.email LIKE '%@keepnew.be'
                AND j.status IN ('scheduled','en_route','in_progress')",
        );
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $this->cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);
        // Notifications dirigées vers un mailer de journalisation : le test ne
        // doit expédier aucun e-mail réel à l'annulation.
        $notifications = new NotificationService(
            $this->db,
            new TemplateRenderer(),
            new LogMailer(sys_get_temp_dir() . '/keepnew-tests'),
            new NullSmsProvider(),
            new Config([]),
        );
        $this->bookings = new BookingService($this->db, $this->cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $notifications);
    }

    /**
     * Des coordonnées complètes, telles que le serveur les exige depuis que
     * `assertCustomerAndAddress()` les valide : ces fixtures n'avaient ni nom,
     * ni téléphone, ni numéro de rue — c'est-à-dire exactement la réservation
     * qui envoyait un technicien sans savoir où aller.
     *
     * @return array<string, mixed>
     */
    private function customer(string $prefix): array
    {
        return [
            'first_name' => 'Test',
            'last_name' => 'Intégration',
            'email' => $prefix . '-' . uniqid() . '@keepnew.be',
            'phone' => '+32 470 12 34 56',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function address(): array
    {
        return [
            'street' => 'Rue Test',
            'number' => '12',
            'postal_code' => '4000',
            'city' => 'Liège',
            'lat' => 50.64,
            'lng' => 5.57,
        ];
    }

    /**
     * Une commande porte un mode unique : plusieurs prestations du même mode
     * sont regroupées en UN seul rendez-vous — donc un seul créneau à choisir.
     */
    public function testCartToBookingCreatesOneJobPerOrder(): void
    {
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1); // canapé 3 places
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1); // second canapé

        $snapshot = $this->cart->snapshot($token);
        self::assertSame(2, $snapshot['item_count']);

        $start = (new \DateTimeImmutable('+3 days 08:00', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $result = $this->bookings->createFromCart(
            $token,
            $this->customer('test'),
            $this->address(),
            ['onsite' => ['start_utc' => $start, 'technician_id' => 4]],
            ['water_access' => 'yes'],
        );

        self::assertStringStartsWith('KN-', $result['reference']);

        $jobs = $this->db->select('SELECT mode, status FROM jobs WHERE booking_id = :b', ['b' => $result['booking_id']]);
        self::assertCount(1, $jobs);
        self::assertSame('onsite', $jobs[0]['mode']);
    }

    /**
     * Le mélange domicile + atelier est refusé dès l'ajout au panier : le
     * tunnel ne fait choisir qu'un créneau, deux modes donneraient un second
     * rendez-vous jamais planifié.
     */
    public function testCartExpiresAfterInactivityButActivityExtendsIt(): void
    {
        $token = $this->cart->create();
        // Panier inactif depuis plus longtemps que sa durée de vie : fermé.
        $this->db->run('UPDATE carts SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE token = :t', ['t' => $token]);
        try {
            $this->cart->snapshot($token);
            self::fail('Un panier expiré ne doit plus être lisible.');
        } catch (\Keepnew\Core\Exception\NotFoundException) {
        }

        // Une activité repousse l'échéance de toute la durée de vie.
        $other = $this->cart->create();
        $this->db->run('UPDATE carts SET expires_at = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE token = :t', ['t' => $other]);
        $this->cart->addItem($other, 4, 'onsite', 21, [], 1);
        $hours = (int) $this->db->scalar('SELECT TIMESTAMPDIFF(HOUR, UTC_TIMESTAMP(), expires_at) FROM carts WHERE token = :t', ['t' => $other]);
        self::assertGreaterThanOrEqual(6 * 24, $hours);
    }

    public function testMixingOnsiteAndWorkshopIsRejected(): void
    {
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1); // canapé à domicile

        $this->expectException(HttpException::class);
        $this->cart->addItem($token, 5, 'workshop', 27, [], 1); // matelas à l'atelier
    }

    public function testDoubleBookingIsRejected(): void
    {
        $start = (new \DateTimeImmutable('+4 days 09:00', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $customer = $this->customer('dbl');
        $address = $this->address();

        $t1 = $this->cart->create();
        $this->cart->addItem($t1, 4, 'onsite', 21, [], 1);
        $this->bookings->createFromCart($t1, $customer, $address, ['onsite' => ['start_utc' => $start, 'technician_id' => 5]]);

        $t2 = $this->cart->create();
        $this->cart->addItem($t2, 4, 'onsite', 21, [], 1);

        $this->expectException(HttpException::class);
        $this->bookings->createFromCart($t2, $customer, $address, ['onsite' => ['start_utc' => $start, 'technician_id' => 5]]);
    }
}
