<?php

declare(strict_types=1);

namespace Keepnew\Tests\TimeClock;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Technician\Leave;
use Keepnew\Tests\Support\Sandbox;
use Keepnew\TimeClock\BelgianCalendar;
use Keepnew\TimeClock\TimeClockStats;
use Keepnew\TimeClock\WorkDayService;
use PHPUnit\Framework\TestCase;

/**
 * Un congé ne crée jamais d'anomalie dans les pointages : pas de journée à
 * vérifier, pas d'heures manquantes, pas d'alerte, « Congé » dans l'export.
 */
final class LeaveClockTest extends TestCase
{
    use Sandbox;

    /** Lundi de la dernière semaine complète sans jour férié. */
    private string $monday = '';

    private Database $db;
    private WorkDayService $days;
    private TimeClockStats $stats;

    /** @var array<string, mixed> */
    private array $karim = [];

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        $this->days = new WorkDayService($this->db);
        $this->stats = new TimeClockStats($this->db, $this->days);
        $m = new \DateTimeImmutable('monday last week');
        while (array_filter(range(0, 4), static fn (int $i): bool => BelgianCalendar::isHoliday($m->modify("+{$i} days")->format('Y-m-d'))) !== []) {
            $m = $m->modify('-7 days');
        }
        $this->monday = $m->format('Y-m-d');
        $this->karim = (array) $this->db->selectOne('SELECT * FROM technicians WHERE id = :id', ['id' => $this->tech['karim']]);
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    private function on(int $day): string
    {
        return (new \DateTimeImmutable($this->monday))->modify(sprintf('%+d days', $day))->format('Y-m-d');
    }

    /** Journée pointée ; sans heure de fin, la personne a oublié de dépointer. */
    private function clock(string $date, string $from, ?string $to): void
    {
        foreach (['day_start' => $from, 'day_end' => $to] as $type => $time) {
            if ($time !== null) {
                $this->db->insert('work_day_events', ['technician_id' => $this->tech['karim'], 'work_date' => $date, 'event_type' => $type,
                    'occurred_at' => Clock::fromDisplay($date . ' ' . $time)->format('Y-m-d H:i:s')]);
            }
        }
    }

    private function off(int $from, int $to): void
    {
        self::assertNull((new Leave($this->db))->add($this->tech['karim'], $this->on($from), $this->on($to), 'Vacances'));
    }

    /** @return list<array<string, mixed>> */
    private function toReview(): array
    {
        return array_values(array_filter($this->days->toReview(), fn (array $r): bool => $r['technician_id'] === $this->tech['karim']));
    }

    /** 37 h par semaine, soit 7 h 24 par jour. */
    private const DAILY = 444;

    public function testLeaveDaysAreNeverAnAnomaly(): void
    {
        // Lundi pointé, congé du mardi au dimanche.
        $this->clock($this->on(0), '08:00', '15:54');
        $this->off(1, 6);
        $days = $this->days->days($this->tech['karim'], $this->on(0), $this->on(6));

        foreach (range(1, 6) as $i) {
            self::assertSame('off', $days[$this->on($i)]['status'], 'jour ' . $i);
            self::assertSame(0, $days[$this->on($i)]['worked_min']);
        }
        self::assertSame([], $this->toReview(), 'rien à vérifier');

        // Seul le lundi est dû : aucune heure manquante.
        self::assertSame(self::DAILY, $this->days->dueMinutes($this->karim, $this->on(0), $this->on(6)));
        $c = $this->days->contract($this->karim, $this->on(0), $this->on(6));
        self::assertSame(self::DAILY, $c['due']);
        self::assertSame(0, $c['review']);
        self::assertSame($c['worked'] - self::DAILY, $c['diff']);
    }

    public function testAWholeWeekOffOwesNothing(): void
    {
        $this->clock($this->on(-7), '08:00', '15:54'); // il pointait déjà avant
        $this->off(0, 4);
        $c = $this->days->contract($this->karim, $this->on(0), $this->on(4));
        self::assertSame([0, 0, 0, 0.0, 0], [$c['worked'], $c['due'], $c['diff'], $c['pct'], $c['review']]);

        $row = $this->stats->perTechnician([$this->karim], $this->on(0), $this->on(4))[0];
        self::assertSame([0, 0], [$row['days'], $row['worked']]);
    }

    public function testTwoLeavesOnTheSameDaysCountOnce(): void
    {
        $this->off(0, 1);
        $this->off(1, 2);
        self::assertSame(2 * self::DAILY, $this->days->dueMinutes($this->karim, $this->on(0), $this->on(4)));
        self::assertSame('off', $this->days->days($this->tech['karim'], $this->on(1), $this->on(1))[$this->on(1)]['status']);
    }

    public function testExportSaysLeave(): void
    {
        $this->clock($this->on(0), '08:00', '15:54');
        $this->off(1, 4);
        $csv = $this->stats->csv([$this->karim], $this->on(0), $this->on(4));
        self::assertSame(4, substr_count($csv, ';Congé'));
        self::assertStringContainsString('Dû : 7 h 24', str_replace("\u{A0}", ' ', $csv));
    }

    public function testWorkingDuringALeaveCountsAsExtraHours(): void
    {
        $this->clock($this->on(0), '08:00', '15:54');
        $this->off(1, 4);
        $before = $this->days->contract($this->karim, $this->on(0), $this->on(4));
        $this->clock($this->on(1), '08:00', '15:54'); // dépannage pendant le congé
        $c = $this->days->contract($this->karim, $this->on(0), $this->on(4));
        self::assertSame($before['due'], $c['due']);
        self::assertSame(2 * $before['worked'], $c['worked']);
        self::assertSame($before['worked'], $c['diff'] - $before['diff'], 'tout est en plus');
        self::assertSame(0, $c['review']);
        self::assertSame([], $this->toReview());

        // Il oublie de dépointer : ça, c'est bien à vérifier, comme tout autre jour.
        $this->clock($this->on(2), '09:00', null);
        self::assertSame([$this->on(2)], array_column($this->toReview(), 'date'));
    }

    public function testRemovingALeaveMakesTheHoursDueAgain(): void
    {
        $this->off(0, 4);
        self::assertSame(0, $this->days->dueMinutes($this->karim, $this->on(0), $this->on(4)));
        $this->db->run('DELETE FROM technician_time_off WHERE technician_id = :t', ['t' => $this->tech['karim']]);
        self::assertSame(5 * self::DAILY, $this->days->dueMinutes($this->karim, $this->on(0), $this->on(4)));
    }
}
