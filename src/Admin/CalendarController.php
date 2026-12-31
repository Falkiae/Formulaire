<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Support\Clock;
use Keepnew\Technician\Leave;
use Keepnew\Technician\TechnicianRepository;
use Keepnew\Zone\ZoneRepository;

/**
 * Calendrier des prestations : vues mensuelle et hebdomadaire, en lecture,
 * avec filtres atelier/domicile et par technicien. Complète le dispatch
 * (agenda du jour) pour la vue d'ensemble.
 *
 * Tout le raisonnement de dates est fait en heure belge (concern d'affichage) ;
 * DispatchService::range() convertit les bornes en UTC pour la requête.
 */
final class CalendarController
{
    private const MONTHS_FR = [
        1 => 'janvier', 2 => 'février', 3 => 'mars', 4 => 'avril', 5 => 'mai', 6 => 'juin',
        7 => 'juillet', 8 => 'août', 9 => 'septembre', 10 => 'octobre', 11 => 'novembre', 12 => 'décembre',
    ];
    private const DAYS_FR = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly DispatchService $dispatch,
        private readonly ZoneRepository $zones,
        private readonly TechnicianRepository $technicians,
        private readonly Csrf $csrf,
    ) {
    }

    /** Planificateur ou admin : peut placer et déplacer (le comptable lit). */
    private function canEdit(): bool
    {
        return in_array((string) $this->session->get('user_role'), ['admin', 'dispatcher'], true);
    }

    /**
     * GET /admin/calendrier?date=YYYY-MM — vue mensuelle.
     */
    public function month(Request $request): Response
    {
        $tz = new \DateTimeZone(Clock::DISPLAY_TZ);
        $param = $request->string('date');
        $anchor = preg_match('/^\d{4}-\d{2}$/', $param) === 1
            ? new \DateTimeImmutable($param . '-01', $tz)
            : (new \DateTimeImmutable('now', $tz))->modify('first day of this month');
        $anchor = $anchor->setTime(0, 0);

        $firstOfMonth = $anchor->modify('first day of this month');
        $lastOfMonth = $anchor->modify('last day of this month');

        // Grille : du lundi précédant (ou égal) le 1er, au dimanche suivant (ou égal) la fin.
        $gridStart = $firstOfMonth->modify('-' . (((int) $firstOfMonth->format('N')) - 1) . ' days');
        $gridEnd = $lastOfMonth->modify('+' . (7 - (int) $lastOfMonth->format('N')) . ' days');

        $filters = ScheduleFilters::parse($request);
        $today = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $leave = $this->dispatch->leave($gridStart->format('Y-m-d'), $gridEnd->format('Y-m-d'));
        $jobs = Leave::mark($this->dispatch->range($gridStart->format('Y-m-d'), $gridEnd->format('Y-m-d'), $filters), $leave, $today);
        $byDate = $this->groupByDate($jobs);
        $capacity = $this->dispatch->capacityByDate($gridStart->format('Y-m-d'), $gridEnd->format('Y-m-d'), (int) $filters['technician_id']);
        $tours = [];
        foreach (Leave::mark($this->dispatch->rugTours($gridStart->format('Y-m-d'), $gridEnd->format('Y-m-d'), $filters), $leave, $today) as $t) {
            $tours[$t['date']][] = $t;
        }

        $month = (int) $anchor->format('n');

        // Construit les semaines (lignes de 7 jours).
        $weeks = [];
        $cursor = $gridStart;
        while ($cursor <= $gridEnd) {
            $week = [];
            for ($i = 0; $i < 7; $i++) {
                $d = $cursor->format('Y-m-d');
                $dayJobs = $byDate[$d] ?? [];
                $week[] = [
                    'date' => $d,
                    'day' => (int) $cursor->format('j'),
                    'in_month' => (int) $cursor->format('n') === $month,
                    'is_today' => $d === $today,
                    'is_past' => $d < $today,
                    'jobs' => $dayJobs,
                    'count' => count(array_filter($dayJobs, static fn (array $j): bool => $j['status'] !== 'no_show')),
                    'tours' => $tours[$d] ?? [],
                    'booked_min' => array_sum(array_map(static fn (array $j): int => (int) $j['active_duration_min'], $dayJobs)) + self::tourMinutes($tours[$d] ?? []),
                    'capacity_min' => $capacity[$d] ?? 0,
                    'to_entrust' => count(array_filter(array_merge($dayJobs, $tours[$d] ?? []), static fn (array $j): bool => $j['entrust'])),
                    'off' => self::offOn($leave, $d, (int) $filters['technician_id']),
                ];
                $cursor = $cursor->modify('+1 day');
            }
            $weeks[] = $week;
        }

        return $this->view->render('admin/calendar/month', [
            'weeks' => $weeks,
            'day_labels' => self::DAYS_FR,
            'label' => ucfirst(self::MONTHS_FR[$month]) . ' ' . $anchor->format('Y'),
            'this_month' => (new \DateTimeImmutable('now', $tz))->format('Y-m'),
            'current' => $anchor->format('Y-m'),
            'prev' => $anchor->modify('-1 month')->format('Y-m'),
            'next' => $anchor->modify('+1 month')->format('Y-m'),
            'week_of' => $firstOfMonth->format('Y-m-d'),
            'filters' => $filters,
            'filter_qs' => ScheduleFilters::queryString($filters),
            'technicians' => $this->dispatch->activeTechnicians(),
            'can_edit' => $this->canEdit(),
            'blocks_on' => $this->dispatch->blocksEnabled(),
            'csrf_token' => $this->csrf->token(),
            'today' => $today,
            'territories' => ScheduleFilters::territories($this->zones, $this->technicians),
            'day_link' => '/admin/dispatch?date=' . $firstOfMonth->format('Y-m-d') . ScheduleFilters::queryString($filters),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * GET /admin/calendrier/semaine?date=YYYY-MM-DD — vue hebdomadaire.
     */
    public function week(Request $request): Response
    {
        $tz = new \DateTimeZone(Clock::DISPLAY_TZ);
        $param = $request->string('date');
        $anchor = preg_match('/^\d{4}-\d{2}-\d{2}$/', $param) === 1
            ? new \DateTimeImmutable($param, $tz)
            : new \DateTimeImmutable('now', $tz);
        $anchor = $anchor->setTime(0, 0);

        $monday = $anchor->modify('-' . (((int) $anchor->format('N')) - 1) . ' days');
        $sunday = $monday->modify('+6 days');

        $filters = ScheduleFilters::parse($request);
        // Tous les techniciens d'abord, pour compter les rendez-vous de
        // chacun sur les boutons de choix ; le filtre s'applique ensuite.
        $today = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $leave = $this->dispatch->leave($monday->format('Y-m-d'), $sunday->format('Y-m-d'));
        $all = Leave::mark($this->dispatch->range($monday->format('Y-m-d'), $sunday->format('Y-m-d'), ['technician_id' => 0] + $filters), $leave, $today);
        $perTech = [];
        foreach ($all as $j) {
            $perTech[(int) ($j['technician_id'] ?? 0)] = ($perTech[(int) ($j['technician_id'] ?? 0)] ?? 0) + 1;
        }
        $techId = (int) $filters['technician_id'];
        $jobs = $techId > 0 ? array_values(array_filter($all, static fn (array $j): bool => (int) $j['technician_id'] === $techId)) : $all;
        $byDate = $this->groupByDate($jobs);
        $capacity = $this->dispatch->capacityByDate($monday->format('Y-m-d'), $sunday->format('Y-m-d'), $techId);
        $tours = [];
        foreach (Leave::mark($this->dispatch->rugTours($monday->format('Y-m-d'), $sunday->format('Y-m-d'), $filters), $leave, $today) as $t) {
            $tours[$t['date']][] = $t;
        }

        // Temps bloqué : une carte par créneau, même pour plusieurs personnes.
        $blocks = [];
        foreach ($this->dispatch->blockList($monday->format('Y-m-d'), $sunday->format('Y-m-d'), $techId) as $b) {
            $blocks[$b['date']][] = $b;
        }

        $days = [];
        $cursor = $monday;
        for ($i = 0; $i < 7; $i++) {
            $d = $cursor->format('Y-m-d');
            $dayJobs = $byDate[$d] ?? [];
            $days[] = [
                'date' => $d,
                'label' => self::DAYS_FR[$i] . ' ' . $cursor->format('j'),
                'is_today' => $d === $today,
                'jobs' => $dayJobs,
                'tours' => $tours[$d] ?? [],
                'booked_min' => array_sum(array_map(static fn (array $j): int => (int) $j['active_duration_min'], $dayJobs)) + self::tourMinutes($tours[$d] ?? []),
                'capacity_min' => $capacity[$d] ?? 0,
                'off' => self::offOn($leave, $d, $techId),
                'blocks' => $blocks[$d] ?? [],
            ];
            $cursor = $cursor->modify('+1 day');
        }

        return $this->view->render('admin/calendar/week', [
            'days' => $days,
            'label' => $this->weekLabel($monday, $sunday),
            'today' => $today,
            'now_local' => Clock::format(Clock::nowUtc(), 'H:i'),
            'this_week' => (new \DateTimeImmutable('now', $tz))->modify('monday this week')->format('Y-m-d'),
            'per_tech' => $perTech,
            // Congés de la semaine : [technicien][date], voir Leave::days().
            'leave' => $leave,
            'blocks_on' => $this->dispatch->blocksEnabled(),
            'total_week' => count($all),
            'unassigned' => $techId > 0 && $this->canEdit() ? $this->dispatch->unscheduledJobs() : [],
            'can_edit' => $this->canEdit(),
            'csrf_token' => $this->csrf->token(),
            'current' => $monday->format('Y-m-d'),
            'prev' => $monday->modify('-7 days')->format('Y-m-d'),
            'next' => $monday->modify('+7 days')->format('Y-m-d'),
            'month_of' => $monday->format('Y-m'),
            'filters' => $filters,
            'filter_qs' => ScheduleFilters::queryString($filters),
            'technicians' => $this->dispatch->activeTechnicians(),
            'territories' => ScheduleFilters::territories($this->zones, $this->technicians),
            'day_link' => '/admin/dispatch?date=' . $monday->format('Y-m-d') . ScheduleFilters::queryString($filters),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * Temps pris par les tournées tapis d'un jour (celles qui ont un
     * technicien) : il occupe l'agenda comme un rendez-vous. La présence à
     * l'atelier, elle, laisse le technicien libre pour d'autres travaux.
     *
     * @param list<array<string,mixed>> $tours
     */
    private static function tourMinutes(array $tours): int
    {
        return array_sum(array_map(static fn (array $t): int => $t['technician_id'] !== null && ($t['agenda_kind'] ?? 'tour') === 'tour' ? (int) $t['active_duration_min'] : 0, $tours));
    }

    /**
     * Qui est en congé toute la journée, un jour où il travaille d'habitude.
     *
     * @param array<int, array<string, array{full:bool, works:bool}>> $leave voir Leave::days()
     * @return list<int>
     */
    private static function offOn(array $leave, string $date, int $technicianId): array
    {
        return array_values(array_filter(array_keys($leave), static fn (int $id): bool => ($technicianId === 0 || $id === $technicianId)
            && ($leave[$id][$date]['full'] ?? false) && $leave[$id][$date]['works']));
    }

    /** « 14 – 20 décembre », « 28 décembre – 3 janvier 2027 ». */
    private function weekLabel(\DateTimeImmutable $monday, \DateTimeImmutable $sunday): string
    {
        $m1 = (int) $monday->format('n');
        $m2 = (int) $sunday->format('n');
        $year = $sunday->format('Y') !== (new \DateTimeImmutable('now', new \DateTimeZone(Clock::DISPLAY_TZ)))->format('Y') ? ' ' . $sunday->format('Y') : '';

        return $m1 === $m2
            ? $monday->format('j') . ' – ' . $sunday->format('j') . ' ' . self::MONTHS_FR[$m2] . $year
            : $monday->format('j') . ' ' . self::MONTHS_FR[$m1] . ' – ' . $sunday->format('j') . ' ' . self::MONTHS_FR[$m2] . $year;
    }

    /**
     * @param list<array<string,mixed>> $jobs
     * @return array<string, list<array<string,mixed>>>
     */
    private function groupByDate(array $jobs): array
    {
        $byDate = [];
        foreach ($jobs as $job) {
            $date = $job['date_local'];
            if ($date === null) {
                continue;
            }
            $byDate[$date][] = $job;
        }

        return $byDate;
    }
}
