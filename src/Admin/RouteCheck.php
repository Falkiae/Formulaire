<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Database;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\GeoProviderInterface;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;
use Keepnew\Technician\TimeBlocks;
use Keepnew\Technician\WorkHours;

/**
 * La route entre deux rendez-vous d'un technicien.
 *
 * Pour un rendez-vous qu'on veut poser, dit ce qui occupe la journée du
 * technicien (rendez-vous à domicile, à l'atelier, tournées tapis), combien de
 * minutes de route il faut avant et après, si l'heure visée tient, et sinon
 * quelle est la première heure qui tient.
 *
 * Le planning affiche les mêmes règles pendant le glisser : la fonction
 * verdict() a sa jumelle dans public/assets/admin-planning.js. Toute règle
 * changée ici doit l'être là-bas.
 *
 * Les heures sont en minutes de la journée, heure belge.
 */
final class RouteCheck
{
    /** Les heures proposées tombent sur un quart d'heure, comme au planning. */
    public const SNAP = 15;

    /** Horaires supposés pour un technicien sans horaire dans sa fiche. */
    private const DEFAULT_HOURS = [480, 1080];

    /** @var array<string, int> */
    private array $memo = [];

    public function __construct(
        private readonly Database $db,
        private readonly GeoProviderInterface $geo,
    ) {
    }

    /**
     * Où se passe un rendez-vous : chez le client, ou à l'atelier.
     *
     * @return array{point:?GeoPoint, town:string, place:string}
     */
    public function placeOf(string $mode, ?int $addressId, ?int $locationId): array
    {
        $row = $mode === 'workshop'
            ? ($locationId !== null ? $this->db->selectOne('SELECT lat, lng, postal_code, city FROM locations WHERE id = :id', ['id' => $locationId]) : null)
            : ($addressId !== null ? $this->db->selectOne('SELECT lat, lng, postal_code, city FROM addresses WHERE id = :id', ['id' => $addressId]) : null);

        return self::place($row ?? [], $mode === 'workshop');
    }

    /**
     * Les journées des techniciens, vues depuis le lieu du rendez-vous à poser.
     *
     * @param array{point:?GeoPoint, town:string, place:string} $at
     * @param list<int> $techIds
     * @return array<int, array<string, array{blocks:list<array<string, mixed>>, windows:list<array{0:int, 1:int}>, from:int}>>
     */
    public function days(array $at, array $techIds, string $fromDate, string $toDate, int $exceptJobId): array
    {
        if ($techIds === []) {
            return [];
        }
        $now = Clock::toDisplay(Clock::nowUtc());
        $hours = (new WorkHours($this->db))->schedules($fromDate, $toDate, $techIds);
        $withHours = array_map('intval', array_column($this->db->select('SELECT DISTINCT technician_id FROM technician_availability'), 'technician_id'));
        $out = [];
        foreach ($techIds as $id) {
            foreach ($hours[$id] as $date => $h) {
                $out[$id][$date] = [
                    'blocks' => [],
                    'windows' => in_array($id, $withHours, true) ? $h['windows'] : [self::DEFAULT_HOURS],
                    // Aujourd'hui, on ne propose pas une heure déjà passée.
                    'from' => $date === $now->format('Y-m-d') ? (int) $now->format('H') * 60 + (int) $now->format('i') : 0,
                ];
            }
        }
        foreach ($this->occupied($techIds, $fromDate, $toDate, $exceptJobId) as [$tech, $date, $block, $point]) {
            if (!isset($out[$tech][$date])) {
                continue;
            }
            $block['in'] = $this->minutes($at['point'], $point);
            $block['out'] = $this->minutes($point, $at['point']);
            $out[$tech][$date]['blocks'][] = $block;
        }
        foreach ($out as &$dates) {
            foreach ($dates as &$day) {
                usort($day['blocks'], static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
            }
        }

        return $out;
    }

    /**
     * L'heure visée tient-elle ? `kind` :
     *  - ok      : oui ;
     *  - tight   : trop juste pour la route, une heure voisine suffit ;
     *  - noroom  : pas assez de place entre les deux rendez-vous voisins ;
     *  - busy    : déjà pris (rendez-vous, tournée ou temps bloqué).
     * `overlap` : deux rendez-vous se chevaucheraient, jamais permis.
     *
     * @param array{blocks:list<array<string, mixed>>, windows:list<array{0:int, 1:int}>, from:int} $day
     * @return array{kind:string, start:int, duration:int, before:int, after:int, late_in:int, late_out:int, missing:int, overlap:bool, prev:?array<string, mixed>, next:?array<string, mixed>, hit:?array<string, mixed>, suggest:?int}
     */
    public static function verdict(array $day, int $start, int $duration): array
    {
        $v = self::fit($day['blocks'], $start, $duration);
        if ($v['kind'] === 'ok') {
            return $v;
        }
        if ($v['kind'] === 'tight') {
            $v['suggest'] = $v['late_in'] > 0
                ? self::snapped($day, $duration, $v['prev']['end'] + $v['before'], 1)
                : self::snapped($day, $duration, $v['next']['start'] - $v['after'] - $duration, -1);
            if ($v['suggest'] !== null) {
                return $v;
            }
            $v['kind'] = 'noroom';
        }
        // Sinon, la place libre la plus proche dans les horaires du jour.
        foreach ($day['windows'] as [$a, $b]) {
            for ($s = (int) ceil(max($a, $day['from']) / self::SNAP) * self::SNAP; $s + $duration <= $b; $s += self::SNAP) {
                if (self::fit($day['blocks'], $s, $duration)['kind'] === 'ok'
                    && ($v['suggest'] === null || abs($s - $start) <= abs($v['suggest'] - $start))) {
                    $v['suggest'] = $s;
                }
            }
        }

        return $v;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @return array{kind:string, start:int, duration:int, before:int, after:int, late_in:int, late_out:int, missing:int, overlap:bool, prev:?array<string, mixed>, next:?array<string, mixed>, hit:?array<string, mixed>, suggest:?int}
     */
    private static function fit(array $blocks, int $start, int $duration): array
    {
        $end = $start + $duration;
        $prev = $next = $hit = null;
        foreach ($blocks as $b) {
            if ($b['kind'] === 'blocked') {
                // Du temps bloqué n'est nulle part : pas de route, mais rien par-dessus.
                $hit = $b['start'] < $end && $b['end'] > $start ? ($hit ?? $b) : $hit;
            } elseif ($b['start'] <= $start && $b['end'] > $start) {
                $hit ??= $b;
            } elseif ($b['end'] <= $start) {
                $prev = $prev === null || $b['end'] >= $prev['end'] ? $b : $prev;
            } else {
                $next ??= $b;
            }
        }
        $before = $prev['out'] ?? 0;
        $after = $next['in'] ?? 0;
        $lateIn = $prev !== null ? max(0, $prev['end'] + $before - $start) : 0;
        $lateOut = $next !== null ? max(0, $end + $after - $next['start']) : 0;
        $missing = $prev !== null && $next !== null
            ? max(0, $before + $duration + $after - ($next['start'] - $prev['end']))
            : 0;

        return [
            'kind' => match (true) {
                $hit !== null => 'busy',
                $lateIn + $lateOut === 0 => 'ok',
                $missing > 0 => 'noroom',
                default => 'tight',
            },
            'start' => $start, 'duration' => $duration, 'before' => $before, 'after' => $after,
            'late_in' => $lateIn, 'late_out' => $lateOut, 'missing' => $missing,
            'overlap' => $hit !== null || ($next !== null && $end > $next['start']),
            'prev' => $prev, 'next' => $next, 'hit' => $hit, 'suggest' => null,
        ];
    }

    /**
     * L'heure ronde la plus proche qui tient : au quart d'heure, sinon à 5
     * minutes, sinon à la minute. $way : 1 = plus tard, -1 = plus tôt.
     *
     * @param array{blocks:list<array<string, mixed>>, windows:list<array{0:int, 1:int}>, from:int} $day
     */
    private static function snapped(array $day, int $duration, int $minute, int $way): ?int
    {
        foreach ([self::SNAP, 5, 1] as $step) {
            $s = (int) ($way > 0 ? ceil($minute / $step) : floor($minute / $step)) * $step;
            if ($s >= $day['from'] && self::fit($day['blocks'], $s, $duration)['kind'] === 'ok') {
                return $s;
            }
        }

        return null;
    }

    /**
     * Ce qui occupe les journées : rendez-vous à venir ou en cours, tournées
     * tapis, temps bloqué. Mêmes règles que les créneaux proposés en ligne ; une tournée
     * terminée, ou fermée sans aucun client, laisse la place.
     *
     * @param list<int> $techIds
     * @return list<array{0:int, 1:string, 2:array<string, mixed>, 3:?GeoPoint}>
     */
    private function occupied(array $techIds, string $fromDate, string $toDate, int $exceptJobId): array
    {
        $in = implode(',', array_map('intval', $techIds));
        $out = [];
        $utc = new \DateTimeZone('UTC');
        foreach ($this->db->select(
            "SELECT j.id, j.technician_id, j.mode, j.scheduled_start, j.scheduled_end, j.active_duration_min,
                    COALESCE(a.lat, l.lat) AS lat, COALESCE(a.lng, l.lng) AS lng,
                    COALESCE(a.postal_code, l.postal_code) AS postal_code, COALESCE(a.city, l.city) AS city
               FROM jobs j
               LEFT JOIN addresses a ON a.id = j.address_id AND j.mode = 'onsite'
               LEFT JOIN locations l ON l.id = j.location_id AND j.mode = 'workshop'
              WHERE j.technician_id IN ({$in}) AND j.id <> :self
                AND j.status IN ('scheduled','en_route','in_progress')
                AND j.scheduled_start BETWEEN :f AND :t",
            [
                'self' => $exceptJobId,
                'f' => Clock::fromDisplay($fromDate . ' 00:00:00')->format('Y-m-d H:i:s'),
                't' => Clock::fromDisplay($toDate . ' 23:59:59')->format('Y-m-d H:i:s'),
            ],
        ) as $r) {
            $start = new \DateTimeImmutable((string) $r['scheduled_start'], $utc);
            $local = Clock::toDisplay($start);
            $from = (int) $local->format('H') * 60 + (int) $local->format('i');
            $length = $r['scheduled_end'] !== null
                ? intdiv((new \DateTimeImmutable((string) $r['scheduled_end'], $utc))->getTimestamp() - $start->getTimestamp(), 60)
                : (int) $r['active_duration_min'];
            $workshop = $r['mode'] === 'workshop';
            $p = self::place($r, $workshop);
            $out[] = [(int) $r['technician_id'], $local->format('Y-m-d'), [
                'kind' => $workshop ? 'workshop' : 'job',
                'start' => $from, 'end' => $from + max(1, $length),
                'town' => $p['town'], 'place' => $p['place'],
            ], $p['point']];
        }

        foreach ((new TimeBlocks($this->db))->occurrences($fromDate, $toDate, $techIds) as $o) {
            foreach (array_intersect($o['techs'], $techIds) as $id) {
                $out[] = [$id, $o['date'], [
                    'kind' => 'blocked', 'start' => $o['from'], 'end' => $o['to'], 'town' => '', 'place' => '', 'title' => $o['title'],
                ], null];
            }
        }

        if (!SchemaStatus::hasColumn($this->db, 'rug_tours', 'id')) {
            return $out;
        }
        $tours = $this->db->select(
            "SELECT t.technician_id, t.tour_date, t.window_from, t.window_to
               FROM rug_tours t
              WHERE t.technician_id IN ({$in}) AND t.tour_date BETWEEN :f AND :t AND t.status <> 'done'
                AND (t.status <> 'closed' OR EXISTS (SELECT 1 FROM rug_tour_stops s WHERE s.tour_id = t.id AND s.status <> 'cancelled'))",
            ['f' => $fromDate, 't' => $toDate],
        );
        if ($tours !== []) {
            // Une tournée part de l'atelier et y revient.
            $p = self::place($this->db->selectOne('SELECT lat, lng, postal_code, city FROM locations WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1') ?? [], true);
            foreach ($tours as $t) {
                $out[] = [(int) $t['technician_id'], (string) $t['tour_date'], [
                    'kind' => 'tour',
                    'start' => self::min((string) $t['window_from']), 'end' => self::min((string) $t['window_to']),
                    'town' => $p['town'], 'place' => $p['place'],
                ], $p['point']];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{point:?GeoPoint, town:string, place:string}
     */
    private static function place(array $row, bool $workshop): array
    {
        $town = trim((string) ($row['city'] ?? '')) ?: trim((string) ($row['postal_code'] ?? ''));
        $known = ($row['lat'] ?? null) !== null && ($row['lng'] ?? null) !== null;

        return [
            'point' => $known || trim((string) ($row['postal_code'] ?? '')) !== '' ? new GeoPoint(
                $known ? (float) $row['lat'] : null,
                $known ? (float) $row['lng'] : null,
                $row['postal_code'] ?? null,
            ) : null,
            'town' => $town !== '' ? $town : ($workshop ? 'l\'atelier' : ''),
            'place' => $workshop ? ($town !== '' ? 'l\'atelier ' . self::de($town) : 'l\'atelier') : $town,
        ];
    }

    /**
     * Minutes de route, arrondies aux 5 minutes du dessus : c'est une
     * estimation. 0 si un des deux lieux est inconnu ou si c'est le même.
     */
    private function minutes(?GeoPoint $a, ?GeoPoint $b): int
    {
        if ($a === null || $b === null || ($a->hasCoordinates() && $a->lat === $b->lat && $a->lng === $b->lng)) {
            return 0;
        }
        $key = "{$a->lat},{$a->lng},{$a->postal}>{$b->lat},{$b->lng},{$b->postal}";
        if (!isset($this->memo[$key])) {
            $sec = $this->geo->travelSeconds($a, $b);
            $this->memo[$key] = $sec === null ? 0 : (int) ceil($sec / 300) * 5;
        }

        return $this->memo[$key];
    }

    /** « de Visé », « d'Ans ». */
    public static function de(string $town): string
    {
        return preg_match('/^[aeiouyàâéèêëîïôöûü]/iu', $town) === 1 ? 'd\'' . $town : 'de ' . $town;
    }

    public static function hhmm(int $min): string
    {
        return sprintf('%d:%02d', intdiv($min, 60), $min % 60);
    }

    private static function min(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }
}
