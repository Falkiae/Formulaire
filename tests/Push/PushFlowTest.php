<?php

declare(strict_types=1);

namespace Keepnew\Tests\Push;

use Keepnew\Admin\DispatchService;
use Keepnew\Admin\RescheduleAvailabilityService;
use Keepnew\Availability\AvailabilityRepository;
use Keepnew\Availability\AvailabilityService;
use Keepnew\Availability\EngineConfig;
use Keepnew\Availability\ZoneResolver;
use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Form\FormRepository;
use Keepnew\Geo\HaversineGeoProvider;
use Keepnew\Http\Middleware\AuthMiddleware;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Push\DailyPush;
use Keepnew\Push\JobWatcher;
use Keepnew\Push\Kinds;
use Keepnew\Push\OfficeNews;
use Keepnew\Push\PushDevices;
use Keepnew\Push\PushQueue;
use Keepnew\Push\PushTransport;
use Keepnew\Push\WebPush;
use Keepnew\Request\QuoteService;
use Keepnew\Request\RequestService;
use Keepnew\Review\SatisfactionService;
use Keepnew\Support\Clock;
use Keepnew\Support\ImageUpload;
use Keepnew\Tech\AgendaService;
use Keepnew\Tests\Support\Sandbox;
use Keepnew\TimeClock\WorkDayService;
use PHPUnit\Framework\TestCase;

/** Notifications de l'équipe : qui reçoit quoi, quand, et une seule fois. */
final class PushFlowTest extends TestCase implements PushTransport
{
    use Sandbox;

    private Database $db;
    private AgendaService $agenda;
    private BookingService $bookings;
    private DispatchService $dispatch;
    private PushDevices $devices;
    private PushQueue $queue;
    private JobWatcher $watcher;
    private OfficeNews $news;
    private SatisfactionService $satisfaction;
    private DailyPush $daily;
    private string $day = '';

    /** @var list<string> adresses des appareils servis */
    private array $sent = [];
    private int $code = 201;

    public function send(array $messages): array
    {
        foreach ($messages as $m) {
            $this->sent[] = $m['url'];
        }

        return array_map(fn (): int => $this->code, $messages);
    }

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        if (!PushDevices::enabled($this->db)) {
            self::markTestSkipped('Migration 034 non importée.');
        }
        foreach (['push_queue', 'push_job_state', 'push_devices', 'push_settings'] as $t) {
            $this->db->run('DELETE FROM ' . $t);
        }
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $geo = new HaversineGeoProvider();
        $notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $this->bookings = new BookingService($this->db, new CartService($this->db, $catalog, $resolver, $calc, $pricing), $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $notifications);
        $repo = new AvailabilityRepository($this->db);
        $zones = new ZoneResolver();
        $this->dispatch = new DispatchService($this->db, $geo, new EngineConfig());
        $this->agenda = new AgendaService($this->db, $this->dispatch, new RescheduleAvailabilityService($this->db, $repo, $catalog, $zones, $geo, new AvailabilityService($repo, $catalog, $resolver, $calc, $zones, $geo, $this->db)), $this->bookings);
        $this->devices = new PushDevices($this->db);
        $this->queue = new PushQueue($this->db, new WebPush($this->db, 'https://booking.example.test'), $this, $this->devices);
        $this->watcher = new JobWatcher($this->db, $this->devices, $this->queue);
        $this->news = new OfficeNews($this->db, $this->devices, $this->queue);
        $this->bookings->setNews($this->news);
        $this->satisfaction = new SatisfactionService($this->db, $notifications, $this->news);
        $this->daily = new DailyPush($this->db, $this->devices, $this->queue, $this->agenda, new WorkDayService($this->db), $this->satisfaction);
        // Karim est aussi gérant ; Lucas ne fait que la route.
        $this->db->run("UPDATE users SET role = 'admin' WHERE id = :u", ['u' => $this->user['karim']]);
        $this->day = (new \DateTimeImmutable('tuesday +2 weeks'))->format('Y-m-d');
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    private function device(string $who, bool $quiet = false): int
    {
        static $n = 0;
        $n++;
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($key)['ec'];
        $point = "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $d = $this->devices->subscribe($this->user[$who], '', 'https://fcm.googleapis.com/fcm/send/' . $who . $n, WebPush::encode($point), WebPush::encode(random_bytes(16)), 'iPhone');
        if (!$quiet) {
            $this->devices->choose($this->user[$who], [], [], false);
        }

        return $d['id'];
    }

    private function book(?string $who, string $time = '09:00', ?string $day = null, string $first = 'Nina'): int
    {
        $r = $this->bookings->createByAdmin(null, ['first_name' => $first, 'last_name' => 'Secret', 'email' => 'push-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00'],
            'onsite', null, ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé'], [['service_id' => $this->sofa, 'quantity' => 1]]);
        $id = (int) $this->db->scalar('SELECT id FROM jobs WHERE booking_id = :b', ['b' => $r['booking_id']]);
        if ($who !== null) {
            $this->place($id, $who, $time, $day);
        }

        return $id;
    }

    private function place(int $job, string $who, string $time, ?string $day = null): void
    {
        self::assertTrue($this->dispatch->reassign($job, $this->tech[$who], $this->utc($time, $day), null)['ok']);
    }

    private function utc(string $time, ?string $day = null): string
    {
        return Clock::fromDisplay(($day ?? $this->day) . ' ' . $time)->format('Y-m-d H:i:s');
    }

    private function bookingOf(int $job): int
    {
        return (int) $this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $job]);
    }

    /** @return list<string> « prénom : titre » des notifications en attente */
    private function waiting(): array
    {
        return array_map(static fn (array $r): string => $r['first_name'] . ' : ' . $r['title'], $this->db->select(
            "SELECT u.first_name, q.title FROM push_queue q JOIN users u ON u.id = q.user_id WHERE q.status = 'waiting' ORDER BY q.id",
        ));
    }

    private function lastBody(): string
    {
        return (string) $this->db->scalar('SELECT body FROM push_queue ORDER BY id DESC LIMIT 1');
    }

    private function label(string $time, ?string $day = null): string
    {
        return AgendaService::day($day ?? $this->day) . ' à ' . $time;
    }

    public function testTechnicianHearsAboutANewMovedAndRemovedJob(): void
    {
        $this->device('lucas');
        $this->watcher->seed();
        $job = $this->book('lucas');
        self::assertSame(1, $this->watcher->sweep());
        self::assertSame(['Lucas : Nouveau rendez-vous pour vous'], $this->waiting());
        self::assertSame(ucfirst($this->label('09:00')) . ' · Nina, Visé · Prestation sofa', $this->lastBody());
        self::assertStringNotContainsString('Secret', $this->lastBody());
        self::assertSame(['sent' => 1, 'failed' => 0], $this->queue->flush());
        self::assertSame(0, $this->watcher->sweep(), 'Rien de neuf : rien à dire.');

        $this->place($job, 'lucas', '11:00');
        $this->watcher->sweep();
        self::assertSame(['Lucas : Rendez-vous déplacé'], $this->waiting());
        self::assertSame('Nina, Visé : ' . AgendaService::day($this->day) . ', 09:00 devient 11:00.', $this->lastBody());
        $this->queue->flush();

        // Confié à quelqu'un qui n'a rien activé : seul l'ancien est prévenu.
        $this->place($job, 'elena', '11:00');
        $this->watcher->sweep();
        self::assertSame(['Lucas : Rendez-vous confié à Elena'], $this->waiting());
        $this->queue->flush();

        $this->place($job, 'lucas', '14:00');
        $this->watcher->sweep();
        $this->queue->flush();
        $this->bookings->cancelById($this->bookingOf($job), null);
        $this->watcher->sweep();
        self::assertSame(['Lucas : Rendez-vous annulé'], $this->waiting());
        self::assertSame(ucfirst($this->label('14:00')) . ' · Nina, Visé', $this->lastBody());
    }

    public function testOwnChangesAreNotAnnounced(): void
    {
        $this->device('lucas');
        $this->device('karim');
        $this->watcher->seed();
        $job = $this->book('lucas');
        $this->watcher->sweep($this->user['lucas']);
        self::assertSame([], $this->waiting());
        // Lucas le confie à Karim : Karim l'apprend, Lucas le sait déjà.
        $this->place($job, 'karim', '09:00');
        $this->watcher->sweep($this->user['lucas']);
        self::assertSame(['Karim : Nouveau rendez-vous pour vous'], $this->waiting());
    }

    public function testChangesOfTheNightAreMergedIntoWhatThePersonDoesNotKnowYet(): void
    {
        $this->device('lucas');
        $this->watcher->seed();
        $job = $this->book('lucas');
        $this->watcher->sweep();
        // Pas encore partie, déplacée entre-temps : toujours « nouveau », à la bonne heure.
        $this->place($job, 'lucas', '13:00');
        $this->watcher->sweep();
        self::assertSame(['Lucas : Nouveau rendez-vous pour vous'], $this->waiting());
        self::assertStringContainsString('13:00', $this->lastBody());
        // Annulée avant d'être annoncée : rien à dire.
        $this->bookings->cancelById($this->bookingOf($job), null);
        $this->watcher->sweep();
        self::assertSame([], $this->waiting());

        // Déplacée puis remise à sa place.
        $job = $this->book('lucas');
        $this->watcher->sweep();
        $this->queue->flush();
        $this->place($job, 'lucas', '15:00');
        $this->watcher->sweep();
        $this->place($job, 'lucas', '09:00');
        $this->watcher->sweep();
        self::assertSame([], $this->waiting());
    }

    public function testCompletedEarlyAndPastJobsStaySilent(): void
    {
        $this->device('lucas');
        $this->watcher->seed();
        $early = $this->book('lucas');
        $past = $this->book('lucas', '11:00');
        $this->watcher->sweep();
        $this->queue->flush();
        $this->db->run("UPDATE jobs SET status = 'completed' WHERE id = :id", ['id' => $early]);
        $this->db->run("UPDATE jobs SET scheduled_start = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = :id", ['id' => $past]);
        $this->db->run("UPDATE push_job_state SET scheduled_start = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE job_id = :id", ['id' => $past]);
        $this->watcher->sweep();
        self::assertSame([], $this->waiting());
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM push_job_state WHERE job_id IN (' . $early . ',' . $past . ')'));
    }

    public function testCronLeavesFreshChangesToThePageThatMadeThem(): void
    {
        $this->device('lucas');
        $this->watcher->seed();
        $job = $this->book('lucas');
        self::assertSame(0, $this->watcher->sweep(null, true));
        $this->db->run('UPDATE jobs SET updated_at = NOW() - INTERVAL 5 MINUTE WHERE id = :id', ['id' => $job]);
        self::assertSame(1, $this->watcher->sweep(null, true));
    }

    public function testDatesAddedByAnEndlessSeriesStaySilent(): void
    {
        $this->device('lucas');
        $this->watcher->seed();
        $before = (int) $this->db->scalar('SELECT MAX(id) FROM jobs');
        $series = $this->book('lucas');
        $other = $this->book('lucas', '11:00', null, 'Sofie');
        $this->db->run('SET FOREIGN_KEY_CHECKS = 0');
        $this->db->run('UPDATE bookings SET series_id = 999999 WHERE id = :b', ['b' => $this->bookingOf($series)]);
        $this->db->run('SET FOREIGN_KEY_CHECKS = 1');
        $this->watcher->absorb($before);
        self::assertSame(1, $this->watcher->sweep());
        self::assertSame('/tech/job/' . $other, $this->db->scalar('SELECT url FROM push_queue ORDER BY id DESC LIMIT 1'));
    }

    public function testOnlineBookingTellsTheOfficeAndMergesForAManagerOnTheRoad(): void
    {
        $this->device('karim');
        $this->device('lucas');
        $this->watcher->seed();
        $job = $this->book('karim');
        $this->news->booked($this->bookingOf($job), false);
        $this->watcher->sweep();
        // Karim est gérant et technicien : une seule notification.
        self::assertSame(['Karim : Nouvelle réservation'], $this->waiting());
        self::assertStringStartsWith('Nina, Visé · ' . $this->label('09:00') . ' · 133,10', $this->lastBody());
        self::assertStringEndsWith(' · pour vous', $this->lastBody());
        $this->queue->flush();

        // Réservation chez Lucas : le bureau et Lucas, chacun la sienne.
        $job = $this->book('lucas', '09:00', null, 'Sofie');
        $this->news->booked($this->bookingOf($job), false);
        $this->watcher->sweep();
        self::assertSame(['Karim : Nouvelle réservation', 'Lucas : Nouveau rendez-vous pour vous'], $this->waiting());
    }

    public function testCustomerCancelsAndMovesOnline(): void
    {
        $this->device('karim');
        $this->device('lucas');
        $job = $this->book('lucas');
        $this->watcher->seed();
        $token = (string) $this->db->scalar('SELECT manage_token FROM bookings WHERE id = :b', ['b' => $this->bookingOf($job)]);

        $this->db->run('UPDATE jobs SET scheduled_start = :s WHERE id = :id', ['s' => $this->utc('10:30'), 'id' => $job]);
        $this->news->changedByCustomer($this->bookingOf($job), 'move', $this->utc('09:00'));
        self::assertSame(['Karim : Rendez-vous déplacé par le client'], $this->waiting());
        self::assertSame('Nina, Visé : ' . AgendaService::day($this->day) . ', 09:00 devient 10:30 · chez Lucas', $this->lastBody());
        $this->queue->flush();
        $this->watcher->sweep();
        $this->queue->flush();

        $this->bookings->cancel($token);
        self::assertSame('Nina, Visé · ' . $this->label('10:30') . ' · place libre chez Lucas', $this->lastBody());
        $this->watcher->sweep();
        self::assertSame(['Karim : Rendez-vous annulé par le client', 'Lucas : Rendez-vous annulé'], $this->waiting());
    }

    public function testAcceptedQuoteTellsTheOfficeWithTheAmountTheCustomerRead(): void
    {
        $this->device('karim');
        $this->device('lucas');
        $notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $requests = new RequestService($this->db, $this->bookings, new BookingEditService($this->db, new CatalogRepository($this->db)), new ImageUpload(sys_get_temp_dir() . '/kn-test-uploads'));
        $quotes = new QuoteService($this->db, $requests, $this->news);
        $accept = function (array $lines, array $opts = [], ?int $option = null, string $company = '') use ($requests, $quotes, $notifications): int {
            $id = $requests->create([
                'kind' => 'quote', 'title' => 'Polissage caravane', 'message' => 'Ternie', 'source' => 'phone',
                'customer' => ['first_name' => 'Julie', 'last_name' => 'Secret', 'company_name' => $company, 'email' => 'push-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00'],
                'address' => ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé'],
            ], 1);
            $draft = (int) $quotes->draftFor($id, 1)['id'];
            $quotes->saveDraft($draft, $lines, 270, '', null, $opts);
            $quotes->send($draft, $notifications, 1);
            self::assertSame([], $this->waiting(), 'Un devis envoyé par le bureau ne se signale pas.');
            $quotes->accept($quotes->find($draft), '127.0.0.1', $notifications, $option);

            return $id;
        };

        $id = $accept([['label' => 'Polissage', 'quantity' => '1', 'price' => '690']]);
        self::assertSame(['Karim : Devis accepté'], $this->waiting(), 'Le bureau seulement.');
        self::assertSame('Polissage caravane · Julie, Visé · 690 €', $this->lastBody());
        self::assertSame('/admin/demande/' . $id, $this->db->scalar('SELECT url FROM push_queue ORDER BY id DESC LIMIT 1'));

        // Deux formules : le montant de celle que le client a choisie.
        $this->db->run('DELETE FROM push_queue');
        $accept([['label' => 'Cire', 'quantity' => '1', 'price' => '650', 'option' => '1'], ['label' => 'Céramique', 'quantity' => '1', 'price' => '900', 'option' => '2']], ['options' => ['Cire', 'Céramique']], 2);
        self::assertStringEndsWith(' · 900 €', $this->lastBody());

        // Devis pour professionnel : HTVA, comme sur le devis.
        $this->db->run('DELETE FROM push_queue');
        $accept([['label' => 'Flotte', 'quantity' => '1', 'price' => '500']], ['prices_ht' => true]);
        self::assertStringEndsWith(' · 500 € HTVA', $this->lastBody());

        $this->db->run('DELETE FROM push_queue');
        $this->devices->choose($this->user['karim'], array_keys(Kinds::ALL), array_values(array_diff(array_keys(Kinds::ALL), ['quote'])), false);
        $accept([['label' => 'Polissage', 'quantity' => '1', 'price' => '690']]);
        self::assertSame([], $this->waiting(), 'Coupée dans « Mes notifications ».');
    }

    public function testUnhappyCustomerWarnsTheOfficeWithTheReason(): void
    {
        $this->device('karim');
        $booking = $this->bookingOf($this->book('lucas'));
        $this->news->rated($booking, 'ko', null, $this->user['lucas']);
        self::assertSame('Nina, Visé · noté par Lucas', $this->lastBody());
        self::assertSame(['sent' => 0, 'failed' => 0], $this->queue->flush(), 'La raison peut encore arriver.');
        $reason = array_key_first(SatisfactionService::REASONS);
        $this->news->rated($booking, 'ko', $reason, $this->user['lucas']);
        self::assertSame(['Karim : Client à rappeler'], $this->waiting());
        self::assertSame('Nina, Visé · ' . SatisfactionService::REASONS[$reason] . ' · noté par Lucas', $this->lastBody());
        $this->news->rated($booking, 'happy', null, $this->user['lucas']);
        self::assertSame([], $this->waiting(), 'Corrigé avant l\'envoi.');
        $this->news->rated($booking, 'ko', $reason, $this->user['karim']);
        self::assertSame([], $this->waiting(), 'Karim l\'a noté : Karim le sait.');
    }

    public function testMutedKindsRolesAndInactiveAccounts(): void
    {
        $this->device('karim');
        $this->device('lucas');
        self::assertSame([$this->user['karim'], $this->user['lucas']], array_keys($this->devices->listeners('planning')));
        self::assertSame([$this->user['karim']], array_keys($this->devices->listeners('booking')), 'Lucas n\'est pas du bureau.');
        $this->devices->choose($this->user['karim'], ['booking', 'planning'], ['planning'], true);
        self::assertSame([], $this->devices->listeners('booking'));
        self::assertTrue($this->devices->listeners('planning')[$this->user['karim']]['quiet']);
        // Un écran qui ne montre pas « réservation » ne la rallume pas.
        $this->devices->choose($this->user['karim'], ['planning'], ['planning'], true);
        self::assertSame(['booking'], $this->devices->choices($this->user['karim'])['muted']);
        $this->db->run('UPDATE users SET is_active = 0 WHERE id = :u', ['u' => $this->user['lucas']]);
        self::assertArrayNotHasKey($this->user['lucas'], $this->devices->listeners('planning'));
    }

    public function testQuietNightWaitsUntilSeven(): void
    {
        $at = static fn (string $local): string => Clock::format(PushQueue::afterNight(Clock::fromDisplay($local)), 'Y-m-d H:i');
        self::assertSame('2027-01-12 20:59', $at('2027-01-12 20:59'));
        self::assertSame('2027-01-13 07:00', $at('2027-01-12 21:00'));
        self::assertSame('2027-01-13 07:00', $at('2027-01-13 03:15'));
        self::assertSame('2027-01-13 07:00', $at('2027-01-13 07:00'));
        self::assertSame('2027-03-28 07:00', $at('2027-03-27 23:30'), 'Nuit du changement d\'heure.');

        $id = $this->device('lucas', true);
        $night = Clock::fromDisplay('2027-01-12 23:00');
        $this->queue->add($this->devices->listeners('planning'), 'job_new', 'Nouveau', 'x', '/tech', 'rdv-1', [], $night);
        self::assertSame(0, $this->queue->flush($night->modify('+5 hours'))['sent']);
        self::assertSame(1, $this->queue->flush(Clock::fromDisplay('2027-01-13 07:05'))['sent']);
        self::assertGreaterThan(0, $id);
    }

    public function testManyAtOnceBecomeOneAndEveryDeviceGetsIt(): void
    {
        $this->device('lucas');
        $this->device('lucas');
        $this->watcher->seed();
        foreach (['09:00', '11:00', '14:00'] as $i => $time) {
            $this->book('lucas', $time, null, 'Client' . $i);
        }
        $this->watcher->sweep();
        self::assertCount(3, $this->waiting());
        self::assertSame(3, $this->queue->flush()['sent']);
        self::assertCount(2, $this->sent, 'Une seule notification, sur chacun des deux appareils.');
    }

    public function testDeadDeviceIsForgottenAndFailuresAreRetried(): void
    {
        $this->device('lucas');
        $now = Clock::nowUtc();
        $add = fn () => $this->queue->add($this->devices->listeners('planning'), 'job_new', 'Nouveau', 'x', '/tech', 'rdv-1', [], $now);
        $add();
        $this->code = 503;
        self::assertSame(['sent' => 0, 'failed' => 0], $this->queue->flush($now));
        self::assertSame(0, $this->queue->flush($now)['sent'], 'Pas avant une minute.');
        $this->code = 201;
        self::assertSame(1, $this->queue->flush($now->modify('+61 seconds'))['sent']);

        $add();
        $this->code = 410;
        self::assertSame(1, $this->queue->flush($now)['failed']);
        self::assertFalse($this->devices->hasAny());
        // Trop tard : un message de la veille n'est plus envoyé.
        $this->code = 201;
        $this->device('lucas');
        $add();
        self::assertSame(['sent' => 0, 'failed' => 0], $this->queue->flush($now->modify('+13 hours')));
    }

    public function testDevicesBelongToOnePersonAndLogoutStopsThem(): void
    {
        $id = $this->device('lucas');
        $row = $this->db->selectOne('SELECT * FROM push_devices WHERE id = :id', ['id' => $id]);
        // Karim se connecte et active le même téléphone.
        $d = $this->devices->subscribe($this->user['karim'], (string) $row['token'], (string) $row['endpoint'], (string) $row['p256dh'], (string) $row['auth'], 'iPhone');
        self::assertSame($id, $d['id']);
        self::assertSame([], $this->devices->of($this->user['lucas']));
        $this->devices->remove($this->user['lucas'], $id);
        self::assertCount(1, $this->devices->of($this->user['karim']), 'On ne retire que ses propres appareils.');
        $this->devices->remove($this->user['karim'], $id);
        self::assertSame('removed', $this->devices->current($this->user['karim'], $d['token'])['status']);
        $this->devices->forget($this->user['karim'], $d['token']);
        self::assertNull($this->devices->current($this->user['karim'], $d['token']));

        $this->expectException(\DomainException::class);
        $this->devices->subscribe($this->user['karim'], '', 'https://exemple.test/interne', (string) $row['p256dh'], (string) $row['auth'], 'iPhone');
    }

    public function testTomorrowAndDayEndAreSentOnceAtTheRightTime(): void
    {
        $this->device('lucas');
        $this->book('lucas', '09:00');
        $this->book('lucas', '14:00');
        $eve = (new \DateTimeImmutable($this->day))->modify('-1 day')->format('Y-m-d');
        $this->daily->run(Clock::fromDisplay($eve . ' 17:55'));
        self::assertSame([], $this->waiting());
        $this->daily->run(Clock::fromDisplay($eve . ' 18:05'));
        $this->daily->run(Clock::fromDisplay($eve . ' 18:20'));
        self::assertSame(['Lucas : Demain : 2 arrêts'], $this->waiting());
        self::assertSame('Premier à 09:00 à Visé, fin prévue vers 15:30.', $this->lastBody());
        self::assertSame(1, $this->queue->flush(Clock::fromDisplay($eve . ' 18:21'))['sent']);
        $this->daily->run(Clock::fromDisplay($eve . ' 18:40'));
        self::assertSame([], $this->waiting(), 'Une seule fois par jour.');

        // Pointage laissé ouvert : une heure après la fin prévue (15:30).
        $this->db->insert('work_day_events', ['technician_id' => $this->tech['lucas'], 'work_date' => $this->day, 'event_type' => 'day_start', 'occurred_at' => $this->utc('08:30')]);
        $this->daily->run(Clock::fromDisplay($this->day . ' 16:15'));
        self::assertSame([], $this->waiting());
        $this->db->run("UPDATE jobs SET status = 'in_progress' WHERE technician_id = :t", ['t' => $this->tech['lucas']]);
        $this->daily->run(Clock::fromDisplay($this->day . ' 16:35'));
        self::assertSame([], $this->waiting(), 'Encore chez un client.');
        $this->db->run("UPDATE jobs SET status = 'completed' WHERE technician_id = :t", ['t' => $this->tech['lucas']]);
        $this->daily->run(Clock::fromDisplay($this->day . ' 16:50'));
        $this->daily->run(Clock::fromDisplay($this->day . ' 17:05'));
        self::assertSame(['Lucas : Terminez votre journée'], $this->waiting());
        self::assertStringStartsWith('Votre pointage est encore ouvert.', $this->lastBody());
    }

    public function testLoginOnlyReturnsToOurOwnPages(): void
    {
        foreach (['/tech/job/12', '/tech/agenda?date=2027-01-12', '/admin/demande/4'] as $ok) {
            self::assertSame($ok, AuthMiddleware::safeReturn($ok));
        }
        foreach (['https://exemple.test', '//exemple.test/tech', '/tech//exemple.test', '/tech/../secret', "/tech\n", '/admin/deconnexion', '/autre'] as $no) {
            self::assertSame('', AuthMiddleware::safeReturn($no), $no);
        }
    }
}
