<?php

declare(strict_types=1);

namespace Keepnew\Tests\Technician;

use Keepnew\Admin\DispatchService;
use Keepnew\Admin\EntrustService;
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
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
use Keepnew\Technician\Leave;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/**
 * Congés dans le planning : qui est absent quand, rien ne peut être confié à
 * une personne en congé, et ce qui était déjà prévu passe à quelqu'un d'autre.
 */
final class LeaveTest extends TestCase
{
    use Sandbox;

    /** Un mardi dans moins de 90 jours (au-delà, aucun créneau). */
    private string $day = '';

    private Database $db;
    private Leave $leave;
    private DispatchService $dispatch;
    private BookingService $bookings;
    private EntrustService $entrust;

    private function connect(): void
    {
        $this->db = $this->sandbox();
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
        $this->entrust = new EntrustService($this->db, $this->dispatch, $slots, new SubscriptionService($this->db, $catalog, new BookingEditService($this->db, $catalog)), $this->bookings);
        $this->leave = new Leave($this->db);
        $this->day = (new \DateTimeImmutable('tuesday +4 weeks'))->format('Y-m-d');
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    private function plus(int $days): string
    {
        return (new \DateTimeImmutable($this->day))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    private function iso(string $time, ?string $day = null): string
    {
        return Clock::fromDisplay(($day ?? $this->day) . ' ' . $time)->format('c');
    }

    /** Un rendez-vous confirmé d'1 h 30, à Liège ou à l'atelier. */
    private function book(string $who, string $time, string $mode = 'onsite', ?int $service = null): int
    {
        $r = $this->bookings->createByAdmin(null, ['first_name' => 'Claire', 'last_name' => 'Congé', 'email' => 'conge-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00'],
            $mode, null, $mode === 'workshop' ? [] : ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4000', 'city' => 'Liège'], [['service_id' => $service ?? $this->sofa, 'quantity' => 1]]);
        $id = (int) $this->db->scalar('SELECT id FROM jobs WHERE booking_id = :b ORDER BY id LIMIT 1', ['b' => $r['booking_id']]);
        $done = $mode === 'workshop'
            ? $this->dispatch->reschedule($id, $this->tech[$who], 'workshop', $this->bay, null, $this->iso($time), null)
            : $this->dispatch->reassign($id, $this->tech[$who], $this->iso($time), null);
        self::assertTrue($done['ok']);
        $this->bookings->afterScheduleChange($r['booking_id'], null);

        return $id;
    }

    /** @return array<string, mixed> */
    private function job(int $id): array
    {
        return (array) $this->db->selectOne('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    }

    private function moved(int $jobId): int
    {
        return (int) $this->db->scalar("SELECT COUNT(*) FROM notifications_log WHERE booking_id = :b AND event_key = 'booking_rescheduled'", ['b' => $this->job($jobId)['booking_id']]);
    }

    /** @return list<int> */
    private static function ids(array $techs): array
    {
        return array_column($techs, 'id');
    }

    // --- Les mots ------------------------------------------------------------

    public function testWords(): void
    {
        self::assertSame('Arnaud est en congé jusqu\'au vendredi 15 janvier', Leave::sentence(['name' => 'Arnaud', 'date' => '2027-01-13', 'until' => '2027-01-15']));
        self::assertSame('Arnaud est en congé ce jour-là', Leave::sentence(['name' => 'Arnaud', 'date' => '2027-01-15', 'until' => '2027-01-15']));
        self::assertSame('12–15/01', Leave::short('2027-01-12', '2027-01-15'));
        self::assertSame('28/12–03/01', Leave::short('2026-12-28', '2027-01-03'));
        self::assertSame('14/01', Leave::short('2027-01-14', '2027-01-14'));
        self::assertSame('du 12 au 15 janvier', Leave::span('2027-01-12', '2027-01-15'));
        self::assertSame('du 28 décembre au 3 janvier', Leave::span('2026-12-28', '2027-01-03'));
        self::assertSame('le 14 janvier', Leave::span('2027-01-14', '2027-01-14'));
        self::assertSame('3 rendez-vous et une tournée tapis', Leave::countText(3, 1));
        self::assertSame('2 tournées tapis', Leave::countText(0, 2));
        self::assertSame('', Leave::countText(0, 0));
    }

    // --- Noter un congé ------------------------------------------------------

    public function testAddRefusesWrongOrAlreadyKnownDates(): void
    {
        $this->connect();
        $karim = $this->tech['karim'];
        self::assertNotNull($this->leave->add($karim, 'demain', '', ''));
        self::assertNotNull($this->leave->add($karim, '2031-02-30', '', ''));
        self::assertNotNull($this->leave->add($karim, $this->plus(2), $this->day, ''));
        self::assertNotNull($this->leave->add($karim, $this->day, $this->plus(500), ''));
        self::assertSame([], $this->leave->days($this->day, $this->plus(3), [$karim])[$karim] ?? []);

        self::assertNull($this->leave->add($karim, $this->day, $this->plus(2), ' Vacances '));
        self::assertNotNull($this->leave->add($karim, $this->plus(1), '', ''), 'déjà dedans');
        self::assertNull($this->leave->add($karim, $this->plus(3), '', ''), 'le lendemain : une suite');

        $days = $this->leave->days($this->plus(-1), $this->plus(5), [$karim])[$karim];
        self::assertSame([$this->day, $this->plus(1), $this->plus(2), $this->plus(3)], array_keys($days));
        // Deux congés qui se suivent n'en font qu'un.
        self::assertSame([$this->day, $this->plus(3)], [$days[$this->plus(1)]['since'], $days[$this->plus(1)]['until']]);
        self::assertTrue($days[$this->day]['full'] && $days[$this->day]['works']);
        self::assertSame('Vacances', $days[$this->day]['reason']);
        self::assertSame([[0, 1440]], $days[$this->day]['ranges']);
    }

    public function testAWeekendInsideALeaveIsNotAWorkingDay(): void
    {
        $this->connect();
        $this->leave->add($this->tech['karim'], $this->day, $this->plus(6), '');
        $days = $this->leave->days($this->day, $this->plus(6), [$this->tech['karim']])[$this->tech['karim']];
        self::assertTrue($days[$this->plus(3)]['works'], 'vendredi');
        self::assertFalse($days[$this->plus(4)]['works'], 'samedi');
    }

    // --- Rien ne peut lui être confié ----------------------------------------

    public function testNothingCanBeGivenToSomeoneOnLeave(): void
    {
        $this->connect();
        $id = $this->book('karim', '10:00');
        $this->leave->add($this->tech['lucas'], $this->day, $this->plus(1), 'Vacances');
        $before = $this->job($id);

        // Même forcé : il faut d'abord retirer le congé.
        foreach ([false, true] as $force) {
            $r = $this->dispatch->reassign($id, $this->tech['lucas'], $this->iso('14:00'), null, $force);
            self::assertFalse($r['ok']);
            self::assertSame($this->plus(1), $r['off']['until']);
            self::assertFalse($r['conflict']);
            self::assertFalse($r['too_tight']);
        }
        $r = $this->dispatch->reschedule($id, $this->tech['lucas'], 'onsite', null, (int) $before['address_id'], $this->iso('14:00'), null);
        self::assertFalse($r['ok']);
        self::assertSame('Lucas', $r['off']['name']);
        self::assertSame($before, $this->job($id), 'rien n\'a changé');

        // Le lendemain du congé : possible.
        self::assertTrue($this->dispatch->reassign($id, $this->tech['lucas'], $this->iso('14:00', $this->plus(2)), null)['ok']);
        // Congé retiré : possible.
        $this->db->run('DELETE FROM technician_time_off WHERE technician_id = :t', ['t' => $this->tech['lucas']]);
        self::assertTrue($this->dispatch->reassign($id, $this->tech['lucas'], $this->iso('14:00'), null)['ok']);
    }

    // --- Ce qui était déjà prévu ---------------------------------------------

    public function testAppointmentsAlreadyPlannedStayAndAreMarked(): void
    {
        $this->connect();
        $id = $this->book('karim', '10:00');
        $other = $this->book('lucas', '10:00');
        self::assertNull($this->leave->add($this->tech['karim'], $this->day, $this->day, ''));

        self::assertSame($this->tech['karim'], (int) $this->job($id)['technician_id'], 'rien ne bouge tout seul');
        $planned = $this->leave->planned($this->tech['karim'], $this->day, $this->day);
        self::assertSame([['kind' => 'job', 'id' => $id, 'date' => $this->day, 'time' => '10:00', 'who' => 'Claire Congé', 'where' => 'Liège']], $planned);
        self::assertSame([], $this->leave->planned($this->tech['karim'], $this->plus(1), $this->plus(4)));

        $filters = ['technician_id' => 0, 'mode' => '', 'zone_id' => 0, 'location_id' => 0];
        $jobs = $this->dispatch->range($this->day, $this->day, $filters);
        $days = $this->dispatch->leave($this->day, $this->day);
        $mark = static fn (string $today): array => array_column(Leave::mark($jobs, $days, $today), 'entrust', 'id');
        self::assertTrue($mark($this->plus(-1))[$id]);
        self::assertFalse($mark($this->plus(-1))[$other]);
        self::assertFalse($mark($this->plus(1))[$id], 'jour passé : plus rien à confier');
        self::assertSame(['Karim Test'], array_map(static fn (array $a): string => str_replace('T.', 'Test', $a['name']), $this->dispatch->absent($this->day)));
    }

    public function testEntrustAtTheSameTimeTellsNobody(): void
    {
        $this->connect();
        // 10:15 n'est pas un créneau proposé en ligne : il doit l'être ici.
        $id = $this->book('karim', '10:15');
        $this->leave->add($this->tech['karim'], $this->day, $this->plus(2), '');
        $o = $this->entrust->options($id);
        self::assertNotNull($o);
        self::assertSame(['10:15', 'Liège', 'Claire Congé'], [$o['time'], $o['place'], $o['customer']]);
        self::assertStringEndsWith('· 1 h 30', $o['what']);
        self::assertSame([$this->tech['karim']], self::ids($o['absent']));
        $same = array_column($o['slots'], 'techs', 'time')['10:15'];
        self::assertContains($this->tech['lucas'], self::ids($same));
        foreach ($o['slots'] as $s) {
            self::assertNotContains($this->tech['karim'], self::ids($s['techs']), 'jamais la personne absente');
            self::assertNotContains($this->tech['sofia'], self::ids($s['techs']), 'atelier seulement');
        }

        $r = $this->entrust->entrust($id, $this->tech['lucas'], '10:15', null);
        self::assertTrue($r['ok'], $r['text']);
        self::assertStringContainsString('n\'est pas prévenu', $r['text']);
        self::assertSame($this->tech['lucas'], (int) $this->job($id)['technician_id']);
        self::assertSame(0, $this->moved($id));
    }

    public function testEntrustAtAnotherTimeTellsTheClient(): void
    {
        $this->connect();
        $id = $this->book('karim', '10:00');
        foreach (['lucas', 'elena', 'nadia'] as $busy) {
            $this->book($busy, '10:00');
        }
        $this->leave->add($this->tech['karim'], $this->day, $this->day, '');
        $o = $this->entrust->options($id);
        $times = array_column($o['slots'], 'techs', 'time');
        self::assertArrayNotHasKey('10:00', $times, 'personne à 10:00');
        self::assertFalse($this->entrust->entrust($id, $this->tech['lucas'], '10:00', null)['ok']);
        self::assertSame($this->tech['karim'], (int) $this->job($id)['technician_id']);

        $time = array_key_last($times);
        $r = $this->entrust->entrust($id, $times[$time][0]['id'], (string) $time, null);
        self::assertTrue($r['ok'], $r['text']);
        self::assertSame(1, min(1, $this->moved($id)), 'le client reçoit la nouvelle heure');
    }

    public function testOnlySkilledPeopleAreOffered(): void
    {
        $this->connect();
        $id = $this->book('karim', '10:15', 'onsite', $this->seats);
        $this->leave->add($this->tech['karim'], $this->day, $this->day, '');
        foreach ($this->entrust->options($id)['slots'] as $s) {
            self::assertSame([$this->tech['lucas']], self::ids($s['techs']), 'elena et nadia n\'ont pas la compétence');
        }
    }

    public function testAStartedAppointmentCannotBeEntrusted(): void
    {
        $this->connect();
        $id = $this->book('karim', '10:00');
        $this->db->run("UPDATE jobs SET status = 'in_progress' WHERE id = :id", ['id' => $id]);
        self::assertNull($this->entrust->options($id));
        self::assertFalse($this->entrust->entrust($id, $this->tech['lucas'], '10:00', null)['ok']);
    }
}
