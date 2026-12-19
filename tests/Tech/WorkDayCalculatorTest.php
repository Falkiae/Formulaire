<?php

declare(strict_types=1);

namespace Keepnew\Tests\Tech;

use Keepnew\TimeClock\BelgianCalendar;
use Keepnew\TimeClock\WorkDayCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Pointage : calcul d'une journée (pause minimum, segments, journée ouverte).
 */
final class WorkDayCalculatorTest extends TestCase
{
    private const BASE = 1_800_000_000; // un instant quelconque

    private static function at(int $hour, int $minute = 0): int
    {
        return self::BASE + ($hour * 60 + $minute) * 60;
    }

    /** @return list<array{event_type:string, occurred_at:int}> */
    private static function events(array $list): array
    {
        return array_map(static fn (array $e): array => ['event_type' => $e[0], 'occurred_at' => self::at(...$e[1])], $list);
    }

    public function testShortBreakIsCompletedToMinimum(): void
    {
        $calc = new WorkDayCalculator(30);
        $day = $calc->compute(self::events([
            ['day_start', [8, 0]],
            ['pause_start', [12, 0]],
            ['pause_end', [12, 18]],
            ['day_end', [17, 0]],
        ]), [], self::at(20), false);

        self::assertSame('ended', $day['state']);
        self::assertSame(540, $day['amplitude_min']);
        self::assertSame(18, $day['pause_taken_min']);
        self::assertSame(30, $day['pause_retained_min']);
        self::assertSame(12, $day['pause_added_min']);
        self::assertSame(510, $day['worked_min']);
    }

    public function testNoBreakRetainsMinimumAndLongBreakIsKept(): void
    {
        $calc = new WorkDayCalculator(30);
        $none = $calc->compute(self::events([['day_start', [8, 0]], ['day_end', [16, 0]]]), [], self::at(20), false);
        self::assertSame(450, $none['worked_min']);
        self::assertSame(30, $none['pause_added_min']);

        $long = $calc->compute(self::events([
            ['day_start', [8, 0]], ['pause_start', [12, 0]], ['pause_end', [12, 45]], ['day_end', [16, 0]],
        ]), [], self::at(20), false);
        self::assertSame(45, $long['pause_retained_min']);
        self::assertSame(0, $long['pause_added_min']);
        self::assertSame(435, $long['worked_min']);
    }

    public function testThresholdSkipsMinimumOnShortDays(): void
    {
        $calc = new WorkDayCalculator(30, 6);
        $short = $calc->compute(self::events([['day_start', [8, 0]], ['day_end', [12, 0]]]), [], self::at(20), false);
        self::assertSame(240, $short['worked_min']);
        self::assertSame(0, $short['pause_added_min']);
    }

    public function testSegmentsSplitTheDay(): void
    {
        $calc = new WorkDayCalculator(30);
        $jobs = [
            ['id' => 1, 'label' => 'A', 'planned_min' => 90, 'intervals' => [[self::at(8, 30), self::at(10, 0)]], 'en_route_at' => self::at(8, 0)],
            ['id' => 2, 'label' => 'B', 'planned_min' => 60, 'intervals' => [[self::at(11, 0), self::at(12, 10)]], 'en_route_at' => self::at(10, 30)],
        ];
        $day = $calc->compute(self::events([['day_start', [8, 0]], ['day_end', [12, 30]]]), $jobs, self::at(20), false);

        self::assertSame(270, $day['amplitude_min']);
        self::assertSame(160, $day['chantier_min']);
        self::assertSame(60, $day['route_min']);
        self::assertSame(50, $day['wait_min']);
        self::assertSame(['route', 'job', 'wait', 'route', 'job', 'wait'], array_column($day['segments'], 'type'));
        self::assertSame([90, 70], array_column($day['jobs'], 'real_min'));
    }

    public function testOpenDayCountsUntilNowAndForgottenEndIsProposed(): void
    {
        $calc = new WorkDayCalculator(30);
        $open = $calc->compute(self::events([['day_start', [8, 0]], ['pause_start', [12, 0]]]), [], self::at(12, 20), true);
        self::assertSame('paused', $open['state']);
        self::assertSame(20, $open['pause_taken_min']);
        self::assertSame(20, $open['pause_retained_min'], 'pas de complément tant que la journée est ouverte');

        $jobs = [['id' => 1, 'label' => 'A', 'planned_min' => 60, 'intervals' => [[self::at(15, 0), self::at(16, 55)]], 'en_route_at' => null]];
        $missing = $calc->compute(self::events([['day_start', [8, 0]]]), $jobs, self::at(30), false);
        self::assertSame('missing_end', $missing['state']);
        self::assertSame(self::at(16, 55), $missing['proposed_end']);
        self::assertSame(0, $missing['worked_min']);
    }

    public function testHoursFormat(): void
    {
        self::assertSame('8 h 05', WorkDayCalculator::hm(485));
        self::assertSame('45 min', WorkDayCalculator::hm(45));
        self::assertSame('+1 h 20', WorkDayCalculator::hm(80, true));
        self::assertSame('−12 min', WorkDayCalculator::hm(-12, true));
    }

    public function testBelgianHolidays(): void
    {
        $h = BelgianCalendar::holidays(2027);
        self::assertCount(10, $h);
        self::assertArrayHasKey('2027-03-29', $h); // lundi de Pâques
        self::assertArrayHasKey('2027-05-06', $h); // Ascension
        self::assertArrayHasKey('2027-05-17', $h); // lundi de Pentecôte
        self::assertTrue(BelgianCalendar::isHoliday('2026-12-25'));
        self::assertFalse(BelgianCalendar::isHoliday('2026-12-24'));
    }
}
