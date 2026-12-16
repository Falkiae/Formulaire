<?php

declare(strict_types=1);

namespace Keepnew\Zone;

use Keepnew\Core\Database;

/**
 * Accès en lecture et écriture aux zones de service (chalandise) et à leurs
 * sous-ressources : codes postaux, règles tarifaires, techniciens couvrants.
 *
 * Ces tables (service_zones, zone_postal_codes, zone_pricing_modifiers,
 * technician_zones) étaient jusqu'ici seulement lues par ZoneResolver
 * (src/Availability) via AvailabilityRepository::zones(). Ce repository
 * fournit l'écriture pour l'administration — la logique de résolution
 * (ZoneResolver) n'est pas modifiée.
 *
 * L'UI n'expose que les types 'radius' et 'postal_codes' (le type 'polygon'
 * reste supporté par le schéma et le moteur, simplement pas géré ici).
 */
final class ZoneRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    // --- Zones -------------------------------------------------------------

    /**
     * Zones avec un résumé (nb de codes postaux, nb de techniciens couvrants).
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->select(
            'SELECT z.*,
                    (SELECT COUNT(*) FROM zone_postal_codes zp WHERE zp.zone_id = z.id) AS postal_count,
                    (SELECT COUNT(*) FROM technician_zones tz WHERE tz.zone_id = z.id) AS technician_count
               FROM service_zones z
              ORDER BY z.priority, z.name',
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->selectOne('SELECT * FROM service_zones WHERE id = :id', ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        return $this->db->insert('service_zones', $this->columns($data));
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $cols = $this->columns($data);
        $set = implode(', ', array_map(static fn (string $c): string => "$c = :$c", array_keys($cols)));
        $cols['id'] = $id;
        $this->db->run("UPDATE service_zones SET $set WHERE id = :id", $cols);
    }

    public function delete(int $id): void
    {
        // ON DELETE CASCADE nettoie zone_postal_codes / zone_pricing_modifiers /
        // technician_zones ; aucune commande ne référence zone_id.
        $this->db->run('DELETE FROM service_zones WHERE id = :id', ['id' => $id]);
    }

    /**
     * Normalise le sous-ensemble de colonnes autorisées en écriture.
     * L'UI ne propose que 'postal_codes' — le type 'radius' ne peut jamais
     * matcher en pratique (le code postal saisi par le client n'est converti
     * en coordonnées GPS nulle part dans le tunnel public, voir ZoneResolver)
     * et 'polygon' reste possible en base mais n'est pas piloté depuis cette
     * interface. On force donc systématiquement 'postal_codes' ici, quelle
     * que soit la valeur envoyée, pour ne jamais créer/laisser dériver une
     * zone silencieusement inopérante.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function columns(array $data): array
    {
        return [
            'name' => (string) ($data['name'] ?? ''),
            'zone_type' => 'postal_codes',
            'center_lat' => null,
            'center_lng' => null,
            'radius_km' => null,
            'priority' => (int) ($data['priority'] ?? 100),
            'is_active' => ($data['is_active'] ?? false) ? 1 : 0,
        ];
    }

    // --- Codes postaux -------------------------------------------------------

    /**
     * @return list<string>
     */
    public function postalCodesFor(int $zoneId): array
    {
        $rows = $this->db->select(
            'SELECT postal_code FROM zone_postal_codes WHERE zone_id = :z ORDER BY postal_code',
            ['z' => $zoneId],
        );

        return array_map(static fn (array $r): string => (string) $r['postal_code'], $rows);
    }

    /**
     * Remplace l'ensemble des codes postaux d'une zone.
     *
     * @param list<string> $postalCodes
     */
    public function syncPostalCodes(int $zoneId, array $postalCodes): void
    {
        $codes = array_values(array_unique(array_filter(array_map(
            static fn (string $c): string => trim($c),
            $postalCodes,
        ), static fn (string $c): bool => $c !== '')));

        $this->db->transaction(function (Database $db) use ($zoneId, $codes): void {
            $db->run('DELETE FROM zone_postal_codes WHERE zone_id = :z', ['z' => $zoneId]);
            foreach ($codes as $code) {
                $db->run(
                    'INSERT INTO zone_postal_codes (zone_id, postal_code) VALUES (:z, :c)',
                    ['z' => $zoneId, 'c' => $code],
                );
            }
        });
    }

    // --- Règles tarifaires (modificateurs) ------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function modifiersFor(int $zoneId): array
    {
        return $this->db->select(
            'SELECT * FROM zone_pricing_modifiers WHERE zone_id = :z ORDER BY id',
            ['z' => $zoneId],
        );
    }

    public function addModifier(int $zoneId, string $type, ?string $calcType, ?int $calcValue, string $label): void
    {
        $this->db->insert('zone_pricing_modifiers', [
            'zone_id' => $zoneId,
            'modifier_type' => in_array($type, ['refuse', 'surcharge', 'discount'], true) ? $type : 'refuse',
            'calc_type' => in_array($calcType, ['fixed', 'percent'], true) ? $calcType : null,
            'calc_value' => $calcValue,
            'label' => $label !== '' ? $label : null,
        ]);
    }

    public function deleteModifier(int $id, int $zoneId): void
    {
        $this->db->run(
            'DELETE FROM zone_pricing_modifiers WHERE id = :id AND zone_id = :z',
            ['id' => $id, 'z' => $zoneId],
        );
    }

    // --- Techniciens couvrant la zone -----------------------------------------

    /**
     * @return list<int>
     */
    public function technicianIdsFor(int $zoneId): array
    {
        $rows = $this->db->select(
            'SELECT technician_id FROM technician_zones WHERE zone_id = :z',
            ['z' => $zoneId],
        );

        return array_map(static fn (array $r): int => (int) $r['technician_id'], $rows);
    }

    /**
     * Remplace l'ensemble des techniciens couvrant une zone.
     *
     * @param list<int> $technicianIds
     */
    public function syncTechnicians(int $zoneId, array $technicianIds): void
    {
        $this->db->transaction(function (Database $db) use ($zoneId, $technicianIds): void {
            $db->run('DELETE FROM technician_zones WHERE zone_id = :z', ['z' => $zoneId]);
            foreach (array_unique($technicianIds) as $techId) {
                $db->run(
                    'INSERT INTO technician_zones (technician_id, zone_id) VALUES (:t, :z)',
                    ['t' => (int) $techId, 'z' => $zoneId],
                );
            }
        });
    }

    /**
     * Techniciens actifs (pour la checklist de couverture d'une zone).
     *
     * @return list<array<string, mixed>>
     */
    public function activeTechnicians(): array
    {
        return $this->db->select(
            "SELECT id, first_name, last_name FROM technicians WHERE is_active = 1 ORDER BY last_name, first_name",
        );
    }

    // --- Vue d'ensemble (page Zones) --------------------------------------------

    /**
     * Zones avec leurs règles, leurs techniciens et un aperçu des codes postaux
     * (avec le nom de la localité quand les adresses BeST sont importées).
     *
     * @return list<array<string, mixed>>
     */
    public function overview(): array
    {
        $zones = $this->all();
        foreach ($zones as &$z) {
            $id = (int) $z['id'];
            $z['modifiers'] = $this->modifiersFor($id);
            $z['technicians'] = $this->db->select(
                'SELECT t.id, t.first_name, t.last_name FROM technician_zones tz
                   JOIN technicians t ON t.id = tz.technician_id AND t.is_active = 1
                  WHERE tz.zone_id = :z ORDER BY t.first_name',
                ['z' => $id],
            );
            $codes = array_slice($this->postalCodesFor($id), 0, 5);
            $z['preview'] = $this->withLocalities($codes);
        }

        return $zones;
    }

    /**
     * @param list<string> $codes
     * @return list<array{code:string, name:?string}>
     */
    public function withLocalities(array $codes): array
    {
        $names = [];
        if ($codes !== []) {
            try {
                $in = implode(',', array_map(static fn (int $k): string => ':c' . $k, array_keys($codes)));
                $params = [];
                foreach ($codes as $k => $c) {
                    $params['c' . $k] = $c;
                }
                foreach ($this->db->select(
                    "SELECT postal_code, name FROM geo_localities WHERE postal_code IN ($in) ORDER BY address_count DESC",
                    $params,
                ) as $r) {
                    $names[(string) $r['postal_code']] ??= (string) $r['name'];
                }
            } catch (\Throwable) {
                // Adresses BeST pas importées : codes seuls.
            }
        }

        return array_map(static fn (string $c): array => ['code' => $c, 'name' => $names[$c] ?? null], $codes);
    }

    /**
     * Codes postaux connus (adresses BeST) entre deux bornes, pour saisir une
     * plage « 4000-4999 » d'un coup. Liste vide si les adresses ne sont pas importées.
     *
     * @return list<string>
     */
    public function knownPostalCodesBetween(string $from, string $to): array
    {
        try {
            $rows = $this->db->select(
                'SELECT DISTINCT postal_code FROM geo_localities WHERE postal_code BETWEEN :a AND :b ORDER BY postal_code',
                ['a' => $from, 'b' => $to],
            );
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (array $r): string => (string) $r['postal_code'], $rows);
    }

    /**
     * Zones actives qui contiennent un code postal, avec leurs règles et
     * techniciens : répond à « que se passe-t-il pour un client de 4600 ? ».
     *
     * @return list<array<string, mixed>>
     */
    public function zonesForPostal(string $postal): array
    {
        $zones = $this->db->select(
            'SELECT z.* FROM service_zones z
               JOIN zone_postal_codes zp ON zp.zone_id = z.id AND zp.postal_code = :p
              WHERE z.is_active = 1 ORDER BY z.priority, z.name',
            ['p' => $postal],
        );
        foreach ($zones as &$z) {
            $z['modifiers'] = $this->modifiersFor((int) $z['id']);
            $z['technicians'] = $this->db->select(
                'SELECT t.first_name, t.last_name FROM technician_zones tz
                   JOIN technicians t ON t.id = tz.technician_id AND t.is_active = 1
                  WHERE tz.zone_id = :z ORDER BY t.first_name',
                ['z' => (int) $z['id']],
            );
        }

        return $zones;
    }

    /**
     * Règle de déplacement simple de la zone : offert, supplément fixe ou
     * refus. Remplace les règles « supplément fixe » et « refus » existantes ;
     * les remises et les pourcentages éventuels sont gardés tels quels.
     */
    public function setTravelRule(int $zoneId, string $rule, int $amountCents): void
    {
        $this->db->transaction(function (Database $db) use ($zoneId, $rule, $amountCents): void {
            $db->run(
                "DELETE FROM zone_pricing_modifiers
                  WHERE zone_id = :z AND (modifier_type = 'refuse' OR (modifier_type = 'surcharge' AND calc_type = 'fixed'))",
                ['z' => $zoneId],
            );
            if ($rule === 'refuse') {
                $db->insert('zone_pricing_modifiers', ['zone_id' => $zoneId, 'modifier_type' => 'refuse', 'label' => 'Zone non desservie']);
            } elseif ($rule === 'surcharge' && $amountCents > 0) {
                $db->insert('zone_pricing_modifiers', [
                    'zone_id' => $zoneId, 'modifier_type' => 'surcharge', 'calc_type' => 'fixed',
                    'calc_value' => $amountCents, 'label' => 'Supplément déplacement',
                ]);
            }
        });
    }
}
