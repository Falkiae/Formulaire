<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Core\Database;
use Keepnew\Receipts\ReceiptJournal;
use Keepnew\Review\SatisfactionService;
use Keepnew\Support\Clock;
use Keepnew\Tech\AgendaService;
use Keepnew\TimeClock\WorkDayService;

/**
 * Les rendez-vous quotidiens, au passage de la tâche planifiée : pour les
 * techniciens, le programme du lendemain à 18 h et « terminez votre journée »
 * une heure après la fin prévue ; pour la comptabilité, les recettes du jour
 * à 19 h. Chacun une seule fois par jour.
 */
final class DailyPush
{
    private const EVENING = 18 * 60;

    public function __construct(
        private readonly Database $db,
        private readonly PushDevices $devices,
        private readonly PushQueue $queue,
        private readonly AgendaService $agenda,
        private readonly WorkDayService $workDays,
        private readonly SatisfactionService $satisfaction,
        private readonly ReceiptJournal $receipts,
    ) {
    }

    public function run(?\DateTimeImmutable $now = null): void
    {
        $now ??= Clock::nowUtc();
        $local = Clock::toDisplay($now);
        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');
        if ($minute >= self::EVENING && $minute < PushQueue::QUIET_FROM * 60) {
            $this->tomorrow($now, $local->modify('+1 day')->format('Y-m-d'));
        }
        $this->dayEnd($now, $local->format('Y-m-d'), $minute);
        if ($minute >= $this->receipts->hour() * 60 && $minute < PushQueue::QUIET_FROM * 60) {
            $this->receipts($now, $local->format('Y-m-d'));
        }
    }

    private function receipts(\DateTimeImmutable $now, string $date): void
    {
        $to = array_filter($this->devices->listeners('receipts'), fn (int $userId): bool => !$this->queue->done($userId, 'recettes-' . $date), ARRAY_FILTER_USE_KEY);
        $text = $to !== [] ? $this->receipts->reminder($now) : null;
        if ($text !== null) {
            $this->queue->add($to, 'receipts', $text['title'], $text['body'], '/admin/recettes', 'recettes', ['dedupe' => 'recettes-' . $date], $now);
        }
    }

    private function tomorrow(\DateTimeImmutable $now, string $date): void
    {
        foreach ($this->devices->listeners('tomorrow') as $userId => $who) {
            // En congé demain : pas d'annonce, même s'il reste un rendez-vous à confier.
            if ($this->queue->done($userId, 'demain-' . $date) || $this->away($who['tech'], $date)) {
                continue;
            }
            $stops = array_values(array_filter($this->agenda->stops($date, $date, [$who['tech']]), AgendaService::counts(...)));
            if ($stops === []) {
                continue;
            }
            $n = count($stops);
            $first = $stops[0];
            $at = match (true) {
                $first['type'] === 'tap' => ', tournée tapis',
                $first['place'] === 'Atelier' => ' à l\'atelier',
                $first['place'] !== '' => ' à ' . $first['place'],
                default => '',
            };
            $end = self::end($stops);
            $this->queue->add([$userId => $who], 'tomorrow', 'Demain : ' . $n . ' arrêt' . ($n > 1 ? 's' : ''),
                ($n > 1 ? 'Premier à ' : 'À ') . $first['start_local'] . $at . ($end !== null ? ', fin prévue vers ' . $end : '') . '.',
                '/tech/agenda?date=' . $date, 'demain', ['dedupe' => 'demain-' . $date], $now);
        }
    }

    private function dayEnd(\DateTimeImmutable $now, string $date, int $minute): void
    {
        foreach ($this->devices->listeners('day_end') as $userId => $who) {
            if ($this->queue->done($userId, 'fin-' . $date)) {
                continue;
            }
            $stops = array_values(array_filter($this->agenda->stops($date, $date, [$who['tech']]), AgendaService::counts(...)));
            // Encore chez un client : ce n'est pas le moment.
            if (array_filter($stops, static fn (array $s): bool => $s['type'] !== 'tap' && in_array($s['status'], ['en_route', 'in_progress'], true)) !== []) {
                continue;
            }
            $open = WorkDayService::enabled($this->db) && in_array($this->workDays->day($who['tech'], $date)['state'], ['working', 'paused', 'missing_end'], true);
            if (!$open && ($stops === [] || $this->away($who['tech'], $date))) {
                continue;
            }
            $end = self::end($stops);
            if ($end === null) {
                // Journée sans arrêt (atelier) : la fin de ses heures.
                $windows = $this->agenda->schedules($date, $date, [$who['tech']])[$who['tech']][$date]['windows'] ?? [];
                $end = $windows !== [] ? AgendaService::hm($windows[count($windows) - 1][1]) : '18:00';
            }
            $due = AgendaService::min($end) + 60;
            // Juste avant le silence plutôt que le lendemain matin.
            $last = $who['quiet'] ? PushQueue::QUIET_FROM * 60 - 15 : 23 * 60;
            if ($minute < min($due, max($last, AgendaService::min($end))) || $minute >= ($who['quiet'] ? PushQueue::QUIET_FROM * 60 : 1440)) {
                continue;
            }
            $toRate = count($this->satisfaction->toRate($who['tech']));
            if (!$open && $toRate === 0) {
                continue;
            }
            $this->queue->add([$userId => $who], 'day_end', 'Terminez votre journée',
                trim(($open ? 'Votre pointage est encore ouvert. ' : '') . ($toRate > 0 ? $toRate . ' client' . ($toRate > 1 ? 's' : '') . ' à noter.' : '')),
                $open ? '/tech/journee' : '/tech', 'fin', ['dedupe' => 'fin-' . $date], $now);
        }
    }

    private function away(int $technicianId, string $date): bool
    {
        return $this->agenda->schedules($date, $date, [$technicianId])[$technicianId][$date]['off'] ?? false;
    }

    /** @param list<array<string, mixed>> $stops */
    private static function end(array $stops): ?string
    {
        $ends = array_filter(array_column($stops, 'end_local'));

        return $ends === [] ? null : max($ends);
    }
}
