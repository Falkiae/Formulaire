<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Technician\WorkMode;

/**
 * Vue d'ensemble de l'équipe : qui travaille quels jours de la semaine, qui
 * est en congé, ce que fait chacun aujourd'hui et à quel point sa semaine est
 * remplie. Lecture seule : alimente la page Équipe et la fiche technicien.
 */
final class TeamService
{
    public const DAY_SHORT = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 0 => 'Dim'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Lundi (date locale) de la semaine qui contient $date.
     */
    public static function mondayOf(string $date): string
    {
        $d = new \DateTimeImmutable($date);

        return $d->modify('-' . (((int) $d->format('N')) - 1) . ' days')->format('Y-m-d');
    }

    /**
     * Techniciens avec leurs compétences, zones, statut du jour et semaine.
     *
     * @return array{days: list<string>, techs: list<array<string,mixed>>, inactive: list<array<string,mixed>>}
     */
    public function overview(string $monday): array
    {
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $days[] = (new \DateTimeImmutable($monday))->modify("+{$i} days")->format('Y-m-d');
        }
        // Le dimanche n'apparaît que si quelqu'un y travaille.
        $techs = $this->db->select(
            'SELECT t.*, u.email AS account_email FROM technicians t
               LEFT JOIN users u ON u.id = t.user_id
              ORDER BY t.first_name, t.last_name',
        );
        $skills = $this->groupBy($this->db->select(
            'SELECT ts.technician_id, s.label FROM technician_skills ts JOIN skills s ON s.id = ts.skill_id ORDER BY s.label',
        ), 'label');
        $zones = $this->groupBy($this->db->select(
            'SELECT tz.technician_id, z.name AS label FROM technician_zones tz
               JOIN service_zones z ON z.id = tz.zone_id AND z.is_active = 1 ORDER BY z.priority, z.name',
        ), 'label');
        $slots = $this->db->select(
            'SELECT ta.*, l.name AS location_name FROM technician_availability ta
               LEFT JOIN locations l ON l.id = ta.location_id ORDER BY ta.start_time',
        );
        $fromUtc = Clock::fromDisplay($days[0] . ' 00:00:00')->format('Y-m-d H:i:s');
        $toUtc = Clock::fromDisplay($days[6] . ' 23:59:59')->format('Y-m-d H:i:s');
        $offs = $this->db->select(
            'SELECT * FROM technician_time_off WHERE ends_at > :f AND starts_at < :t',
            ['f' => $fromUtc, 't' => $toUtc],
        );
        $jobs = $this->db->select(
            "SELECT technician_id, scheduled_start, scheduled_end, status, mode, active_duration_min
               FROM jobs
              WHERE technician_id IS NOT NULL AND scheduled_start >= :f AND scheduled_start <= :t
                AND status NOT IN ('cancelled','unscheduled')",
            ['f' => $fromUtc, 't' => $toUtc],
        );

        $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
        $nowTs = Clock::nowUtc()->getTimestamp();
        $sundayUsed = false;
        $active = [];
        $inactive = [];
        foreach ($techs as $t) {
            $id = (int) $t['id'];
            $t['skills'] = $skills[$id] ?? [];
            $t['zones'] = $zones[$id] ?? [];
            if ((int) $t['is_active'] !== 1) {
                $inactive[] = $t;
                continue;
            }
            $mySlots = array_values(array_filter($slots, static fn (array $s): bool => (int) $s['technician_id'] === $id));
            $myOffs = array_values(array_filter($offs, static fn (array $o): bool => (int) $o['technician_id'] === $id));
            $myJobs = array_values(array_filter($jobs, static fn (array $j): bool => (int) $j['technician_id'] === $id));

            $week = [];
            $capacity = 0;
            $booked = 0;
            foreach ($days as $date) {
                $weekday = (int) (new \DateTimeImmutable($date))->format('w');
                $ranges = [];
                $modes = [];
                foreach ($mySlots as $s) {
                    if ((int) $s['weekday'] !== $weekday
                        || ($s['valid_from'] !== null && $s['valid_from'] > $date)
                        || ($s['valid_until'] !== null && $s['valid_until'] < $date)) {
                        continue;
                    }
                    $ranges[] = substr((string) $s['start_time'], 0, 5) . '–' . substr((string) $s['end_time'], 0, 5);
                    $modes[WorkMode::of($s)] = true;
                    $a = Clock::fromDisplay($date . ' ' . $s['start_time'])->getTimestamp();
                    $b = Clock::fromDisplay($date . ' ' . $s['end_time'])->getTimestamp();
                    $minutes = max(0, ($b - $a) / 60);
                    foreach ($myOffs as $o) {
                        $overlap = min($b, $this->ts($o['ends_at'])) - max($a, $this->ts($o['starts_at']));
                        if ($overlap > 0) {
                            $minutes -= $overlap / 60;
                        }
                    }
                    $capacity += (int) max(0, round($minutes));
                }
                $dayStart = Clock::fromDisplay($date . ' 00:00:00')->getTimestamp();
                $dayEnd = $dayStart + 86400;
                $off = null;
                foreach ($myOffs as $o) {
                    $oa = $this->ts($o['starts_at']);
                    $ob = $this->ts($o['ends_at']);
                    // Absence d'au moins 4 h ce jour-là : le jour compte comme absence.
                    if (min($dayEnd, $ob) - max($dayStart, $oa) >= 4 * 3600) {
                        $off = (string) ($o['reason'] ?? '') !== '' ? (string) $o['reason'] : 'Absent';
                        break;
                    }
                }
                $count = 0;
                foreach ($myJobs as $j) {
                    $js = $this->ts($j['scheduled_start']);
                    if ($js >= $dayStart && $js < $dayEnd) {
                        $count++;
                        $booked += (int) $j['active_duration_min'];
                    }
                }
                if ($weekday === 0 && $ranges !== []) {
                    $sundayUsed = true;
                }
                $week[$date] = [
                    'state' => $off !== null ? 'off' : ($ranges === [] ? 'rest' : 'work'),
                    'hours' => implode(', ', $ranges),
                    'where' => $this->whereLabel(array_keys($modes)),
                    'reason' => $off,
                    'jobs' => $count,
                ];
            }

            // Ce qu'il fait maintenant (seulement si la semaine affichée contient aujourd'hui).
            $status = null;
            if (isset($week[$today])) {
                $day = $week[$today];
                $now = null;
                $todayStart = Clock::fromDisplay($today . ' 00:00:00')->getTimestamp();
                foreach ($myJobs as $j) {
                    $js = $this->ts($j['scheduled_start']);
                    if ($js >= $todayStart && $js < $todayStart + 86400
                        && in_array($j['status'], ['en_route', 'in_progress'], true)) {
                        $now = $j['status'];
                        break;
                    }
                }
                if ($day['state'] === 'off') {
                    $status = ['label' => $day['reason'] ?? 'Absent', 'tone' => 'warn'];
                } elseif ($now === 'en_route') {
                    $status = ['label' => 'En route', 'tone' => 'info'];
                } elseif ($now === 'in_progress') {
                    $status = ['label' => 'En cours', 'tone' => 'ok'];
                } elseif ($day['state'] === 'rest') {
                    $status = ['label' => 'Repos', 'tone' => 'muted'];
                } else {
                    $left = 0;
                    foreach ($myJobs as $j) {
                        if ($j['status'] === 'scheduled' && $this->ts($j['scheduled_start']) > $nowTs
                            && Clock::toDisplay(new \DateTimeImmutable((string) $j['scheduled_start'], new \DateTimeZone('UTC')))->format('Y-m-d') === $today) {
                            $left++;
                        }
                    }
                    $nowHm = Clock::toDisplay(Clock::nowUtc())->format('H:i');
                    $hours = explode(', ', (string) $day['hours']);
                    $firstStart = substr($hours[0], 0, 5);
                    $lastEnd = substr((string) end($hours), -5);
                    if ($nowHm < $firstStart) {
                        $status = ['label' => 'Commence à ' . str_replace(':00', 'h', $firstStart), 'tone' => 'muted'];
                    } elseif ($nowHm >= $lastEnd) {
                        $status = ['label' => 'Journée terminée', 'tone' => 'muted'];
                    } elseif ($day['where'] === WorkMode::LABELS[WorkMode::WORKSHOP]) {
                        $status = ['label' => "À l'atelier", 'tone' => 'info'];
                    } else {
                        $status = $left > 0 ? ['label' => 'Au travail', 'tone' => 'ok'] : ['label' => 'Disponible', 'tone' => 'ok'];
                    }
                }
            }

            $t['week'] = $week;
            $t['status'] = $status;
            $t['today_jobs'] = $week[$today]['jobs'] ?? null;
            $t['fill'] = $capacity > 0 ? min(100, (int) round($booked * 100 / $capacity)) : null;
            $t['upcoming_off'] = $this->nextTimeOff($id);
            $active[] = $t;
        }

        if (!$sundayUsed) {
            array_pop($days);
        }

        return ['days' => $days, 'techs' => $active, 'inactive' => $inactive];
    }

    /**
     * Prochaine absence (en cours ou à venir), pour la carte technicien.
     *
     * @return array<string,mixed>|null
     */
    public function nextTimeOff(int $technicianId): ?array
    {
        return $this->db->selectOne(
            'SELECT * FROM technician_time_off WHERE technician_id = :t AND ends_at > :now ORDER BY starts_at LIMIT 1',
            ['t' => $technicianId, 'now' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        );
    }

    /**
     * Rendez-vous déjà planifiés d'un technicien sur une période (UTC).
     */
    public function jobsDuring(int $technicianId, string $startUtc, string $endUtc): int
    {
        return (int) $this->db->scalar(
            "SELECT COUNT(*) FROM jobs
              WHERE technician_id = :t AND status IN ('scheduled','en_route','in_progress')
                AND scheduled_start < :e AND COALESCE(scheduled_end, scheduled_start) > :s",
            ['t' => $technicianId, 's' => $startUtc, 'e' => $endUtc],
        );
    }

    /**
     * Compteurs des onglets Équipe.
     *
     * @return array{techs:int, zones:int, locations:int, skills:int}
     */
    public function counts(): array
    {
        return [
            'techs' => (int) $this->db->scalar('SELECT COUNT(*) FROM technicians WHERE is_active = 1'),
            'zones' => (int) $this->db->scalar('SELECT COUNT(*) FROM service_zones WHERE is_active = 1'),
            'locations' => (int) $this->db->scalar('SELECT COUNT(*) FROM locations WHERE is_active = 1'),
            'skills' => (int) $this->db->scalar('SELECT COUNT(*) FROM skills'),
        ];
    }

    /**
     * Où il travaille ce jour-là, en un mot ('' = seulement sur la route).
     *
     * @param list<string> $modes
     */
    private function whereLabel(array $modes): string
    {
        if ($modes === [] || $modes === [WorkMode::ONSITE]) {
            return '';
        }
        if (count($modes) === 1) {
            return WorkMode::LABELS[$modes[0]];
        }

        return 'Route + atelier';
    }

    private function ts(mixed $utc): int
    {
        return (new \DateTimeImmutable((string) $utc, new \DateTimeZone('UTC')))->getTimestamp();
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<int, list<string>>
     */
    private function groupBy(array $rows, string $field): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['technician_id']][] = (string) $r[$field];
        }

        return $out;
    }
}
