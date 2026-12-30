<?php

declare(strict_types=1);

namespace Keepnew\Travel;

use Keepnew\Core\Database;

/**
 * Tarifs des trajets (CP 121), chacun valable à partir d'un 1er du mois.
 *
 * Un mois passé garde les tarifs de son époque. Les montants se calculent en
 * entiers : kilomètres en dixièmes × tarif en dix-millièmes d'euro, soit des
 * cent-millièmes d'euro (« unités »), arrondis au cent une seule fois, au
 * total du mois.
 */
final class TravelRates
{
    /** Repris si la table est vide. */
    private const FALLBACK = ['valid_from' => '2026-07-01', 'driver_rate' => 0.1929, 'passenger_rate' => 0.0965, 'between_rate' => 0.1095, 'between_min' => 2.19];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array{valid_from:string, driver:int, passenger:int, between:int, min_cents:int}> du plus ancien au plus récent */
    public function all(): array
    {
        $rows = $this->db->select('SELECT * FROM travel_rates ORDER BY valid_from') ?: [self::FALLBACK];

        return array_map(static fn (array $r): array => [
            'valid_from' => (string) $r['valid_from'],
            'driver' => (int) round((float) $r['driver_rate'] * 10000),
            'passenger' => (int) round((float) $r['passenger_rate'] * 10000),
            'between' => (int) round((float) $r['between_rate'] * 10000),
            'min_cents' => (int) round((float) $r['between_min'] * 100),
        ], $rows);
    }

    /**
     * Tarifs d'un mois ; avant la première date connue, les plus anciens.
     *
     * @return array{valid_from:string, driver:int, passenger:int, between:int, min_cents:int}
     */
    public function forMonth(string $month): array
    {
        $all = $this->all();
        $rate = $all[0];
        foreach ($all as $r) {
            if ($r['valid_from'] <= $month . '-01') {
                $rate = $r;
            }
        }

        return $rate;
    }

    /** Enregistre les tarifs d'une date (remplace ceux de la même date). */
    public function save(string $from, int $driver, int $passenger, int $between, int $minCents): void
    {
        $this->db->run(
            'INSERT INTO travel_rates (valid_from, driver_rate, passenger_rate, between_rate, between_min) VALUES (:f, :d, :p, :b, :m)
             ON DUPLICATE KEY UPDATE driver_rate = VALUES(driver_rate), passenger_rate = VALUES(passenger_rate), between_rate = VALUES(between_rate), between_min = VALUES(between_min)',
            ['f' => $from, 'd' => $driver / 10000, 'p' => $passenger / 10000, 'b' => $between / 10000, 'm' => $minCents / 100],
        );
    }

    /** Retire des tarifs ; les derniers restants ne partent pas. */
    public function delete(string $from): bool
    {
        if (count($this->all()) < 2) {
            return false;
        }

        return $this->db->run('DELETE FROM travel_rates WHERE valid_from = :f', ['f' => $from])->rowCount() > 0;
    }

    /** Domicile ↔ chantier, en unités. */
    public static function home(int $km10, int $rate): int
    {
        return $km10 * $rate;
    }

    /** D'un chantier à l'autre, en unités : rien jusqu'à 1 km, puis le tarif avec un minimum par trajet. */
    public static function between(int $km10, int $rate, int $minCents): int
    {
        return $km10 > 10 ? max($km10 * $rate, $minCents * 1000) : 0;
    }

    /** Unités → cents. */
    public static function cents(int $units): int
    {
        return intdiv($units + 500, 1000);
    }

    /** 1929 → « 0,1929 » */
    public static function text(int $rate): string
    {
        return number_format($rate / 10000, 4, ',', '');
    }
}
