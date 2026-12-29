<?php

declare(strict_types=1);

namespace Keepnew\Tests\Rug;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Http\Api\SiteApiController;
use Keepnew\Form\FormRepository;
use Keepnew\Notification\MailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SmsProviderInterface;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Request\RequestService;
use Keepnew\Rug\RugNotifier;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugSettings;
use Keepnew\Rug\RugTourService;
use Keepnew\Geo\HaversineGeoProvider;
use Keepnew\Support\ImageUpload;
use PHPUnit\Framework\TestCase;

/**
 * Base des tests tapis : services branchés sur la base de test, e-mails et
 * SMS capturés (rien ne part), aides pour créer commandes et tournées.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
abstract class RugTestCase extends TestCase
{
    protected Database $db;
    protected RugService $rugs;
    protected RugTourService $tours;
    protected RugSettings $settings;
    protected NotificationService $notifications;
    protected RequestService $requests;
    /** @var list<array<string, string>> */
    protected array $sent = [];

    protected function setUp(): void
    {
        $this->db = $this->connect();
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);

        $sent = &$this->sent;
        $mailer = new class ($sent) implements MailerInterface {
            /** @param list<array<string, string>> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(string $to, string $subject, string $htmlBody): string
            {
                $this->sent[] = ['channel' => 'email', 'to' => $to, 'subject' => $subject, 'body' => $htmlBody];

                return 'test-' . count($this->sent);
            }

            public function name(): string
            {
                return 'test';
            }
        };
        $sms = new class ($sent) implements SmsProviderInterface {
            /** @param list<array<string, string>> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(string $to, string $message): string
            {
                $this->sent[] = ['channel' => 'sms', 'to' => $to, 'subject' => '', 'body' => $message];

                return 'sms-' . count($this->sent);
            }

            public function name(): string
            {
                return 'test';
            }
        };
        $this->notifications = new NotificationService($this->db, new TemplateRenderer(), $mailer, $sms, new Config(['app' => ['url' => 'https://booking.test']]));
        $bookings = new BookingService($this->db, $cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $this->notifications);
        $requests = new RequestService($this->db, $bookings, new BookingEditService($this->db, $catalog), new ImageUpload(sys_get_temp_dir() . '/kn-test-uploads'));
        $this->settings = new RugSettings($this->db);
        $this->tours = new RugTourService($this->db, $this->settings, new HaversineGeoProvider());
        $this->requests = $requests;
        $this->rugs = new RugService($this->db, $this->settings, $this->tours, $requests);
        $this->rugs->onNotify(fn (string $ev, int $id): int => $this->notifications->triggerEntity('rug', $ev, $id));
        $this->notifications->registerEntityNotifier('rug', new RugNotifier($this->rugs, $this->notifications->links(), 'https://booking.test'));
    }

    /** Base de test (les tests qui nettoient derrière eux en donnent une autre). */
    protected function connect(): Database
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

        return new Database($pdo);
    }

    protected function newOrder(string $mode = 'home', array $rugs = [[300, 200]]): int
    {
        $tag = bin2hex(random_bytes(4));

        return $this->rugs->create([
            'mode' => $mode,
            'source' => 'phone',
            'rugs' => array_map(static fn (array $r): array => ['length' => $r[0], 'width' => $r[1]], $rugs),
            'customer' => ['first_name' => 'Léa', 'last_name' => 'T' . $tag, 'email' => 'rug-' . $tag . '@example.test', 'phone' => '0471' . random_int(100000, 999999)],
            'address' => ['street' => 'Rue Saint-Gilles', 'number' => '10', 'postal_code' => '4000', 'city' => 'Liège'],
        ], 1);
    }

    protected function events(int $orderId): array
    {
        return array_column($this->notifications->entityLog('rug', $orderId), 'event_key');
    }
}
