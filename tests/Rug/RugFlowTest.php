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
 * Tapis : prix identiques au simulateur du site, réception avec prix revu,
 * partenaire, contrôle, retour choisi, rendu et brouillon de facture,
 * absence et remise atelier.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class RugFlowTest extends TestCase
{
    private Database $db;
    private RugService $rugs;
    private RugTourService $tours;
    private RugSettings $settings;
    private NotificationService $notifications;
    private RequestService $requests;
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
        $requests = new RequestService($this->db, $bookings, new BookingEditService($this->db, $catalog), new ImageUpload(sys_get_temp_dir() . '/kn-test-uploads'));
        $this->settings = new RugSettings($this->db);
        $this->tours = new RugTourService($this->db, $this->settings, new HaversineGeoProvider());
        $this->requests = $requests;
        $this->rugs = new RugService($this->db, $this->settings, $this->tours, $requests);
        $this->rugs->onNotify(fn (string $ev, int $id): int => $this->notifications->triggerEntity('rug', $ev, $id));
        $this->notifications->registerEntityNotifier('rug', new RugNotifier($this->rugs, $this->notifications->links(), 'https://booking.test'));
    }

    private function newOrder(string $mode = 'home', array $rugs = [[300, 200]]): int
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

    private function events(int $orderId): array
    {
        return array_column($this->notifications->entityLog('rug', $orderId), 'event_key');
    }

    public function testPricingMatchesTheSiteSimulator(): void
    {
        $p = $this->settings->pricing();
        self::assertSame(14800, $p->rugPrice(300, 200));
        self::assertSame(3900, $p->rugPrice(60, 40));
        $one = $p->order([[150, 100]], 'home');
        self::assertSame(8900, $one['total']);
        $atelier = $p->order([[300, 200]], 'atelier');
        self::assertSame(14800 - 2000, $atelier['total']);
        self::assertSame(1299, $this->settings->partnerTvacPerM2Cents());
    }

    public function testFullHomeFlowEndsWithAnInvoiceDraft(): void
    {
        $id = $this->newOrder();
        $o = $this->rugs->find($id);
        self::assertSame(14800, (int) $o['total_cents']);
        self::assertContains('rug_received', $this->events($id));

        // Mesures réelles plus grandes : nouveau prix, ancien gardé dans l'historique.
        $rug = $this->rugs->rugs($id)[0];
        $r = $this->rugs->collect($id, [(int) $rug['id'] => ['length' => 320, 'width' => 210, 'material' => 'Laine']], [], [], 1);
        self::assertMatchesRegularExpression('/^T-\d{2}-\d{4}$/', $r['numbers'][0]);
        self::assertSame(14800, $r['old_total']);
        self::assertGreaterThan(14800, $r['new_total']);
        self::assertSame(14800, (int) $this->rugs->find($id)['announced_cents']);
        self::assertContains('price_changed', array_column($this->rugs->events($id), 'kind'));
        self::assertContains('rug_collected', $this->events($id));

        // Partenaire puis contrôle : prêts, le client est prévenu.
        $rid = (int) $rug['id'];
        $lot = $this->rugs->sendToPartner([$rid], 1);
        self::assertGreaterThan(0, $lot);
        self::assertSame($lot, (int) $this->rugs->rug($rid)['lot_id']);
        self::assertSame(1, $this->rugs->lotReturn($lot, [$rid], 1));
        $this->rugs->controlOk($rid, 1);
        self::assertSame('ready', $this->rugs->rug($rid)['status']);
        self::assertNotNull($this->rugs->find($id)['ready_notified_at']);
        self::assertContains('rug_ready', $this->events($id));

        // Le client choisit une tournée de retour.
        // Tournée neuve à une heure tirée au hasard : celles des lancements
        // précédents se remplissent.
        $date = (new \DateTimeImmutable('+10 days'))->format('Y-m-d');
        do {
            $from = sprintf('%02d:%02d', random_int(5, 8), random_int(0, 59));
        } while ($this->db->scalar('SELECT id FROM rug_tours WHERE tour_date = :d AND window_from = :f', ['d' => $date, 'f' => $from . ':00']) !== null);
        $tour = $this->tours->addExtra($date, $from, '12:30', null);
        $this->rugs->chooseReturn($id, $tour, null);
        self::assertSame($date, $this->rugs->find($id)['return_on']);
        self::assertSame('planned', $this->rugs->stop($id, 'return')['status']);

        // Rendu et payé : commande terminée et brouillon de facture.
        $due = $this->rugs->priceDetail($id)['due'];
        $bookingId = $this->rugs->completeReturn($id, 'cash', 1);
        self::assertNotNull($bookingId);
        self::assertSame('returned', $this->rugs->find($id)['status']);
        self::assertSame('done', $this->rugs->stop($id, 'return')['status']);
        self::assertSame($due, (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :b', ['b' => $bookingId]));
        self::assertNotNull($this->db->scalar('SELECT id FROM invoices WHERE booking_id = :b', ['b' => $bookingId]));
    }

    public function testChangingRulesCleansEmptyToursAndToursCanBeDeleted(): void
    {
        $before = $this->settings->string('rug.tour_rules');
        $count = fn (int $dow, string $from): int => (int) $this->db->scalar(
            "SELECT COUNT(*) FROM rug_tours WHERE tour_date >= CURDATE() AND DAYOFWEEK(tour_date) = :w AND window_from = :f AND is_extra = 0",
            ['w' => $dow + 1, 'f' => $from . ':00'],
        );
        try {
            // Mardi 9h–12h30 seulement.
            $this->settings->save(['rug.tour_rules' => json_encode([['day' => 2, 'from' => '09:00', 'to' => '12:30', 'technician_id' => null]])]);
            $this->settings->reset();
            $this->tours->ensureTours();
            self::assertGreaterThan(1, $count(2, '09:00'));

            // Un client sur le premier mardi.
            $tue = $this->db->selectOne("SELECT * FROM rug_tours WHERE tour_date > DATE_ADD(CURDATE(), INTERVAL 3 DAY) AND DAYOFWEEK(tour_date) = 3 AND window_from = '09:00:00' AND is_extra = 0 ORDER BY tour_date LIMIT 1");
            $order = $this->newOrder();
            $this->rugs->schedulePickup($order, (int) $tue['id'], 1, true);

            // On passe au mercredi : les mardis vides disparaissent, celui avec un client reste.
            $this->settings->save(['rug.tour_rules' => json_encode([['day' => 3, 'from' => '09:00', 'to' => '12:30', 'technician_id' => null]])]);
            $this->settings->reset();
            $this->tours->ensureTours();
            // Plus aucun mardi vide (ceux d'anciens passages du test gardent leurs clients).
            self::assertSame(0, (int) $this->db->scalar(
                "SELECT COUNT(*) FROM rug_tours t WHERE t.tour_date >= CURDATE() AND DAYOFWEEK(t.tour_date) = 3
                    AND t.window_from = '09:00:00' AND t.is_extra = 0
                    AND NOT EXISTS (SELECT 1 FROM rug_tour_stops s WHERE s.tour_id = t.id AND s.status <> 'cancelled')",
            ));
            self::assertGreaterThanOrEqual(1, $count(2, '09:00'));
            self::assertGreaterThan(1, $count(3, '09:00'));
            $kept = $this->tours->find((int) $tue['id']);
            self::assertNotNull($kept);
            self::assertFalse($this->tours->matchesRules($kept));
            self::assertNull($this->tours->deleteBlocker($kept));

            // Suppression : le client passe dans « à rappeler ».
            self::assertSame(1, $this->rugs->deleteTour((int) $tue['id'], 1));
            self::assertNull($this->tours->find((int) $tue['id']));
            self::assertNull($this->rugs->find($order)['dropoff_on']);

            // Un mercredi supprimé à la main ne revient pas.
            $wed = $this->db->selectOne("SELECT * FROM rug_tours WHERE tour_date >= CURDATE() AND DAYOFWEEK(tour_date) = 4 AND window_from = '09:00:00' AND is_extra = 0 ORDER BY tour_date LIMIT 1");
            $n = $count(3, '09:00');
            self::assertSame(0, $this->rugs->deleteTour((int) $wed['id'], 1));
            $this->tours->ensureTours();
            self::assertSame($n - 1, $count(3, '09:00'));
            self::assertContains($wed['tour_date'] . ' 09:00', $this->tours->skippedTours());

            // Heure de fin changée : les tournées vides suivent.
            $this->settings->save(['rug.tour_rules' => json_encode([['day' => 3, 'from' => '09:00', 'to' => '13:00', 'technician_id' => null]])]);
            $this->settings->reset();
            $this->tours->ensureTours();
            self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM rug_tours WHERE tour_date >= CURDATE() AND DAYOFWEEK(tour_date) = 4 AND window_from = '09:00:00' AND is_extra = 0 AND window_to <> '13:00:00'"));

            // Une tournée passée ou terminée ne se supprime pas.
            self::assertNotNull($this->tours->deleteBlocker(['id' => 0, 'status' => 'done', 'tour_date' => date('Y-m-d')]));
            self::assertNotNull($this->tours->deleteBlocker(['id' => 0, 'status' => 'closed', 'tour_date' => '2020-01-07']));
        } finally {
            $this->settings->save(['rug.tour_rules' => $before, 'rug.skipped_tours' => '[]']);
            $this->settings->reset();
        }
    }

    public function testToursShowInTheTechnicianPlanning(): void
    {
        $techId = (int) $this->db->scalar('SELECT id FROM technicians WHERE is_active = 1 ORDER BY id LIMIT 1');
        $date = (new \DateTimeImmutable('+19 days'))->format('Y-m-d');
        $mine = $this->tours->addExtra($date, '08:30', '12:00', $techId);
        $nobody = $this->tours->addExtra($date, '14:00', '17:00', null);
        try {
            $dispatch = new \Keepnew\Admin\DispatchService($this->db, new HaversineGeoProvider(), new \Keepnew\Availability\EngineConfig());
            $items = array_column($dispatch->rugTours($date, $date), null, 'id');
            // Sa tournée, même vide, occupe sa colonne ; une tournée vide
            // sans technicien n'encombre pas le planning.
            self::assertArrayHasKey($mine, $items);
            self::assertArrayNotHasKey($nobody, $items);
            self::assertSame($techId, $items[$mine]['technician_id']);
            self::assertSame(['08:30', '12:00', 210], [$items[$mine]['start_local'], $items[$mine]['end_local'], $items[$mine]['active_duration_min']]);
            self::assertSame('/admin/tapis/tournee/' . $mine, $items[$mine]['href']);
            self::assertSame([], $dispatch->rugTours($date, $date, ['mode' => 'workshop']));

            // Dès qu'un client y est placé, la tournée sans technicien apparaît.
            $this->rugs->schedulePickup($this->newOrder(), $nobody, 1, true);
            $items = array_column($dispatch->rugTours($date, $date), null, 'id');
            self::assertSame('1 enlèvement', $items[$nobody]['where'] ?? null);
            self::assertNull($items[$nobody]['technician_id']);
            self::assertSame([$mine], array_column($dispatch->rugTours($date, $date, ['technician_id' => $techId]), 'id'));
        } finally {
            $this->db->run('DELETE FROM rug_tour_stops WHERE tour_id IN (:a, :b)', ['a' => $mine, 'b' => $nobody]);
            $this->db->run('DELETE FROM rug_tours WHERE id IN (:a, :b)', ['a' => $mine, 'b' => $nobody]);
        }
    }

    public function testAtelierPresenceShowsInThePlanning(): void
    {
        $techId = (int) $this->db->scalar('SELECT id FROM technicians WHERE is_active = 1 ORDER BY id DESC LIMIT 1');
        // Un lundi dans trois semaines : créneau de dépôt 10:00 – 11:30 (données de base).
        $monday = (new \DateTimeImmutable('monday next week'))->modify('+14 days')->format('Y-m-d');
        $avail = $this->db->insert('technician_availability', [
            'technician_id' => $techId, 'weekday' => 1, 'start_time' => '09:00:00', 'end_time' => '12:00:00',
            'mode' => 'workshop', 'valid_from' => $monday, 'valid_until' => $monday,
        ]);
        try {
            $dispatch = new \Keepnew\Admin\DispatchService($this->db, new HaversineGeoProvider(), new \Keepnew\Availability\EngineConfig(), $this->tours);
            $mine = array_values(array_filter(
                $dispatch->rugTours($monday, $monday, ['technician_id' => $techId]),
                static fn (array $i): bool => $i['agenda_kind'] === 'atelier',
            ));
            self::assertCount(1, $mine);
            self::assertSame(['10:00', '11:30', 'Atelier : dépôts tapis', 'Aucun client attendu'], [$mine[0]['start_local'], $mine[0]['end_local'], $mine[0]['customer'], $mine[0]['where']]);
            // Le filtre « Domicile » ne montre pas la présence à l'atelier.
            self::assertSame([], array_filter($dispatch->rugTours($monday, $monday, ['mode' => 'onsite', 'technician_id' => $techId]), static fn (array $i): bool => $i['agenda_kind'] === 'atelier'));
            $slot = array_values(array_filter($this->tours->atelierAgenda($monday, $monday), static fn (array $sl): bool => $sl['kind'] === 'dropoff'))[0];
            self::assertContains($techId, array_column($slot['who'], 'id'));
        } finally {
            $this->db->run('DELETE FROM technician_availability WHERE id = :id', ['id' => $avail]);
        }
    }

    public function testAbsenceFeeIsADecisionNotAutomatic(): void
    {
        $id = $this->newOrder();
        $date = (new \DateTimeImmutable('+12 days'))->format('Y-m-d');
        $tour = $this->tours->addExtra($date, '13:00', '17:00', null);
        $this->rugs->schedulePickup($id, $tour, 1, true);
        $stop = $this->rugs->stop($id, 'pickup');
        $this->rugs->markAbsent((int) $stop['id'], 1);
        $o = $this->rugs->find($id);
        self::assertSame('pending', $o['absent_status']);
        self::assertSame(0, (int) $o['fee_cents']);
        self::assertNull($o['dropoff_on']);
        $this->rugs->decideAbsence($id, true, 1);
        self::assertSame(2500, (int) $this->rugs->find($id)['fee_cents']);
        self::assertSame(14800 + 2500, $this->rugs->priceDetail($id)['due']);
    }

    public function testAtelierDiscountAndCollectNeedsARug(): void
    {
        $id = $this->newOrder('atelier', [[200, 140]]);
        $d = $this->rugs->priceDetail($id);
        self::assertSame(2000, $d['discount']);
        $rug = $this->rugs->rugs($id)[0];
        $this->expectException(ValidationException::class);
        $this->rugs->collect($id, [(int) $rug['id'] => ['absent' => 1]], [], [], 1);
    }
    public function testSiteApiNeedsAValidSignatureAndCreatesAnOrder(): void
    {
        $this->db->run("UPDATE settings SET `value` = :v WHERE `key` = 'site.api_secret'", ['v' => str_repeat('k', 64)]);
        $this->settings->reset();
        $api = new SiteApiController($this->db, $this->settings, $this->rugs, $this->tours, $this->requests, $this->notifications, 'https://booking.test');
        $call = static function (string $method, string $path, array $query, ?array $body, ?string $secret) use ($api): array {
            $raw = $body === null ? '' : (string) json_encode($body);
            $t = time();
            $sig = $secret === null ? 'nope' : SiteApiController::sign($secret, $t, $method, $path, $query, $method === 'GET' ? '' : $raw);
            $req = new Request($method, $path, $query, $body ?? [], [], ['x-keepnew-time' => (string) $t, 'x-keepnew-signature' => $sig], [], $raw);
            $res = match ($path) {
                '/api/site/tapis/creneaux' => $api->rugSlots($req),
                '/api/site/tapis' => $api->rugCreate($req),
                '/api/site/tapis/etat' => $api->rugStatus($req),
                default => $api->requestCreate($req),
            };

            return [$res->status(), json_decode($res->body(), true)];
        };
        $key = str_repeat('k', 64);

        [$status] = $call('GET', '/api/site/tapis/creneaux', ['rugs' => '300x200'], null, null);
        self::assertSame(401, $status);
        [$status] = $call('GET', '/api/site/tapis/creneaux', ['rugs' => '300x200'], null, str_repeat('x', 64));
        self::assertSame(401, $status);

        [$status, $json] = $call('GET', '/api/site/tapis/creneaux', ['mode' => 'atelier', 'rugs' => '300x200, 60x40'], null, $key);
        self::assertSame(200, $status);
        self::assertSame(14800 + 3900 - 390 - 2000, $json['quote']['total']); // −10 % sur le 2e tapis, −20 € atelier
        if ($json['slots'] === []) {
            self::assertContains($json['reason'], ['no_atelier_rules', 'no_presence']);
        }
        [$status, $json] = $call('GET', '/api/site/tapis/creneaux', ['mode' => 'home', 'rugs' => '300x200'], null, $key);
        self::assertSame('need_address', $json['reason']);

        // État pour « Tester la liaison » : chiffres et raisons d'un vide.
        [$status, $json] = $call('GET', '/api/site/tapis/etat', [], null, $key);
        self::assertSame(200, $status);
        self::assertTrue($json['enabled']);
        self::assertSame($this->tours->openTourCount(), $json['open_tours']);
        self::assertIsArray($json['warnings']);
        if ($json['drop_rules'] > 0 && $json['drop_slots'] === 0) {
            self::assertStringContainsString('Personne n\'est prévu à l\'atelier', implode(' ', $json['warnings']));
        }
        $saved = $this->settings->string('rug.tour_rules', '[]');
        try {
            $this->settings->save(['rug.tour_rules' => '[]']);
            [, $json] = $call('GET', '/api/site/tapis/etat', [], null, $key);
            self::assertStringContainsString('Aucun jour de tournée', implode(' ', $json['warnings']));
        } finally {
            $this->settings->save(['rug.tour_rules' => $saved]);
        }

        [$status, $json] = $call('POST', '/api/site/tapis', [], [
            'mode' => 'home',
            'customer' => ['first_name' => 'Site', 'last_name' => 'Api', 'email' => 'site-api@example.test'],
            'address' => ['street' => 'Rue Test', 'number' => '1', 'postal_code' => '4000', 'city' => 'Liège'],
            'rugs' => [['length' => 300, 'width' => 200]],
        ], $key);
        self::assertSame(201, $status);
        self::assertSame(14800, $json['total_cents']);
        self::assertStringStartsWith('https://booking.test/tapis/', $json['manage_url']);
        self::assertSame('site', $this->db->scalar('SELECT source FROM rug_orders WHERE id = :id', ['id' => $json['order_id']]));

        [$status, $json] = $call('POST', '/api/site/demandes', [], [
            'kind' => 'terrace', 'estimate_cents' => 34900, 'details' => [['Surface', '35 m²']],
            'customer' => ['first_name' => 'Terr', 'email' => 'terrasse@example.test'],
        ], $key);
        self::assertSame(201, $status);
        self::assertSame('terrace', $this->db->scalar('SELECT kind FROM requests WHERE id = :id', ['id' => $json['request_id']]));
        $sid = (int) $this->db->scalar("SELECT id FROM services WHERE is_active = 1 ORDER BY id LIMIT 1");
        $slug = (string) $this->db->scalar('SELECT slug FROM services WHERE id = :id', ['id' => $sid]);
        [$status, $json] = $call('POST', '/api/site/demandes', [], [
            'kind' => 'quote', 'service_slug' => ['slug-inconnu', $slug], 'title' => 'Camping-car · 7 à 8 m',
            'customer' => ['first_name' => 'Cc', 'phone' => '0470 00 00 00'],
        ], $key);
        self::assertSame(201, $status);
        self::assertSame($sid, (int) $this->db->scalar('SELECT service_id FROM requests WHERE id = :id', ['id' => $json['request_id']]));
        self::assertSame('Camping-car · 7 à 8 m', $this->db->scalar('SELECT title FROM requests WHERE id = :id', ['id' => $json['request_id']]));
        [$status, $json] = $call('POST', '/api/site/demandes', [], [
            'kind' => 'quote', 'service_slug' => 'absent', 'service_hint' => ['zzz-introuvable'],
            'customer' => ['first_name' => 'Cc', 'phone' => '0470 00 00 00'],
        ], $key);
        self::assertSame(201, $status);
        self::assertNull($this->db->scalar('SELECT service_id FROM requests WHERE id = :id', ['id' => $json['request_id']]));
        self::assertSame([[300, 200], [150, 100]], SiteApiController::parseSizes('200x300 ; 150×100, abc'));
    }
}
