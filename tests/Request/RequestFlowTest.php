<?php

declare(strict_types=1);

namespace Keepnew\Tests\Request;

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
use Keepnew\Form\FormRepository;
use Keepnew\Notification\MailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SmsProviderInterface;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Request\QuotePdf;
use Keepnew\Request\QuoteService;
use Keepnew\Request\RequestNotifier;
use Keepnew\Request\RequestService;
use Keepnew\Support\ImageUpload;
use PHPUnit\Framework\TestCase;

/**
 * Demandes et devis : prise de demande, devis (numérotation DEV, totaux TVAC),
 * envoi, acceptation en ligne, relances J+3 / J+10 / J+17, révision et
 * création de la prestation au prix convenu.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class RequestFlowTest extends TestCase
{
    private Database $db;
    private RequestService $requests;
    private QuoteService $quotes;
    private NotificationService $notifications;
    /** @var list<array<string, string>> */
    private array $sent = [];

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
        $sms = new class implements SmsProviderInterface {
            public function send(string $to, string $message): string
            {
                return 'sms';
            }

            public function name(): string
            {
                return 'test';
            }
        };
        $this->notifications = new NotificationService($this->db, new TemplateRenderer(), $mailer, $sms, new Config(['app' => ['url' => 'https://booking.test']]));
        $bookings = new BookingService($this->db, $cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $this->notifications);
        $this->requests = new RequestService($this->db, $bookings, new BookingEditService($this->db, $catalog), new ImageUpload(sys_get_temp_dir() . '/kn-test-uploads'));
        $this->quotes = new QuoteService($this->db, $this->requests);
        $pdf = new QuotePdf($this->db, $this->quotes, $this->requests, 'https://booking.test');
        $this->notifications->registerEntityNotifier('request', new RequestNotifier($this->requests, $this->quotes, $pdf));
    }

    private function newRequest(string $kind = 'quote', array $over = []): int
    {
        $tag = bin2hex(random_bytes(4));

        return $this->requests->create($over + [
            'kind' => $kind,
            'title' => 'Polissage caravane ' . $tag,
            'message' => 'Caravane ternie',
            'source' => 'phone',
            'customer' => ['first_name' => 'Julie', 'last_name' => 'T' . $tag, 'email' => 'dev-' . $tag . '@example.test', 'phone' => '0470' . random_int(100000, 999999)],
            'address' => ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé'],
        ], 1);
    }

    private function sendQuote(int $requestId, array $lines): array
    {
        $draft = $this->quotes->draftFor($requestId, 1);
        $this->quotes->saveDraft((int) $draft['id'], $lines, 270, 'Bonjour', null);
        $number = $this->quotes->send((int) $draft['id'], $this->notifications, 1);

        return ['id' => (int) $draft['id'], 'number' => $number];
    }

    public function testQuoteTotalsNumberingAndAcceptance(): void
    {
        $rid = $this->newRequest();
        $q = $this->sendQuote($rid, [
            ['label' => 'Polissage', 'quantity' => '1', 'price' => '349'],
            ['label' => 'Céramique', 'quantity' => '1', 'price' => '120,50'],
            ['label' => '', 'quantity' => '', 'price' => ''],
        ]);
        self::assertMatchesRegularExpression('#^DEV / \d{4} / \d{5}$#', $q['number']);
        $quote = $this->quotes->find($q['id']);
        self::assertSame(46950, (int) $quote['total_cents']);
        self::assertSame(46950, (int) $quote['subtotal_cents'] + (int) $quote['vat_cents']);
        self::assertCount(2, $this->quotes->lines($q['id']));
        self::assertSame('quote_sent', $this->requests->find($rid)['status']);
        self::assertContains('quote_sent', array_column($this->notifications->entityLog('request', $rid), 'event_key'));

        $this->quotes->accept($this->quotes->find($q['id']), '127.0.0.1', $this->notifications);
        self::assertSame('accepted', $this->quotes->find($q['id'])['status']);
        self::assertSame('accepted', $this->requests->find($rid)['status']);
        self::assertContains('quote_accepted', array_column($this->notifications->entityLog('request', $rid), 'event_key'));
    }

    public function testDraftNeedsALabelledLine(): void
    {
        $rid = $this->newRequest();
        $draft = $this->quotes->draftFor($rid, 1);
        $this->expectException(ValidationException::class);
        $this->quotes->saveDraft((int) $draft['id'], [['label' => '', 'quantity' => '1', 'price' => '10']], 60, '', null);
    }

    public function testRemindersThenNoAnswer(): void
    {
        $rid = $this->newRequest();
        $q = $this->sendQuote($rid, [['label' => 'Nettoyage', 'quantity' => '1', 'price' => '199']]);
        $age = function (int $days) use ($q): void {
            $this->db->run('UPDATE quotes SET sent_at = UTC_TIMESTAMP() - INTERVAL :d DAY WHERE id = :id', ['d' => $days, 'id' => $q['id']]);
        };
        $age(1);
        $this->quotes->remindDue($this->notifications);
        self::assertNull($this->quotes->find($q['id'])['reminded1_at']);
        $age(4);
        $this->quotes->remindDue($this->notifications);
        self::assertNotNull($this->quotes->find($q['id'])['reminded1_at']);
        $age(11);
        $this->quotes->remindDue($this->notifications);
        self::assertNotNull($this->quotes->find($q['id'])['reminded2_at']);
        $age(18);
        $this->quotes->remindDue($this->notifications);
        self::assertSame('expired', $this->quotes->find($q['id'])['status']);
        self::assertSame('no_answer', $this->requests->find($rid)['status']);
        $keys = array_column($this->notifications->entityLog('request', $rid), 'event_key');
        self::assertContains('quote_reminder', $keys);
        self::assertContains('quote_reminder_last', $keys);
    }

    public function testRevisionReplacesTheQuote(): void
    {
        $rid = $this->newRequest();
        $q = $this->sendQuote($rid, [['label' => 'Nettoyage', 'quantity' => '1', 'price' => '199']]);
        $newId = $this->quotes->revise($q['id'], 1);
        self::assertNotSame($q['id'], $newId);
        self::assertSame(['Nettoyage'], array_column($this->quotes->lines($newId), 'label'));
        $this->quotes->saveDraft($newId, [['label' => 'Nettoyage', 'quantity' => '1', 'price' => '179']], 120, '', null);
        $this->quotes->send($newId, $this->notifications, 1);
        self::assertSame('sent', $this->quotes->find($newId)['status']);
        self::assertNotSame('sent', $this->quotes->find($q['id'])['status']);
    }

    public function testScheduleUsesTheAgreedPrice(): void
    {
        $rid = $this->newRequest();
        $q = $this->sendQuote($rid, [
            ['label' => 'Polissage', 'quantity' => '1', 'price' => '349'],
            ['label' => 'Céramique', 'quantity' => '1', 'price' => '120,50'],
        ]);
        $this->quotes->accept($this->quotes->find($q['id']), '127.0.0.1', $this->notifications);
        $res = $this->requests->schedule($rid, 1, $this->quotes->find($q['id']), 1);
        $b = $this->db->selectOne('SELECT total_cents, total_duration_min FROM bookings WHERE id = :b', ['b' => $res['booking_id']]);
        self::assertSame(46950, (int) $b['total_cents']);
        self::assertSame(270, (int) $b['total_duration_min']);
        self::assertSame('scheduled', $this->requests->find($rid)['status']);
        // Deuxième clic : même prestation, pas de doublon.
        self::assertSame($res, $this->requests->schedule($rid, 1, $this->quotes->find($q['id']), 1));
    }

    public function testTerraceWithoutStreetAsksForTheAddress(): void
    {
        $rid = $this->newRequest('terrace', ['estimate_cents' => 36000, 'address' => ['postal_code' => '4600', 'city' => 'Visé']]);
        self::assertSame('4600 Visé', $this->requests->find($rid)['city']);
        try {
            $this->requests->schedule($rid, 1, null, 1);
            self::fail('Adresse attendue');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('street', $e->errors());
        }
        $res = $this->requests->schedule($rid, 1, null, 1, ['street' => 'Rue Haute', 'number' => '5', 'postal_code' => '4600', 'city' => 'Visé']);
        self::assertSame(36000, (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :b', ['b' => $res['booking_id']]));
        self::assertNotNull($this->requests->find($rid)['address_id']);
    }
}
