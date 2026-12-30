<?php

declare(strict_types=1);

namespace Keepnew\Travel;

use Keepnew\Core\Database;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Rug\RugService;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * Les trajets d'un mois : domicile → chantiers → domicile, jour par jour.
 *
 * Seul ce qui a été fait compte : prestations terminées (à domicile ou à
 * l'atelier) et tapis pris ou rendus chez un client, dans l'ordre réel. Deux
 * arrêts de suite à la même adresse n'en font qu'un. Les kilomètres sont en
 * dixièmes, les montants en unités (voir TravelRates).
 */
final class TravelMonth
{
    /** Adresses cherchées sur la carte par affichage (1 par seconde, règle d'OpenStreetMap). */
    private const MAX_LOOKUPS = 4;

    /** @var list<string> adresses introuvables, à ne pas rechercher à chaque affichage */
    private array $notFound = [];

    public function __construct(
        private readonly Database $db,
        private readonly RoadDistances $roads,
        private readonly TravelRates $rates,
        private readonly TravelProfiles $profiles,
        private readonly ?NominatimGeocoder $geocoder = null,
        private readonly int $lookupPauseMs = 1000,
    ) {
    }

    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'travel_distances', 'pair_key');
    }

    /** @return list<string> */
    public function notFound(): array
    {
        return $this->notFound;
    }

    /**
     * @param string $month AAAA-MM
     * @param bool $call false : n'appelle aucun service, montre ce qui est connu
     * @param list<string> $skip adresses déjà cherchées sans succès
     * @return array{month:string, rates:array<string, mixed>, problem:?string, left:int, techs:list<array<string, mixed>>}
     */
    public function month(string $month, bool $call = true, array $skip = []): array
    {
        $rates = $this->rates->forMonth($month);
        $first = $month . '-01';
        $last = (new \DateTimeImmutable($first))->format('Y-m-t');
        $stops = $this->stops($first, $last);
        if ($call) {
            $stops = $this->locate($stops, $skip);
        }
        $homes = $this->profiles->homes();
        $settings = $this->profiles->settings();
        $fixes = [];
        foreach ($this->db->select('SELECT * FROM travel_fixes WHERE work_date BETWEEN :f AND :t', ['f' => $first, 't' => $last]) as $f) {
            $fixes[(int) $f['technician_id']][$f['work_date']][$f['from_key'] . '>' . $f['to_key']] = (int) round((float) $f['km'] * 10);
        }

        // Tous les trajets du mois d'abord : les distances se demandent ensemble.
        $techs = $pairs = [];
        foreach ($this->db->select('SELECT id, first_name, last_name, is_active FROM technicians ORDER BY first_name, last_name, id') as $t) {
            $id = (int) $t['id'];
            $setting = TravelProfiles::settingFor($settings[$id] ?? [], $month);
            if (!$setting['paid'] || ((int) $t['is_active'] !== 1 && !isset($stops[$id]))) {
                continue;
            }
            $days = [];
            foreach ($stops[$id] ?? [] as $date => $list) {
                $home = TravelProfiles::on($homes[$id] ?? [], $date);
                $homePlace = ['key' => 'home', 'point' => $home !== null && $home['lat'] !== null ? [(float) $home['lat'], (float) $home['lng']] : null];
                $path = [$homePlace, ...$list, $homePlace];
                $legs = [];
                for ($i = 1, $n = count($path); $i < $n; $i++) {
                    [$a, $b] = [$path[$i - 1], $path[$i]];
                    $pair = $a['point'] !== null && $b['point'] !== null ? [$a['point'], $b['point']] : null;
                    if ($pair !== null) {
                        $pairs[] = $pair;
                    }
                    $legs[] = ['from' => $a['key'], 'to' => $b['key'], 'home' => $i === 1 || $i === $n - 1, 'pair' => $pair,
                        'fix' => $fixes[$id][$date][$a['key'] . '>' . $b['key']] ?? null];
                }
                $days[$date] = ['date' => $date, 'stops' => $list, 'legs' => $legs, 'has_home' => $homePlace['point'] !== null];
            }
            $today = TravelProfiles::on($homes[$id] ?? [], $last);
            $techs[] = [
                'id' => $id,
                'name' => trim($t['first_name'] . ' ' . $t['last_name']),
                'short' => trim($t['first_name'] . ' ' . ((string) $t['last_name'] !== '' ? mb_substr((string) $t['last_name'], 0, 1) . '.' : '')),
                'role' => $setting['role'],
                'has_home' => $today !== null && $today['lat'] !== null,
                'days' => $days,
            ];
        }

        $metres = $this->roads->measure($pairs, $call);
        foreach ($techs as &$t) {
            $t = $this->count($t, $metres, $rates);
        }

        return ['month' => $month, 'rates' => $rates, 'problem' => $this->roads->problem(), 'left' => $this->roads->left(), 'techs' => $techs];
    }

    /**
     * Montants d'un technicien : kilomètres retenus, trajets à compléter, totaux.
     *
     * @param array<string, mixed> $t
     * @param array<string, int> $metres
     * @param array<string, mixed> $rates
     * @return array<string, mixed>
     */
    private function count(array $t, array $metres, array $rates): array
    {
        $rate = $t['role'] === 'passenger' ? $rates['passenger'] : $rates['driver'];
        $sum = ['home_km' => 0, 'home_units' => 0, 'site_km' => 0, 'site_units' => 0, 'site_n' => 0, 'missing' => 0];
        $max = 0;
        foreach ($t['days'] as &$d) {
            $day = array_fill_keys(array_keys($sum), 0);
            foreach ($d['legs'] as $i => &$leg) {
                $m = $leg['pair'] !== null ? ($metres[RoadDistances::key(...$leg['pair'])] ?? null) : null;
                $leg['auto'] = $m !== null ? (int) round($m / 100) : null;
                $leg['km'] = $leg['fix'] ?? $leg['auto'];
                // Pas de numéro : la distance vaut pour le milieu de la rue.
                $leg['check'] = $leg['fix'] === null && $leg['km'] !== null && isset($d['stops'][$i]) && !$d['stops'][$i]['complete'];
                $leg['units'] = 0;
                if ($leg['km'] === null) {
                    $day['missing']++;
                } elseif ($leg['home']) {
                    $leg['units'] = TravelRates::home($leg['km'], $rate);
                    $day['home_km'] += $leg['km'];
                    $day['home_units'] += $leg['units'];
                } else {
                    $leg['units'] = TravelRates::between($leg['km'], $rates['between'], $rates['min_cents']);
                    $day['site_km'] += $leg['km'];
                    $day['site_units'] += $leg['units'];
                    $day['site_n'] += $leg['km'] > 10 ? 1 : 0;
                }
                unset($leg['pair']);
            }
            unset($leg);
            $d += $day;
            foreach ($day as $k => $v) {
                $sum[$k] += $v;
            }
            $max = max($max, count($d['stops']));
        }
        unset($d);

        return $t + $sum + [
            'rate' => $rate,
            'max_stops' => $max,
            'home_cents' => TravelRates::cents($sum['home_units']),
            'site_cents' => TravelRates::cents($sum['site_units']),
        ];
    }

    /**
     * Arrêts faits, par technicien puis par jour (heure belge), dans l'ordre.
     *
     * @return array<int, array<string, list<array<string, mixed>>>>
     */
    private function stops(string $first, string $last): array
    {
        $bounds = [
            'f' => Clock::fromDisplay($first . ' 00:00:00')->format('Y-m-d H:i:s'),
            't' => Clock::fromDisplay($last . ' 23:59:59')->format('Y-m-d H:i:s'),
        ];
        $place = "a.id AS address_id, a.street, a.number, a.postal_code, a.city, a.lat, a.lng";
        $rugs = RugService::enabled($this->db);
        $raw = [];
        foreach ($this->db->select(
            "SELECT j.technician_id, j.mode, j.scheduled_start, {$place},
                    l.id AS location_id, l.name AS l_name, l.address_line, l.postal_code AS l_postal, l.city AS l_city, l.lat AS l_lat, l.lng AS l_lng,
                    (SELECT MIN(s.occurred_at) FROM time_entries s WHERE s.job_id = j.id AND s.entry_type = 'start'
                        AND NOT EXISTS (SELECT 1 FROM time_entries x WHERE x.corrects_id = s.id)) AS started_at,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.job_id = j.id) AS services
               FROM jobs j
               LEFT JOIN addresses a ON a.id = j.address_id
               LEFT JOIN locations l ON l.id = j.location_id
              WHERE j.status = 'completed' AND j.technician_id IS NOT NULL AND j.scheduled_start BETWEEN :f AND :t"
              // Prestation créée pour encaisser des tapis : le passage est déjà compté par rug_events.
              . ($rugs ? ' AND NOT EXISTS (SELECT 1 FROM rug_orders o WHERE o.booking_id = j.booking_id)' : ''),
            $bounds,
        ) as $j) {
            $date = self::local((string) $j['scheduled_start'], 'Y-m-d');
            // L'ordre réel vient du chrono, s'il a démarré ce jour-là.
            $at = $j['started_at'] !== null && self::local((string) $j['started_at'], 'Y-m-d') === $date ? (string) $j['started_at'] : (string) $j['scheduled_start'];
            $raw[(int) $j['technician_id']][$date][] = [$at, ($j['mode'] === 'workshop' ? self::workshop($j) : self::address($j))
                + ['services' => trim((string) ($j['services'] ?? '')) ?: 'Prestation']];
        }
        if ($rugs) {
            foreach ($this->db->select(
                // L'heure vient du tapis ou de la commande (UTC), pas du journal (heure du serveur MySQL).
                "SELECT x.technician_id, x.kind, MIN(x.at) AS at, {$place}
                   FROM (SELECT e.technician_id, e.kind, e.order_id, o.address_id, COALESCE(IF(e.kind = 'returned', o.returned_at, r.collected_at), e.created_at) AS at
                           FROM rug_events e JOIN rug_orders o ON o.id = e.order_id LEFT JOIN rugs r ON r.id = e.rug_id
                          WHERE e.kind IN ('collected', 'returned') AND e.technician_id IS NOT NULL AND o.mode = 'home') x
                   LEFT JOIN addresses a ON a.id = x.address_id
                  WHERE x.at BETWEEN :f AND :t
                  GROUP BY x.technician_id, x.kind, x.order_id, DATE(x.at), a.id, a.street, a.number, a.postal_code, a.city, a.lat, a.lng",
                $bounds,
            ) as $e) {
                $raw[(int) $e['technician_id']][self::local((string) $e['at'], 'Y-m-d')][] = [(string) $e['at'], self::address($e)
                    + ['services' => $e['kind'] === 'returned' ? 'Retour de tapis' : 'Enlèvement de tapis']];
            }
        }

        $out = [];
        foreach ($raw as $tech => $days) {
            ksort($days);
            foreach ($days as $date => $list) {
                usort($list, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                $merged = [];
                foreach ($list as [, $stop]) {
                    $prev = array_key_last($merged);
                    if ($prev !== null && ($merged[$prev]['key'] === $stop['key'] || $merged[$prev]['same'] === $stop['same'])) {
                        $merged[$prev]['services'] .= $merged[$prev]['services'] === $stop['services'] ? '' : ' + ' . $stop['services'];
                        $merged[$prev]['point'] ??= $stop['point'];
                        continue;
                    }
                    $merged[] = $stop;
                }
                $out[$tech][$date] = $merged;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function address(array $r): array
    {
        $number = trim((string) ($r['number'] ?? ''));
        $street = trim((string) ($r['street'] ?? ''));

        return [
            'key' => 'a' . (int) ($r['address_id'] ?? 0),
            'same' => mb_strtolower($street . '|' . $number . '|' . ($r['postal_code'] ?? '')),
            'label' => trim(trim($street . ' ' . $number) . ', ' . ($r['postal_code'] ?? '') . ' ' . ($r['city'] ?? ''), ' ,') ?: 'Adresse inconnue',
            'point' => ($r['lat'] ?? null) !== null && ($r['lng'] ?? null) !== null ? [(float) $r['lat'], (float) $r['lng']] : null,
            // Le numéro est parfois écrit dans la rue (« Rue Haute 12 »).
            'complete' => $number !== '' || preg_match('/\s\d+\s*[a-z]?$/iu', $street) === 1,
            'search' => [$street, $number, (string) ($r['postal_code'] ?? ''), (string) ($r['city'] ?? '')],
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function workshop(array $r): array
    {
        return [
            'key' => 'l' . (int) ($r['location_id'] ?? 0),
            'same' => 'atelier|' . (int) ($r['location_id'] ?? 0),
            'label' => implode(', ', array_filter([(string) ($r['l_name'] ?? 'Atelier'), trim((string) ($r['address_line'] ?? '')), trim(($r['l_postal'] ?? '') . ' ' . ($r['l_city'] ?? ''))])),
            'point' => ($r['l_lat'] ?? null) !== null && ($r['l_lng'] ?? null) !== null ? [(float) $r['l_lat'], (float) $r['l_lng']] : null,
            'complete' => true,
            'search' => [(string) ($r['address_line'] ?? ''), '', (string) ($r['l_postal'] ?? ''), (string) ($r['l_city'] ?? '')],
        ];
    }

    /**
     * Cherche sur la carte les adresses qui n'y sont pas encore, et les retient.
     *
     * @param array<int, array<string, list<array<string, mixed>>>> $stops
     * @param list<string> $skip
     * @return array<int, array<string, list<array<string, mixed>>>>
     */
    private function locate(array $stops, array $skip): array
    {
        $this->notFound = [];
        if ($this->geocoder === null) {
            return $stops;
        }
        $found = [];
        $tries = 0;
        foreach ($stops as &$days) {
            foreach ($days as &$list) {
                foreach ($list as &$s) {
                    if ($s['point'] !== null || in_array($s['key'], $skip, true) || in_array($s['key'], ['a0', 'l0'], true)) {
                        continue;
                    }
                    if (!array_key_exists($s['key'], $found)) {
                        if ($tries >= self::MAX_LOOKUPS) {
                            continue;
                        }
                        if ($tries++ > 0) {
                            usleep($this->lookupPauseMs * 1000);
                        }
                        try {
                            $p = $this->geocoder->geocode(...$s['search']);
                        } catch (\Throwable) {
                            $p = null;
                        }
                        $found[$s['key']] = $p !== null ? [$p['lat'], $p['lng']] : null;
                        if ($p === null) {
                            $this->notFound[] = $s['key'];
                        } else {
                            $this->db->run(
                                'UPDATE ' . ($s['key'][0] === 'l' ? 'locations' : 'addresses') . ' SET lat = :la, lng = :ln WHERE id = :id AND lat IS NULL',
                                ['la' => $p['lat'], 'ln' => $p['lng'], 'id' => (int) substr($s['key'], 1)],
                            );
                        }
                    }
                    $s['point'] = $found[$s['key']];
                }
            }
        }

        return $stops;
    }

    /** Corrige les kilomètres d'un trajet ; null = remettre le calcul. */
    public function fix(int $techId, string $date, string $from, string $to, ?int $km10, ?int $userId): void
    {
        $id = ['t' => $techId, 'd' => $date, 'f' => $from, 'o' => $to];
        if ($km10 === null) {
            $this->db->run('DELETE FROM travel_fixes WHERE technician_id = :t AND work_date = :d AND from_key = :f AND to_key = :o', $id);

            return;
        }
        $this->db->run(
            'INSERT INTO travel_fixes (technician_id, work_date, from_key, to_key, km, user_id, updated_at) VALUES (:t, :d, :f, :o, :k, :u, :n)
             ON DUPLICATE KEY UPDATE km = VALUES(km), user_id = VALUES(user_id), updated_at = VALUES(updated_at)',
            $id + ['k' => $km10 / 10, 'u' => $userId, 'n' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        );
    }

    private static function local(string $utc, string $format): string
    {
        return Clock::format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')), $format);
    }
}
