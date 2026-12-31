<?php

declare(strict_types=1);

namespace Keepnew\Technician;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

/**
 * Congés et absences de l'équipe : qui est absent, jusqu'à quand, et ce qui
 * est encore prévu pendant ce temps. Le planning, les tournées tapis et le
 * déplacement d'un rendez-vous s'appuient sur la même réponse : on ne confie
 * jamais rien à une personne en congé.
 */
final class Leave
{
    /** Un congé plus long est une date mal tapée. */
    private const MAX_DAYS = 366;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Absences qui touchent la période, jour par jour. Deux congés qui se
     * suivent n'en font qu'un (« du 12 au 20 »).
     *
     * `full` = toute la journée ; `ranges` = parts absentes, en minutes ;
     * `works` = la personne travaille d'habitude ce jour-là.
     *
     * @param list<int>|null $techIds null : toute l'équipe active
     * @return array<int, array<string, array{since:string, until:string, reason:string, full:bool, ranges:list<array{0:int, 1:int}>, works:bool}>>
     */
    public function days(string $from, string $to, ?array $techIds = null): array
    {
        $periods = $this->periods($from, $techIds);
        if ($periods === []) {
            return [];
        }
        $rules = [];
        $in = implode(',', array_keys($periods));
        foreach ($this->db->select("SELECT * FROM technician_availability WHERE technician_id IN ({$in})") as $r) {
            $rules[(int) $r['technician_id']][] = $r;
        }

        $out = [];
        foreach ($periods as $tech => $list) {
            foreach ($list as $p) {
                $first = max($from, $p['from']->format('Y-m-d'));
                $last = min($to, $p['until']);
                for ($d = new \DateTimeImmutable($first); $d->format('Y-m-d') <= $last; $d = $d->modify('+1 day')) {
                    $date = $d->format('Y-m-d');
                    $a = $p['from']->format('Y-m-d') < $date ? 0 : self::minute($p['from']);
                    $b = $p['to']->format('Y-m-d') > $date ? 1440 : self::minute($p['to']);
                    $day = $out[$tech][$date] ?? [
                        'since' => $p['from']->format('Y-m-d'), 'until' => $p['until'], 'reason' => $p['reason'],
                        'full' => false, 'ranges' => [], 'works' => self::works($rules[$tech] ?? [], $d),
                    ];
                    $day['ranges'][] = [$a, $b];
                    $day['full'] = $day['full'] || ($a === 0 && $b === 1440);
                    $out[$tech][$date] = $day;
                }
            }
        }

        return $out;
    }

    /**
     * Périodes d'absence encore en cours ou à venir à partir de $from, par
     * personne ; celles qui se touchent sont réunies.
     *
     * @param list<int>|null $techIds
     * @return array<int, list<array{from:\DateTimeImmutable, to:\DateTimeImmutable, until:string, reason:string}>> `until` : dernier jour d'absence
     */
    public function periods(string $from, ?array $techIds = null): array
    {
        $who = $techIds === null
            ? 't.is_active = 1'
            : 't.id IN (' . (implode(',', array_map('intval', $techIds)) ?: '0') . ')';
        $rows = $this->db->select(
            "SELECT o.technician_id, o.starts_at, o.ends_at, o.reason
               FROM technician_time_off o JOIN technicians t ON t.id = o.technician_id
              WHERE {$who} AND o.ends_at > :f AND o.ends_at > o.starts_at
              ORDER BY o.technician_id, o.starts_at, o.ends_at",
            // Un peu plus tôt : un congé en deux fois garde son vrai début.
            ['f' => Clock::fromDisplay($from . ' 00:00:00')->modify('-60 days')->format('Y-m-d H:i:s')],
        );
        $utc = new \DateTimeZone('UTC');
        $all = [];
        foreach ($rows as $r) {
            $tech = (int) $r['technician_id'];
            $a = Clock::toDisplay(new \DateTimeImmutable((string) $r['starts_at'], $utc));
            $b = Clock::toDisplay(new \DateTimeImmutable((string) $r['ends_at'], $utc));
            $n = count($all[$tech] ?? []) - 1;
            if ($n >= 0 && $a <= $all[$tech][$n]['to']) {
                $all[$tech][$n]['to'] = max($all[$tech][$n]['to'], $b);
                $all[$tech][$n]['reason'] = $all[$tech][$n]['reason'] !== '' ? $all[$tech][$n]['reason'] : trim((string) $r['reason']);
                continue;
            }
            $all[$tech][] = ['from' => $a, 'to' => $b, 'until' => '', 'reason' => trim((string) $r['reason'])];
        }
        $out = [];
        foreach ($all as $tech => $list) {
            foreach ($list as $p) {
                $p['until'] = $p['to']->modify('-1 minute')->format('Y-m-d');
                if ($p['until'] >= $from) {
                    $out[$tech][] = $p;
                }
            }
        }

        return $out;
    }

    /**
     * La personne est-elle absente à ce moment-là (heures UTC) ?
     *
     * @return array{name:string, until:string, date:string}|null `date` : le jour demandé
     */
    public function blocking(int $technicianId, string $startUtc, string $endUtc): ?array
    {
        $off = $this->db->scalar(
            'SELECT 1 FROM technician_time_off WHERE technician_id = :t AND starts_at < :e AND ends_at > :s LIMIT 1',
            ['t' => $technicianId, 's' => $startUtc, 'e' => $endUtc],
        );
        if ($off === null) {
            return null;
        }
        $date = Clock::format(new \DateTimeImmutable($startUtc, new \DateTimeZone('UTC')), 'Y-m-d');
        $until = $date;
        foreach ($this->periods($date, [$technicianId])[$technicianId] ?? [] as $p) {
            if ($p['from']->format('Y-m-d') <= $date) {
                $until = max($until, $p['until']);
            }
        }

        return [
            'name' => (string) $this->db->scalar('SELECT first_name FROM technicians WHERE id = :t', ['t' => $technicianId]),
            'until' => $until,
            'date' => $date,
        ];
    }

    /**
     * « Arnaud est en congé jusqu'au vendredi 15 janvier », ou « Arnaud a un
     * créneau bloqué à ce moment-là : Réunion, de 8:00 à 9:00 ».
     *
     * @param array{name:string, until:string, date:string, block?:array{title:string, from:string, to:string}} $off voir blocking() et TimeBlocks::blocking()
     */
    public static function sentence(array $off): string
    {
        if (isset($off['block'])) {
            return $off['name'] . ' a un créneau bloqué à ce moment-là : ' . $off['block']['title']
                . ', de ' . ltrim($off['block']['from'], '0') . ' à ' . ltrim($off['block']['to'], '0');
        }

        return $off['name'] . ' est en congé ' . ($off['until'] > $off['date'] ? 'jusqu\'au ' . DateFmt::long($off['until'], false) : 'ce jour-là');
    }

    /** « jusqu'au vendredi 15 janvier », vu un jour donné. @param array{since:string, until:string, full:bool, ranges:list<array{0:int, 1:int}>} $day */
    public static function label(array $day, string $date): string
    {
        if (!$day['full']) {
            return implode(', ', array_map(static fn (array $r): string => 'de ' . self::hhmm($r[0]) . ' à ' . self::hhmm($r[1]), $day['ranges']));
        }

        return match (true) {
            $day['until'] > $date => 'jusqu\'au ' . DateFmt::long($day['until'], false),
            $day['since'] < $date => 'dernier jour',
            default => 'toute la journée',
        };
    }

    /** « du 12 au 15 janvier », « le 14 janvier » ou « du 28 décembre au 3 janvier ». */
    public static function span(string $since, string $until): string
    {
        $day = static fn (string $d): string => substr((string) strstr(DateFmt::long($d, false), ' '), 1);
        if ($since === $until) {
            return 'le ' . $day($since);
        }

        return 'du ' . (substr($since, 0, 7) === substr($until, 0, 7) ? (int) substr($since, 8, 2) : $day($since)) . ' au ' . $day($until);
    }

    /** « 12–15/01 », « 14/01 » ou « 28/12–03/01 ». */
    public static function short(string $since, string $until): string
    {
        $a = substr($since, 8, 2) . '/' . substr($since, 5, 2);
        $b = substr($until, 8, 2) . '/' . substr($until, 5, 2);

        return $since === $until ? $a : (substr($since, 0, 7) === substr($until, 0, 7) ? substr($a, 0, 2) : $a) . '–' . $b;
    }

    /**
     * Marque les rendez-vous et tournées encore attribués à une personne en
     * congé : `entrust` = à confier à quelqu'un d'autre.
     *
     * @param list<array<string, mixed>> $items voir DispatchService::range() et rugTours()
     * @param array<int, array<string, array<string, mixed>>> $days voir days()
     * @return list<array<string, mixed>>
     */
    public static function mark(array $items, array $days, string $today): array
    {
        foreach ($items as &$j) {
            $date = (string) ($j['date'] ?? $j['date_local'] ?? '');
            $off = $days[(int) ($j['technician_id'] ?? 0)][$date] ?? null;
            $isTour = !empty($j['is_tour']);
            $j['entrust'] = $off !== null && $date >= $today && $j['status'] === 'scheduled'
                && (!$isTour || (($j['agenda_kind'] ?? '') === 'tour' && ($j['clients'] ?? 0) > 0))
                && self::hits($off['ranges'], (string) ($j['start_local'] ?? '00:00'), (string) ($j['end_local'] ?? $j['start_local'] ?? '24:00'));
        }

        return $items;
    }

    /**
     * Ce qui est encore prévu chez une personne entre deux dates : rendez-vous
     * et tournées tapis avec des clients, dans l'ordre.
     *
     * @return list<array{kind:string, id:int, date:string, time:string, who:string, where:string}>
     */
    public function planned(int $technicianId, string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT j.id, j.mode, j.scheduled_start, c.first_name, c.last_name, c.company_name, a.city
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN addresses a ON a.id = j.address_id
              WHERE j.technician_id = :t AND j.status IN ('scheduled','en_route','in_progress')
                AND j.scheduled_start < :e AND COALESCE(j.scheduled_end, j.scheduled_start) > :s
              ORDER BY j.scheduled_start",
            [
                't' => $technicianId,
                's' => Clock::fromDisplay($from . ' 00:00:00')->format('Y-m-d H:i:s'),
                'e' => Clock::fromDisplay((new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00')->format('Y-m-d H:i:s'),
            ],
        ) as $r) {
            $at = Clock::toDisplay(new \DateTimeImmutable((string) $r['scheduled_start'], new \DateTimeZone('UTC')));
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $out[] = [
                'kind' => 'job', 'id' => (int) $r['id'], 'date' => $at->format('Y-m-d'), 'time' => $at->format('H:i'),
                'who' => $name !== '' ? $name : (string) $r['company_name'],
                'where' => $r['mode'] === 'workshop' ? 'Atelier' : (string) $r['city'],
            ];
        }
        foreach ($this->db->select(
            "SELECT t.id, t.tour_date, t.window_from, COUNT(s.id) AS clients
               FROM rug_tours t JOIN rug_tour_stops s ON s.tour_id = t.id AND s.status = 'planned'
              WHERE t.technician_id = :t AND t.tour_date BETWEEN :f AND :to AND t.status IN ('open','closed','validated')
              GROUP BY t.id, t.tour_date, t.window_from",
            ['t' => $technicianId, 'f' => $from, 'to' => $to],
        ) as $r) {
            $n = (int) $r['clients'];
            $out[] = [
                'kind' => 'tour', 'id' => (int) $r['id'], 'date' => (string) $r['tour_date'], 'time' => substr((string) $r['window_from'], 0, 5),
                'who' => 'Tournée tapis', 'where' => $n . ' client' . ($n > 1 ? 's' : ''),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['date'] . $a['time'], $b['date'] . $b['time']));

        return $out;
    }

    /** « 3 rendez-vous et une tournée tapis » */
    public static function countText(int $jobs, int $tours): string
    {
        return implode(' et ', array_filter([
            $jobs > 0 ? $jobs . ' rendez-vous' : '',
            $tours > 0 ? ($tours > 1 ? $tours . ' tournées tapis' : 'une tournée tapis') : '',
        ]));
    }

    /**
     * Note un congé en jours entiers, dernier jour inclus.
     *
     * @return string|null ce qui empêche de l'enregistrer, ou null si c'est fait
     */
    public function add(int $technicianId, string $from, string $to, string $reason): ?string
    {
        $to = $to !== '' ? $to : $from;
        if (!self::isDate($from) || !self::isDate($to) || $to < $from) {
            return 'choisissez une date de début, puis une date de fin égale ou postérieure.';
        }
        $first = new \DateTimeImmutable($from);
        $last = new \DateTimeImmutable($to);
        if ($first->diff($last)->days > self::MAX_DAYS) {
            return 'ce congé dure plus d\'un an, vérifiez les dates.';
        }
        foreach ($this->periods($from, [$technicianId])[$technicianId] ?? [] as $p) {
            if ($p['from']->format('Y-m-d H:i') <= $from . ' 00:00' && $p['until'] >= $to && $p['to']->format('H:i') === '00:00') {
                return 'ces dates sont déjà notées en congé.';
            }
        }
        $this->db->insert('technician_time_off', [
            'technician_id' => $technicianId,
            'starts_at' => Clock::fromDisplay($from . ' 00:00:00')->format('Y-m-d H:i:s'),
            'ends_at' => Clock::fromDisplay($last->modify('+1 day')->format('Y-m-d') . ' 00:00:00')->format('Y-m-d H:i:s'),
            'reason' => trim($reason) !== '' ? mb_substr(trim($reason), 0, 190) : null,
        ]);

        return null;
    }

    public static function isDate(string $d): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @param list<array{0:int, 1:int}> $ranges */
    private static function hits(array $ranges, string $from, string $to): bool
    {
        $min = static fn (string $t): int => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $a = $min($from);
        $b = max($min($to), $a + 1);
        foreach ($ranges as [$x, $y]) {
            if ($a < $y && $b > $x) {
                return true;
            }
        }

        return false;
    }

    /** Sans aucun horaire dans sa fiche, on suppose du lundi au samedi. @param list<array<string, mixed>> $rules */
    private static function works(array $rules, \DateTimeImmutable $d): bool
    {
        if ($rules === []) {
            return (int) $d->format('w') !== 0;
        }
        foreach ($rules as $r) {
            if ((int) $r['weekday'] === (int) $d->format('w') && WorkMode::validOn($r, $d->format('Y-m-d'))) {
                return true;
            }
        }

        return false;
    }

    private static function minute(\DateTimeImmutable $d): int
    {
        return (int) $d->format('H') * 60 + (int) $d->format('i');
    }

    private static function hhmm(int $min): string
    {
        return intdiv($min, 60) . ':' . str_pad((string) ($min % 60), 2, '0', STR_PAD_LEFT);
    }
}
