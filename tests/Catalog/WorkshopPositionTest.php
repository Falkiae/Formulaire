<?php

declare(strict_types=1);

namespace Keepnew\Tests\Catalog;

use Keepnew\Catalog\KeepnewCatalogue;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/** L'atelier est à sa vraie adresse, pas au centre de Visé. */
final class WorkshopPositionTest extends TestCase
{
    use Sandbox;

    public function testTheMigrationMovesOnlyTheViseWorkshop(): void
    {
        $db = $this->sandbox();
        $row = static fn (string $slug, string $street, string $postal): array => [
            'name' => $slug, 'slug' => $slug, 'address_line' => $street, 'postal_code' => $postal, 'city' => 'Ville', 'lat' => 50.7375, 'lng' => 5.699,
        ];
        $w = KeepnewCatalogue::definition()['workshop'];
        $vise = $db->insert('locations', $row('t-vise', $w['address_line'], $w['postal_code']));
        $others = [
            $db->insert('locations', $row('t-rue', 'Rue Haute 24', '4600')),
            $db->insert('locations', $row('t-ailleurs', 'Rue des Cyclistes Frontières 24', '4852')),
        ];
        $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(dirname(__DIR__, 2) . '/database/migrations/043_position_atelier.sql'));
        foreach ([1, 2] as $_) { // rejouable
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $q) {
                $db->run($q);
            }
        }
        $at = static fn (int $id): array => array_map('floatval', array_values((array) $db->selectOne('SELECT lat, lng FROM locations WHERE id = :id', ['id' => $id])));
        self::assertEqualsWithDelta([$w['lat'], $w['lng']], $at($vise), 0.0000001, 'même position que l\'import du catalogue');
        foreach ($others as $id) {
            self::assertEqualsWithDelta([50.7375, 5.699], $at($id), 0.0000001);
        }
    }
}
