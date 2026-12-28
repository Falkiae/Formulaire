<?php

declare(strict_types=1);

namespace Keepnew\Tests\Admin;

use Keepnew\Admin\TeamService;
use Keepnew\Availability\AvailabilityRepository;
use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Technician\TechnicianRepository;
use PHPUnit\Framework\TestCase;

/**
 * Équipe : semaine type des techniciens, congés, fermetures d'atelier.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class TeamTest extends TestCase
{
    private Database $db;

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
    }

    public function testWeeklyScheduleReplacesOnlyUndatedRanges(): void
    {
        $repo = new TechnicianRepository($this->db);
        $id = $repo->create(['first_name' => 'Test', 'last_name' => 'Semaine']);
        $repo->addAvailability($id, ['weekday' => 1, 'start_time' => '07:00', 'end_time' => '09:00', 'valid_from' => '2030-01-01']);
        $repo->addAvailability($id, ['weekday' => 3, 'start_time' => '10:00', 'end_time' => '11:00']);

        $repo->replaceWeeklySchedule($id, [1 => [['08:00', '12:00'], ['13:00', '17:00']], 2 => [['09:00', '16:00']]], null);

        $rows = $this->db->select(
            'SELECT weekday, start_time, end_time, valid_from FROM technician_availability WHERE technician_id = :t ORDER BY weekday, start_time',
            ['t' => $id],
        );
        $flat = array_map(static fn (array $r): string => $r['weekday'] . ' ' . substr($r['start_time'], 0, 5) . '-' . substr($r['end_time'], 0, 5) . ($r['valid_from'] !== null ? ' temp' : ''), $rows);
        self::assertSame(['1 07:00-09:00 temp', '1 08:00-12:00', '1 13:00-17:00', '2 09:00-16:00'], $flat);
    }

    public function testAgendaRightsAreSavedAndKeptWhenAbsentFromTheForm(): void
    {
        $repo = new TechnicianRepository($this->db);
        $id = $repo->create(['first_name' => 'Test', 'last_name' => 'Droits']);
        $read = fn (): array => array_values($this->db->selectOne('SELECT sees_team, can_move FROM technicians WHERE id = :i', ['i' => $id]));
        self::assertSame([1, 'team'], $read(), 'Départ : voit et déplace toute l\'équipe.');

        $repo->update($id, ['first_name' => 'Test', 'last_name' => 'Droits', 'sees_team' => false, 'can_move' => 'own']);
        self::assertSame([0, 'own'], $read());

        $repo->update($id, ['first_name' => 'Test', 'last_name' => 'Droits', 'sees_team' => null, 'can_move' => null]);
        self::assertSame([0, 'own'], $read(), 'Un formulaire sans ces champs ne change rien.');
    }

    public function testManagerAccountsCanBeLinkedToATechnicianSheet(): void
    {
        $repo = new TechnicianRepository($this->db);
        $ids = [];
        foreach (['admin', 'dispatcher', 'technician', 'accountant'] as $role) {
            $ids[$role] = $this->db->insert('users', [
                'email' => 'lien.' . $role . '.' . bin2hex(random_bytes(4)) . '@example.test', 'password_hash' => 'x',
                'first_name' => 'Lien', 'last_name' => $role, 'role' => $role, 'is_active' => 1,
            ]);
        }
        $listed = array_column($repo->linkableUsers(), 'role', 'id');
        self::assertSame('admin', $listed[$ids['admin']] ?? null);
        self::assertSame('dispatcher', $listed[$ids['dispatcher']] ?? null);
        self::assertSame('technician', $listed[$ids['technician']] ?? null);
        self::assertArrayNotHasKey($ids['accountant'], $listed);

        $tech = $repo->create(['first_name' => 'Lien', 'last_name' => 'Gérant', 'user_id' => $ids['admin']]);
        self::assertTrue($repo->existsForUser($ids['admin']));
        self::assertArrayNotHasKey($ids['admin'], array_column($repo->linkableUsers(), 'role', 'id'), 'Déjà relié : plus proposé ailleurs.');
        self::assertArrayHasKey($ids['admin'], array_column($repo->linkableUsers($tech), 'role', 'id'));

        $this->db->run('DELETE FROM technicians WHERE id = :i', ['i' => $tech]);
        $this->db->run('DELETE FROM users WHERE id IN (' . implode(',', $ids) . ')');
    }

    public function testOverviewShowsWorkRestAndTimeOff(): void
    {
        $repo = new TechnicianRepository($this->db);
        $id = $repo->create(['first_name' => 'Test', 'last_name' => 'Vue', 'is_active' => true]);
        $repo->replaceWeeklySchedule($id, [1 => [['08:00', '17:00']], 2 => [['08:00', '17:00']]], null);
        $monday = '2031-03-03'; // un lundi
        $repo->addTimeOff($id, '2031-03-04 00:00:00', '2031-03-05 00:00:00', 'Formation');

        $ov = (new TeamService($this->db))->overview($monday);
        $me = null;
        foreach ($ov['techs'] as $t) {
            if ((int) $t['id'] === $id) {
                $me = $t;
            }
        }
        self::assertNotNull($me);
        self::assertSame('work', $me['week']['2031-03-03']['state']);
        self::assertSame('off', $me['week']['2031-03-04']['state']);
        self::assertSame('Formation', $me['week']['2031-03-04']['reason']);
        self::assertSame('rest', $me['week']['2031-03-05']['state']);
    }

    public function testWorkshopClosureBlocksEveryBay(): void
    {
        $loc = $this->db->insert('locations', ['name' => 'Atelier test', 'slug' => 'atelier-test-' . bin2hex(random_bytes(3)), 'is_active' => 1]);
        $this->db->insert('workshop_bays', ['location_id' => $loc, 'name' => 'Poste A', 'is_active' => 1, 'sort_order' => 0]);
        $this->db->insert('workshop_bays', ['location_id' => $loc, 'name' => 'Poste B', 'is_active' => 1, 'sort_order' => 1]);
        $this->db->insert('location_closures', [
            'location_id' => $loc,
            'starts_at' => Clock::fromDisplay('2031-03-05 00:00:00')->format('Y-m-d H:i:s'),
            'ends_at' => Clock::fromDisplay('2031-03-06 00:00:00')->format('Y-m-d H:i:s'),
            'reason' => 'Inventaire',
        ]);

        $from = Clock::fromDisplay('2031-03-04 00:00:00');
        $to = Clock::fromDisplay('2031-03-07 00:00:00');
        $bays = (new AvailabilityRepository($this->db))->bayContexts($loc, $from, $to);

        self::assertCount(2, $bays);
        $workday = new \Keepnew\Availability\Interval(Clock::fromDisplay('2031-03-05 08:00:00'), Clock::fromDisplay('2031-03-05 18:00:00'));
        foreach ($bays as $bay) {
            $covered = false;
            foreach ($bay->busy('2031-03-05') as $iv) {
                $covered = $covered || $iv->contains($workday);
            }
            self::assertTrue($covered, 'Le jour fermé doit être occupé sur chaque poste.');
            foreach ($bay->busy('2031-03-04') as $iv) {
                self::assertFalse($iv->overlaps(new \Keepnew\Availability\Interval(Clock::fromDisplay('2031-03-04 08:00:00'), Clock::fromDisplay('2031-03-04 18:00:00'))), 'La veille reste ouverte.');
            }
        }
    }
}
