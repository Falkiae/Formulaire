<?php

declare(strict_types=1);

namespace Keepnew\TimeClock;

/**
 * Calcul d'une journée pointée, sans base de données (testable seul).
 *
 * Entrées : les événements effectifs de la journée (début, pauses, fin), les
 * chronos des chantiers et l'heure « En route » de chaque rendez-vous.
 *
 * Règles :
 * - amplitude = de « Commencer ma journée » à « Terminer ma journée » ;
 * - pause retenue = la pause prise, complétée jusqu'au minimum (30 min par
 *   défaut) quand la journée dépasse le seuil d'heures (0 = toujours) ;
 * - heures prestées = amplitude − pause retenue ;
 * - la journée est découpée en segments : chantier (chrono), route (« En
 *   route » → arrivée), pause ; ce qui reste entre deux segments est de
 *   l'attente.
 */
final class WorkDayCalculator
{
    public function __construct(
        private readonly int $minBreakMin = 30,
        private readonly int $minBreakAfterHours = 0,
    ) {
    }

    /**
     * @param list<array{event_type:string, occurred_at:int}> $events triés
     * @param list<array{id:int, label:string, planned_min:int, intervals:list<array{0:int,1:?int}>, en_route_at:?int}> $jobs
     * @return array<string, mixed>
     */
    public function compute(array $events, array $jobs, int $now, bool $isToday): array
    {
        $start = null;
        $end = null;
        $pauses = [];
        $openPause = null;
        foreach ($events as $ev) {
            $t = (int) $ev['occurred_at'];
            switch ($ev['event_type']) {
                case 'day_start':
                    $start ??= $t;
                    break;
                case 'pause_start':
                    $openPause ??= $t;
                    break;
                case 'pause_end':
                    if ($openPause !== null) {
                        $pauses[] = [$openPause, max($openPause, $t)];
                        $openPause = null;
                    }
                    break;
                case 'day_end':
                    $end = $t;
                    break;
            }
        }

        $state = 'none';
        if ($start !== null) {
            $state = $end !== null ? 'ended' : ($isToday ? ($openPause !== null ? 'paused' : 'working') : 'missing_end');
        }
        $lastJobEnd = $this->lastJobEnd($jobs);
        $out = [
            'state' => $state,
            'start' => $start,
            'end' => $end,
            'open_pause_since' => $state === 'paused' ? $openPause : null,
            'proposed_start' => $state === 'none' ? $this->firstJobStart($jobs) : null,
            'proposed_end' => in_array($state, ['missing_end', 'none'], true) ? ($lastJobEnd ?? ($state === 'none' ? null : $this->lastEvent($events))) : null,
            'last_job_end' => $lastJobEnd,
            'amplitude_min' => 0, 'pause_taken_min' => 0, 'pause_retained_min' => 0, 'pause_added_min' => 0,
            'worked_min' => 0, 'chantier_min' => 0, 'route_min' => 0, 'wait_min' => 0,
            'pauses' => [], 'segments' => [], 'jobs' => [],
        ];
        if ($start === null) {
            $out['jobs'] = $this->jobSummaries($jobs);

            return $out;
        }

        // Jusqu'où compte-t-on ? La fin pointée, sinon maintenant (journée en
        // cours), sinon rien (journée non clôturée : heures inconnues).
        $ref = $end ?? ($isToday ? max($start, $now) : null);
        if ($openPause !== null && $ref !== null) {
            $pauses[] = [$openPause, max($openPause, $ref)];
        }
        $out['pauses'] = $pauses;
        if ($ref === null) {
            $out['jobs'] = $this->jobSummaries($jobs);

            return $out;
        }

        $segments = [];
        foreach ($pauses as [$a, $b]) {
            $segments[] = ['type' => 'pause', 'from' => $a, 'to' => $b, 'job' => null];
        }
        foreach ($jobs as $job) {
            $firstStart = null;
            foreach ($job['intervals'] as [$a, $b]) {
                $firstStart = $firstStart === null ? $a : min($firstStart, $a);
                $segments[] = ['type' => 'job', 'from' => $a, 'to' => $b ?? $ref, 'job' => $job['id']];
            }
            if ($job['en_route_at'] !== null && $firstStart !== null && $job['en_route_at'] < $firstStart) {
                $segments[] = ['type' => 'route', 'from' => $job['en_route_at'], 'to' => $firstStart, 'job' => $job['id']];
            }
        }
        // Dans la journée seulement, sans chevauchement (le premier arrivé garde
        // sa place), puis les trous deviennent de l'attente.
        usort($segments, static fn (array $x, array $y): int => [$x['from'], $x['to']] <=> [$y['from'], $y['to']]);
        $clean = [];
        $cursor = $start;
        foreach ($segments as $s) {
            $from = max($s['from'], $cursor, $start);
            $to = min($s['to'], $ref);
            if ($to <= $from) {
                continue;
            }
            if ($from > $cursor) {
                $clean[] = ['type' => 'wait', 'from' => $cursor, 'to' => $from, 'job' => null];
            }
            $clean[] = ['type' => $s['type'], 'from' => $from, 'to' => $to, 'job' => $s['job']];
            $cursor = $to;
        }
        if ($ref > $cursor) {
            $clean[] = ['type' => 'wait', 'from' => $cursor, 'to' => $ref, 'job' => null];
        }

        $sum = ['job' => 0, 'route' => 0, 'wait' => 0, 'pause' => 0];
        foreach ($clean as $s) {
            $sum[$s['type']] += $s['to'] - $s['from'];
        }
        $min = static fn (int $seconds): int => intdiv($seconds + 30, 60);

        $amplitude = $min($ref - $start);
        $taken = $min($sum['pause']);
        $retained = $taken;
        if ($end !== null && $taken < $this->minBreakMin
            && ($this->minBreakAfterHours <= 0 || $amplitude - $taken >= $this->minBreakAfterHours * 60)) {
            $retained = min($this->minBreakMin, $amplitude);
        }

        $out['amplitude_min'] = $amplitude;
        $out['pause_taken_min'] = $taken;
        $out['pause_retained_min'] = $retained;
        $out['pause_added_min'] = $retained - $taken;
        $out['worked_min'] = max(0, $amplitude - $retained);
        $out['chantier_min'] = $min($sum['job']);
        $out['route_min'] = $min($sum['route']);
        // L'attente absorbe les arrondis : les quatre parts font l'amplitude.
        $out['wait_min'] = max(0, $amplitude - $out['chantier_min'] - $out['route_min'] - $taken);
        $out['segments'] = $clean;
        $out['jobs'] = $this->jobSummaries($jobs, $ref);

        return $out;
    }

    /**
     * @param list<array<string,mixed>> $jobs
     * @return list<array<string,mixed>>
     */
    private function jobSummaries(array $jobs, ?int $ref = null): array
    {
        $out = [];
        foreach ($jobs as $job) {
            $real = 0;
            $first = null;
            $open = false;
            foreach ($job['intervals'] as [$a, $b]) {
                $first = $first === null ? $a : min($first, $a);
                if ($b === null) {
                    $open = true;
                }
                $to = $b ?? $ref;
                if ($to !== null && $to > $a) {
                    $real += $to - $a;
                }
            }
            if ($first === null) {
                continue;
            }
            $out[] = [
                'id' => $job['id'],
                'label' => $job['label'],
                'first_start' => $first,
                'real_min' => intdiv($real + 30, 60),
                'planned_min' => (int) $job['planned_min'],
                'running' => $open,
            ];
        }
        usort($out, static fn (array $x, array $y): int => $x['first_start'] <=> $y['first_start']);

        return $out;
    }

    /** @param list<array<string,mixed>> $jobs */
    private function lastJobEnd(array $jobs): ?int
    {
        $last = null;
        foreach ($jobs as $job) {
            foreach ($job['intervals'] as [, $b]) {
                if ($b !== null) {
                    $last = $last === null ? $b : max($last, $b);
                }
            }
        }

        return $last;
    }

    /**
     * Début proposé d'une journée non pointée : départ « En route » du premier
     * chantier, sinon début de son chrono.
     *
     * @param list<array<string,mixed>> $jobs
     */
    private function firstJobStart(array $jobs): ?int
    {
        $first = null;
        foreach ($jobs as $job) {
            foreach ($job['intervals'] as [$a]) {
                $t = $job['en_route_at'] !== null && $job['en_route_at'] < $a ? $job['en_route_at'] : $a;
                $first = $first === null ? $t : min($first, $t);
            }
        }

        return $first;
    }

    /** @param list<array<string,mixed>> $events */
    private function lastEvent(array $events): ?int
    {
        $last = null;
        foreach ($events as $ev) {
            $last = max($last ?? 0, (int) $ev['occurred_at']);
        }

        return $last;
    }

    /** « 8 h 44 », « 45 min », « 0 min ». */
    public static function hm(int $minutes, bool $signed = false): string
    {
        $sign = $minutes < 0 ? '−' : ($signed && $minutes > 0 ? '+' : '');
        $m = abs($minutes);
        if ($m < 60) {
            return $sign . $m . ' min';
        }

        return $sign . intdiv($m, 60) . ' h ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT);
    }
}
