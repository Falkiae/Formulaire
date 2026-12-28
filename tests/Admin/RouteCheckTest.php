<?php

declare(strict_types=1);

namespace Keepnew\Tests\Admin;

use Keepnew\Admin\DispatchService;
use Keepnew\Admin\RouteCheck;
use Keepnew\Availability\EngineConfig;
use Keepnew\Core\Database;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\GeoProviderInterface;
use Keepnew\Support\Clock;
use PHPUnit\Framework\TestCase;

/**
 * La route entre deux rendez-vous : verdict, heure proposée, et refus avant
 * enregistrement quand le planning place un rendez-vous trop juste.
 */
final class RouteCheckTest extends TestCase
{
    private const DAY = '2027-06-08'; // un mardi

    private ?Database $db = null;

    protected function tearDown(): void
    {
        if ($this->db !== null && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    // --- Le verdict ----------------------------------------------------------

    /** @return array<string, mixed> */
    private static function block(string $from, string $to, int $road, string $kind = 'job'): array
    {
        return ['kind' => $kind, 'start' => self::m($from), 'end' => self::m($to), 'town' => 'Visé', 'place' => 'Visé', 'in' => $road, 'out' => $road];
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @return array<string, mixed>
     */
    private static function verdict(array $blocks, string $at, int $minutes, string $now = '0:00'): array
    {
        return RouteCheck::verdict(['blocks' => $blocks, 'windows' => [[480, 1020]], 'from' => self::m($now)], self::m($at), $minutes);
    }

    private static function m(string $t): int
    {
        [$h, $m] = explode(':', $t);

        return (int) $h * 60 + (int) $m;
    }

    public function testRightAfterAWorkshopJobIsTooTight(): void
    {
        $v = self::verdict([self::block('8:30', '14:45', 25, 'workshop')], '14:45', 120);

        self::assertSame('tight', $v['kind']);
        self::assertFalse($v['overlap']);
        self::assertSame(25, $v['late_in']);
        self::assertSame(self::m('15:15'), $v['suggest'], '14:45 + 25 min = 15:10, au quart d\'heure suivant');
        self::assertSame('ok', self::verdict([self::block('8:30', '14:45', 25, 'workshop')], '15:15', 120)['kind']);
    }

    public function testTheRoadToTheNextJobCountsToo(): void
    {
        $v = self::verdict([self::block('14:00', '16:00', 25)], '12:45', 60);

        self::assertSame('tight', $v['kind']);
        self::assertSame(10, $v['late_out']);
        self::assertSame(self::m('12:30'), $v['suggest']);
    }

    public function testRunningIntoTheNextJobIsAnOverlap(): void
    {
        $v = self::verdict([self::block('14:00', '16:00', 25)], '13:30', 60);

        self::assertTrue($v['overlap']);
        self::assertSame(self::m('12:30'), $v['suggest']);
    }

    public function testNotEnoughRoomBetweenTwoJobs(): void
    {
        $day = [self::block('9:30', '11:30', 15), self::block('13:30', '15:00', 25)];
        $v = self::verdict($day, '11:45', 120);

        self::assertSame('noroom', $v['kind']);
        self::assertSame(40, $v['missing'], '15 + 120 + 25 pour 120 minutes libres');
        self::assertNull($v['suggest'], 'plus de place avant 17:00');
        self::assertSame(self::m('15:30'), self::verdict($day, '11:45', 90)['suggest']);
    }

    public function testDroppingOnAJobProposesTheNearestFreeTime(): void
    {
        $v = self::verdict([self::block('9:00', '12:30', 25, 'tour')], '10:00', 60);

        self::assertSame('busy', $v['kind']);
        self::assertTrue($v['overlap']);
        self::assertSame(self::m('13:00'), $v['suggest']);
    }

    public function testNoPastTimeIsProposedToday(): void
    {
        $v = self::verdict([self::block('14:00', '17:00', 25)], '13:00', 60, '12:50');

        self::assertSame('noroom', $v['kind'], 'il aurait fallu commencer à 12:30, c\'est passé');
        self::assertNull($v['suggest']);
    }

    /**
     * Le planning applique les mêmes règles à l'écran, pendant le glisser :
     * les deux versions doivent toujours répondre la même chose.
     */
    public function testTheScreenGivesTheSameAnswers(): void
    {
        if (trim((string) shell_exec('command -v node 2>/dev/null')) === '') {
            self::markTestSkipped('node absent.');
        }
        mt_srand(7);
        $cases = [];
        for ($i = 0; $i < 3000; $i++) {
            $blocks = [];
            for ($t = 480 + 5 * mt_rand(0, 30); $t < 1000 && count($blocks) < 5; $t += 5 * mt_rand(0, 40)) {
                $end = $t + 5 * mt_rand(6, 48);
                $blocks[] = ['kind' => 'job', 'start' => $t, 'end' => $end, 'town' => 'A', 'place' => 'A', 'in' => 5 * mt_rand(0, 12), 'out' => 5 * mt_rand(0, 12)];
                $t = $end;
            }
            $day = ['blocks' => $blocks, 'windows' => mt_rand(0, 9) === 0 ? [] : [[480, 720], [780, 1080]], 'from' => mt_rand(0, 3) === 0 ? mt_rand(400, 1000) : 0];
            $start = 15 * mt_rand(30, 75);
            $duration = 5 * mt_rand(6, 40);
            $cases[] = [$day, $start, $duration, RouteCheck::verdict($day, $start, $duration)];
        }
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/admin-planning.js');
        self::assertSame(1, preg_match('/  function verdict\(day, start, dur\).*?(?=\n  function px\()/s', $js, $m));
        $file = tempnam(sys_get_temp_dir(), 'kn-route-');
        file_put_contents($file, json_encode($cases));
        $script = 'var SNAP=15;' . $m[0] . ';var c=JSON.parse(require("fs").readFileSync(process.argv[1],"utf8")),bad=0;'
            . 'c.forEach(function(x){var v=verdict(x[0],x[1],x[2]);Object.keys(x[3]).forEach(function(k){if(JSON.stringify(v[k])!==JSON.stringify(x[3][k]))bad++;});});console.log(c.length+" "+bad);';
        $out = trim((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg($file) . ' 2>&1'));
        unlink($file);

        self::assertSame('3000 0', $out);
    }

    // --- Le planning -----------------------------------------------------------

    /** 25 minutes entre deux lieux différents, en secondes un peu en dessous. */
    private function dispatch(): DispatchService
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
        $pdo->beginTransaction(); // tout est annulé à la fin du test
        $geo = new class () implements GeoProviderInterface {
            public function name(): string
            {
                return 'test';
            }

            public function travelSeconds(GeoPoint $from, GeoPoint $to): ?int
            {
                return $from->postal === $to->postal ? 0 : 24 * 60;
            }
        };

        return new DispatchService($this->db, $geo, new EngineConfig());
    }

    private function utc(string $time): string
    {
        return Clock::fromDisplay(self::DAY . ' ' . $time)->format('Y-m-d H:i:s');
    }

    /** Un rendez-vous de la démo, posé comme voulu le jour du test. */
    private function job(int $offset, ?int $tech, ?string $from, int $minutes, string $postal, bool $workshop = false): int
    {
        $row = $this->db->selectOne("SELECT id, address_id FROM jobs WHERE mode = 'onsite' AND address_id IS NOT NULL ORDER BY id LIMIT 1 OFFSET " . $offset);
        self::assertNotNull($row);
        $start = $from !== null ? $this->utc($from) : null;
        $address = $this->db->insert('addresses', ['customer_id' => $this->db->scalar('SELECT customer_id FROM addresses WHERE id = :a', ['a' => $row['address_id']]), 'street' => 'Rue', 'number' => '1', 'postal_code' => $postal, 'city' => 'Ville ' . $postal]);
        $this->db->run(
            'UPDATE jobs SET mode = :m, address_id = :a, location_id = :l, bay_id = NULL, technician_id = :t, status = :s, scheduled_start = :f, scheduled_end = :e, active_duration_min = :d WHERE id = :id',
            [
                'm' => $workshop ? 'workshop' : 'onsite', 'a' => $workshop ? null : $address, 'l' => $workshop ? $this->location() : null,
                't' => $tech, 's' => $from !== null ? 'scheduled' : 'unscheduled', 'f' => $start,
                'e' => $start !== null ? (new \DateTimeImmutable($start))->modify("+{$minutes} minutes")->format('Y-m-d H:i:s') : null,
                'd' => $minutes, 'id' => $row['id'],
            ],
        );

        return (int) $row['id'];
    }

    private function location(): int
    {
        return (int) $this->db->scalar('SELECT id FROM locations WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1');
    }

    /** @return array<string, mixed> */
    private function placed(int $id): array
    {
        return (array) $this->db->selectOne('SELECT technician_id, status, scheduled_start, travel_in_min, travel_out_min FROM jobs WHERE id = :id', ['id' => $id]);
    }

    public function testNothingIsSavedWhenTheRoadDoesNotFit(): void
    {
        $dispatch = $this->dispatch();
        $this->job(0, 6, '8:30', 375, '', true);
        $id = $this->job(1, null, null, 120, '4430');
        $before = $this->placed($id);

        $r = $dispatch->reassign($id, 6, $this->utc('14:45') . ' UTC', null);
        self::assertFalse($r['ok']);
        self::assertTrue($r['too_tight']);
        self::assertFalse($r['conflict']);
        self::assertSame('Ville 4430', $r['town']);
        self::assertSame(self::m('15:15'), $r['route']['suggest']);
        self::assertStringStartsWith('l\'atelier', $r['route']['prev']['place']);
        self::assertSame($before, $this->placed($id), 'rien n\'est enregistré');

        self::assertTrue($dispatch->reassign($id, 6, $this->utc('15:15') . ' UTC', null)['ok']);
        self::assertSame($this->utc('15:15'), $this->placed($id)['scheduled_start']);
        self::assertSame(25, (int) $this->placed($id)['travel_in_min']);
    }

    public function testPlaceAnywayWorksButNeverOverAnotherJob(): void
    {
        $dispatch = $this->dispatch();
        $this->job(0, 6, '9:00', 60, '4600');
        $id = $this->job(1, null, null, 60, '4430');

        self::assertTrue($dispatch->reassign($id, 6, $this->utc('10:00') . ' UTC', null, true)['ok']);
        self::assertSame($this->utc('10:00'), $this->placed($id)['scheduled_start']);

        $r = $dispatch->reassign($id, 6, $this->utc('9:30') . ' UTC', null, true);
        self::assertFalse($r['ok']);
        self::assertTrue($r['conflict']);
        self::assertSame($this->utc('10:00'), $this->placed($id)['scheduled_start']);
    }

    public function testARugTourOccupiesTheDayAndEndsAtTheWorkshop(): void
    {
        $dispatch = $this->dispatch();
        if ($this->db->scalar("SHOW TABLES LIKE 'rug_tours'") === null) {
            self::markTestSkipped('Module tapis absent.');
        }
        $tour = $this->db->insert('rug_tours', ['tour_date' => self::DAY, 'window_from' => '09:00', 'window_to' => '12:30', 'technician_id' => 6, 'status' => 'open']);
        $id = $this->job(1, null, null, 60, '4430');

        self::assertTrue($dispatch->reassign($id, 6, $this->utc('10:00') . ' UTC', null, true)['conflict'], 'jamais dans une tournée');
        self::assertTrue($dispatch->reassign($id, 6, $this->utc('12:30') . ' UTC', null)['too_tight'], 'le retour à l\'atelier compte');
        self::assertTrue($dispatch->reassign($id, 6, $this->utc('13:00') . ' UTC', null)['ok']);

        // Fermée sans aucun client : la place est libre.
        $this->db->run("UPDATE rug_tours SET status = 'closed' WHERE id = :id", ['id' => $tour]);
        self::assertTrue($dispatch->reassign($id, 6, $this->utc('10:00') . ' UTC', null)['ok']);
    }

    public function testTheMovedJobIsNotItsOwnNeighbour(): void
    {
        $dispatch = $this->dispatch();
        $id = $this->job(1, 6, '10:00', 60, '4430');

        self::assertTrue($dispatch->reassign($id, 6, $this->utc('10:15') . ' UTC', null)['ok']);
        $data = $dispatch->routeDays($id, [6], self::DAY, self::DAY);
        self::assertSame([], $data['days'][6][self::DAY]['blocks']);
        self::assertNull($dispatch->routeDays(999999999, [6], self::DAY, self::DAY));
    }
}
