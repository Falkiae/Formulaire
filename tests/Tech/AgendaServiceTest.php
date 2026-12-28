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
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Form\FormRepository;
use Keepnew\Geo\HaversineGeoProvider;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Support\Clock;
use Keepnew\Tech\AgendaService;
use PHPUnit\Framework\TestCase;

/**
 * Agenda de l'équipe (app technicien) : droits, temps libre, déplacer, confier.
 *
 * Les droits et le calcul du temps libre se testent sans base ; le reste
 * demande KN_TEST_DSN (démo : 1 « Karim », 2 « Lucas », 3 « Sofia », 5 « Elena »).
 */
final class AgendaServiceTest extends TestCase
{
    /** Un mardi dans moins de 90 jours (au-delà, aucun créneau), sans rendez-vous de démo cette semaine-là. */
    private string $day = '';

    private Database $db;
    private AgendaService $agenda;
    private BookingService $bookings;
    private DispatchService $dispatch;
    private bool $connected = false;

    private function connect(): void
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
        $this->connected = true;
        $this->cleanUp();
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);
        $geo = new HaversineGeoProvider();
        $notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $this->bookings = new BookingService($this->db, $cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $notifications);
        $repo = new AvailabilityRepository($this->db);
        $zones = new ZoneResolver();
        $this->dispatch = new DispatchService($this->db, $geo, new EngineConfig());
        $slots = new RescheduleAvailabilityService($this->db, $repo, $catalog, $zones, $geo, new AvailabilityService($repo, $catalog, $resolver, $calc, $zones, $geo, $this->db));
        $this->agenda = new AgendaService($this->db, $this->dispatch, $slots, $this->bookings);

        for ($d = new \DateTimeImmutable('tuesday +4 weeks'), $n = 0; $n < 7; $n++, $d = $d->modify('+7 days')) {
            $busy = (int) $this->db->scalar(
                "SELECT COUNT(*) FROM jobs WHERE technician_id IN (1,2,3,5,6) AND status IN ('scheduled','en_route','in_progress') AND scheduled_start BETWEEN :a AND :b",
                ['a' => $d->modify('-1 day')->format('Y-m-d'), 'b' => $d->modify('+5 days')->format('Y-m-d')],
            );
            if ($busy === 0 && $d->format('m') === $d->modify('+4 days')->format('m')) {
                $this->day = $d->format('Y-m-d');
                break;
            }
        }
        self::assertNotSame('', $this->day, 'Pas de semaine libre dans le planning de démo.');
    }

    protected function tearDown(): void
    {
        if ($this->connected) {
            $this->cleanUp();
        }
    }

    private function cleanUp(): void
    {
        $this->db->run("DELETE al FROM audit_log al JOIN jobs j ON al.entity_type = 'job' AND j.id = al.entity_id JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id WHERE c.email LIKE 'agenda-%@example.test'");
        $this->db->run("UPDATE jobs j JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id SET j.status = 'cancelled', b.status = 'cancelled' WHERE c.email LIKE 'agenda-%@example.test'");
        $this->db->run("DELETE FROM technician_time_off WHERE reason = 'test-agenda'");
    }

    /** Un rendez-vous confirmé ; service 6 « canapé » (domicile) ou 9 (atelier possible). */
    private function book(int $tech, string $time, ?string $day = null, string $mode = 'onsite', int $service = 6): int
    {
        $r = $this->bookings->createByAdmin(null, ['first_name' => 'Claire', 'last_name' => 'Agenda', 'email' => 'agenda-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00'],
            $mode, $mode === 'workshop' ? 1 : null, $mode === 'workshop' ? [] : ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4000', 'city' => 'Liège'], [['service_id' => $service, 'quantity' => 1]]);
        $id = (int) $this->db->scalar('SELECT id FROM jobs WHERE booking_id = :b ORDER BY id LIMIT 1', ['b' => $r['booking_id']]);
        $start = Clock::fromDisplay(($day ?? $this->day) . ' ' . $time)->format('c');
        $done = $mode === 'workshop'
            ? $this->dispatch->reschedule($id, $tech, 'workshop', 1, null, $start, null)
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
        self::assertSame('De 14:00 à 15:30', AgendaService::state([$s('scheduled')], $work, '2032-01-14', $d));
    }

    public function testStopsAndSchedulesOfSeveralPeople(): void
    {
        $this->connect();
        $this->book(1, '09:00');
        $this->book(2, '10:00');
        $this->book(2, '13:00', $this->plus(1));
        $stops = $this->agenda->stops($this->day, $this->plus(1), [1, 2]);
        self::assertSame([[$this->plus(0), 1, '09:00'], [$this->plus(0), 2, '10:00'], [$this->plus(1), 2, '13:00']], array_map(static fn (array $s): array => [$s['date'], $s['tech'], $s['start_local']], $stops));
        self::assertSame('Liège', $stops[0]['place']);
        self::assertCount(1, $this->agenda->stops($this->day, $this->day, [1]));

        // Congé d'un jour et demi : matin libre, puis absent le lendemain.
        $this->db->insert('technician_time_off', ['technician_id' => 1, 'reason' => 'test-agenda',
            'starts_at' => Clock::fromDisplay($this->plus(0) . ' 12:00')->format('Y-m-d H:i:s'), 'ends_at' => Clock::fromDisplay($this->plus(2) . ' 00:00')->format('Y-m-d H:i:s')]);
        $sched = $this->agenda->schedules($this->day, $this->plus(4), [1, 2]);
        self::assertSame([[480, 720]], $sched[1][$this->plus(0)]['windows']);
        self::assertFalse($sched[1][$this->plus(0)]['off']);
        self::assertTrue($sched[1][$this->plus(1)]['off']);
        self::assertSame($this->plus(1), $sched[1][$this->plus(1)]['until']);
        self::assertSame([[480, 1020]], $sched[1][$this->plus(2)]['windows']);
        self::assertSame([], $sched[1][$this->plus(4)]['windows']); // samedi
        self::assertFalse($sched[1][$this->plus(4)]['off']);
        self::assertSame([[510, 1050]], $sched[2][$this->plus(1)]['windows']);
    }

    public function testMovingUsesOnlyThatPersonsFreeSlotsAndTellsTheCustomer(): void
    {
        $this->connect();
        $id = $this->book(1, '09:00');
        $this->book(1, '14:00', $this->plus(2));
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
        $yes = $this->agenda->move($job, $this->plus(2), '09:00', 'Demande du client', 4);
        self::assertTrue($yes['ok']);
        self::assertTrue($yes['told']);
        self::assertSame(1, $this->messages($bookingId, 'booking_rescheduled'));
        $after = $this->job($id);
        self::assertSame([$this->plus(2), '09:00', 1], [$after['stop']['date'], $after['stop']['start_local'], (int) $after['technician_id']]);
        self::assertTrue($this->agenda->stops($this->plus(2), $this->plus(2), [1])[0]['moved']);

        $changes = array_values(array_filter(AgendaService::changes($this->db), static fn (array $c): bool => $c['job_id'] === $id));
        self::assertCount(1, $changes);
        self::assertSame(['tech.move', 'Karim', 'Demande du client', 1], [$changes[0]['action'], $changes[0]['by'], $changes[0]['reason'], $changes[0]['by_tech']]);
        self::assertStringStartsWith('mardi ', $changes[0]['from']);
        self::assertStringStartsWith('jeudi ', $changes[0]['to']);
        // Ses propres déplacements ne lui sont pas rappelés.
        self::assertNotContains($id, array_column(AgendaService::changes($this->db, 1, 4), 'job_id'));
        self::assertContains($id, array_column(AgendaService::changes($this->db, 1, 5), 'job_id'));
        self::assertNotContains($id, array_column(AgendaService::changes($this->db, 2, 5), 'job_id'));
        self::assertStringContainsString('Déplacé par Karim', (string) $this->db->scalar('SELECT note FROM booking_status_history WHERE job_id = :j ORDER BY id DESC LIMIT 1', ['j' => $id]));
    }

    public function testMovingWhileOnTheRoadPutsItBackInThePlan(): void
    {
        $this->connect();
        $id = $this->book(1, '09:00');
        $bookingId = (int) $this->job($id)['booking_id'];
        $this->db->run("UPDATE jobs SET status = 'en_route' WHERE id = :id", ['id' => $id]);
        $this->bookings->syncStatusFromJobs($bookingId);
        $r = $this->agenda->move($this->job($id), $this->plus(2), '10:00', 'Panne ou matériel', 4);
        self::assertTrue($r['ok'] && $r['told']);
        self::assertSame('scheduled', $this->job($id)['status']);
        self::assertSame('confirmed', $this->db->scalar('SELECT status FROM bookings WHERE id = :b', ['b' => $bookingId]));
    }

    public function testMovingAtTheWorkshopKeepsABay(): void
    {
        $this->connect();
        $id = $this->book(3, '09:00', $this->day, 'workshop', 9);
        $times = $this->agenda->freeTimes($this->job($id), $this->plus(2));
        self::assertNotSame([], $times);
        $time = (string) array_key_first($times);
        self::assertTrue($this->agenda->move($this->job($id), $this->plus(2), $time, '', 4)['ok']);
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
        $this->book(2, '14:00');
        $id = $this->book(2, '9:00');
        $this->db->run('UPDATE jobs SET active_duration_min = 240, occupancy_duration_min = 240, scheduled_end = scheduled_start + INTERVAL 240 MINUTE WHERE id = :id', ['id' => $id]);

        $free = array_keys($this->agenda->freeTimes($this->job($id), $this->day));
        self::assertNotSame([], $free);
        self::assertNotContains('10:30', $free, '4 h dès 10:30 débordent sur 14:00');
        $day = $this->dispatch->routeDays($id, [2], $this->day, $this->day)['days'][2][$this->day];
        foreach ($free as $time) {
            [$h, $m] = array_map('intval', explode(':', (string) $time));
            self::assertSame('ok', \Keepnew\Admin\RouteCheck::verdict($day, $h * 60 + $m, 240)['kind'], $time . ' est proposé');
        }

        $shop = $this->book(3, '09:00', null, 'workshop', 9);
        $this->db->run('UPDATE jobs SET active_duration_min = 200, occupancy_duration_min = 200, scheduled_end = scheduled_start + INTERVAL 200 MINUTE WHERE id = :id', ['id' => $shop]);
        $times = $this->agenda->freeTimes($this->job($shop), $this->plus(2));
        self::assertNotSame([], $times);
        self::assertTrue($this->agenda->move($this->job($shop), $this->plus(2), (string) array_key_first($times), '', null)['ok']);
        self::assertSame(200, (int) $this->db->scalar('SELECT active_duration_min FROM jobs WHERE id = :id', ['id' => $shop]));
    }

    public function testHandingOverKeepsTheTimeAndStaysSilent(): void
    {
        $this->connect();
        $id = $this->book(1, '10:00');
        $clash = $this->book(2, '10:00');
        $this->db->insert('technician_time_off', ['technician_id' => 6, 'reason' => 'test-agenda',
            'starts_at' => Clock::fromDisplay($this->plus(0) . ' 00:00')->format('Y-m-d H:i:s'), 'ends_at' => Clock::fromDisplay($this->plus(1) . ' 00:00')->format('Y-m-d H:i:s')]);
        $job = $this->job($id);
        $by = array_column($this->agenda->candidates($job), null, 'id');
        self::assertArrayNotHasKey(1, $by);
        self::assertSame('busy', $by[2]['level']);
        self::assertStringStartsWith('Occupé de 10:00', $by[2]['note']);
        self::assertSame(['busy', 'Absent'], [$by[6]['level'], $by[6]['note']]);
        self::assertSame('free', $by[5]['level']);

        self::assertFalse($this->agenda->assign($job, 2, 4)['ok']);
        self::assertFalse($this->agenda->assign($job, 1, 4)['ok']);
        self::assertTrue($this->agenda->assign($job, 5, 4)['ok']);
        $after = $this->job($id);
        self::assertSame([5, $job['scheduled_start'], $job['scheduled_end']], [(int) $after['technician_id'], $after['scheduled_start'], $after['scheduled_end']]);
        self::assertSame(0, $this->messages((int) $job['booking_id'], 'booking_rescheduled'));
        self::assertSame(2, (int) $this->job($clash)['technician_id']);
        // Celle qui reçoit et celui qui n'a plus le rendez-vous sont prévenus.
        self::assertContains($id, array_column(AgendaService::changes($this->db, 5, 8), 'job_id'));
        self::assertContains($id, array_column(AgendaService::changes($this->db, 1, 1), 'job_id'));
    }

    public function testASkillMissingIsAWarningNotAWall(): void
    {
        $this->connect();
        $id = $this->book(1, '10:00', $this->day, 'onsite', 8); // compétence 1, que Elena n'a pas
        $by = array_column($this->agenda->candidates($this->job($id)), null, 'id');
        self::assertSame('check', $by[5]['level']);
        self::assertSame('free', $by[2]['level']);
        // Confié par le bureau à quelqu'un sans la compétence : la date peut quand même bouger.
        self::assertTrue($this->agenda->assign($this->job($id), 5, 4)['ok']);
        self::assertNotSame([], $this->agenda->freeTimes($this->job($id), $this->plus(2)));
    }

    public function testAColleaguesSheetHidesAddressPhoneAndPriceFromTechnicians(): void
    {
        $this->connect();
        $id = $this->book(2, '09:00');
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
}
