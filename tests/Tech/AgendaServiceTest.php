<?php

declare(strict_types=1);

namespace Keepnew\Tests\Tech;

use Keepnew\Admin\DispatchService;
use Keepnew\Admin\RescheduleAvailabilityService;
use Keepnew\Availability\AvailabilityRepository;
use Keepnew\Availability\AvailabilityService;
use Keepnew\Availability\EngineConfig;
use Keepnew\Availability\ZoneResolver;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Cash\CashService;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Customer\BillingProfile;
use Keepnew\Form\FormRepository;
use Keepnew\Geo\HaversineGeoProvider;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Rug\RugSettings;
use Keepnew\Rug\RugTourService;
use Keepnew\Support\Clock;
use Keepnew\Support\ImageUpload;
use Keepnew\Tech\AgendaController;
use Keepnew\Tech\AgendaService;
use Keepnew\Tech\FieldEditService;
use Keepnew\Tech\TechController;
use Keepnew\Tech\TimeEntryService;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/**
 * Agenda de l'équipe (app technicien) : droits, temps libre, déplacer, confier.
 *
 * Les droits et le calcul du temps libre se testent sans base ; le reste
 * demande KN_TEST_DSN (équipe et prestations du test : voir Sandbox).
 */
final class AgendaServiceTest extends TestCase
{
    use Sandbox;

    /** Un mardi dans moins de 90 jours (au-delà, aucun créneau), samedi du même mois. */
    private string $day = '';

    private Database $db;
    private AgendaService $agenda;
    private BookingService $bookings;
    private DispatchService $dispatch;
    private NotificationService $notifications;
    private ?Session $session = null;

    private function connect(): void
    {
        $this->db = $this->sandbox();
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);
        $geo = new HaversineGeoProvider();
        $notifications = $this->notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $this->bookings = new BookingService($this->db, $cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $notifications);
        $repo = new AvailabilityRepository($this->db);
        $zones = new ZoneResolver();
        $this->dispatch = new DispatchService($this->db, $geo, new EngineConfig());
        $slots = new RescheduleAvailabilityService($this->db, $repo, $catalog, $zones, $geo, new AvailabilityService($repo, $catalog, $resolver, $calc, $zones, $geo, $this->db));
        $this->agenda = new AgendaService($this->db, $this->dispatch, $slots, $this->bookings);

        $d = new \DateTimeImmutable('tuesday +4 weeks');
        while ($d->format('m') !== $d->modify('+4 days')->format('m')) {
            $d = $d->modify('+7 days');
        }
        $this->day = $d->format('Y-m-d');
    }

    protected function tearDown(): void
    {
        foreach (['user_id', 'user_role'] as $key) {
            $this->session?->forget($key);
        }
        $this->closeSandbox();
    }

    /** Un rendez-vous confirmé, 1 h 30 : canapé à domicile, sauf autre prestation. */
    private function book(string $who, string $time, ?string $day = null, string $mode = 'onsite', ?int $service = null): int
    {
        $tech = $this->tech[$who];
        $r = $this->bookings->createByAdmin(null, ['first_name' => 'Claire', 'last_name' => 'Agenda', 'email' => 'agenda-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00'],
            $mode, null, $mode === 'workshop' ? [] : ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4000', 'city' => 'Liège'], [['service_id' => $service ?? $this->sofa, 'quantity' => 1]]);
        $id = (int) $this->db->scalar('SELECT id FROM jobs WHERE booking_id = :b ORDER BY id LIMIT 1', ['b' => $r['booking_id']]);
        $start = Clock::fromDisplay(($day ?? $this->day) . ' ' . $time)->format('c');
        $done = $mode === 'workshop'
            ? $this->dispatch->reschedule($id, $tech, 'workshop', $this->bay, null, $start, null)
            : $this->dispatch->reassign($id, $tech, $start, null);
        self::assertTrue($done['ok']);
        $this->bookings->afterScheduleChange($r['booking_id'], null);

        return $id;
    }

    /** Le jour de test, décalé de n jours. */
    private function plus(int $days): string
    {
        return (new \DateTimeImmutable($this->day))->modify('+' . $days . ' days')->format('Y-m-d');
    }

    /** @return array<string, mixed> */
    private function job(int $id): array
    {
        $job = $this->agenda->job($id);
        self::assertNotNull($job);

        return $job;
    }

    private function messages(int $bookingId, string $event): int
    {
        return (int) $this->db->scalar("SELECT COUNT(*) FROM notifications_log WHERE booking_id = :b AND event_key = :e AND status IN ('queued','sent')", ['b' => $bookingId, 'e' => $event]);
    }

    private function signIn(string $who, string $role = 'technician'): Session
    {
        $this->session = new Session(false);
        $this->session->set('user_id', $this->user[$who]);
        $this->session->set('user_role', $role);

        return $this->session;
    }

    private function agendaPages(): AgendaController
    {
        return new AgendaController(new View(dirname(__DIR__, 2) . '/views'), $this->session, new Csrf($this->session), $this->db, $this->agenda, new CashService($this->db),
            new RugTourService($this->db, new RugSettings($this->db), new HaversineGeoProvider()));
    }

    private function techPages(): TechController
    {
        return new TechController(new View(dirname(__DIR__, 2) . '/views'), $this->session, new Csrf($this->session), $this->db, new TimeEntryService($this->db), $this->notifications,
            new ImageUpload(sys_get_temp_dir() . '/keepnew-tests'), $this->bookings, new BillingProfile($this->db),
            (new \ReflectionClass(FieldEditService::class))->newInstanceWithoutConstructor(), $this->agenda);
    }

    private static function location(Response $r): string
    {
        return $r->headers()['location'] ?? '';
    }

    public function testRights(): void
    {
        $job = ['status' => 'scheduled', 'scheduled_start' => '2032-01-13 08:00:00', 'technician_id' => 2];
        $me = ['id' => 1];
        // Réglage de départ (et base sans la migration 032) : toute l'équipe.
        self::assertTrue(AgendaService::canMove(AgendaService::access($me, 'technician'), $job));
        self::assertTrue(AgendaService::canMove(AgendaService::access($me + ['sees_team' => 1, 'can_move' => 'team'], 'technician'), $job));
        $own = AgendaService::access($me + ['sees_team' => 1, 'can_move' => 'own'], 'technician');
        self::assertFalse(AgendaService::canMove($own, $job));
        self::assertTrue(AgendaService::canMove($own, ['technician_id' => 1] + $job));
        self::assertFalse(AgendaService::canMove(AgendaService::access($me + ['can_move' => 'none'], 'technician'), ['technician_id' => 1] + $job));
        // Sans voir l'équipe, on ne déplace que les siens.
        $alone = AgendaService::access($me + ['sees_team' => 0, 'can_move' => 'team'], 'technician');
        self::assertSame('own', $alone['move']);
        self::assertFalse($alone['sees_team']);
        // Gérant ou planification : toujours tout, quoi que dise la fiche.
        foreach (['admin', 'dispatcher'] as $role) {
            $boss = AgendaService::access($me + ['sees_team' => 0, 'can_move' => 'none'], $role);
            self::assertTrue($boss['manager'] && $boss['sees_team'] && AgendaService::canMove($boss, $job));
        }
        // Commencé, terminé ou pas planifié : plus rien à déplacer.
        foreach (['in_progress', 'completed', 'no_show', 'unscheduled'] as $status) {
            self::assertFalse(AgendaService::canMove(AgendaService::access($me, 'admin'), ['status' => $status] + $job));
        }
    }

    public function testFreeTime(): void
    {
        $stop = static fn (string $a, string $b, string $status = 'scheduled'): array => ['start_local' => $a, 'end_local' => $b, 'status' => $status];
        $day = [[480, 720], [780, 1020]]; // 8-12 et 13-17
        self::assertSame([[480, 720, false], [780, 1020, true]], AgendaService::gaps($day, []));
        // Moins d'une heure ne compte pas ; un client absent libère sa place.
        self::assertSame([[840, 1020, true]], AgendaService::gaps($day, [$stop('08:30', '11:15'), $stop('13:00', '14:00')]));
        self::assertSame([[480, 720, false]], AgendaService::gaps($day, [$stop('08:30', '11:15', 'no_show'), $stop('13:00', '17:00')]));
        // Aujourd'hui, le temps déjà passé ne compte plus.
        self::assertSame([[780, 1020, true]], AgendaService::gaps($day, [], 690));
        self::assertSame([], AgendaService::gaps($day, [], 1000));
    }

    public function testStatesInWords(): void
    {
        $s = static fn (string $status, string $place = 'Andenne', string $type = 'dom'): array => ['status' => $status, 'place' => $place, 'type' => $type, 'start_local' => '14:00', 'end_local' => '15:30'];
        $work = ['windows' => [[480, 1020]], 'off' => false, 'until' => null];
        $d = '2032-01-13';
        self::assertSame('En route vers Andenne', AgendaService::state([$s('completed'), $s('en_route')], $work, $d, $d));
        self::assertSame('Sur place à Andenne', AgendaService::state([$s('in_progress')], $work, $d, $d));
        self::assertSame('À l\'atelier', AgendaService::state([$s('in_progress', 'Atelier', 'atl')], $work, $d, $d));
        self::assertSame('Prochain : Andenne à 14:00', AgendaService::state([$s('completed'), $s('scheduled')], $work, $d, $d));
        // L'heure est passée sans pointage : on ne prétend pas que c'est le prochain.
        self::assertSame('Pas à jour : arrêt non pointé', AgendaService::state([$s('scheduled')], $work, $d, $d, 960));
        self::assertSame('Prochain : Huy à 14:00', AgendaService::state([['end_local' => '09:00'] + $s('scheduled'), $s('scheduled', 'Huy')], $work, $d, $d, 600));
        self::assertSame('Arrêts terminés', AgendaService::state([$s('completed')], $work, $d, $d));
        self::assertSame('Aucun arrêt', AgendaService::state([], $work, $d, $d));
        self::assertSame('Ne travaille pas', AgendaService::state([], ['windows' => [], 'off' => false, 'until' => null], $d, $d));
        self::assertSame('Absent jusqu\'au vendredi 16 janvier', AgendaService::state([], ['windows' => [], 'off' => true, 'until' => '2032-01-16'], $d, $d));
        // En congé avec des arrêts encore à son nom : rien n'est « pas à jour ».
        $off = ['windows' => [], 'off' => true, 'until' => '2032-01-16'];
        self::assertSame('Absent, 1 arrêt à confier', AgendaService::state([$s('scheduled')], $off, $d, $d, 960));
        self::assertSame('Absent, 2 arrêts à confier', AgendaService::state([$s('scheduled'), $s('scheduled')], $off, '2032-01-14', $d));
        self::assertSame('Sur place à Andenne', AgendaService::state([$s('in_progress')], $off, $d, $d));
        self::assertSame('De 14:00 à 15:30', AgendaService::state([$s('scheduled')], $work, '2032-01-14', $d));
    }

    public function testStopsAndSchedulesOfSeveralPeople(): void
    {
        $this->connect();
        ['karim' => $karim, 'lucas' => $lucas] = $this->tech;
        $this->book('karim', '09:00');
        $this->book('lucas', '10:00');
        $this->book('lucas', '13:00', $this->plus(1));
        $stops = $this->agenda->stops($this->day, $this->plus(1), [$karim, $lucas]);
        self::assertSame([[$this->plus(0), $karim, '09:00'], [$this->plus(0), $lucas, '10:00'], [$this->plus(1), $lucas, '13:00']], array_map(static fn (array $s): array => [$s['date'], $s['tech'], $s['start_local']], $stops));
        self::assertSame('Liège', $stops[0]['place']);
        self::assertCount(1, $this->agenda->stops($this->day, $this->day, [$karim]));

        // Congé d'un jour et demi : matin libre, puis absent le lendemain.
        $this->db->insert('technician_time_off', ['technician_id' => $karim, 'reason' => 'test-agenda',
            'starts_at' => Clock::fromDisplay($this->plus(0) . ' 12:00')->format('Y-m-d H:i:s'), 'ends_at' => Clock::fromDisplay($this->plus(2) . ' 00:00')->format('Y-m-d H:i:s')]);
        $sched = $this->agenda->schedules($this->day, $this->plus(4), [$karim, $lucas]);
        self::assertSame([[480, 720]], $sched[$karim][$this->plus(0)]['windows']);
        self::assertFalse($sched[$karim][$this->plus(0)]['off']);
        self::assertTrue($sched[$karim][$this->plus(1)]['off']);
        self::assertSame($this->plus(1), $sched[$karim][$this->plus(1)]['until']);
        self::assertSame([[480, 1020]], $sched[$karim][$this->plus(2)]['windows']);
        self::assertSame([], $sched[$karim][$this->plus(4)]['windows']); // samedi
        self::assertFalse($sched[$karim][$this->plus(4)]['off']);
        self::assertSame([[510, 1050]], $sched[$lucas][$this->plus(1)]['windows']);
    }

    public function testMovingUsesOnlyThatPersonsFreeSlotsAndTellsTheCustomer(): void
    {
        $this->connect();
        $karim = $this->tech['karim'];
        $id = $this->book('karim', '09:00');
        $this->book('karim', '14:00', $this->plus(2));
        $job = $this->job($id);
        self::assertContains($this->plus(2), $this->agenda->freeDays($job, substr($this->day, 0, 7)));
        self::assertNotContains($this->plus(4), $this->agenda->freeDays($job, substr($this->day, 0, 7)));

        $times = $this->agenda->freeTimes($job, $this->plus(2));
        self::assertArrayHasKey('09:00', $times);
        self::assertArrayNotHasKey('14:00', $times); // il a déjà quelqu'un
        self::assertArrayNotHasKey('09:00', $this->agenda->freeTimes($job, $this->day)); // l'heure actuelle

        $no = $this->agenda->move($job, $this->plus(2), '14:00', '', null);
        self::assertFalse($no['ok']);
        self::assertSame($this->day, $this->job($id)['stop']['date']);

        $bookingId = (int) $job['booking_id'];
        $yes = $this->agenda->move($job, $this->plus(2), '09:00', 'Demande du client', $this->user['karim']);
        self::assertTrue($yes['ok']);
        self::assertTrue($yes['told']);
        self::assertSame(1, $this->messages($bookingId, 'booking_rescheduled'));
        $after = $this->job($id);
        self::assertSame([$this->plus(2), '09:00', $karim], [$after['stop']['date'], $after['stop']['start_local'], (int) $after['technician_id']]);
        self::assertTrue($this->agenda->stops($this->plus(2), $this->plus(2), [$karim])[0]['moved']);

        $changes = array_values(array_filter(AgendaService::changes($this->db), static fn (array $c): bool => $c['job_id'] === $id));
        self::assertCount(1, $changes);
        self::assertSame(['tech.move', 'Karim', 'Demande du client', $karim], [$changes[0]['action'], $changes[0]['by'], $changes[0]['reason'], $changes[0]['by_tech']]);
        self::assertStringStartsWith('mardi ', $changes[0]['from']);
        self::assertStringStartsWith('jeudi ', $changes[0]['to']);
        // Ses propres déplacements ne lui sont pas rappelés.
        self::assertNotContains($id, array_column(AgendaService::changes($this->db, $karim, $this->user['karim']), 'job_id'));
        self::assertContains($id, array_column(AgendaService::changes($this->db, $karim, $this->user['lucas']), 'job_id'));
        self::assertNotContains($id, array_column(AgendaService::changes($this->db, $this->tech['lucas'], $this->user['lucas']), 'job_id'));
        self::assertStringContainsString('Déplacé par Karim', (string) $this->db->scalar('SELECT note FROM booking_status_history WHERE job_id = :j ORDER BY id DESC LIMIT 1', ['j' => $id]));
    }

    public function testMovingWhileOnTheRoadPutsItBackInThePlan(): void
    {
        $this->connect();
        $id = $this->book('karim', '09:00');
        $bookingId = (int) $this->job($id)['booking_id'];
        $this->db->run("UPDATE jobs SET status = 'en_route' WHERE id = :id", ['id' => $id]);
        $this->bookings->syncStatusFromJobs($bookingId);
        $r = $this->agenda->move($this->job($id), $this->plus(2), '10:00', 'Panne ou matériel', $this->user['karim']);
        self::assertTrue($r['ok'] && $r['told']);
        self::assertSame('scheduled', $this->job($id)['status']);
        self::assertSame('confirmed', $this->db->scalar('SELECT status FROM bookings WHERE id = :b', ['b' => $bookingId]));
    }

    public function testMovingAtTheWorkshopKeepsABay(): void
    {
        $this->connect();
        $id = $this->book('sofia', '09:00', $this->day, 'workshop', $this->seats);
        $times = $this->agenda->freeTimes($this->job($id), $this->plus(2));
        self::assertNotSame([], $times);
        $time = (string) array_key_first($times);
        self::assertTrue($this->agenda->move($this->job($id), $this->plus(2), $time, '', $this->user['karim'])['ok']);
        $after = $this->job($id);
        self::assertSame(['workshop', $this->plus(2), $time], [$after['mode'], $after['stop']['date'], $after['stop']['start_local']]);
        self::assertGreaterThan(0, (int) $after['bay_id']);
    }

    /**
     * Le bureau a allongé la durée : les heures proposées en tiennent compte,
     * toutes tiennent avec la route, et déplacer ne remet pas l'ancienne durée.
     */
    public function testProposedTimesFollowTheRealDurationAndAlwaysFit(): void
    {
        $this->connect();
        $lucas = $this->tech['lucas'];
        $this->book('lucas', '14:00');
        $id = $this->book('lucas', '9:00');
        $this->db->run('UPDATE jobs SET active_duration_min = 240, occupancy_duration_min = 240, scheduled_end = scheduled_start + INTERVAL 240 MINUTE WHERE id = :id', ['id' => $id]);

        $free = array_keys($this->agenda->freeTimes($this->job($id), $this->day));
        self::assertNotSame([], $free);
        self::assertNotContains('10:30', $free, '4 h dès 10:30 débordent sur 14:00');
        $day = $this->dispatch->routeDays($id, [$lucas], $this->day, $this->day)['days'][$lucas][$this->day];
        foreach ($free as $time) {
            [$h, $m] = array_map('intval', explode(':', (string) $time));
            self::assertSame('ok', \Keepnew\Admin\RouteCheck::verdict($day, $h * 60 + $m, 240)['kind'], $time . ' est proposé');
        }

        $shop = $this->book('sofia', '09:00', null, 'workshop', $this->seats);
        $this->db->run('UPDATE jobs SET active_duration_min = 200, occupancy_duration_min = 200, scheduled_end = scheduled_start + INTERVAL 200 MINUTE WHERE id = :id', ['id' => $shop]);
        $times = $this->agenda->freeTimes($this->job($shop), $this->plus(2));
        self::assertNotSame([], $times);
        self::assertTrue($this->agenda->move($this->job($shop), $this->plus(2), (string) array_key_first($times), '', null)['ok']);
        self::assertSame(200, (int) $this->db->scalar('SELECT active_duration_min FROM jobs WHERE id = :id', ['id' => $shop]));
    }

    public function testHandingOverKeepsTheTimeAndStaysSilent(): void
    {
        $this->connect();
        ['karim' => $karim, 'lucas' => $lucas, 'elena' => $elena, 'nadia' => $nadia] = $this->tech;
        $userId = $this->user['karim'];
        $id = $this->book('karim', '10:00');
        $clash = $this->book('lucas', '10:00');
        $this->db->insert('technician_time_off', ['technician_id' => $nadia, 'reason' => 'test-agenda',
            'starts_at' => Clock::fromDisplay($this->plus(0) . ' 00:00')->format('Y-m-d H:i:s'), 'ends_at' => Clock::fromDisplay($this->plus(1) . ' 00:00')->format('Y-m-d H:i:s')]);
        $job = $this->job($id);
        $by = array_column($this->agenda->candidates($job), null, 'id');
        self::assertArrayNotHasKey($karim, $by);
        self::assertSame('busy', $by[$lucas]['level']);
        self::assertStringStartsWith('Occupé de 10:00', $by[$lucas]['note']);
        self::assertSame(['busy', 'Absent'], [$by[$nadia]['level'], $by[$nadia]['note']]);
        self::assertSame('free', $by[$elena]['level']);

        self::assertFalse($this->agenda->assign($job, $lucas, $userId)['ok']);
        self::assertFalse($this->agenda->assign($job, $karim, $userId)['ok']);
        self::assertTrue($this->agenda->assign($job, $elena, $userId)['ok']);
        $after = $this->job($id);
        self::assertSame([$elena, $job['scheduled_start'], $job['scheduled_end']], [(int) $after['technician_id'], $after['scheduled_start'], $after['scheduled_end']]);
        self::assertSame(0, $this->messages((int) $job['booking_id'], 'booking_rescheduled'));
        self::assertSame($lucas, (int) $this->job($clash)['technician_id']);
        // Celle qui reçoit et celui qui n'a plus le rendez-vous sont prévenus.
        self::assertContains($id, array_column(AgendaService::changes($this->db, $elena, $this->user['elena']), 'job_id'));
        self::assertContains($id, array_column(AgendaService::changes($this->db, $karim, $this->user['lucas']), 'job_id'));
    }

    public function testASkillMissingIsAWarningNotAWall(): void
    {
        $this->connect();
        $id = $this->book('karim', '10:00', $this->day, 'onsite', $this->seats); // compétence que Elena n'a pas
        $by = array_column($this->agenda->candidates($this->job($id)), null, 'id');
        self::assertSame('check', $by[$this->tech['elena']]['level']);
        self::assertSame('free', $by[$this->tech['lucas']]['level']);
        // Confié par le bureau à quelqu'un sans la compétence : la date peut quand même bouger.
        self::assertTrue($this->agenda->assign($this->job($id), $this->tech['elena'], $this->user['karim'])['ok']);
        self::assertNotSame([], $this->agenda->freeTimes($this->job($id), $this->plus(2)));
    }

    public function testAColleaguesSheetHidesAddressPhoneAndPriceFromTechnicians(): void
    {
        $this->connect();
        $id = $this->book('lucas', '09:00');
        $view = new \Keepnew\Core\View(dirname(__DIR__, 2) . '/views');
        $sheet = fn (string $role): string => $view->render('tech/agenda-job', [
            'job' => $this->job($id), 'access' => AgendaService::access(['id' => 1], $role), 'can_move' => true, 'partial' => true, 'back' => '/tech/agenda',
        ])->body();

        $tech = $sheet('technician');
        self::assertStringContainsString('Claire Agenda', $tech);
        self::assertStringContainsString('Liège', $tech);
        foreach (['Rue Haute', '0470 00 00 00', '0470000000', '€', '/admin/job/', '/confier'] as $private) {
            self::assertStringNotContainsString($private, $tech);
        }
        $boss = $sheet('admin');
        foreach (['Rue Haute 3', '€', '/admin/job/' . $id, '/confier'] as $shown) {
            self::assertStringContainsString($shown, $boss);
        }
    }

    // --- Naviguer ----------------------------------------------------------------

    public function testWeeksInWords(): void
    {
        $today = '2026-12-30'; // un mercredi
        foreach ([
            '2026-12-28' => 'Cette semaine', '2027-01-03' => 'Cette semaine', '2027-01-04' => 'Semaine prochaine',
            '2026-12-27' => 'Semaine passée', '2027-01-20' => 'Dans 3 semaines', '2026-12-14' => 'Il y a 2 semaines',
        ] as $date => $name) {
            self::assertSame($name, AgendaService::weekName($date, $today), $date);
        }
        // Le changement d'heure ne décale pas le compte.
        self::assertSame('Semaine prochaine', AgendaService::weekName('2027-03-29', '2027-03-26'));
        self::assertSame('28 décembre – 3 janvier', AgendaService::weekRange($today));
        self::assertSame('18 – 24 janvier', AgendaService::weekRange('2027-01-20'));
        self::assertSame($today, AgendaService::weekStart('2027-01-02', $today));
        self::assertSame('2027-01-04', AgendaService::weekStart('2027-01-06', $today));
        self::assertSame([0, 1, 4, 4], [AgendaService::dots(0), AgendaService::dots(1), AgendaService::dots(4), AgendaService::dots(9)]);
        self::assertSame([1, 2, 4], [AgendaService::dots(3, 6), AgendaService::dots(7, 6), AgendaService::dots(40, 6)]);
    }

    public function testTheAgendaShowsTheWholeWeekAndTheWayToTheNextOne(): void
    {
        $this->connect();
        $this->book('karim', '10:00');
        $this->book('karim', '10:00', $this->plus(2));
        $this->signIn('karim');
        $html = $this->agendaPages()->index(new Request('GET', '/tech/agenda', ['date' => $this->day]))->body();

        foreach (range(-1, 5) as $i) {
            self::assertStringContainsString('data-goto="' . $this->plus($i) . '"', $html);
            self::assertStringContainsString('data-day="' . $this->plus($i) . '"', $html);
        }
        self::assertSame(2, substr_count($html, '<em>Domicile</em>'));
        self::assertSame(3, substr_count($html, 'Rien de prévu') - substr_count($html, 'data-empty'));
        // Le week-end vide attend qu'on le touche.
        self::assertStringContainsString('data-day="' . $this->plus(4) . '" aria-labelledby="j-' . $this->plus(4) . '" data-empty hidden', $html);
        self::assertStringContainsString('Libre de 8:00', str_replace('08:', '8:', $html));
        self::assertStringContainsString('href="/tech/agenda?date=' . $this->plus(6) . '" data-week="1"', $html);
        self::assertStringContainsString('href="/tech/agenda?date=' . $this->day . '&amp;qui=equipe" data-keep-day', $html);
        self::assertStringContainsString('user-scalable=no', $html);
    }

    public function testWithoutTeamAccessThereIsNoTeamTab(): void
    {
        $this->connect();
        $this->db->run('UPDATE technicians SET sees_team = 0 WHERE id = :id', ['id' => $this->tech['karim']]);
        $this->book('lucas', '10:00');
        $this->signIn('karim');
        foreach (['equipe', (string) $this->tech['lucas']] as $qui) {
            $html = $this->agendaPages()->index(new Request('GET', '/tech/agenda', ['date' => $this->day, 'qui' => $qui]))->body();
            self::assertStringNotContainsString('qui=equipe', $html);
            self::assertStringNotContainsString('Lucas', $html);
            self::assertStringNotContainsString('Claire Agenda', $html);
        }
        self::assertStringNotContainsString('qui=equipe', $this->techPages()->planning(new Request('GET', '/tech'))->body());
    }

    public function testAColleaguesLeaveIsOnlyCalledAbsent(): void
    {
        $this->connect();
        $this->db->insert('technician_time_off', ['technician_id' => $this->tech['lucas'], 'starts_at' => Clock::fromDisplay($this->day . ' 00:00')->format('Y-m-d H:i:s'),
            'ends_at' => Clock::fromDisplay($this->plus(1) . ' 00:00')->format('Y-m-d H:i:s'), 'reason' => 'Rendez-vous médical']);
        $week = ['date' => $this->day, 'qui' => (string) $this->tech['lucas']];
        $this->signIn('karim');
        $html = $this->agendaPages()->index(new Request('GET', '/tech/agenda', $week))->body();
        self::assertStringContainsString('<span>Absent</span>', $html);
        self::assertStringNotContainsString('médical', $html);
        self::assertStringNotContainsString('congé', $html);
        $this->signIn('lucas');
        self::assertStringContainsString('<span>En congé</span>', $this->agendaPages()->index(new Request('GET', '/tech/agenda', ['date' => $this->day]))->body());
    }

    public function testTheCalendarCountsStopsAndLeadsToTheDay(): void
    {
        $this->connect();
        $this->book('karim', '10:00');
        $this->book('karim', '13:00');
        $this->signIn('karim');
        $month = substr($this->day, 0, 7);
        $ask = fn (array $query, array $headers = []): string => $this->agendaPages()->month(new Request('GET', '/tech/agenda/mois', $query, [], [], $headers))->body();

        $sheet = $ask(['mois' => $month, 'date' => $this->day], ['x-tech-sheet' => '1']);
        self::assertStringNotContainsString('<html', $sheet);
        self::assertSame(42, substr_count($sheet, 'data-goto=') - 1); // six semaines, plus « Aujourd'hui »
        self::assertStringContainsString(', 2 arrêts">' . (int) substr($this->day, 8) . '<i><u></u><u></u></i>', $sheet);
        // Sans JavaScript : la même chose en page entière. Mois illisible : celui de la date.
        self::assertStringContainsString('<html', $ask(['mois' => '2027-99', 'date' => $this->day]));
        self::assertStringContainsString('&amp;qui=equipe', $ask(['date' => $this->day, 'qui' => 'equipe']));
    }

    public function testWorkshopRugSlotsAreInTheAgendaButAreNotStops(): void
    {
        $rows = AgendaService::presence([
            ['date' => '2027-01-14', 'kind' => 'pickup', 'from' => '16:00', 'to' => '18:00', 'who' => [['id' => 2], ['id' => 5]], 'expected' => ['Anne', 'Marc']],
            ['date' => '2027-01-15', 'kind' => 'dropoff', 'from' => '09:00', 'to' => '10:00', 'who' => [['id' => 5]], 'expected' => []],
        ], [2]);
        self::assertCount(1, $rows);
        self::assertSame(['Retraits à l\'atelier', '2 clients : Anne, Marc', '16:00'], [$rows[0]['customer'], $rows[0]['services'], $rows[0]['start_local']]);
        self::assertFalse(AgendaService::counts($rows[0]));
        self::assertNull($rows[0]['href']);
    }

    // --- Aujourd'hui, et pas un autre jour -----------------------------------------

    public function testTheDayScreenIsTodayOnly(): void
    {
        $this->connect();
        $this->signIn('karim');
        $today = Clock::format(Clock::nowUtc(), 'Y-m-d');
        // Les anciennes notifications « Demain » menaient ici avec une date.
        self::assertSame('/tech/agenda?date=' . $this->day, self::location($this->techPages()->planning(new Request('GET', '/tech', ['date' => $this->day]))));
        foreach ([[], ['date' => $today]] as $query) {
            $html = $this->techPages()->planning(new Request('GET', '/tech', $query))->body();
            self::assertStringContainsString('Bonjour Karim', $html);
            self::assertStringContainsString('Demain : aucun arrêt', $html);
        }
    }

    public function testNobodyLeavesForAnAppointmentOfAnotherDay(): void
    {
        $this->connect();
        $id = $this->book('karim', '10:00');
        $bookingId = (int) $this->job($id)['booking_id'];
        $this->signIn('karim');
        foreach (['en_route', 'in_progress', 'no_show', 'completed'] as $status) {
            $r = $this->techPages()->status(new Request('POST', '/', [], ['status' => $status, 'reason' => TechController::ABSENT_REASONS[0]], ['id' => (string) $id]));
            self::assertSame('/tech/job/' . $id, self::location($r));
            self::assertStringContainsString('prévu un autre jour', (string) $this->session->pullFlash('tech_error'));
            self::assertSame('scheduled', $this->job($id)['status']);
        }
        self::assertSame(0, $this->messages($bookingId, 'technician_en_route'));
        $html = $this->techPages()->job(new Request('GET', '/', [], [], ['id' => (string) $id]))->body();
        self::assertStringContainsString('/aujourdhui', $html);
        self::assertStringNotContainsString('/tech/job/' . $id . '/statut"', $html);
    }

    public function testDoingItTodayMovesItNowWithoutTellingTheCustomer(): void
    {
        $this->connect();
        // Dans quelques jours : ses rappels sont déjà prévus.
        $soon = new \DateTimeImmutable('+2 days');
        while ($soon->format('N') > 5) {
            $soon = $soon->modify('+1 day');
        }
        $id = $this->book('karim', '10:00', $soon->format('Y-m-d'));
        $bookingId = (int) $this->job($id)['booking_id'];
        self::assertGreaterThan(0, $this->messages($bookingId, 'appointment_reminder'));
        $this->signIn('karim');
        $r = $this->agendaPages()->today(new Request('POST', '/', [], [], ['id' => (string) $id]));
        self::assertSame('/tech/job/' . $id, self::location($r));

        $job = $this->job($id);
        $start = new \DateTimeImmutable((string) $job['scheduled_start'], new \DateTimeZone('UTC'));
        self::assertLessThan(400, abs($start->getTimestamp() - time()));
        self::assertSame(90 * 60, (new \DateTimeImmutable((string) $job['scheduled_end'], new \DateTimeZone('UTC')))->getTimestamp() - $start->getTimestamp());
        self::assertSame($this->tech['karim'], (int) $job['technician_id']);
        self::assertFalse(AgendaService::isAhead($job));
        // Ni « déplacé », ni rappel pour l'ancienne date ; l'historique le dit.
        self::assertSame(0, $this->messages($bookingId, NotificationService::RESCHEDULED));
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM notifications_log WHERE booking_id = :b AND event_key = 'appointment_reminder' AND status = 'queued'", ['b' => $bookingId]));
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = :b AND note LIKE 'Avancé à aujourd%'", ['b' => $bookingId]));
        // Une deuxième fois : plus rien à avancer.
        self::assertFalse($this->agenda->doToday($job, null));
    }

    public function testOnlyThePersonWhoMayMoveItCanDoItToday(): void
    {
        $this->connect();
        $id = $this->book('karim', '10:00');
        $ask = fn (): Response => $this->agendaPages()->today(new Request('POST', '/', [], [], ['id' => (string) $id]));
        // Le rendez-vous d'un collègue : jamais, même quand on voit l'équipe.
        $this->signIn('lucas');
        self::assertSame('/tech/agenda/rdv/' . $id, self::location($ask()));
        $this->db->run("UPDATE technicians SET can_move = 'none' WHERE id = :id", ['id' => $this->tech['karim']]);
        $this->signIn('karim');
        $ask();
        self::assertStringContainsString('demandez au bureau', (string) $this->session->pullFlash('tech_error'));
        self::assertTrue(AgendaService::isAhead($this->job($id)));
        self::assertStringNotContainsString('/aujourdhui', $this->techPages()->job(new Request('GET', '/', [], [], ['id' => (string) $id]))->body());
    }
}
