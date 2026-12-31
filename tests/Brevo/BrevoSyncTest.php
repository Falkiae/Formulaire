<?php

declare(strict_types=1);

namespace Keepnew\Tests\Brevo;

use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Brevo\BrevoClient;
use Keepnew\Brevo\BrevoSync;
use Keepnew\Brevo\BrevoWebhook;
use Keepnew\Brevo\ContactProfile;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Form\FormRepository;
use Keepnew\Notification\MailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Synchronisation Brevo contre une vraie base (KN_TEST_DSN), l'API Brevo
 * étant remplacée par un faux transport qui enregistre les appels.
 */
final class BrevoSyncTest extends TestCase
{
    private Database $db;
    private BookingService $bookings;
    private CartService $cart;
    private BrevoSync $sync;
    private NotificationService $notifications;
    /** @var list<array{0:string, 1:string, 2:?array<string, mixed>}> */
    private array $calls = [];
    /** Réponse HTTP du faux Brevo : [statut, corps]. */
    private array $reply = [201, '{"id":1}'];
    /** @var array<string, string> réglages Brevo d'origine, rétablis après le test */
    private array $savedSettings = [];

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
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }
        $this->db = new Database($pdo);
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $this->cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);

        $client = new BrevoClient('xkeysib-test', function (string $method, string $url, ?string $body): array {
            $this->calls[] = [$method, substr($url, strlen(BrevoClient::BASE)), $body !== null ? json_decode($body, true) : null];

            return $this->reply;
        });
        $this->sync = new BrevoSync($this->db, $client, new ContactProfile($this->db), 'https://booking.test/webhooks/brevo/k');

        $mailer = new class () implements MailerInterface {
            public function send(string $to, string $subject, string $htmlBody): string
            {
                return 'msg-' . bin2hex(random_bytes(4));
            }

            public function name(): string
            {
                return 'test';
            }
        };
        $this->notifications = new NotificationService($this->db, new TemplateRenderer(), $mailer, new NullSmsProvider(), new Config(['app' => ['url' => 'https://booking.test']]));
        $this->notifications->addListener($this->sync);
        $this->bookings = new BookingService($this->db, $this->cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $this->notifications);

        foreach (['brevo.sync_enabled' => '1', 'brevo.list_id' => '7'] as $k => $v) {
            $this->savedSettings[$k] = (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $k]) ?? '');
            $this->db->run('UPDATE settings SET `value` = :v WHERE `key` = :k', ['v' => $v, 'k' => $k]);
        }
        // Chaque test part d'une file vide.
        $this->db->run("UPDATE brevo_sync_queue SET status = 'done' WHERE status <> 'done'");
    }

    protected function tearDown(): void
    {
        foreach ($this->savedSettings as $k => $v) {
            $this->db->run('UPDATE settings SET `value` = :v WHERE `key` = :k', ['v' => $v, 'k' => $k]);
        }
    }

    /** @return array{booking:int, customer:int, email:string, start:\DateTimeImmutable} */
    private function book(): array
    {
        $start = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify('+' . random_int(250, 330) . ' days')->setTime(random_int(6, 14), random_int(0, 59));
        $email = 'brevo-' . uniqid() . '@keepnew.be';
        for ($attempt = 0; ; $attempt++) {
            $token = $this->cart->create();
            $this->cart->addItem($token, 4, 'onsite', 21, [], 1); // canapé
            try {
                $r = $this->bookings->createFromCart(
                    $token,
                    ['first_name' => 'Lou', 'last_name' => 'Brevo', 'email' => $email, 'phone' => '0470 12 34 56'],
                    ['street' => 'Rue des Tests', 'number' => '7', 'postal_code' => '4020', 'city' => 'Liège', 'lat' => 50.64, 'lng' => 5.57],
                    ['onsite' => ['start_utc' => $start->format('Y-m-d H:i:s'), 'technician_id' => random_int(1, 5)]],
                    ['water_access' => 'yes'],
                );
                break;
            } catch (\Keepnew\Core\Exception\HttpException $e) {
                if ($attempt >= 20) {
                    throw $e;
                }
                $start = $start->modify('+' . random_int(150, 400) . ' minutes');
            }
        }
        $bookingId = (int) $r['booking_id'];

        return [
            'booking' => $bookingId,
            'customer' => (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $bookingId]),
            'email' => $email,
            'start' => $start,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function queued(string $email): array
    {
        return $this->db->select("SELECT * FROM brevo_sync_queue WHERE email = :e AND status = 'queued' ORDER BY id", ['e' => $email]);
    }

    public function testEventAndContactAreQueuedThenSent(): void
    {
        $b = $this->book();
        // Le contrôleur API déclenche booking_confirmed après la réservation.
        $this->notifications->trigger('booking_confirmed', $b['booking']);

        $queue = $this->queued($b['email']);
        self::assertSame(['event', 'contact'], array_column($queue, 'kind'));
        self::assertSame('reservation_confirmee', $queue[0]['event_name']);
        $props = json_decode((string) $queue[0]['payload'], true)['properties'];
        self::assertSame('CANAPE', $props['categories']);
        self::assertSame('domicile', $props['mode']);

        [$ok, $ko] = $this->sync->process(50);
        self::assertSame([2, 0], [$ok, $ko]);
        // La fiche part avant l'événement (un scénario lit la fiche à jour).
        [$m1, $path1, $contact] = $this->calls[0];
        self::assertSame(['POST', '/contacts'], [$m1, $path1]);
        self::assertSame($b['email'], $contact['email']);
        self::assertSame([7], $contact['listIds']);
        self::assertTrue($contact['updateEnabled']);
        self::assertSame('Lou', $contact['attributes']['PRENOM']);
        self::assertSame('+32470123456', $contact['attributes']['SMS']);
        self::assertSame($b['start']->format('Y-m-d'), $contact['attributes']['PROCHAIN_RDV']);
        self::assertSame('confirmée', $contact['attributes']['STATUT_DERNIERE_COMMANDE']);
        self::assertSame('4020', $contact['attributes']['CODE_POSTAL']);
        self::assertArrayNotHasKey('emailBlacklisted', $contact, 'une désinscription faite chez Brevo n\'est jamais annulée');
        self::assertArrayNotHasKey('DERNIER_CANAPE', $contact['attributes'], 'date inconnue : non envoyée');

        [, $path2, $event] = $this->calls[1];
        self::assertSame('/events', $path2);
        self::assertSame('reservation_confirmee', $event['event_name']);
        self::assertSame(['email_id' => $b['email']], $event['identifiers']);
        self::assertSame([], $this->queued($b['email']));
    }

    /** Une personne jamais venue n'entre pas dans Brevo, sauf si elle était cliente avant la plateforme. */
    public function testOnlyRealClientsEnterBrevo(): void
    {
        $email = 'brevo-' . uniqid() . '@keepnew.be';
        $id = $this->db->insert('customers', ['first_name' => 'Jamais', 'last_name' => 'Venue', 'email' => $email, 'unsubscribed_at' => '2026-12-20 10:00:00']);
        $before = $this->sync->launchState();
        $this->sync->enqueueContact($id);
        self::assertSame([], $this->queued($email));

        $this->db->run('UPDATE customers SET past_client = 1 WHERE id = :c', ['c' => $id]);
        $this->sync->enqueueContact($id);
        self::assertCount(1, $this->queued($email));
        $after = $this->sync->launchState();
        self::assertSame($before['clients'] + 1, $after['clients']);
        self::assertSame($before['never'] - 1, $after['never']);
        self::assertSame($before['waiting'] + 1, $after['waiting']);

        // Désinscrite ici : plus de campagnes chez Brevo.
        $this->sync->process(50);
        $sent = array_values(array_filter($this->calls, static fn (array $c): bool => ($c[2]['email'] ?? '') === $email));
        self::assertTrue($sent[0][2]['emailBlacklisted']);

        // Plus cliente au moment de l'envoi (fiche corrigée entre-temps) : rien ne part.
        $this->db->run('UPDATE customers SET unsubscribed_at = NULL WHERE id = :c', ['c' => $id]);
        $this->sync->enqueueContact($id);
        $this->db->run('UPDATE customers SET past_client = 0 WHERE id = :c', ['c' => $id]);
        $this->calls = [];
        $this->sync->process(50);
        self::assertSame([], array_filter($this->calls, static fn (array $c): bool => ($c[2]['email'] ?? '') === $email));
    }

    public function testTemporaryFailureIsRetriedAndRejectionIsNot(): void
    {
        $b = $this->book();
        $this->sync->enqueueContact($b['customer']);

        $this->reply = [503, '{"message":"indisponible"}'];
        self::assertSame([0, 1], $this->sync->process(50));
        $row = $this->db->selectOne("SELECT * FROM brevo_sync_queue WHERE email = :e ORDER BY id DESC LIMIT 1", ['e' => $b['email']]);
        self::assertSame('queued', $row['status']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'), $row['next_attempt_at'], 'réessai différé');

        // Refus définitif : abandon, sans réessai.
        $this->db->run('UPDATE brevo_sync_queue SET next_attempt_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => (int) $row['id']]);
        $this->reply = [400, '{"code":"invalid_parameter","message":"email invalide"}'];
        $this->sync->process(50);
        $row = $this->db->selectOne('SELECT * FROM brevo_sync_queue WHERE id = :id', ['id' => (int) $row['id']]);
        self::assertSame('failed', $row['status']);
        self::assertStringContainsString('email invalide', (string) $row['last_error']);

        self::assertGreaterThanOrEqual(1, $this->sync->retryFailed());
        self::assertSame('queued', $this->db->scalar('SELECT status FROM brevo_sync_queue WHERE id = :id', ['id' => (int) $row['id']]));
    }

    public function testCompletedServiceFeedsCategoryDateAndSingleRebookSignal(): void
    {
        $b = $this->book();
        $done = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify('-400 days')->setTime(9, 0);
        $this->db->run("UPDATE jobs SET status = 'completed', scheduled_start = :s, scheduled_end = :e WHERE booking_id = :b",
            ['s' => $done->format('Y-m-d H:i:s'), 'e' => $done->modify('+2 hours')->format('Y-m-d H:i:s'), 'b' => $b['booking']]);
        $this->db->run("UPDATE bookings SET status = 'completed' WHERE id = :b", ['b' => $b['booking']]);

        $profile = (new ContactProfile($this->db))->forCustomer($b['customer'], ['first' => 'PRENOM', 'last' => 'NOM']);
        self::assertSame($done->format('Y-m-d'), $profile['attributes']['DERNIER_CANAPE']);
        self::assertSame($done->format('Y-m-d'), $profile['attributes']['DERNIERE_PRESTATION']);
        self::assertSame(1, $profile['attributes']['NB_PRESTATIONS']);
        self::assertGreaterThan(0, $profile['attributes']['CA_TOTAL']);
        self::assertSame($done->modify('+365 days')->format('Y-m-d'), $profile['attributes']['PROCHAINE_RELANCE']);

        $this->sync->signalRebookings();
        $events = array_values(array_filter($this->queued($b['email']), static fn (array $r): bool => $r['event_name'] === 'relance_prestation'));
        self::assertCount(1, $events);
        self::assertSame('CANAPE', json_decode((string) $events[0]['payload'], true)['properties']['categorie']);

        // Une seule fois par prestation.
        $this->sync->signalRebookings();
        $events = array_filter($this->queued($b['email']), static fn (array $r): bool => $r['event_name'] === 'relance_prestation');
        self::assertCount(1, $events);
    }

    public function testNoRebookSignalWhenSameCategoryAlreadyBooked(): void
    {
        $first = $this->book();
        $done = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify('-400 days')->setTime(9, 0);
        $this->db->run("UPDATE jobs SET status = 'completed', scheduled_start = :s, scheduled_end = :e WHERE booking_id = :b",
            ['s' => $done->format('Y-m-d H:i:s'), 'e' => $done->modify('+2 hours')->format('Y-m-d H:i:s'), 'b' => $first['booking']]);
        $this->db->run("UPDATE bookings SET status = 'completed' WHERE id = :b", ['b' => $first['booking']]);
        // Nouvelle réservation canapé, même client, déjà confirmée.
        $second = $this->book();
        $this->db->run('UPDATE bookings SET customer_id = :c WHERE id = :b', ['c' => $first['customer'], 'b' => $second['booking']]);

        $this->sync->signalRebookings();
        $events = array_filter($this->queued($first['email']), static fn (array $r): bool => $r['event_name'] === 'relance_prestation');
        self::assertCount(0, $events, 'pas de relance pour un client qui a déjà réservé');
    }

    public function testDemoAndDisabledSyncSendNothing(): void
    {
        $b = $this->book();
        $this->db->run("UPDATE settings SET `value` = '0' WHERE `key` = 'brevo.sync_enabled'");
        $this->sync->onBookingEvent('booking_confirmed', $b['booking']);
        self::assertSame([], $this->queued($b['email']));

        $this->db->run("UPDATE settings SET `value` = '1' WHERE `key` = 'brevo.sync_enabled'");
        $this->db->run("UPDATE bookings SET reference = CONCAT('KN-DEMO-', id) WHERE id = :b", ['b' => $b['booking']]);
        $this->sync->onBookingEvent('booking_confirmed', $b['booking']);
        self::assertSame([], $this->queued($b['email']));
    }

    public function testAbandonedCartOfAProspectNeverReachesBrevo(): void
    {
        $email = 'prospect-' . uniqid() . '@keepnew.be';
        $this->sync->onCartEvent('cart_abandoned', 1, [
            'customer' => ['email' => $email, 'first_name' => 'Zoé', 'phone' => '0499 11 22 33'],
            'cart' => ['services' => 'Matelas 1 personne', 'total' => '89,00 €', 'resume_url' => 'https://keepnew.be/reserver?kn_cart=abc'],
        ]);
        $this->sync->process(50);
        self::assertSame([], array_filter($this->calls, static fn (array $c): bool => in_array($c[1], ['/contacts', '/events'], true)),
            'ni fiche ni événement pour quelqu\'un qui n\'est pas client');
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM brevo_sync_queue WHERE email = :e', ['e' => $email]));
    }

    public function testAbandonedCartOfACustomerIsAnEventOnItsContact(): void
    {
        $b = $this->book();
        $this->calls = [];
        $this->db->run("DELETE FROM brevo_sync_queue");
        $this->sync->onCartEvent('cart_abandoned', 1, [
            'customer' => ['email' => $b['email'], 'first_name' => 'Zoé'],
            'cart' => ['services' => 'Matelas 1 personne', 'total' => '89,00 €', 'resume_url' => 'https://keepnew.be/reserver?kn_cart=abc'],
        ]);
        $this->sync->process(50);
        $events = array_values(array_filter($this->calls, static fn (array $c): bool => $c[1] === '/events'));
        self::assertCount(1, $events);
        self::assertSame('panier_abandonne', $events[0][2]['event_name']);
    }

    public function testWebhookRecordsDeliveryAndBadAddresses(): void
    {
        $b = $this->book();
        $logId = $this->db->insert('notifications_log', [
            'booking_id' => $b['booking'], 'event_key' => 'booking_confirmed', 'channel' => 'email',
            'recipient' => $b['email'], 'status' => 'sent', 'provider_ref' => '<m1@smtp-relay.brevo.com>',
        ]);
        $hook = new BrevoWebhook($this->db);

        $hook->handle(['event' => 'opened', 'email' => $b['email'], 'message-id' => '<m1@smtp-relay.brevo.com>', 'ts_event' => 1765800000]);
        // Un « délivré » arrivé en retard ne remplace pas « ouvert ».
        $hook->handle(['event' => 'delivered', 'email' => $b['email'], 'message-id' => '<m1@smtp-relay.brevo.com>']);
        self::assertSame('ouvert', $this->db->scalar('SELECT delivery_status FROM notifications_log WHERE id = :id', ['id' => $logId]));

        // Rebond définitif, envoyé en lot comme Brevo le fait parfois.
        self::assertSame(1, $hook->handle([['event' => 'hard_bounce', 'email' => strtoupper($b['email']), 'message-id' => 'autre']]));
        self::assertSame('hard_bounce', $this->db->scalar('SELECT email_status FROM customers WHERE id = :c', ['c' => $b['customer']]));

        $hook->handle(['event' => 'unsubscribed', 'email' => $b['email']]);
        self::assertNotNull($this->db->scalar('SELECT unsubscribed_at FROM customers WHERE id = :c', ['c' => $b['customer']]));
        self::assertSame(0, $hook->handle(['event' => 'delivered']), 'événement sans message ni adresse : ignoré');
    }

    public function testSetupWorksOnABrandNewAccountAndIsReplayable(): void
    {
        // Faux compte Brevo neuf : aucun webhook (Brevo répond alors 404),
        // dossiers et listes vides, champs PRENOM/NOM présents d'office.
        $state = ['attrs' => ['EMAIL', 'PRENOM', 'NOM', 'SMS'], 'folders' => [], 'lists' => [], 'hooks' => [], 'n' => 100];
        $posts = [];
        $client = new BrevoClient('xkeysib-test', function (string $m, string $url, ?string $body) use (&$state, &$posts): array {
            $path = substr($url, strlen(BrevoClient::BASE));
            $b = $body !== null ? json_decode($body, true) : null;
            if ($m === 'POST') {
                $posts[] = preg_replace('#/normal/.*#', '/normal/*', $path);
            }
            if ($m === 'GET' && $path === '/contacts/attributes') {
                return [200, json_encode(['attributes' => array_map(static fn ($a) => ['name' => $a], $state['attrs'])])];
            }
            if ($m === 'POST' && str_starts_with($path, '/contacts/attributes/normal/')) {
                $state['attrs'][] = substr($path, 28);

                return [201, ''];
            }
            if ($m === 'GET' && str_starts_with($path, '/contacts/folders')) {
                return [200, json_encode(['folders' => $state['folders'], 'count' => count($state['folders'])])];
            }
            if ($m === 'POST' && $path === '/contacts/folders') {
                $state['folders'][] = ['id' => ++$state['n'], 'name' => $b['name']];

                return [201, json_encode(['id' => $state['n']])];
            }
            if ($m === 'GET' && str_starts_with($path, '/contacts/lists')) {
                return [200, json_encode(['lists' => $state['lists'], 'count' => count($state['lists'])])];
            }
            if ($m === 'POST' && $path === '/contacts/lists') {
                $state['lists'][] = ['id' => ++$state['n'], 'name' => $b['name']];

                return [201, json_encode(['id' => $state['n']])];
            }
            if ($m === 'GET' && str_starts_with($path, '/webhooks')) {
                parse_str((string) parse_url($path, PHP_URL_QUERY), $q);
                $hooks = array_values(array_filter($state['hooks'], static fn ($h) => $h['type'] === ($q['type'] ?? 'transactional')));

                return $hooks === []
                    ? [404, '{"code":"document_not_found","message":"Webhook record does not exist"}']
                    : [200, json_encode(['webhooks' => $hooks])];
            }
            if ($m === 'POST' && $path === '/webhooks') {
                $state['hooks'][] = $b;

                return [201, json_encode(['id' => ++$state['n']])];
            }

            return [404, '{"message":"inattendu ' . $m . ' ' . $path . '"}'];
        });
        $sync = new BrevoSync($this->db, $client, new ContactProfile($this->db), 'https://booking.test/webhooks/brevo/k');

        $report = $sync->setup();
        self::assertCount(2, $state['hooks'], 'retours e-mails et campagnes branchés');
        self::assertSame(['transactional', 'marketing'], array_column($state['hooks'], 'type'));
        self::assertCount(1, $state['lists'], 'liste des clients seulement');
        self::assertContains('KEEPNEW_ID', $state['attrs']);
        self::assertContains('DERNIER_CANAPE', $state['attrs']);
        self::assertStringContainsString('branchés', implode(' ', $report));

        // Rejouer : rien de nouveau n'est créé.
        $posts = [];
        $sync->setup();
        self::assertSame([], $posts, 'une préparation rejouée ne crée rien en double');
    }

    public function testRefusedWebhooksDoNotBlockTheRestOfTheSetup(): void
    {
        $client = new BrevoClient('xkeysib-test', static function (string $m, string $url): array {
            $path = substr($url, strlen(BrevoClient::BASE));
            if (str_starts_with($path, '/webhooks')) {
                // Variante : Brevo répond 400 « document_not_found » à la
                // lecture, puis refuse la création.
                return $m === 'GET'
                    ? [400, '{"code":"document_not_found","message":"Webhook record does not exist"}']
                    : [400, '{"code":"invalid_parameter","message":"url is not valid"}'];
            }
            if ($m === 'GET' && $path === '/contacts/attributes') {
                return [200, '{"attributes":[{"name":"PRENOM"},{"name":"NOM"}]}'];
            }
            if ($m === 'GET') {
                return [200, '{"count":0}'];
            }

            return [201, '{"id":55}'];
        });
        $sync = new BrevoSync($this->db, $client, new ContactProfile($this->db), 'https://booking.test/webhooks/brevo/k');

        $report = implode("\n", $sync->setup());
        self::assertStringContainsString('Liste « Clients Keepnew » : n° 55', $report);
        self::assertStringContainsString('NON BRANCHÉS — création du webhook refusée par Brevo (HTTP 400, invalid_parameter) : url is not valid', $report);
        self::assertSame('55', $this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'brevo.list_id'"));
    }

    public function testQueueIsSentAtOnceWhenTheDatabaseRunsOnParisTime(): void
    {
        // Serveur MySQL d'OVH : heure de Paris. L'envoi ne doit pas attendre
        // une heure, et un changement ne doit être repris qu'une fois.
        $this->db->run("SET time_zone = '+01:00'");
        try {
            $b = $this->book();
            $this->sync->enqueueContact($b['customer']);
            self::assertSame(1, $this->sync->process(50)[0], 'fiche envoyée tout de suite');

            $this->db->run("UPDATE settings SET `value` = '' WHERE `key` = 'brevo.sync_cursor'");
            $this->sync->collectChanges(); // premier passage : pose le curseur
            sleep(1);
            $this->db->run("UPDATE bookings SET notes = :n WHERE id = :b", ['n' => 'modifiée ' . uniqid(), 'b' => $b['booking']]);
            sleep(1);
            self::assertGreaterThanOrEqual(1, $this->sync->collectChanges());
            self::assertCount(1, $this->queued($b['email']));
            $this->sync->process(50);
            sleep(1);
            $this->sync->collectChanges();
            self::assertSame([], $this->queued($b['email']), 'un changement n\'est repris qu\'une fois');
        } finally {
            $this->db->run("SET time_zone = '+00:00'");
        }
    }
}
