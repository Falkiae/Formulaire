<?php

declare(strict_types=1);

namespace Keepnew\Tests\Availability;

use Keepnew\Availability\AvailabilityRepository;
use Keepnew\Core\Database;
use Keepnew\Technician\TechnicianRepository;
use Keepnew\Technician\WorkMode;
use PHPUnit\Framework\TestCase;

/**
 * Horaires « Route », « Atelier », « Route ou atelier », et horaires
 * temporaires limités à leurs dates.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class WorkScheduleTest extends TestCase
{
    private Database $db;
    private int $techId;
    private int $locationId;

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
        $this->locationId = (int) $this->db->scalar('SELECT id FROM locations ORDER BY id LIMIT 1');
        // Technicien inactif : il ne fausse pas les autres tests ; on l'active
        // le temps de lire ses contextes.
        $this->techId = $this->db->insert('technicians', [
            'first_name' => 'Horaires', 'last_name' => 'Test' . bin2hex(random_bytes(3)), 'is_active' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->techId)) {
            $this->db->run('DELETE FROM technicians WHERE id = :id', ['id' => $this->techId]);
        }
    }

    /** @return array<string, list<string>> date => plages « HH:MM-HH:MM » (heure belge) */
    private function windows(string $scope, string $from, string $to): array
    {
        $this->db->run('UPDATE technicians SET is_active = 1 WHERE id = :id', ['id' => $this->techId]);
        try {
            $repo = new AvailabilityRepository($this->db);
            $contexts = $repo->technicianContexts(
                new \DateTimeImmutable($from . ' 00:00', new \DateTimeZone('UTC')),
                new \DateTimeImmutable($to . ' 23:00', new \DateTimeZone('UTC')),
                $scope,
            );
        } finally {
            $this->db->run('UPDATE technicians SET is_active = 0 WHERE id = :id', ['id' => $this->techId]);
        }
        $out = [];
        foreach ($contexts as $ctx) {
            if ($ctx->technicianId !== $this->techId) {
                continue;
            }
            foreach ($ctx->windowsByDate as $date => $wins) {
                foreach ($wins as $w) {
                    $tz = new \DateTimeZone('Europe/Brussels');
                    $out[$date][] = $w->start->setTimezone($tz)->format('H:i') . '-' . $w->end->setTimezone($tz)->format('H:i');
                }
            }
        }

        return $out;
    }

    public function testOneDayMixesRouteWorkshopAndBoth(): void
    {
        // Lundi : route le matin, atelier l'après-midi. Mardi : l'un ou l'autre.
        (new TechnicianRepository($this->db))->replaceWeeklySchedule($this->techId, [
            1 => [['08:00', '12:00', WorkMode::ONSITE], ['13:00', '17:00', WorkMode::WORKSHOP]],
            2 => [['08:00', '17:00', WorkMode::BOTH]],
        ], $this->locationId);

        $rows = $this->db->select('SELECT mode, location_id FROM technician_availability WHERE technician_id = :t ORDER BY weekday, start_time', ['t' => $this->techId]);
        self::assertSame(['onsite', 'workshop', 'both'], array_column($rows, 'mode'));
        self::assertNull($rows[0]['location_id'], 'une plage Route n\'a pas d\'atelier');
        self::assertSame($this->locationId, (int) $rows[2]['location_id']);

        // 2027-01-04 = lundi, 2027-01-05 = mardi.
        self::assertSame(
            ['2027-01-04' => ['08:00-12:00'], '2027-01-05' => ['08:00-17:00']],
            $this->windows('onsite', '2027-01-04', '2027-01-05'),
        );
        self::assertSame(
            ['2027-01-04' => ['13:00-17:00'], '2027-01-05' => ['08:00-17:00']],
            $this->windows('workshop', '2027-01-04', '2027-01-05'),
        );
    }

    public function testWithoutWorkshopEveryRangeIsRoute(): void
    {
        (new TechnicianRepository($this->db))->replaceWeeklySchedule($this->techId, [
            3 => [['08:00', '17:00', WorkMode::BOTH]],
        ], null);
        self::assertSame('onsite', $this->db->scalar('SELECT mode FROM technician_availability WHERE technician_id = :t', ['t' => $this->techId]));
    }

    public function testTemporaryHoursOnlyApplyBetweenTheirDates(): void
    {
        // Samedi 9 h – 13 h à l'atelier, du 9 au 16 janvier 2027 seulement.
        (new TechnicianRepository($this->db))->addAvailability($this->techId, [
            'weekday' => 6, 'start_time' => '09:00', 'end_time' => '13:00',
            'mode' => WorkMode::WORKSHOP, 'location_id' => $this->locationId,
            'valid_from' => '2027-01-09', 'valid_until' => '2027-01-16',
        ]);

        $seen = $this->windows('workshop', '2027-01-02', '2027-01-23');
        self::assertSame(['2027-01-09', '2027-01-16'], array_keys($seen), 'ni le 2, ni le 23 janvier');
        self::assertSame([], $this->windows('onsite', '2027-01-02', '2027-01-23'), 'une plage Atelier ne s\'ouvre pas aux clients à domicile');
    }
}
