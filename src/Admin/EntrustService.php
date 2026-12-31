<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Booking\BookingService;
use Keepnew\Booking\Utilities;
use Keepnew\Booking\VisitPlanner;
use Keepnew\Core\Database;
use Keepnew\Notification\ClientMute;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;

/**
 * « Confier à quelqu'un » depuis le planning : le rendez-vous d'une personne
 * en congé passe à quelqu'un de présent, le même jour. Ne propose que des
 * heures où la personne est libre, dans ses horaires, avec la compétence et le
 * temps de faire la route.
 */
final class EntrustService
{
    public function __construct(
        private readonly Database $db,
        private readonly DispatchService $dispatch,
        private readonly RescheduleAvailabilityService $slots,
        private readonly VisitPlanner $hours,
        private readonly BookingService $bookings,
    ) {
    }

    /**
     * Le rendez-vous, et qui peut le reprendre à quelle heure ce jour-là.
     *
     * @return array<string, mixed>|null null si le rendez-vous ne peut pas changer de mains
     */
    public function options(int $jobId): ?array
    {
        $job = $this->db->selectOne(
            "SELECT j.*, c.first_name, c.last_name, c.company_name, a.city,
                    (SELECT GROUP_CONCAT(COALESCE(bi.label_snapshot, s.name) ORDER BY bi.id SEPARATOR ', ')
                       FROM booking_items bi LEFT JOIN services s ON s.id = bi.service_id WHERE bi.job_id = j.id) AS services
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN addresses a ON a.id = j.address_id
              WHERE j.id = :id AND j.status = 'scheduled' AND j.scheduled_start IS NOT NULL",
            ['id' => $jobId],
        );
        if ($job === null) {
            return null;
        }
        $start = Clock::toDisplay(new \DateTimeImmutable((string) $job['scheduled_start'], new \DateTimeZone('UTC')));
        $date = $start->format('Y-m-d');
        $time = $start->format('H:i');
        $current = (int) $job['technician_id'];

        $team = [];
        foreach ($this->dispatch->activeTechnicians() as $t) {
            $tint = TechColor::of((int) $t['id']);
            $team[(int) $t['id']] = [
                'id' => (int) $t['id'], 'first' => (string) $t['first_name'],
                'name' => TechColor::shortName((string) $t['first_name'], (string) $t['last_name']),
                'initials' => TechColor::initials((string) $t['first_name'], (string) $t['last_name']),
            ] + $tint;
        }

        $byTime = [];
        foreach ($this->slots->slotsForDate($jobId, $date) as $at => $techs) {
            foreach ($techs as $t) {
                if ($t['id'] !== $current && isset($team[$t['id']])) {
                    $byTime[(string) $at][] = $team[$t['id']] + ['bay_id' => $t['bay_id'] ?? null];
                }
            }
        }
        // Même heure : l'heure du rendez-vous ne tombe pas toujours sur un
        // créneau proposé en ligne (14:15, ou une heure déjà entamée).
        if (!isset($byTime[$time]) && $job['mode'] === 'onsite') {
            $byTime[$time] = $this->freeAt($job, $start, array_diff_key($team, [$current => 0]));
        }
        $byTime = array_filter($byTime);
        ksort($byTime);

        $min = (int) $job['active_duration_min'];
        $duration = intdiv($min, 60) > 0
            ? intdiv($min, 60) . ' h' . ($min % 60 > 0 ? ' ' . str_pad((string) ($min % 60), 2, '0', STR_PAD_LEFT) : '')
            : $min . ' min';
        $name = trim($job['first_name'] . ' ' . $job['last_name']);

        return [
            'id' => $jobId,
            'booking_id' => (int) $job['booking_id'],
            'mode' => (string) $job['mode'],
            'customer' => $name !== '' ? $name : (string) $job['company_name'],
            'place' => $job['mode'] === 'workshop' ? 'à l\'atelier' : (string) $job['city'],
            'what' => trim($job['services'] . ' · ' . $duration, ' ·'),
            'date' => $date,
            'day' => ucfirst(DateFmt::long($date, false)),
            'time' => $time,
            'slots' => array_map(
                static fn (string $at, array $techs): array => ['time' => $at, 'techs' => $techs],
                array_map('strval', array_keys($byTime)),
                array_values($byTime),
            ),
            'absent' => array_map(
                static fn (array $a): array => $a + ['initials' => $team[$a['id']]['initials'] ?? ''],
                $this->dispatch->absent($date),
            ),
        ];
    }

    /**
     * Confie le rendez-vous. Même heure : le client ne reçoit rien ; autre
     * heure : le message « rendez-vous déplacé » part, comme au planning.
     *
     * @return array{ok:bool, text:string}
     */
    public function entrust(int $jobId, int $technicianId, string $time, ?int $userId): array
    {
        $o = $this->options($jobId);
        if ($o === null) {
            return ['ok' => false, 'text' => 'Ce rendez-vous a changé entre-temps. Rechargez la page.'];
        }
        $techs = array_column($o['slots'], 'techs', 'time')[$time] ?? [];
        $to = array_values(array_filter($techs, static fn (array $t): bool => $t['id'] === $technicianId))[0] ?? null;
        if ($to === null) {
            return ['ok' => false, 'text' => 'Cette place vient d\'être prise. Choisissez une autre heure.'];
        }
        $previous = $this->bookings->nextAppointmentStart($o['booking_id']);
        $start = Clock::fromDisplay($o['date'] . ' ' . $time)->format('c');
        // À l'atelier, l'heure dépend aussi d'un poste libre.
        $r = $o['mode'] === 'workshop'
            ? $this->dispatch->reschedule($jobId, $technicianId, 'workshop', (int) $to['bay_id'], null, $start, $userId)
            : $this->dispatch->reassign($jobId, $technicianId, $start, $userId);
        if (!$r['ok']) {
            if (!empty($r['utilities'])) {
                return ['ok' => false, 'text' => Utilities::refusal()];
            }

            return ['ok' => false, 'text' => 'Cette place vient d\'être prise. Choisissez une autre heure.'];
        }
        $this->bookings->afterScheduleChange($o['booking_id'], $previous, $userId);

        return ['ok' => true, 'text' => 'Rendez-vous de ' . $o['customer'] . ' confié à ' . $to['first'] . ', ' . mb_strtolower($o['day']) . ' à ' . $time . '. '
            . ($time === $o['time'] ? 'Même heure : le client n\'est pas prévenu.' : (ClientMute::booking($this->db, (int) $o['booking_id']) ? 'Le client n\'est pas prévenu : dites-lui la nouvelle heure.' : 'Le client recevra la nouvelle heure.'))];
    }

    /**
     * Qui est libre exactement à cette heure, chez le client.
     *
     * @param array<string, mixed> $job
     * @param array<int, array<string, mixed>> $team
     * @return list<array<string, mixed>>
     */
    private function freeAt(array $job, \DateTimeImmutable $start, array $team): array
    {
        if ($team === []) {
            return [];
        }
        $date = $start->format('Y-m-d');
        $duration = (int) $job['active_duration_min'];
        $ids = array_keys($team);
        $days = $this->dispatch->routeDays((int) $job['id'], $ids, $date, $date)['days'] ?? [];
        $in = implode(',', $ids);
        $unskilled = array_map('intval', array_column($this->db->select(
            "SELECT DISTINCT t.id FROM technicians t
               JOIN booking_items bi ON bi.job_id = :j
               JOIN service_skills ss ON ss.service_id = bi.service_id
              WHERE t.id IN ({$in})
                AND NOT EXISTS (SELECT 1 FROM technician_skills ts WHERE ts.technician_id = t.id AND ts.skill_id = ss.skill_id)",
            ['j' => (int) $job['id']],
        ), 'id'));
        $utc = $start->setTimezone(new \DateTimeZone('UTC'));
        $minute = (int) $start->format('H') * 60 + (int) $start->format('i');
        $out = [];
        foreach ($team as $id => $t) {
            if (in_array($id, $unskilled, true) || !isset($days[$id][$date])
                || $this->hours->unavailableReason($id, $utc, $utc->modify("+{$duration} minutes")) !== null
                || RouteCheck::verdict($days[$id][$date], $minute, $duration)['kind'] !== 'ok') {
                continue;
            }
            $out[] = $t + ['bay_id' => null];
        }

        return $out;
    }
}
