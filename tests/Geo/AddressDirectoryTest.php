<?php

declare(strict_types=1);

namespace Keepnew\Tests\Geo;

use Keepnew\Core\Database;
use Keepnew\Geo\AddressDirectory;
use PHPUnit\Framework\TestCase;

final class AddressDirectoryTest extends TestCase
{
    private Database $db;
    private AddressDirectory $dir;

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
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }
        $this->db = new Database($pdo);
        $this->db->run("DELETE FROM geo_streets WHERE postal_code = '9999'");
        $this->db->run("DELETE FROM geo_localities WHERE postal_code = '9999'");
        foreach ([['Visé', 5000], ['Richelle', 700], ['Lixhe', 800]] as [$name, $n]) {
            $this->db->insert('geo_localities', ['postal_code' => '9999', 'name' => $name, 'municipality' => 'Visé', 'address_count' => $n]);
        }
        foreach ([
            ['Rue de Richelle', 'Richelle', 50],
            ['Rue du Pont', 'Visé', 80],
            ['Pont de Wandre', 'Visé', 10],
            ['Féronstrée', 'Visé', 300],
            ['Rue Dupont', 'Lixhe', 20],
            ['Rue 100%', 'Visé', 1],
        ] as [$name, $loc, $n]) {
            $this->db->insert('geo_streets', ['postal_code' => '9999', 'name' => $name, 'locality' => $loc, 'address_count' => $n]);
        }
        $this->dir = new AddressDirectory($this->db);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->run("DELETE FROM geo_streets WHERE postal_code = '9999'");
            $this->db->run("DELETE FROM geo_localities WHERE postal_code = '9999'");
        }
    }

    public function testLocalitiesComeMainOneFirst(): void
    {
        self::assertSame(['Visé', 'Lixhe', 'Richelle'], $this->dir->localities('9999'));
        self::assertSame([], $this->dir->localities('0000'));
        self::assertSame([], $this->dir->localities('abc'));
    }

    public function testStreetsIgnoreAccentsAndCaseAndRankWordStartsFirst(): void
    {
        self::assertSame([['name' => 'Féronstrée', 'locality' => 'Visé']], $this->dir->streets('9999', 'FERON'));

        // « pont » : début de nom, puis début de mot, puis au milieu d'un mot.
        $names = array_column($this->dir->streets('9999', 'pont'), 'name');
        self::assertSame(['Pont de Wandre', 'Rue du Pont', 'Rue Dupont'], $names);
    }

    public function testShortOrSpecialQueriesAreSafe(): void
    {
        self::assertSame([], $this->dir->streets('9999', 'r'));
        self::assertSame([], $this->dir->streets('99', 'rue'));
        // « % » est cherché tel quel, pas comme joker.
        self::assertSame(['Rue 100%'], array_column($this->dir->streets('9999', '0%'), 'name'));
    }
}
