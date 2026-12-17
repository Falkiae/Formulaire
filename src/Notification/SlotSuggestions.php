<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Admin\RescheduleAvailabilityService;
use Keepnew\Availability\AvailabilityService;
use Keepnew\Availability\TimeSlot;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

/**
 * Prochains créneaux libres d'une prestation qui attend sa date, proposés
 * dans l'e-mail « choisissez votre date » : un clic ouvre la page
 * /rdv/{jeton}/choisir?debut=AAAA-MM-JJTHH:MM, où le client confirme.
 *
 * Le créneau du lien n'est jamais pris tel quel : il est recalculé au clic
 * (find()), et refusé s'il n'est plus libre.
 */
final class SlotSuggestions
{
    private const HORIZON_DAYS = 21;

    public function __construct(
        private readonly Database $db,
        private readonly RescheduleAvailabilityService $slots,
        private readonly AvailabilityService $availability,
        private readonly Config $config,
    ) {
    }

    /**
     * Jusqu'à $count créneaux, un par jour (le premier libre de chaque jour).
     *
     * @return list<array{label:string, url:string}>
     */
    public function forBooking(int $bookingId, int $count = 3): array
    {
        $row = $this->db->selectOne(
            "SELECT b.manage_token, j.id AS job_id FROM bookings b
               JOIN jobs j ON j.booking_id = b.id AND j.status = 'unscheduled'
              WHERE b.id = :b AND b.status = 'pending' ORDER BY j.id LIMIT 1",
            ['b' => $bookingId],
        );
        if ($row === null) {
            return [];
        }
        $now = Clock::nowUtc();
        try {
            $all = $this->slots->clientSlots((int) $row['job_id'], $now, $now->modify('+' . self::HORIZON_DAYS . ' days'));
        } catch (\Throwable) {
            return [];
        }
        usort($all, static fn (TimeSlot $a, TimeSlot $b): int => $a->start <=> $b->start);

        $base = rtrim((string) $this->config->get('app.url', ''), '/') . '/rdv/' . $row['manage_token'] . '/choisir?debut=';
        $out = [];
        $days = [];
        foreach ($all as $slot) {
            $local = Clock::toDisplay($slot->start);
            $day = $local->format('Y-m-d');
            if (isset($days[$day])) {
                continue;
            }
            $days[$day] = true;
            $out[] = ['label' => $this->label($slot), 'url' => $base . $local->format('Y-m-d\TH:i')];
            if (count($out) >= $count) {
                break;
            }
        }

        return $out;
    }

    /**
     * Le créneau libre qui commence à cette heure belge (« 2026-12-22T08:30 »), s'il l'est encore.
     */
    public function find(int $jobId, string $localStart): ?TimeSlot
    {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})$/', $localStart, $m)) {
            return null;
        }
        try {
            $wanted = Clock::fromDisplay($m[1] . ' ' . $m[2] . ':00');
        } catch (\Exception) {
            return null;
        }
        if ($wanted <= Clock::nowUtc()) {
            return null;
        }
        $from = Clock::fromDisplay($m[1] . ' 00:00:00');
        $to = Clock::fromDisplay($m[1] . ' 23:59:59');
        foreach ($this->slots->clientSlots($jobId, $from, $to) as $slot) {
            if ($slot->start->getTimestamp() === $wanted->getTimestamp()) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * « Mardi 22 décembre · entre 8 h 30 et 10 h 30 » ; atelier : « Mardi 22 décembre · à 9 h, à l'atelier ».
     */
    public function label(TimeSlot $slot): string
    {
        $local = Clock::toDisplay($slot->start);
        $sameYear = $local->format('Y') === Clock::toDisplay(Clock::nowUtc())->format('Y');
        $day = DateFmt::long($local, !$sameYear);
        $day = mb_strtoupper(mb_substr($day, 0, 1)) . mb_substr($day, 1);
        if ($slot->mode === 'workshop') {
            return $day . ' · à ' . self::hour($local) . ', à l\'atelier';
        }
        $to = $local->modify('+' . $this->availability->publicEngineConfig()->arrivalWindowMin . ' minutes');

        return $day . ' · entre ' . self::hour($local) . ' et ' . self::hour($to);
    }

    private static function hour(\DateTimeImmutable $d): string
    {
        $m = (int) $d->format('i');

        return (int) $d->format('G') . ' h' . ($m > 0 ? ' ' . sprintf('%02d', $m) : '');
    }
}
