<?php

declare(strict_types=1);

namespace Keepnew\Tests\Availability;

use Keepnew\Availability\AvailabilityEngine;
use Keepnew\Availability\BayContext;
use Keepnew\Availability\BusyBlock;
use Keepnew\Availability\EngineConfig;
use Keepnew\Availability\Interval;
use Keepnew\Availability\JobDraft;
use Keepnew\Availability\ScheduleBuilder;
use Keepnew\Availability\TechnicianContext;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\GeoProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests du moteur de disponibilité sur les cas limites imposés : chevauchement,
 * trajet trop long, congé (retrait de fenêtre), réservation concurrente (hold),
 * changement d'heure d'été, plus la contrainte poste+technicien en atelier.
 */
final class AvailabilityEngineTest extends TestCase
{
    private const DATE = '2026-08-03'; // lundi, été (UTC+2)

    private \DateTimeZone $utc;
    private \DateTimeImmutable $now;
    private GeoPoint $home;
    private GeoPoint $jobA;
    private GeoPoint $far;
    private EngineConfig $cfg;

    protected function setUp(): void
    {
        $this->utc = new \DateTimeZone('UTC');
        $this->now = new \DateTimeImmutable('2026-07-01 00:00:00', $this->utc);
        $this->home = new GeoPoint(50.6326, 5.5797, '4000');
        $this->jobA = new GeoPoint(50.6400, 5.5700, '4000');
        $this->far = new GeoPoint(50.5900, 5.8600, '4800');
        $this->cfg = new EngineConfig(30, 24, 90, 15, 360, 120, 100);
    }

    private function stubGeo(array $map): GeoProviderInterface
    {
        return new class ($map) implements GeoProviderInterface {
            public function __construct(private array $map)
            {
            }

            public function name(): string
            {
                return 'stub';
            }

            public function travelSeconds(GeoPoint $a, GeoPoint $b): ?int
            {
                $k = "{$a->lat},{$a->lng}>{$b->lat},{$b->lng}";

                return isset($this->map[$k]) ? $this->map[$k] * 60 : 0;
            }
        };
    }

    private function win(string $s, string $end): Interval
    {
        return ScheduleBuilder::windowForDate(self::DATE, $s, $end);
    }

    private function range(): array
    {
        return [
            new \DateTimeImmutable(self::DATE . ' 00:00', $this->utc),
            new \DateTimeImmutable(self::DATE . ' 23:59', $this->utc),
        ];
    }

    public function testDstWindowConversion(): void
    {
        self::assertSame('08:00', ScheduleBuilder::windowForDate('2026-01-12', '09:00', '10:00')->start->format('H:i')); // UTC+1
        self::assertSame('07:00', ScheduleBuilder::windowForDate('2026-08-03', '09:00', '10:00')->start->format('H:i')); // UTC+2
        self::assertSame('07:00', ScheduleBuilder::windowForDate('2026-03-29', '09:00', '17:00')->start->format('H:i')); // jour de bascule
    }

    public function testTimeOffRemovesAvailability(): void
    {
        $window = $this->win('08:00', '17:00');
        self::assertCount(2, ScheduleBuilder::subtract($window, $this->win('12:00', '13:00')));
        self::assertSame([], ScheduleBuilder::subtract($window, $this->win('07:00', '18:00')));
    }

    public function testOverlapRejected(): void
    {
        $engine = new AvailabilityEngine($this->cfg, $this->stubGeo([]));
        $busy = $this->win('09:00', '11:00');
        $tech = new TechnicianContext(1, [1], $this->home, [self::DATE => [$this->win('08:00', '17:00')]], [self::DATE => [new BusyBlock($busy, $this->jobA)]]);
        $job = new JobDraft('onsite', 60, 0, [1], $this->jobA);

        [$from, $to] = $this->range();
        $slots = $engine->onsiteSlots($job, [$tech], $from, $to, $this->now);

        self::assertNotEmpty($slots);
        foreach ($slots as $s) {
            self::assertFalse((new Interval($s->start, $s->end))->overlaps($busy));
        }
    }

    public function testTravelTooLongRejectsNearSlots(): void
    {
        $geo = $this->stubGeo(["{$this->far->lat},{$this->far->lng}>{$this->jobA->lat},{$this->jobA->lng}" => 40]);
        $engine = new AvailabilityEngine($this->cfg, $geo);
        $busyFar = $this->win('08:00', '10:00');
        $tech = new TechnicianContext(2, [1], $this->home, [self::DATE => [$this->win('08:00', '13:00')]], [self::DATE => [new BusyBlock($busyFar, $this->far)]]);
        $job = new JobDraft('onsite', 60, 0, [1], $this->jobA);

        [$from, $to] = $this->range();
        $slots = $engine->onsiteSlots($job, [$tech], $from, $to, $this->now);

        $earliest = $slots[0]->start ?? null;
        self::assertNotNull($earliest);
        // Fin du job à 10:00 local (08:00 UTC) + 40 min trajet → pas avant 08:40 UTC.
        $limit = $this->win('10:00', '11:00')->start->modify('+40 minutes');
        self::assertGreaterThanOrEqual($limit, $earliest);
    }

    public function testConcurrentHoldRespected(): void
    {
        $engine = new AvailabilityEngine($this->cfg, $this->stubGeo([]));
        $hold = $this->win('14:00', '15:00');
        $tech = new TechnicianContext(3, [1], $this->home, [self::DATE => [$this->win('08:00', '17:00')]], [self::DATE => [new BusyBlock($hold, $this->jobA)]]);
        $job = new JobDraft('onsite', 60, 0, [1], $this->jobA);

        [$from, $to] = $this->range();
        foreach ($engine->onsiteSlots($job, [$tech], $from, $to, $this->now) as $s) {
            self::assertFalse((new Interval($s->start, $s->end))->overlaps($hold));
        }
    }

    public function testWorkshopNeedsBayAndTechnician(): void
    {
        $engine = new AvailabilityEngine($this->cfg, $this->stubGeo([]));
        $job = new JobDraft('workshop', 75, 195, [3], null);
        $window = $this->win('08:00', '18:00');
        $tech = new TechnicianContext(4, [3], $this->home, [self::DATE => [$window]], [self::DATE => []]);

        [$from, $to] = $this->range();

        // Poste libre → au moins un créneau, avec reprise = dépôt + 195 min.
        $slots = $engine->workshopSlots($job, [$tech], [new BayContext(1, [self::DATE => []])], $from, $to, $this->now);
        self::assertNotEmpty($slots);
        self::assertSame(1, $slots[0]->bayId);
        self::assertSame(195, (int) (($slots[0]->pickupAt->getTimestamp() - $slots[0]->start->getTimestamp()) / 60));

        // Poste occupé toute la journée → aucun créneau.
        $slotsNoBay = $engine->workshopSlots($job, [$tech], [new BayContext(1, [self::DATE => [$window]])], $from, $to, $this->now);
        self::assertSame([], $slotsNoBay);
    }

    public function testWorkshopSlotLeavesTimeToComeBackFromAClient(): void
    {
        // Journée « Route ou atelier » : un client loin jusqu'à 10:00, puis
        // 40 min de route jusqu'à l'atelier.
        $workshop = $this->home;
        $engine = new AvailabilityEngine($this->cfg, $this->stubGeo([
            "{$this->far->lat},{$this->far->lng}>{$workshop->lat},{$workshop->lng}" => 40,
        ]));
        $job = new JobDraft('workshop', 60, 60, [3], null);
        $client = new BusyBlock($this->win('08:00', '10:00'), $this->far);
        $tech = new TechnicianContext(4, [3], $this->home, [self::DATE => [$this->win('08:00', '18:00')]], [self::DATE => [$client]]);
        $bays = [new BayContext(1, [self::DATE => []])];
        [$from, $to] = $this->range();

        $slots = $engine->workshopSlots($job, [$tech], $bays, $from, $to, $this->now, $workshop);
        self::assertNotEmpty($slots);
        self::assertEquals($this->win('11:00', '12:00')->start, $slots[0]->start, '10:00 + 40 min de route, puis la grille de 30 min');

        // Sans position d'atelier connue : comme avant, dès la fin du client.
        $slots = $engine->workshopSlots($job, [$tech], $bays, $from, $to, $this->now);
        self::assertEquals($this->win('10:00', '11:00')->start, $slots[0]->start);
    }

    /**
     * Techniciens disponibles 08:00–17:00 tous les jours ouvrés d'août 2026.
     *
     * @return list<TechnicianContext>
     */
    private function augustTeam(int $count): array
    {
        $windows = [];
        for ($d = 1; $d <= 31; $d++) {
            $date = sprintf('2026-08-%02d', $d);
            if ((int) (new \DateTimeImmutable($date))->format('N') <= 5) {
                $windows[$date] = [ScheduleBuilder::windowForDate($date, '08:00', '17:00')];
            }
        }
        $team = [];
        for ($i = 1; $i <= $count; $i++) {
            $team[] = new TechnicianContext($i, [1], $this->home, $windows, []);
        }

        return $team;
    }

    /** @return list<string> */
    private function days(array $slots): array
    {
        $days = [];
        foreach ($slots as $s) {
            $days[$s->start->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('Y-m-d')] = true;
        }

        return array_keys($days);
    }

    /**
     * Régression : avec un créneau PAR technicien, la limite anti-énumération
     * était atteinte dès le premier jour ouvert et le calendrier mensuel
     * n'affichait qu'un ou deux jours.
     */
    public function testMonthlyCalendarShowsEveryWorkingDay(): void
    {
        $team = $this->augustTeam(5);
        $job = new JobDraft('onsite', 90, 0, [1], $this->jobA);
        $from = new \DateTimeImmutable('2026-07-31 22:00', $this->utc); // 1er août 00:00 Bruxelles
        $to = new \DateTimeImmutable('2026-08-31 22:00', $this->utc);   // 1er septembre 00:00

        $old = new AvailabilityEngine(new EngineConfig(30, 24, 90, 15, 360, 120, 60), $this->stubGeo([]));
        self::assertLessThanOrEqual(2, count($this->days($old->onsiteSlots($job, $team, $from, $to, $this->now))));

        $engine = new AvailabilityEngine(new EngineConfig(30, 24, 90, 15, 360, 120, 1500, true), $this->stubGeo([]));
        $slots = $engine->onsiteSlots($job, $team, $from, $to, $this->now);
        self::assertCount(21, $this->days($slots), '21 jours ouvrés en août 2026');

        $starts = array_map(static fn ($s): int => $s->start->getTimestamp(), $slots);
        self::assertSame(count($starts), count(array_unique($starts)), 'une seule proposition par heure');
    }

    public function testHourGoesToLeastLoadedTechnician(): void
    {
        $busy = $this->win('08:00', '09:00');
        $loaded = new TechnicianContext(1, [1], $this->home, [self::DATE => [$this->win('08:00', '17:00')]], [self::DATE => [new BusyBlock($busy, $this->jobA)]]);
        $free = new TechnicianContext(2, [1], $this->home, [self::DATE => [$this->win('08:00', '17:00')]], [self::DATE => []]);
        $engine = new AvailabilityEngine(new EngineConfig(30, 24, 90, 15, 360, 120, 1500, true), $this->stubGeo([]));
        [$from, $to] = $this->range();

        $slots = $engine->onsiteSlots(new JobDraft('onsite', 60, 0, [1], $this->jobA), [$loaded, $free], $from, $to, $this->now);

        self::assertNotEmpty($slots);
        foreach ($slots as $s) {
            self::assertSame(2, $s->technicianId);
        }
    }

    /**
     * Régression : le jour où tombe la fin de fenêtre (le 1er du mois
     * suivant) était proposé en entier et gonflait le « 1er » affiché.
     */
    public function testNoSlotAfterWindowEnd(): void
    {
        $team = $this->augustTeam(1);
        $engine = new AvailabilityEngine(new EngineConfig(30, 24, 90, 15, 360, 120, 1500, true), $this->stubGeo([]));
        $from = new \DateTimeImmutable('2026-08-02 22:00', $this->utc); // lundi 3 août 00:00 Bruxelles
        $to = new \DateTimeImmutable('2026-08-03 22:00', $this->utc);   // mardi 4 août 00:00

        $slots = $engine->onsiteSlots(new JobDraft('onsite', 60, 0, [1], $this->jobA), $team, $from, $to, $this->now);

        self::assertSame(['2026-08-03'], $this->days($slots));
    }
    /** Le technicien déjà sur place à Verviers passe devant le collègue libre parti de Huy. */
    public function testHourGoesToNearestTechnicianBeforeLeastLoaded(): void
    {
        $huy = new GeoPoint(50.519, 5.239, '4500');
        $geo = $this->stubGeo([
            '50.6326,5.5797>50.59,5.86' => 25, '50.59,5.86>50.6326,5.5797' => 25,
            '50.519,5.239>50.59,5.86' => 45, '50.59,5.86>50.519,5.239' => 45,
        ]);
        $day = [self::DATE => [$this->win('08:00', '17:00')]];
        $near = new TechnicianContext(1, [1], $this->home, $day, [self::DATE => [new BusyBlock($this->win('08:00', '09:00'), $this->far)]]);
        $idle = new TechnicianContext(2, [1], $huy, $day, [self::DATE => []]);
        $engine = new AvailabilityEngine(new EngineConfig(30, 24, 90, 15, 360, 120, 1500, true), $geo);
        [$from, $to] = $this->range();

        $slots = $engine->onsiteSlots(new JobDraft('onsite', 60, 0, [1], $this->far), [$idle, $near], $from, $to, $this->now);

        self::assertNotEmpty($slots);
        $nineUtc = $this->win('09:00', '10:00')->start;
        foreach ($slots as $s) {
            // Avant 9 h, seul le collègue est libre ; ensuite, le plus proche.
            self::assertSame($s->start < $nineUtc ? 2 : 1, $s->technicianId, $s->start->format('H:i'));
        }
        $starts = array_map(static fn ($s): int => $s->start->getTimestamp(), $slots);
        self::assertSame(count($starts), count(array_unique($starts)), 'une seule proposition par heure');
    }

    /** À 10 minutes de route près, le moins chargé du jour garde la main. */
    public function testSmallDetourDifferenceFallsBackToLoad(): void
    {
        $other = new GeoPoint(50.62, 5.59, '4020');
        $geo = $this->stubGeo([
            '50.6326,5.5797>50.64,5.57' => 5, '50.64,5.57>50.6326,5.5797' => 5,
            '50.62,5.59>50.64,5.57' => 9, '50.64,5.57>50.62,5.59' => 9,
        ]);
        $day = [self::DATE => [$this->win('08:00', '17:00')]];
        // Le n° 1 a un rendez-vous tôt, loin (le stub met 0 min) : il est plus chargé.
        $loaded = new TechnicianContext(1, [1], $this->home, $day, [self::DATE => [new BusyBlock($this->win('16:00', '17:00'), null)]]);
        $free = new TechnicianContext(2, [1], $other, $day, [self::DATE => []]);
        $engine = new AvailabilityEngine(new EngineConfig(30, 24, 90, 15, 360, 120, 1500, true), $geo);
        [$from, $to] = $this->range();

        $slots = $engine->onsiteSlots(new JobDraft('onsite', 60, 0, [1], $this->jobA), [$loaded, $free], $from, $to, $this->now);

        self::assertNotEmpty($slots);
        foreach ($slots as $s) {
            self::assertSame(2, $s->technicianId, 'détour 18 min contre 10 : écart ≤ 10, le moins chargé gagne');
        }
    }

    /** Un technicien sans point de départ connu passe après ceux dont on connaît le trajet. */
    public function testTechnicianWithoutStartingPointComesLast(): void
    {
        $geo = $this->stubGeo(['50.6326,5.5797>50.59,5.86' => 40, '50.59,5.86>50.6326,5.5797' => 40]);
        $day = [self::DATE => [$this->win('08:00', '17:00')]];
        $known = new TechnicianContext(1, [1], $this->home, $day, [self::DATE => [new BusyBlock($this->win('08:00', '09:00'), $this->jobA)]]);
        $unknown = new TechnicianContext(2, [1], new GeoPoint(null, null, null), $day, [self::DATE => []]);
        $engine = new AvailabilityEngine(new EngineConfig(30, 24, 90, 15, 360, 120, 1500, true), $geo);
        [$from, $to] = $this->range();

        $slots = $engine->onsiteSlots(new JobDraft('onsite', 60, 0, [1], $this->far), [$unknown, $known], $from, $to, $this->now);

        $byTech = array_count_values(array_map(static fn ($s): int => $s->technicianId, $slots));
        self::assertGreaterThan(0, $byTech[1] ?? 0);
        foreach ($slots as $s) {
            if ($s->technicianId === 2) {
                // Seulement quand l'autre est pris (8 h – 9 h et le trajet qui suit).
                self::assertLessThan($this->win('10:00', '11:00')->start, $s->start);
            }
        }
    }
}
