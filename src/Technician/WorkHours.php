<?php

declare(strict_types=1);

namespace Keepnew\Technician;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * Les horaires réels des techniciens, jour par jour : plages de travail
 * (« Route » et « Atelier » réunies), congés retirés. En minutes de la
 * journée, heure belge.
 */
final class WorkHours
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Horaires de travail, congés retirés, en minutes depuis minuit (heure
     * belge) ; `off` = absent toute la journée, `until` = dernier jour
     * d'absence.
     *
     * @param list<int> $techIds
     * @return array<int, array<string, array{windows:list<array{0:int, 1:int}>, off:bool, until:?string}>>
     */
    public function schedules(string $from, string $to, array $techIds): array
    {
        $in = implode(',', array_map('intval', $techIds)) ?: '0';
        $rules = $offs = [];
        foreach ($this->db->select("SELECT * FROM technician_availability WHERE technician_id IN ({$in}) ORDER BY start_time") as $r) {
            $rules[(int) $r['technician_id']][] = $r;
        }
        foreach ($this->db->select(
            "SELECT technician_id, starts_at, ends_at FROM technician_time_off WHERE technician_id IN ({$in}) AND ends_at > :f AND starts_at < :t",
            ['f' => Clock::fromDisplay($from . ' 00:00:00')->format('Y-m-d H:i:s'), 't' => Clock::fromDisplay($to . ' 23:59:59')->format('Y-m-d H:i:s')],
        ) as $o) {
            $utc = new \DateTimeZone('UTC');
            $offs[(int) $o['technician_id']][] = [
                Clock::toDisplay(new \DateTimeImmutable((string) $o['starts_at'], $utc)),
                Clock::toDisplay(new \DateTimeImmutable((string) $o['ends_at'], $utc)),
            ];
        }

        $out = [];
        foreach ($techIds as $id) {
            for ($d = new \DateTimeImmutable($from), $end = new \DateTimeImmutable($to); $d <= $end; $d = $d->modify('+1 day')) {
                $date = $d->format('Y-m-d');
                $windows = [];
                foreach ($rules[$id] ?? [] as $r) {
                    if ((int) $r['weekday'] === (int) $d->format('w') && WorkMode::validOn($r, $date)) {
                        $windows[] = [self::min((string) $r['start_time']), self::min((string) $r['end_time'])];
                    }
                }
                $planned = $windows = self::merge($windows);
                $until = null;
                foreach ($offs[$id] ?? [] as [$a, $b]) {
                    if ($a->format('Y-m-d') > $date || $b->format('Y-m-d H:i') <= $date . ' 00:00') {
                        continue;
                    }
                    $fromMin = $a->format('Y-m-d') < $date ? 0 : self::min($a->format('H:i'));
                    $toMin = $b->format('Y-m-d') > $date ? 1440 : self::min($b->format('H:i'));
                    $windows = self::cut($windows, $fromMin, $toMin);
                    $until = max($until ?? '', $b->modify('-1 minute')->format('Y-m-d'));
                }
                $off = $windows === [] && $until !== null && ($planned !== [] || $until > $date);
                $out[$id][$date] = ['windows' => $windows, 'off' => $off, 'until' => $off ? $until : null];
            }
        }

        return $out;
    }

    /**
     * @param list<array{0:int, 1:int}> $w
     * @return list<array{0:int, 1:int}>
     */
    private static function merge(array $w): array
    {
        sort($w);
        $out = [];
        foreach ($w as [$a, $b]) {
            $n = count($out) - 1;
            if ($n >= 0 && $a <= $out[$n][1]) {
                $out[$n][1] = max($out[$n][1], $b);
            } elseif ($b > $a) {
                $out[] = [$a, $b];
            }
        }

        return $out;
    }

    /**
     * @param list<array{0:int, 1:int}> $windows
     * @return list<array{0:int, 1:int}>
     */
    public static function cut(array $windows, int $from, int $to): array
    {
        $out = [];
        foreach ($windows as [$a, $b]) {
            if ($to <= $a || $from >= $b) {
                $out[] = [$a, $b];
                continue;
            }
            if ($from > $a) {
                $out[] = [$a, $from];
            }
            if ($to < $b) {
                $out[] = [$to, $b];
            }
        }

        return $out;
    }

    private static function min(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }
}
