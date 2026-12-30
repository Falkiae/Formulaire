<?php

declare(strict_types=1);

namespace Keepnew\Tests\Travel;

use Keepnew\Core\Database;
use Keepnew\Customer\CustomerRepository;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Tests\Support\Sandbox;
use Keepnew\Travel\RoadDistances;
use Keepnew\Travel\TravelMonth;
use Keepnew\Travel\TravelProfiles;
use Keepnew\Travel\TravelRates;
use Keepnew\Travel\TravelWorkbook;
use PHPUnit\Framework\TestCase;

/**
 * Trajets du mois (CP 121) sur une route droite : chaque adresse est à N km du
 * point zéro, et remonter la route coûte 0,2 km de plus que la descendre.
 */
final class TravelMonthTest extends TestCase
{
    use Sandbox;

    private const MONTH = '2031-03';

    private Database $db;
    private TravelRates $rates;
    private TravelProfiles $profiles;
    private int $customer;

    /** @var list<int> nombre de points de chaque appel au faux service */
    private array $calls = [];
    private int $status = 200;
    private string $body = '';
    /** Point que le service refuse, avec tout le lot. */
    private ?float $offRoad = null;

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        $this->rates = new TravelRates($this->db);
        $this->profiles = new TravelProfiles($this->db);
        $this->db->run('DELETE FROM travel_rates');
        $this->rates->save('2026-07-01', 1929, 965, 1095, 219);
        $this->db->run("INSERT INTO settings (`key`, value) VALUES ('geo.ors_api_key', 'cle-test') ON DUPLICATE KEY UPDATE value = VALUES(value)");
        $this->customer = $this->db->insert('customers', ['first_name' => 'Ada', 'last_name' => 'Test', 'email' => 'ada-' . bin2hex(random_bytes(4)) . '@example.test']);
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    private function roads(): RoadDistances
    {
        return new RoadDistances($this->db, '', function (string $url, string $body, string $key): array {
            self::assertStringStartsWith('https://api.heigit.org/openrouteservice/', $url);
            self::assertSame('cle-test', $key);
            $points = json_decode($body, true)['locations'];
            $this->calls[] = count($points);
            if ($this->status !== 200) {
                return ['status' => $this->status, 'body' => $this->body];
            }
            $km = array_map(static fn (array $p): float => ($p[1] - 50) * 100, $points); // [longitude, latitude]
            if ($this->offRoad !== null && array_filter($km, fn (float $k): bool => abs($k - $this->offRoad) < 0.01) !== []) {
                return ['status' => 404, 'body' => '{"error":{"code":6010}}'];
            }
            $rows = array_map(static fn (float $a): array => array_map(static fn (float $b): float => abs($a - $b) * 1000 + ($b > $a ? 200 : 0), $km), $km);

            return ['status' => 200, 'body' => (string) json_encode(['distances' => $rows])];
        });
    }

    /** @return array<string, mixed> */
    private function month(string $month = self::MONTH, bool $call = true): array
    {
        return (new TravelMonth($this->db, $this->roads(), $this->rates, $this->profiles))->month($month, $call);
    }

    /** @return array<string, mixed> */
    private function of(string $name, string $month = self::MONTH, bool $call = true): array
    {
        foreach ($this->month($month, $call)['techs'] as $t) {
            if ($t['id'] === $this->tech[$name]) {
                return $t;
            }
        }
        self::fail($name . ' absent du mois');
    }

    private function home(string $name, float $km, string $since = ''): void
    {
        self::assertNotNull($this->profiles->saveHome($this->tech[$name], ['street' => 'Rue ' . $km, 'number' => '1', 'postal' => '4000', 'city' => 'Liège'], $since, [50 + $km / 100, 5.5]));
    }

    private function address(?float $km, string $street = '', ?string $number = '1'): int
    {
        return $this->db->insert('addresses', ['customer_id' => $this->customer, 'street' => $street ?: 'Rue du km ' . ($km ?? '?'), 'number' => $number, 'postal_code' => '4000', 'city' => 'Liège',
            'lat' => $km === null ? null : 50 + $km / 100, 'lng' => $km === null ? null : 5.5]);
    }

    /** Heure belge ; en mars avant le 30, il est une heure de moins en UTC. */
    private function job(string $name, string $day, string $time, ?int $address, string $status = 'completed'): int
    {
        $at = (new \DateTimeImmutable("$day $time", new \DateTimeZone('Europe/Brussels')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $booking = $this->db->insert('bookings', ['customer_id' => $this->customer, 'reference' => 'T' . bin2hex(random_bytes(5)), 'manage_token' => bin2hex(random_bytes(24)), 'status' => 'completed']);
        $job = $this->db->insert('jobs', ['booking_id' => $booking, 'mode' => $address === null ? 'workshop' : 'onsite', 'technician_id' => $this->tech[$name], 'address_id' => $address,
            'location_id' => $address === null ? $this->location : null, 'status' => $status, 'scheduled_start' => $at, 'scheduled_end' => $at]);
        $this->db->insert('booking_items', ['booking_id' => $booking, 'job_id' => $job, 'service_id' => $this->sofa, 'mode' => 'onsite', 'label_snapshot' => 'Canapé ' . $time]);

        return $job;
    }

    /** @return list<?int> kilomètres retenus du jour, en dixièmes */
    private function km(array $tech, string $day): array
    {
        return array_column($tech['days'][$day]['legs'], 'km');
    }

    public function testDayGoesFromHomeToEachSiteAndBack(): void
    {
        $this->home('karim', 0);
        $this->job('karim', '2031-03-04', '14:00', $this->address(14.3));
        $this->job('karim', '2031-03-04', '09:00', $this->address(10));
        $t = $this->of('karim');

        // 10,2 à l'aller (sens montant), 4,5 entre les deux, 14,3 au retour.
        self::assertSame([102, 45, 143], $this->km($t, '2031-03-04'));
        self::assertSame([245, 45, 1, 0], [$t['home_km'], $t['site_km'], $t['site_n'], $t['missing']]);
        self::assertSame(245 * 1929, $t['home_units']);
        self::assertSame([473, 219], [$t['home_cents'], $t['site_cents']]); // 24,5 × 0,1929 = 4,726 ; minimum 2,19
        self::assertSame(['Canapé 09:00', 'Canapé 14:00'], array_column($t['days']['2031-03-04']['stops'], 'services'));
    }

    public function testRealStartDecidesTheOrder(): void
    {
        $this->home('karim', 0);
        $first = $this->job('karim', '2031-03-04', '09:00', $this->address(10));
        $second = $this->job('karim', '2031-03-04', '14:00', $this->address(20));
        foreach ([[$second, '07:30:00'], [$first, '12:00:00']] as [$job, $utc]) {
            $this->db->insert('time_entries', ['technician_id' => $this->tech['karim'], 'job_id' => $job, 'entry_type' => 'start', 'occurred_at' => '2031-03-04 ' . $utc]);
        }
        self::assertSame([202, 100, 100], $this->km($this->of('karim'), '2031-03-04'));

        // Chrono démarré un autre jour : l'heure prévue fait foi.
        $this->db->run("UPDATE time_entries SET occurred_at = '2031-03-01 07:30:00' WHERE job_id = :j", ['j' => $second]);
        self::assertSame([102, 102, 200], $this->km($this->of('karim'), '2031-03-04'));
    }

    public function testOnlyWhatWasDoneCounts(): void
    {
        $this->home('karim', 0);
        $this->job('karim', '2031-03-04', '09:00', $this->address(10));
        foreach (['cancelled', 'no_show', 'scheduled', 'en_route', 'in_progress'] as $i => $status) {
            $this->job('karim', '2031-03-04', (10 + $i) . ':00', $this->address(30 + $i), $status);
        }
        $this->job('karim', '2031-03-05', '09:00', $this->address(50), 'cancelled');
        $t = $this->of('karim');
        self::assertSame(['2031-03-04'], array_keys($t['days']));
        self::assertSame([102, 100], $this->km($t, '2031-03-04'));
    }

    public function testMonthFollowsBelgianDays(): void
    {
        $this->home('karim', 0);
        $this->job('karim', '2031-03-01', '00:10', $this->address(10)); // encore février en UTC
        $this->job('karim', '2031-04-01', '00:10', $this->address(20)); // encore mars en UTC
        self::assertSame(['2031-03-01'], array_keys($this->of('karim')['days']));
        self::assertSame(['2031-04-01'], array_keys($this->of('karim', '2031-04')['days']));
    }

    public function testSameAddressTwiceInARowIsOneSite(): void
    {
        $this->home('karim', 0);
        $a = $this->address(10, 'Rue Haute');
        $this->job('karim', '2031-03-04', '09:00', $a);
        $this->job('karim', '2031-03-04', '10:00', $a);
        $this->job('karim', '2031-03-04', '11:00', $this->address(10, 'Rue HAUTE')); // le voisin d'étage, autre fiche
        $this->job('karim', '2031-03-04', '13:00', $this->address(20));
        $this->job('karim', '2031-03-04', '15:00', $a); // on y revient : c'est un trajet
        $t = $this->of('karim');
        self::assertSame([102, 102, 100, 100], $this->km($t, '2031-03-04'));
        self::assertSame('Canapé 09:00 + Canapé 10:00 + Canapé 11:00', $t['days']['2031-03-04']['stops'][0]['services']);
        self::assertSame(3, $t['max_stops']);
    }

    public function testWorkshopIsASite(): void
    {
        $this->db->run('UPDATE locations SET lat = 50.3, lng = 5.5 WHERE id = :l', ['l' => $this->location]);
        $this->home('sofia', 0);
        $this->job('sofia', '2031-03-04', '09:00', null);
        $this->job('sofia', '2031-03-04', '13:00', $this->address(20));
        $t = $this->of('sofia');
        self::assertSame([302, 100, 200], $this->km($t, '2031-03-04'));
        self::assertStringStartsWith('Atelier Visé', $t['days']['2031-03-04']['stops'][0]['label']);
    }

    public function testRugStopsCountOnce(): void
    {
        $this->home('karim', 0);
        $this->job('karim', '2031-03-04', '09:00', $this->address(10));
        $order = fn (float $km, string $mode = 'home'): int => $this->db->insert('rug_orders', ['customer_id' => $this->customer, 'address_id' => $this->address($km), 'mode' => $mode, 'manage_token' => bin2hex(random_bytes(24))]);
        $event = fn (int $o, string $kind, ?int $rug, string $server = '2031-03-20 23:00:00'): int => $this->db->insert('rug_events', ['order_id' => $o, 'rug_id' => $rug, 'kind' => $kind, 'technician_id' => $this->tech['karim'], 'created_at' => $server]);

        // Deux tapis pris chez le même client : un seul arrêt, à l'heure du tapis.
        $o = $order(20);
        foreach (['10:00:00', '10:05:00'] as $at) {
            $event($o, 'collected', $this->db->insert('rugs', ['order_id' => $o, 'collected_at' => '2031-03-04 ' . $at]));
        }
        // Un retour, payé sur place : la prestation d'encaissement ne recompte pas le passage.
        $back = $order(30);
        $paid = $this->job('karim', '2031-03-04', '15:00', $this->address(30));
        $this->db->run("UPDATE rug_orders SET returned_at = '2031-03-04 14:00:00', booking_id = (SELECT booking_id FROM jobs WHERE id = :j) WHERE id = :o", ['j' => $paid, 'o' => $back]);
        $event($back, 'returned', null);
        // Rendu à l'atelier par le client : personne n'a roulé.
        $event($order(90, 'atelier'), 'returned', null, '2031-03-04 15:00:00');

        $t = $this->of('karim');
        self::assertSame(['2031-03-04'], array_keys($t['days']));
        self::assertSame([102, 102, 102, 300], $this->km($t, '2031-03-04'));
        self::assertSame(['Canapé 09:00', 'Enlèvement de tapis', 'Retour de tapis'], array_column($t['days']['2031-03-04']['stops'], 'services'));
    }

    public function testBetweenSitesMinimumAndThreshold(): void
    {
        self::assertSame(0, TravelRates::between(0, 1095, 219));
        self::assertSame(0, TravelRates::between(10, 1095, 219), '1 km pile : rien');
        self::assertSame(219000, TravelRates::between(11, 1095, 219));
        self::assertSame(219000, TravelRates::between(200, 1095, 219), '20 km : égal au minimum');
        self::assertSame(201 * 1095, TravelRates::between(201, 1095, 219));
        self::assertSame([0, 1, 1, 2], array_map(TravelRates::cents(...), [499, 500, 1499, 1500]));
        self::assertSame('0,1929', TravelRates::text(1929));
    }

    public function testPassengerRateAndDatedAnswers(): void
    {
        $this->home('lucas', 0);
        foreach (['2031-03-04', '2031-04-04'] as $d) {
            $this->job('lucas', $d, '09:00', $this->address(10, 'Rue ' . $d));
        }
        $this->profiles->saveSetting($this->tech['lucas'], true, 'passenger', '2031-04');
        self::assertSame(['driver', 1929], [$this->of('lucas')['role'], $this->of('lucas')['rate']], 'le passé ne change pas');
        $april = $this->of('lucas', '2031-04');
        self::assertSame(['passenger', 202 * 965], [$april['role'], $april['home_units']]);

        // De nouveaux tarifs ne touchent que les mois suivants.
        $this->rates->save('2031-04-01', 2000, 1000, 1100, 230);
        self::assertSame(202 * 1929, $this->of('lucas')['home_units']);
        self::assertSame(202 * 1000, $this->of('lucas', '2031-04')['home_units']);
        self::assertSame(1929, $this->rates->forMonth('2020-01')['driver']);
        self::assertTrue($this->rates->delete('2031-04-01'));
        self::assertFalse($this->rates->delete('2026-07-01'), 'les derniers tarifs restent');
        self::assertSame(202 * 965, $this->of('lucas', '2031-04')['home_units']);

        // Plus compté à partir de mai : avril reste.
        $this->profiles->saveSetting($this->tech['lucas'], false, 'passenger', '2031-05');
        self::assertSame(202 * 965, $this->of('lucas', '2031-04')['home_units']);
        self::assertNotContains($this->tech['lucas'], array_column($this->month('2031-05')['techs'], 'id'));
    }

    public function testMovingHouseKeepsThePast(): void
    {
        $this->home('karim', 0);
        foreach (['2031-03-04', '2031-03-20'] as $d) {
            $this->job('karim', $d, '09:00', $this->address(10));
        }
        $this->home('karim', 5, '2031-03-15');
        $t = $this->of('karim');
        self::assertSame([[102, 100], [52, 50]], [$this->km($t, '2031-03-04'), $this->km($t, '2031-03-20')]);

        // Sans date : la dernière adresse était fausse, on la corrige.
        $this->home('karim', 7);
        $t = $this->of('karim');
        self::assertSame([[102, 100], [32, 30]], [$this->km($t, '2031-03-04'), $this->km($t, '2031-03-20')]);
        self::assertCount(2, $this->profiles->homes()[$this->tech['karim']]);
    }

    public function testCorrectionWinsAndCanBeRemoved(): void
    {
        $this->home('karim', 0);
        $a = $this->address(10);
        $b = $this->address(20);
        $this->job('karim', '2031-03-04', '09:00', $a);
        $this->job('karim', '2031-03-04', '11:00', $b);
        $m = new TravelMonth($this->db, $this->roads(), $this->rates, $this->profiles);
        $m->fix($this->tech['karim'], '2031-03-04', 'a' . $a, 'a' . $b, 255, null);
        $m->fix($this->tech['karim'], '2031-03-04', 'a' . $b, 'home', 0, null);
        $t = $this->of('karim');
        self::assertSame([102, 255, 0], $this->km($t, '2031-03-04'));
        self::assertSame(102, $t['days']['2031-03-04']['legs'][1]['auto'], 'le calcul reste visible');
        self::assertSame([102 * 1929, 255 * 1095], [$t['home_units'], $t['site_units']]);
        $m->fix($this->tech['karim'], '2031-03-04', 'a' . $a, 'a' . $b, null, null);
        self::assertSame([102, 102, 0], $this->km($this->of('karim'), '2031-03-04'));
    }

    public function testWhatIsUnknownIsNeverInvented(): void
    {
        $a = $this->address(10, 'Rue sans numéro', null);
        $lost = $this->address(null);
        $this->job('karim', '2031-03-04', '09:00', $a);
        $this->job('karim', '2031-03-04', '11:00', $lost);
        $this->job('karim', '2031-03-04', '13:00', $this->address(20));
        $t = $this->of('karim');
        self::assertFalse($t['has_home']);
        self::assertSame([null, null, null, null], $this->km($t, '2031-03-04'));
        self::assertSame([4, 0, 0], [$t['missing'], $t['home_units'], $t['site_units']]);

        $this->home('karim', 0);
        $t = $this->of('karim');
        self::assertSame([102, null, null, 200], $this->km($t, '2031-03-04'));
        self::assertSame([true, false], [$t['days']['2031-03-04']['legs'][0]['check'], $t['days']['2031-03-04']['legs'][3]['check']], 'rue sans numéro : à vérifier');

        // Les kilomètres se complètent à la main.
        (new TravelMonth($this->db, $this->roads(), $this->rates, $this->profiles))->fix($this->tech['karim'], '2031-03-04', 'a' . $a, 'a' . $lost, 60, null);
        self::assertSame([102, 60, null, 200], $this->km($this->of('karim'), '2031-03-04'));
    }

    public function testServiceProblemsAreNamed(): void
    {
        $this->home('karim', 0);
        $this->job('karim', '2031-03-04', '09:00', $this->address(10));
        foreach ([403 => 'refused', 401 => 'refused', 429 => 'busy', 0 => 'down', 500 => 'down'] as $status => $problem) {
            $this->status = $status;
            $month = $this->month();
            self::assertSame($problem, $month['problem'], (string) $status);
            self::assertSame([null, null], $this->km($this->of('karim'), '2031-03-04'));
        }
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM travel_distances WHERE measured_at > :n', ['n' => gmdate('Y-m-d H:i:s', time() - 5)]));
        $this->calls = [];
        self::assertNull($this->month(self::MONTH, false)['problem'], 'sans appel, pas de problème');
        self::assertSame([], $this->calls);

        $this->status = 200;
        $this->db->run("UPDATE settings SET value = '' WHERE `key` = 'geo.ors_api_key'");
        self::assertSame('no_key', $this->month()['problem']);
        self::assertSame([], $this->calls);
    }

    public function testDistancesAreAskedOnceAndInBatches(): void
    {
        $pairs = [];
        for ($i = 1; $i <= 80; $i++) {
            $pairs[] = [[50.0, 6.0], [50 + $i / 100, 6.0]];
        }
        $roads = $this->roads();
        self::assertCount(80, $roads->measure($pairs));
        self::assertSame([50, 32], $this->calls, '50 points au plus par appel');
        self::assertCount(80, $roads->measure($pairs));
        self::assertCount(2, $this->calls, 'jamais redemandées');

        // Un point hors de toute route ne prive pas les autres de leur distance.
        $this->calls = [];
        $this->offRoad = 5.0;
        $there = static fn (float $km): array => [[50 + $km / 100, 7.0], [50.0, 7.0]];
        $found = $roads->measure(array_map($there, [1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0, 8.0]));
        self::assertCount(7, $found);
        self::assertArrayNotHasKey(RoadDistances::key(...$there(5.0)), $found);
        self::assertNull($roads->problem());
        self::assertSame(0, $roads->measure([[[50.1, 5.0], [50.1, 5.0]]])[RoadDistances::key([50.1, 5.0], [50.1, 5.0])]);
    }

    public function testKeyIsTriedBeforeUse(): void
    {
        $pair = [[50.0, 6.0], [50.1, 6.0]];
        self::assertNull($this->roads()->check($pair));
        $this->status = 403;
        self::assertSame('refused', $this->roads()->check($pair));

        // Le refus dit pourquoi, et la limite du jour n'est pas une mauvaise clé.
        foreach ([
            '{"error":"Access to this API has been disallowed"}' => ['refused', 'Access to this API has been disallowed (403)'],
            '{"error":{"code":5004,"message":"Quota exceeded"}}' => ['quota', 'Quota exceeded (403)'],
            '<html><b>Forbidden</b></html>' => ['refused', '(403)'],
        ] as $this->body => [$problem, $answer]) {
            $roads = $this->roads();
            self::assertSame([$problem, $answer], [$roads->check($pair), $roads->answer()]);
        }
        $this->status = 0;
        self::assertSame('down', $roads->check($pair));
        self::assertSame('', $roads->answer());

        $this->roads()->saveKey('');
        self::assertSame('no_key', $this->roads()->check($pair));
    }

    public function testPastedKeyIsCleaned(): void
    {
        $key = 'eyJvcmciOiI1YjNj' . str_repeat('Ab1+/', 10) . 'fQ==';
        foreach ([" {$key}\n", "\"{$key}\"", "Bearer {$key}", "Authorization: Bearer {$key}", "Authorization: {$key}", "api_key={$key}", "\u{200B}{$key}\u{FEFF}", "«\u{00A0}{$key}\u{00A0}»", substr($key, 0, 30) . "\r\n" . substr($key, 30)] as $pasted) {
            self::assertSame($key, RoadDistances::clean($pasted), json_encode($pasted) ?: '');
        }
        self::assertFalse(RoadDistances::masked($key));
        foreach (['eyJvcm************fQ0=', 'eyJv••••fQ0=', 'eyJv…fQ0=', 'eyJv...fQ0='] as $shown) {
            self::assertTrue(RoadDistances::masked(RoadDistances::clean($shown)), $shown);
        }
        $this->roads()->saveKey(" {$key} ");
        self::assertSame($key, $this->roads()->apiKey());
        self::assertSame('eyJv…fQ==, ' . strlen($key) . ' caractères', $this->roads()->keyHint());
        $this->roads()->saveKey('court');
        self::assertSame('5 caractères', $this->roads()->keyHint(), 'une clé courte n\'est jamais montrée');
    }

    public function testInactiveTechnicianKeepsPastMonths(): void
    {
        $this->home('ancien', 0);
        self::assertNotContains($this->tech['ancien'], array_column($this->month()['techs'], 'id'));
        $this->job('ancien', '2031-03-04', '09:00', $this->address(10));
        self::assertSame([102, 100], $this->km($this->of('ancien'), '2031-03-04'));
    }

    public function testWrongMapPositionIsDroppedWithTheOldAddress(): void
    {
        // Carte injoignable : la correction s'enregistre quand même.
        $repo = new CustomerRepository($this->db, new NominatimGeocoder('http://127.0.0.1:9/', timeoutSeconds: 1));
        $id = $this->address(10, 'Rue Haute', null);
        $lat = fn (): mixed => $this->db->scalar('SELECT lat FROM addresses WHERE id = :i', ['i' => $id]);
        $repo->updateAddress($id, $this->customer, ['label' => 'Domicile', 'street' => 'Rue Haute', 'number' => '', 'postal_code' => '4000', 'city' => 'Liège']);
        self::assertNotNull($lat(), 'même adresse : la position reste');
        $repo->updateAddress($id, $this->customer, ['street' => 'Rue Haute', 'number' => '12', 'postal_code' => '4000', 'city' => 'Liège']);
        self::assertNull($lat());
    }

    public function testWorkbookMatchesTheScreen(): void
    {
        $this->home('karim', 0);
        $this->db->run("UPDATE technicians SET first_name = 'Karim', last_name = 'Test' WHERE id = :t", ['t' => $this->tech['lucas']]); // homonyme
        $this->profiles->saveSetting($this->tech['lucas'], true, 'passenger');
        $this->home('lucas', 1);
        foreach ([10, 14, 40, 41, 80] as $i => $km) {
            $this->job('karim', '2031-03-04', (8 + $i) . ':00', $this->address($km));
        }
        $this->job('karim', '2031-03-31', '09:00', $this->address(3));
        $this->job('lucas', '2031-03-06', '09:00', $this->address(9, 'Rue <Haute> & Basse'));
        $data = $this->month();
        $bytes = TravelWorkbook::build($data);

        $file = (string) tempnam(sys_get_temp_dir(), 'kn');
        file_put_contents($file, $bytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file));
        $xml = static fn (string $path): \SimpleXMLElement => new \SimpleXMLElement((string) $zip->getFromName($path));
        $names = [];
        foreach ($xml('xl/workbook.xml')->sheets->sheet as $s) {
            $names[] = (string) $s['name'];
        }
        self::assertSame($names, array_unique($names));
        self::assertSame('Détail des trajets', end($names));
        $busy = array_values(array_filter($data['techs'], static fn (array $t): bool => $t['days'] !== []));
        self::assertCount(3, $names, 'une feuille par technicien qui a roulé, puis le détail');

        foreach ($busy as $n => $t) {
            $cells = $formulas = [];
            foreach ($xml('xl/worksheets/sheet' . ($n + 1) . '.xml')->sheetData->row as $row) {
                foreach ($row->c as $c) {
                    $cells[(string) $c['r']] = isset($c->is) ? (string) $c->is->t : (isset($c->v) ? (float) $c->v : null);
                    if (isset($c->f)) {
                        $formulas[(string) $c['r']] = (string) $c->f;
                    }
                }
            }
            $total = array_search('TOTAL', $cells, true);
            self::assertSame('A35', $total, '31 jours');
            self::assertSame(RoadDistances::SOURCE, $cells['A37'], 'source des distances');
            // Aller, 3 trajets entre chantiers au moins, retour, puis les deux montants.
            $between = max(3, $t['max_stops'] - 1);
            [$back, $home, $site] = array_map(static fn (int $i): string => chr(ord('B') + $between + $i), [1, 2, 3]);
            self::assertEqualsWithDelta($t['home_cents'] / 100, $cells[$home . '35'], 0.0001, $t['short']);
            self::assertEqualsWithDelta($t['site_cents'] / 100, $cells[$site . '35'], 0.0001, $t['short']);
            self::assertEqualsWithDelta($t['home_km'] / 10, $cells['B35'] + $cells[$back . '35'], 0.0001);
            if ($t['id'] === $this->tech['karim']) {
                self::assertSame([10.2, 4.2, 26.2, 1.2, 39.2, 80.0], array_map(static fn (string $c) => $cells[$c . '7'], ['B', 'C', 'D', 'E', 'F', 'G']));
                self::assertStringContainsString('B7+G7', $formulas[$home . '7']);
                self::assertStringContainsString('F7>1', $formulas[$site . '7']);
                self::assertStringNotContainsString('G7>1', $formulas[$site . '7'], 'le retour n\'est pas un trajet entre chantiers');
                self::assertContains('Indemnité de mobilité chauffeurs', $cells);
            }
            if ($t['id'] === $this->tech['lucas']) {
                self::assertContains('Indemnité de mobilité', $cells);
            }
        }
        $detail = (string) $zip->getFromName('xl/worksheets/sheet' . count($names) . '.xml');
        self::assertStringContainsString('Rue &lt;Haute&gt; &amp; Basse', $detail);
        self::assertStringContainsString(RoadDistances::SOURCE, $detail);
        $zip->close();
        unlink($file);
    }
}
