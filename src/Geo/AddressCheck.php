<?php

declare(strict_types=1);

namespace Keepnew\Geo;

use Keepnew\Core\Database;
use Keepnew\Support\SchemaStatus;

/**
 * Recontrôle, une seule fois, les positions enregistrées avant que la
 * recherche d'adresse ne vérifie la commune. Celles qui sont ailleurs que dans
 * leur rue sont remises au milieu de la bonne rue, d'après le registre
 * officiel : aucun service n'est appelé. Le texte de l'adresse ne change pas.
 */
final class AddressCheck
{
    /** Adresses relues par passage (une demi-seconde environ). */
    private const BATCH = 5000;

    /** Au-delà de la rue plus un kilomètre, la position est fausse à coup sûr. */
    private const MARGIN_M = 1000;

    private const TABLES = ['technician_homes', 'addresses'];

    public function __construct(
        private readonly Database $db,
        private readonly StreetPoints $streets,
    ) {
    }

    /** @return array{checked:int, moved:int}|null null = tout a déjà été contrôlé */
    public function run(): ?array
    {
        $checked = $moved = 0;
        foreach (self::TABLES as $table) {
            if (!$this->streets->ready() || !SchemaStatus::hasColumn($this->db, $table, 'lat')) {
                continue;
            }
            $setting = 'geo.checked.' . $table;
            $rows = $this->db->select(
                "SELECT * FROM {$table} WHERE id > :id AND lat IS NOT NULL ORDER BY id LIMIT " . self::BATCH,
                ['id' => (int) $this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $setting])],
            );
            if ($rows === []) {
                continue;
            }
            foreach ($rows as $a) {
                if ($a['lat'] !== null && $a['lng'] !== null
                    && $this->streets->fits(trim((string) $a['postal_code']), (string) $a['street'], (float) $a['lat'], (float) $a['lng'], self::MARGIN_M) === false) {
                    $this->move($table, $a);
                    $moved++;
                }
            }
            $checked += count($rows);
            $this->db->run(
                "INSERT INTO settings (`key`, `value`, value_type, `group`, label) VALUES (:k, :v, 'int', 'system', 'Adresses : dernière position contrôlée')
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
                ['k' => $setting, 'v' => (string) $rows[count($rows) - 1]['id']],
            );
        }

        return $checked > 0 ? ['checked' => $checked, 'moved' => $moved] : null;
    }

    /** @param array<string, mixed> $a */
    private function move(string $table, array $a): void
    {
        // Rue inconnue du registre : pas de position plutôt qu'une fausse, elle
        // sera cherchée sur la carte au besoin.
        $new = $this->streets->street(trim((string) $a['postal_code']), (string) $a['street']);
        $to = ['la' => $new['lat'] ?? null, 'ln' => $new['lng'] ?? null];
        $home = $table === 'technician_homes';
        $this->db->run("UPDATE {$table} SET lat = :la, lng = :ln" . ($home ? ', is_exact = 0' : '') . ' WHERE id = :id', $to + ['id' => (int) $a['id']]);
        if ($home) {
            // Le planning part de la copie gardée sur la fiche du technicien.
            $this->db->run(
                'UPDATE technicians SET home_lat = :la, home_lng = :ln WHERE id = :t AND ABS(home_lat - :ola) < 0.00001 AND ABS(home_lng - :oln) < 0.00001',
                $to + ['t' => (int) $a['technician_id'], 'ola' => (float) $a['lat'], 'oln' => (float) $a['lng']],
            );
        }
    }
}
