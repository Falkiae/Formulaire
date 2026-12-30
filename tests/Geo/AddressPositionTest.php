<?php

declare(strict_types=1);

namespace Keepnew\Tests\Geo;

use Keepnew\Core\Database;
use Keepnew\Geo\AddressCheck;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Geo\StreetPoints;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/** Une adresse est dans sa commune, pas dans la rue du même nom d'à côté. */
final class AddressPositionTest extends TestCase
{
    use Sandbox;

    private const FILE = __DIR__ . '/../../config/street-points.tsv';
    private const LIEGE = [50.6463, 5.5705];
    private const ESNEUX = [50.5308, 5.5669];

    /** @var list<string> */
    private array $asked = [];

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    /** @param list<array{0:array{0:float, 1:float}, 1:string, 2?:string}>|int $results position, code postal, numéro ; ou code HTTP d'échec */
    private function geocoder(array|int $results, bool $registry = true): NominatimGeocoder
    {
        return new NominatimGeocoder(streets: $registry ? new StreetPoints(self::FILE) : null, http: function (string $url) use ($results): array {
            $this->asked[] = $url;

            return is_int($results) ? ['status' => $results, 'body' => ''] : ['status' => 200, 'body' => (string) json_encode(array_map(static fn (array $r): array => [
                'lat' => (string) $r[0][0], 'lon' => (string) $r[0][1], 'address' => ['postcode' => $r[1]] + (isset($r[2]) ? ['house_number' => $r[2]] : []),
            ], $results))];
        });
    }

    /** @param array{0:float, 1:float} $where */
    private static function assertNear(array $where, ?array $got, string $why = '', float $degrees = 0.003): void
    {
        self::assertNotNull($got, $why);
        self::assertEqualsWithDelta($where, [$got['lat'], $got['lng']], $degrees, $why);
    }

    public function testSameStreetNameInAnotherTownIsRefused(): void
    {
        // Le n° 21 n'est pas connu à Liège, mais il existe à Esneux.
        $got = $this->geocoder([[self::ESNEUX, '4130', '21']])->locate('Rue de Bruxelles', '21', '4000', 'Liège');
        self::assertNear(self::LIEGE, $got, 'milieu de la rue de Bruxelles à Liège');
        self::assertFalse($got['exact']);

        // Le bon numéro est plus loin dans la liste.
        $got = $this->geocoder([[self::ESNEUX, '4130', '21'], [[50.6461, 5.5701], '4000', '21']])->locate('rue de bruxelles', '21', '4000', 'Liège');
        self::assertSame(['lat' => 50.6461, 'lng' => 5.5701, 'exact' => true], $got);

        // Et à Esneux, c'est bien Esneux.
        self::assertSame(['lat' => self::ESNEUX[0], 'lng' => self::ESNEUX[1], 'exact' => true], $this->geocoder([[self::ESNEUX, '4130', '21A']])->locate('Rue de Bruxelles', '21', '4130', 'Esneux'));
        self::assertStringContainsString('limit=8', $this->asked[0]);

        // Longue rue à cheval sur deux communes : le numéro du bon code postal d'abord.
        $two = [[[50.6470, 5.5710], '4020', '8'], [[50.6462, 5.5700], '4000', '8']];
        self::assertSame(['lat' => 50.6462, 'lng' => 5.57, 'exact' => true], $this->geocoder($two)->locate('Rue de Bruxelles', '8', '4000', 'Liège'));
        self::assertSame(['lat' => 50.647, 'lng' => 5.571, 'exact' => true], $this->geocoder([$two[0]])->locate('Rue de Bruxelles', '8', '4000', 'Liège'));
    }

    public function testStreetsMissingFromTheRegistryFollowThePostalCode(): void
    {
        $bxl = [50.8467, 4.3525];
        self::assertNear($bxl, $this->geocoder([[[51.05, 3.72], '9000', '1'], [$bxl, '1000', '1']])->locate('Grand-Place', '1', '1000', 'Bruxelles'));
        self::assertNull($this->geocoder([[[51.05, 3.72], '9000', '1']])->locate('Grand-Place', '1', '1000', 'Bruxelles'), 'mieux vaut rien qu\'une autre ville');
        // Rue trop récente pour le registre, code postal voisin (4000 pour 4020) : plausible de près seulement.
        self::assertNear([50.633, 5.59], $this->geocoder([[[50.633, 5.59], '4020']])->locate('Rue Toute Neuve', '3', '4000', 'Liège'));
        self::assertNull($this->geocoder([[self::ESNEUX, '4130']])->locate('Rue Toute Neuve', '3', '4000', 'Liège'));
        self::assertNull($this->geocoder([])->locate('Rue Toute Neuve', '3', '4000', 'Liège'));
        self::assertNull($this->geocoder(503)->locate('Rue de Bruxelles', '21', '4000', 'Liège'), 'service en panne : à chercher plus tard');
    }

    public function testStreetNamesAreRecognised(): void
    {
        $s = new StreetPoints(self::FILE);
        self::assertTrue($s->ready());
        $same = $s->street('4600', 'Rue des Cyclistes Frontière');
        self::assertNotNull($same);
        foreach (['rue des cyclistes frontières', 'Rue des Cyclistes-Frontières 24', 'R. des Cyclistes Frontiere'] as $typed) {
            self::assertSame($same, $s->street('4600', $typed), $typed);
        }
        self::assertSame($s->street('4000', 'Boulevard d\'Avroy'), $s->street('4000', 'Bd d’Avroy'));
        self::assertNull($s->street('4000', 'Rue Qui N\'existe Pas'));
        self::assertNull($s->street('1000', 'Grand-Place'), 'hors des trois provinces');
        self::assertNull($s->fits('1000', 'Grand-Place', 50.8, 4.3));
        self::assertTrue($s->fits('4000', 'Rue de Bruxelles', ...self::LIEGE));
        self::assertFalse($s->fits('4000', 'Rue de Bruxelles', ...self::ESNEUX));
    }

    public function testAnIncompleteFileIsIgnored(): void
    {
        $cut = tempnam(sys_get_temp_dir(), 'rues');
        file_put_contents($cut, substr((string) file_get_contents(self::FILE), 0, 300000));
        $s = new StreetPoints($cut);
        self::assertFalse($s->ready());
        self::assertNull((new AddressCheck($this->sandbox(), $s))->run());
        file_put_contents($cut, str_replace("\n", "\r\n", (string) file_get_contents(self::FILE)));
        self::assertNotNull((new StreetPoints($cut))->street('4000', 'Rue de Bruxelles'), 'fins de ligne changées par l\'envoi');
        unlink($cut);
    }

    public function testSavedPositionsAreCheckedOnce(): void
    {
        $db = $this->sandbox();
        $last = (int) $db->scalar('SELECT MAX(id) FROM addresses');
        $db->run("INSERT INTO settings (`key`, `value`) VALUES ('geo.checked.addresses', :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", ['v' => (string) $last]);
        $db->run('DELETE FROM technician_homes');
        $customer = $db->insert('customers', ['first_name' => 'Ada', 'last_name' => 'Test', 'email' => 'pos-' . bin2hex(random_bytes(4)) . '@example.test']);
        $add = static fn (string $street, string $number, string $postal, ?array $at): int => $db->insert('addresses', [
            'customer_id' => $customer, 'street' => $street, 'number' => $number, 'postal_code' => $postal, 'city' => 'Ville', 'lat' => $at[0] ?? null, 'lng' => $at[1] ?? null,
        ]);
        $tech = (int) $db->scalar('SELECT MIN(id) FROM technicians');
        $db->run('UPDATE technicians SET home_lat = :la, home_lng = :ln WHERE id = :id', ['la' => self::ESNEUX[0], 'ln' => self::ESNEUX[1], 'id' => $tech]);
        $home = $db->insert('technician_homes', ['technician_id' => $tech, 'valid_from' => '2000-01-01', 'street' => 'Rue de Bruxelles', 'number' => '3',
            'postal_code' => '4000', 'city' => 'Liège', 'lat' => self::ESNEUX[0], 'lng' => self::ESNEUX[1], 'is_exact' => 1]);
        $wrong = $add('Rue de Bruxelles', '21', '4000', self::ESNEUX);
        $right = $add('Rue de Bruxelles', '8', '4000', [50.64627, 5.56999]);
        $empty = $add('Rue de Bruxelles', '9', '4000', null);
        $abroad = $add('Grand-Place', '1', '1000', [51.05, 3.72]);
        $lost = $add('Rue Qui N\'existe Pas', '1', '4000', [50.05, 5.0]);
        $wrong2 = $add('Rue de Bruxelles', '22', '4000', self::ESNEUX);
        $at = static fn (int $id, string $t = 'addresses'): ?array => (static fn (array $r): ?array => $r['lat'] === null ? null : ['lat' => (float) $r['lat'], 'lng' => (float) $r['lng']])((array) $db->selectOne("SELECT lat, lng FROM {$t} WHERE id = :id", ['id' => $id]));

        $check = new AddressCheck($db, new StreetPoints(self::FILE));
        self::assertSame(['checked' => 6, 'moved' => 4], $check->run());
        self::assertNear(self::LIEGE, $at($home, 'technician_homes'));
        self::assertSame(0, (int) $db->scalar('SELECT is_exact FROM technician_homes WHERE id = :id', ['id' => $home]));
        self::assertEquals($at($home, 'technician_homes'), $db->selectOne('SELECT home_lat + 0e0 AS lat, home_lng + 0e0 AS lng FROM technicians WHERE id = :id', ['id' => $tech]), 'le planning suit');
        self::assertNear(self::LIEGE, $at($wrong));
        self::assertNear(self::LIEGE, $at($wrong2));
        self::assertSame(['lat' => 50.64627, 'lng' => 5.56999], $at($right), 'une position juste ne bouge pas');
        self::assertNull($at($empty));
        self::assertSame(['lat' => 51.05, 'lng' => 3.72], $at($abroad), 'hors registre : on ne touche à rien');
        self::assertNull($at($lost), 'hors du code postal et rue inconnue : plus de position');

        // Une seule fois : une position corrigée ensuite à la main reste.
        $db->run('UPDATE addresses SET lat = 50.5, lng = 5.5 WHERE id = :id', ['id' => $wrong]);
        self::assertNull($check->run(), 'terminé');
        self::assertSame(['lat' => 50.5, 'lng' => 5.5], $at($wrong));
    }
}
