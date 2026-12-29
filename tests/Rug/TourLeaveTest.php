<?php

declare(strict_types=1);

namespace Keepnew\Tests\Rug;

use Keepnew\Core\Database;
use Keepnew\Geo\HaversineGeoProvider;
use Keepnew\Rug\RugSettings;
use Keepnew\Rug\RugTourService;
use Keepnew\Support\Clock;
use Keepnew\Technician\Leave;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/**
 * Tournées tapis et congés : on ne peut pas choisir une personne absente, et
 * une tournée des réglages encore vide attend quelqu'un d'autre.
 */
final class TourLeaveTest extends TestCase
{
    use Sandbox;

    private Database $db;
    private RugSettings $settings;
    private RugTourService $tours;
    private Leave $leave;
    private int $karim = 0;

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        $this->settings = new RugSettings($this->db);
        $this->tours = new RugTourService($this->db, $this->settings, new HaversineGeoProvider());
        $this->leave = new Leave($this->db);
        $this->karim = $this->tech['karim'];
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    private function day(int $plus): string
    {
        return Clock::toDisplay(Clock::nowUtc())->modify(sprintf('%+d days', $plus))->format('Y-m-d');
    }

    private function techOf(int $tourId): ?int
    {
        $t = $this->db->scalar('SELECT technician_id FROM rug_tours WHERE id = :id', ['id' => $tourId]);

        return $t !== null ? (int) $t : null;
    }

    public function testAnAbsentPersonCannotBeChosen(): void
    {
        $day = $this->day(9);
        $tour = $this->tours->addExtra($day, '04:11', '05:13', null);
        self::assertNull($this->leave->add($this->karim, $this->day(8), $this->day(10), 'Vacances'));

        try {
            $this->tours->setTechnician($tour, $this->karim);
            self::fail('une personne en congé a été choisie');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Karim est en congé jusqu\'au', $e->getMessage());
        }
        self::assertNull($this->techOf($tour));

        $this->expectException(\InvalidArgumentException::class);
        $this->tours->addExtra($day, '04:12', '05:13', $this->karim);
    }

    public function testTheLeaveDoesNotTouchATourAlreadyGiven(): void
    {
        $tour = $this->tours->addExtra($this->day(9), '04:14', '05:13', $this->karim);
        self::assertNull($this->leave->add($this->karim, $this->day(9), '', ''));
        self::assertSame($this->karim, $this->techOf($tour), 'le bureau décide');
        self::assertNotNull($this->tours->onLeave($this->karim, $this->day(9), '04:14:00', '05:13:00'));
        self::assertNull($this->tours->onLeave($this->karim, $this->day(8), '04:14:00', '05:13:00'));
        self::assertNull($this->tours->onLeave(null, $this->day(9), '04:14:00', '05:13:00'));
    }

    public function testEmptyWeeklyToursWaitForSomeoneElse(): void
    {
        $day = $this->day(9);
        $weekday = (int) (new \DateTimeImmutable($day))->format('w');
        $rules = $this->settings->tourRules();
        $rules[] = ['day' => $weekday, 'from' => '04:17', 'to' => '05:13', 'technician_id' => $this->karim];
        $this->settings->save(['rug.tour_rules' => json_encode($rules)]);
        $this->tours->ensureTours();
        $id = (int) $this->db->scalar("SELECT id FROM rug_tours WHERE tour_date = :d AND window_from = '04:17:00'", ['d' => $day]);
        self::assertGreaterThan(0, $id);
        self::assertSame($this->karim, $this->techOf($id));

        $this->leave->add($this->karim, $day, $day, '');
        $this->tours->syncWithRules();
        self::assertNull($this->techOf($id), 'à choisir');

        // Congé retiré : la tournée lui revient.
        $this->db->run('DELETE FROM technician_time_off WHERE technician_id = :t', ['t' => $this->karim]);
        $this->tours->syncWithRules();
        self::assertSame($this->karim, $this->techOf($id));
    }
}
