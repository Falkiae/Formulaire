<?php

declare(strict_types=1);

namespace Keepnew\Tests\Technician;

use Keepnew\Admin\DispatchService;
use Keepnew\Admin\RescheduleAvailabilityService;
use Keepnew\Admin\RouteCheck;
use Keepnew\Availability\AvailabilityRepository;
use Keepnew\Availability\AvailabilityService;
use Keepnew\Availability\EngineConfig;
use Keepnew\Availability\ZoneResolver;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Booking\VisitPlanner;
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
use Keepnew\Technician\Leave;
use Keepnew\Technician\TimeBlocks;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/**
 * Temps bloqué dans l'agenda des techniciens : les jours d'une série, ce qui ne
 * peut plus y être placé, et les changements d'un jour ou de tous les suivants.
 */
final class TimeBlocksTest extends TestCase
{
    use Sandbox;

    /** Un mardi dans moins de 90 jours (au-delà, aucun créneau). */
    private string $day = '';

    private Database $db;
    private TimeBlocks $blocks;
    private DispatchService $dispatch;
    private BookingService $bookings;
    private RescheduleAvailabilityService $slots;
    private AgendaService $agenda;
    private HaversineGeoProvider $geo;

    private function connect(): void
    {
        $this->db = $this->sandbox();
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);
        $geo = $this->geo = new HaversineGeoProvider();
        $notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $this->bookings = new BookingService($this->db, $cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $notifications);
        $repo = new AvailabilityRepository($this->db);
        $zones = new ZoneResolver();
        $this->dispatch = new DispatchService($this->db, $geo, new EngineConfig());
        $this->slots = new RescheduleAvailabilityService($this->db, $repo, $catalog, $zones, $geo, new AvailabilityService($repo, $catalog, $resolver, $calc, $zones, $geo, $this->db));
        $this->agenda = new AgendaService($this->db, $this->dispatch, $this->slots, $this->bookings);
        $this->blocks = new TimeBlocks($this->db);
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

    /** @param array<string, mixed> $with @return array<string, mixed> */
    private function input(array $with = []): array
    {
        return $with + ['techs' => [$this->tech['karim']], 'title' => 'Réunion', 'on' => $this->day, 'from' => '10:00', 'to' => '12:00', 'rhythm' => 'once', 'days' => [], 'until' => ''];
    }

    /** @param array<string, mixed> $with */
    private function block(array $with = []): void
    {
        $r = $this->blocks->create($this->input($with), null);
        self::assertTrue($r['ok'], $r['text']);
    }

    /** @return list<string> « 2027-02-02 10:00 Réunion » */
    private function seen(int $from, int $to, ?string $who = null): array
    {
        return array_map(
            static fn (array $o): string => $o['date'] . ' ' . TimeBlocks::hm($o['from']) . ' ' . $o['title'],
            $this->blocks->occurrences($this->plus($from), $this->plus($to), $who !== null ? [$this->tech[$who]] : null),
        );
    }

    private function id(int $days = 0): int
    {
        return $this->blocks->occurrences($this->plus($days), $this->plus($days))[0]['id'];
    }

    // --- Les jours d'une série -------------------------------------------------

    /** @return list<string> */
    private static function dates(string $rhythm, string $starts, array $days, string $to, ?string $until = null): array
    {
        return TimeBlocks::dates(['from' => 0, 'to' => 60, 'rhythm' => $rhythm, 'days' => $days, 'starts' => $starts, 'until' => $until], '2027-01-01', $to);
    }

    public function testRhythms(): void
    {
        // Le 18 janvier 2027 est un lundi, le 3ᵉ du mois.
        self::assertSame(['2027-01-18'], self::dates('once', '2027-01-18', [], '2027-12-31'));
        self::assertSame(['2027-01-18', '2027-01-25', '2027-02-01'], self::dates('w1', '2027-01-18', [1], '2027-02-07'));
        self::assertSame(['2027-01-18', '2027-01-21', '2027-02-01', '2027-02-04'], self::dates('w2', '2027-01-18', [1, 4], '2027-02-10'));
        self::assertSame(['2027-01-18', '2027-02-08', '2027-03-01'], self::dates('w3', '2027-01-18', [1], '2027-03-10'));
        self::assertSame(['2027-01-18', '2027-02-15', '2027-03-15'], self::dates('m1', '2027-01-18', [], '2027-04-01'));
        // Une série commencée un mercredi ne revient pas sur le lundi d'avant.
        self::assertSame(['2027-01-20', '2027-01-25', '2027-01-27'], self::dates('w1', '2027-01-20', [1, 3], '2027-01-31'));
        self::assertSame(['2027-01-18', '2027-01-25'], self::dates('w1', '2027-01-18', [1], '2027-12-31', '2027-01-31'));
        // Le 5ᵉ vendredi : le dernier du mois, pour n'en sauter aucun.
        self::assertSame(['2027-01-29', '2027-02-26', '2027-03-26', '2027-04-30'], self::dates('m1', '2027-01-29', [], '2027-04-30'));
        // Le changement d'heure ne décale pas les semaines.
        self::assertSame(['2027-03-15', '2027-03-29', '2027-04-12'], self::dates('w2', '2027-03-15', [1], '2027-04-20'));
    }

    public function testWords(): void
    {
        self::assertSame('Arnaud et Thibault', TimeBlocks::names(['Arnaud', 'Thibault']));
        self::assertSame('Arnaud, Mathieu et Thibault', TimeBlocks::names(['Arnaud', 'Mathieu', 'Thibault']));
        self::assertSame('Arnaud', TimeBlocks::names(['Arnaud']));
        self::assertSame(
            'Arnaud a un créneau bloqué à ce moment-là : Réunion, de 8:00 à 10:00',
            Leave::sentence(['name' => 'Arnaud', 'date' => '2027-01-13', 'until' => '2027-01-13', 'block' => ['title' => 'Réunion', 'from' => '08:00', 'to' => '10:00']]),
        );
    }

    // --- Ce qui est refusé -----------------------------------------------------

    public function testWrongInputSaysWhatIsMissing(): void
    {
        $this->connect();
        foreach ([
            'pour qui' => ['techs' => []], 'ancien' => ['techs' => [$this->tech['ancien']]], 'titre' => ['title' => '  '], 'date' => ['on' => '2027-02-30'],
            'heures' => ['to' => '10:00'], 'heure' => ['from' => '25:00'], 'rythme' => ['rhythm' => 'w9'], 'fin' => ['rhythm' => 'w1', 'until' => $this->plus(-1)],
        ] as $case => $with) {
            $r = $this->blocks->create($this->input($with), null);
            self::assertFalse($r['ok'], $case);
            self::assertNotSame('', $r['text']);
        }
        self::assertSame([], $this->seen(-10, 60));
    }

    // --- Plus rien ne s'y place --------------------------------------------------

    public function testBlockedTimeIsNoLongerOffered(): void
    {
        $this->connect();
        $id = $this->book('elena', '14:00');
        $times = fn (): array => array_keys($this->slots->slotsForDate($id, $this->day, null, null, $this->tech['karim']));
        self::assertContains('10:00', $times());
        $this->block();
        self::assertNotSame([], $times());
        foreach ($times() as $at) {
            self::assertTrue($at <= '08:30' || $at >= '12:00', $at . ' tombe dans le créneau bloqué');
        }
        // Un client qui avait la page ouverte ne le prend plus.
        $holds = new HoldService($this->db);
        $utc = fn (string $t): string => Clock::fromDisplay($this->day . ' ' . $t)->format('Y-m-d H:i:s');
        self::assertFalse($holds->technicianFree($this->db, $this->tech['karim'], $utc('11:00'), $utc('12:30')));
        self::assertTrue($holds->technicianFree($this->db, $this->tech['karim'], $utc('12:00'), $utc('13:30')));
        self::assertTrue($holds->technicianFree($this->db, $this->tech['lucas'], $utc('11:00'), $utc('12:30')));
    }

    public function testNothingCanBePlacedOnIt(): void
    {
        $this->connect();
        $id = $this->book('lucas', '14:00');
        $this->block(['title' => 'Entretien du matériel']);
        $before = $this->job($id);
        foreach ([false, true] as $force) {
            $r = $this->dispatch->reassign($id, $this->tech['karim'], $this->iso('11:00'), null, $force);
            self::assertFalse($r['ok']);
            self::assertSame('Karim a un créneau bloqué à ce moment-là : Entretien du matériel, de 10:00 à 12:00', Leave::sentence($r['off']));
        }
        self::assertSame($before, $this->job($id));
        self::assertTrue($this->dispatch->reassign($id, $this->tech['karim'], $this->iso('12:00'), null)['ok'], 'juste après : possible');

        // Rendez-vous récurrents et passages d'abonnement : même règle.
        $why = (new VisitPlanner($this->db))->unavailableReason($this->tech['karim'], Clock::fromDisplay($this->day . ' 11:00'), Clock::fromDisplay($this->day . ' 11:45'));
        self::assertSame('occupé (créneau bloqué)', $why);
    }

    public function testThePlanningKnowsIt(): void
    {
        $this->connect();
        $id = $this->book('lucas', '14:00');
        $capacity = fn (): int => $this->dispatch->capacityByDate($this->day, $this->day)[$this->day];
        $full = $capacity();
        $this->block(['techs' => [$this->tech['karim'], $this->tech['elena']]]);
        self::assertSame($full - 240, $capacity(), 'deux fois deux heures en moins');

        $route = new RouteCheck($this->db, $this->geo);
        $day = $route->days($route->placeOf('onsite', (int) $this->job($id)['address_id'], null), [$this->tech['karim']], $this->day, $this->day, $id)[$this->tech['karim']][$this->day];
        $at = static fn (int $min): string => RouteCheck::verdict($day, $min, 90)['kind'];
        self::assertSame('busy', $at(9 * 60), 'finirait dedans');
        self::assertSame('busy', $at(10 * 60));
        self::assertNotSame('busy', $at(12 * 60), 'juste après, sans route à compter');
    }

    // --- Ce qui était déjà prévu -------------------------------------------------

    public function testAppointmentsAlreadyPlannedStayAndAreShown(): void
    {
        $this->connect();
        $id = $this->book('karim', '11:00');
        $before = $this->job($id);
        self::assertSame([['date' => $this->day, 'time' => '11:00', 'kind' => 'job', 'tech' => 'Karim', 'who' => 'Claire Congé', 'where' => 'Liège']], $this->blocks->planned($this->input()));
        self::assertCount(1, $this->blocks->planned($this->input(['on' => $this->plus(-7), 'rhythm' => 'w1'])), 'aussi plus loin dans la série');
        self::assertSame([], $this->blocks->planned($this->input(['from' => '08:00', 'to' => '11:00'])));
        self::assertSame([], $this->blocks->planned($this->input(['techs' => [$this->tech['lucas']]])));
        $this->block();
        self::assertSame($before, $this->job($id), 'rien ne bouge tout seul');
    }

    // --- Changer, supprimer --------------------------------------------------------

    public function testOneDayOfASeriesChangesAlone(): void
    {
        $this->connect();
        $this->block(['rhythm' => 'w1']);
        $all = [$this->day . ' 10:00 Réunion', $this->plus(7) . ' 10:00 Réunion', $this->plus(14) . ' 10:00 Réunion'];
        self::assertSame($all, $this->seen(0, 14));

        $r = $this->blocks->update($this->id(), $this->plus(7), true, $this->input(['on' => $this->plus(8), 'from' => '09:00', 'to' => '10:00']), null);
        self::assertTrue($r['ok'], $r['text']);
        self::assertSame([$all[0], $this->plus(8) . ' 09:00 Réunion', $all[2]], $this->seen(0, 14));

        self::assertSame('Supprimé pour ce mardi. Les suivants restent.', $this->blocks->delete($this->id(14), $this->plus(14), true)['text']);
        self::assertSame([$all[0], $this->plus(8) . ' 09:00 Réunion', $this->plus(21) . ' 10:00 Réunion'], $this->seen(0, 21));
        // Un jour déjà retiré ne se change plus.
        self::assertFalse($this->blocks->delete($this->id(), $this->plus(14), true)['ok']);
    }

    public function testADayAndAllTheFollowingOnesChange(): void
    {
        $this->connect();
        $this->block(['rhythm' => 'w1']);
        $this->blocks->delete($this->id(), $this->plus(21), true);
        $r = $this->blocks->update($this->id(), $this->plus(7), false, $this->input(['on' => $this->plus(7), 'title' => 'Formation', 'rhythm' => 'w1', 'techs' => [$this->tech['lucas']]]), null);
        self::assertTrue($r['ok'], $r['text']);
        self::assertSame([$this->day . ' 10:00 Réunion'], $this->seen(0, 28, 'karim'), 'ce qui est passé reste noté');
        self::assertSame([$this->plus(7) . ' 10:00 Formation', $this->plus(14) . ' 10:00 Formation', $this->plus(28) . ' 10:00 Formation'], $this->seen(0, 28, 'lucas'), 'le jour retiré le reste');

        self::assertTrue($this->blocks->delete($this->id(14), $this->plus(14), false)['ok']);
        self::assertSame([$this->day . ' 10:00 Réunion', $this->plus(7) . ' 10:00 Formation'], $this->seen(0, 60));
        // Depuis le premier jour : la série entière disparaît.
        self::assertTrue($this->blocks->delete($this->id(), $this->day, false)['ok']);
        self::assertSame([$this->plus(7) . ' 10:00 Formation'], $this->seen(0, 60));
    }

    // --- App technicien --------------------------------------------------------------

    public function testTheTeamSeesIt(): void
    {
        $this->connect();
        $this->block(['techs' => [$this->tech['karim'], $this->tech['lucas']], 'title' => 'Réunion d\'équipe']);
        $rows = $this->agenda->blocked($this->day, $this->day, [$this->tech['karim']]);
        self::assertCount(1, $rows);
        self::assertSame(['Réunion d\'équipe', 'avec Lucas', '10:00', '12:00', null], [$rows[0]['customer'], $rows[0]['services'], $rows[0]['start_local'], $rows[0]['end_local'], $rows[0]['href']]);
        self::assertFalse(AgendaService::counts($rows[0]), 'pas un arrêt');
        self::assertSame([[480, 600, false], [720, 1020, true]], AgendaService::gaps([[480, 1020]], $rows));

        // On ne peut pas lui confier un rendez-vous à ce moment-là.
        $id = $this->book('elena', '11:00');
        $job = $this->agenda->job($id);
        self::assertNotNull($job);
        $notes = array_column($this->agenda->candidates($job), 'note', 'id');
        self::assertSame('Occupé de 10:00 à 12:00, Réunion d\'équipe', $notes[$this->tech['karim']]);
        self::assertStringStartsWith('Libre', $notes[$this->tech['nadia']]);
        self::assertFalse($this->agenda->assign($job, $this->tech['karim'], null)['ok']);
    }
}
