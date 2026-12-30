<?php

declare(strict_types=1);

namespace Keepnew\Travel;

use Keepnew\Core\Database;
use Keepnew\Geo\NominatimGeocoder;

/**
 * Ce qu'il faut savoir d'un technicien pour compter ses trajets : son domicile
 * exact, si on les compte, et s'il conduit. Chaque réponse porte sa date, pour
 * qu'un déménagement ou un changement de rôle ne touche pas les mois passés.
 */
final class TravelProfiles
{
    /** Date de la toute première réponse : elle vaut aussi pour les jours d'avant. */
    public const ALWAYS = '2000-01-01';

    public function __construct(
        private readonly Database $db,
        private readonly ?NominatimGeocoder $geocoder = null,
    ) {
    }

    /** @return array<int, list<array<string, mixed>>> par technicien, du plus ancien au plus récent */
    public function homes(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT * FROM technician_homes ORDER BY technician_id, valid_from') as $h) {
            $out[(int) $h['technician_id']][] = $h;
        }

        return $out;
    }

    /** @return array<string, mixed>|null domicile actuel */
    public function home(int $techId): ?array
    {
        return $this->db->selectOne('SELECT * FROM technician_homes WHERE technician_id = :t ORDER BY valid_from DESC LIMIT 1', ['t' => $techId]);
    }

    /**
     * La ligne qui vaut ce jour-là : la dernière commencée, sinon la première.
     *
     * @param list<array<string, mixed>> $rows triées par valid_from
     * @return array<string, mixed>|null
     */
    public static function on(array $rows, string $date): ?array
    {
        $found = $rows[0] ?? null;
        foreach ($rows as $r) {
            if ((string) $r['valid_from'] <= $date) {
                $found = $r;
            }
        }

        return $found;
    }

    /**
     * Enregistre l'adresse du domicile et la cherche sur la carte.
     *
     * @param array{street:string, number:string, postal:string, city:string} $address
     * @param string $since jour du déménagement ; '' = correction, tous les trajets sont recalculés
     * @param array{0:float, 1:float}|null $point position donnée à la main
     * @return array<string, mixed>|null le domicile enregistré ; null = rien à enregistrer
     */
    public function saveHome(int $techId, array $address, string $since = '', ?array $point = null): ?array
    {
        if ($address['street'] === '' || $address['number'] === '') {
            return null;
        }
        $current = $this->home($techId);
        $same = $current !== null && [$current['street'], $current['number'], $current['postal_code'], $current['city']]
            === [$address['street'], $address['number'], $address['postal'], $address['city']];
        if ($same && $point === null && $current['lat'] !== null) {
            return $current;
        }
        $exact = $point !== null;
        if ($point === null) {
            try {
                $found = $this->geocoder?->locate($address['street'], $address['number'], $address['postal'], $address['city']);
            } catch (\Throwable) {
                $found = null;
            }
            [$point, $exact] = $found !== null ? [[$found['lat'], $found['lng']], $found['exact']] : [null, false];
        }
        $row = [
            'street' => $address['street'], 'number' => $address['number'], 'postal_code' => $address['postal'], 'city' => $address['city'],
            'lat' => $point[0] ?? null, 'lng' => $point[1] ?? null, 'is_exact' => $exact ? 1 : 0,
        ];
        $this->db->transaction(function () use ($techId, $current, $same, $since, $row): void {
            if ($current !== null && ($same || $since === '')) {
                $this->db->run(
                    'UPDATE technician_homes SET street = :street, number = :number, postal_code = :postal_code, city = :city, lat = :lat, lng = :lng, is_exact = :is_exact WHERE id = :id',
                    $row + ['id' => (int) $current['id']],
                );

                return;
            }
            $from = $current === null ? self::ALWAYS : $since;
            // Une date plus ancienne que la précédente la remplace.
            $this->db->run('DELETE FROM technician_homes WHERE technician_id = :t AND valid_from >= :f', ['t' => $techId, 'f' => $from]);
            $this->db->insert('technician_homes', ['technician_id' => $techId, 'valid_from' => $from] + $row);
        });

        return $this->home($techId);
    }

    /** @return array<int, list<array<string, mixed>>> par technicien, du plus ancien au plus récent */
    public function settings(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT * FROM technician_travel ORDER BY technician_id, valid_from') as $r) {
            $out[(int) $r['technician_id']][] = $r;
        }

        return $out;
    }

    /**
     * Trajets comptés, et au volant ou passager, pour un mois.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{paid:bool, role:string}
     */
    public static function settingFor(array $rows, string $month): array
    {
        $r = self::on($rows, $month . '-01');

        return ['paid' => (int) ($r['is_paid'] ?? 1) === 1, 'role' => (string) ($r['role'] ?? 'driver')];
    }

    /** @return array{paid:bool, role:string} réponse la plus récente */
    public function setting(int $techId): array
    {
        return self::settingFor($this->db->select('SELECT * FROM technician_travel WHERE technician_id = :t ORDER BY valid_from', ['t' => $techId]), '9999-12');
    }

    /** @param string $month AAAA-MM à partir duquel ça vaut ; '' = depuis toujours */
    public function saveSetting(int $techId, bool $paid, string $role, string $month = ''): void
    {
        $from = $month === '' ? self::ALWAYS : $month . '-01';
        $this->db->transaction(function () use ($techId, $paid, $role, $from): void {
            // La réponse d'avant doit exister, sinon la nouvelle vaudrait aussi pour le passé.
            if ($from !== self::ALWAYS && $this->db->scalar('SELECT 1 FROM technician_travel WHERE technician_id = :t LIMIT 1', ['t' => $techId]) === null) {
                $this->db->insert('technician_travel', ['technician_id' => $techId, 'valid_from' => self::ALWAYS, 'is_paid' => 1, 'role' => 'driver']);
            }
            $this->db->run('DELETE FROM technician_travel WHERE technician_id = :t AND valid_from >= :f', ['t' => $techId, 'f' => $from]);
            $this->db->run(
                'INSERT INTO technician_travel (technician_id, valid_from, is_paid, role) VALUES (:t, :f, :p, :r)',
                ['t' => $techId, 'f' => $from, 'p' => $paid ? 1 : 0, 'r' => $role === 'passenger' ? 'passenger' : 'driver'],
            );
        });
    }
}
