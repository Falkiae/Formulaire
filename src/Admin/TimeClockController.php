<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\TimeClock\TimeClockStats;
use Keepnew\TimeClock\WorkDayService;

/**
 * Pointage des techniciens côté bureau : semaine de chacun, correction d'une
 * journée (tracée), export CSV et statistiques.
 */
final class TimeClockController
{
    public const REASONS = ['Oubli de dépointage', 'Erreur de pointage', 'Autre'];

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly WorkDayService $workDays,
        private readonly TimeClockStats $stats,
    ) {
    }

    /** GET /admin/pointages?semaine=AAAA-MM-JJ&tech=ID&jour=AAAA-MM-JJ */
    public function index(Request $request): Response
    {
        if (!WorkDayService::enabled($this->db)) {
            return $this->missing('Pointages');
        }
        $today = WorkDayService::today();
        $week = $this->date($request->string('semaine')) ?? $this->date($request->string('jour')) ?? $today;
        $monday = TeamService::mondayOf($week);
        $sunday = (new \DateTimeImmutable($monday))->modify('+6 days')->format('Y-m-d');
        $techs = $this->workDays->technicians();

        $weeks = [];
        foreach ($techs as $t) {
            $days = $this->workDays->days((int) $t['id'], $monday, $sunday);
            $contract = $this->workDays->contract($t, $monday, $sunday);
            $offDays = count(array_filter($days, static fn (array $d): bool => $d['status'] === 'off' && (int) (new \DateTimeImmutable($d['date']))->format('N') <= 5));
            // Lun.–ven. toujours, samedi et dimanche seulement s'il y a du pointage.
            $days = array_filter($days, static fn (array $d): bool => (int) (new \DateTimeImmutable($d['date']))->format('N') <= 5 || $d['status'] !== 'none');
            $weeks[] = ['tech' => $t, 'days' => $days, 'contract' => $contract, 'off_days' => $offDays];
        }
        // Les techniciens qui ont pointé d'abord, ceux sans pointage ensuite.
        $quiet = static fn (array $w): bool => array_filter($w['days'], static fn (array $d): bool => !in_array($d['status'], ['none', 'off', 'holiday'], true)) === [];
        usort($weeks, static fn (array $a, array $b): int => $quiet($a) <=> $quiet($b));

        // Journée ouverte dans le panneau : celle demandée, sinon la première à vérifier.
        $selTech = $request->int('tech');
        $selDate = $this->date($request->string('jour'));
        $review = $this->workDays->toReview();
        if ($selDate === null && $review !== []) {
            $first = null;
            foreach ($review as $r) {
                if ($r['date'] >= $monday && $r['date'] <= $sunday) {
                    $first = $r;
                    break;
                }
            }
            if ($first !== null) {
                [$selTech, $selDate] = [$first['technician_id'], $first['date']];
            }
        }
        $panel = null;
        if ($selDate !== null && $selTech > 0) {
            $tech = null;
            foreach ($this->workDays->technicians(false) as $t) {
                if ((int) $t['id'] === $selTech) {
                    $tech = $t;
                }
            }
            if ($tech !== null && $selDate <= $today) {
                $panel = [
                    'tech' => $tech,
                    'day' => $this->workDays->day($selTech, $selDate),
                    'history' => $this->workDays->history($selTech, $selDate),
                ];
            }
        }

        return $this->view->render('admin/timeclock/index', [
            'csrf' => $this->csrf->field(),
            'monday' => $monday,
            'sunday' => $sunday,
            'today' => $today,
            'weeks' => $weeks,
            'review' => $review,
            'panel' => $panel,
            'reasons' => self::REASONS,
            'min_break' => $this->workDays->setting('timeclock.min_break_min', 30),
            'flash' => $this->session->pullFlash('tc_ok'),
            'error' => $this->session->pullFlash('tc_error'),
            'old' => $this->session->pullFlash('tc_old'),
            'can_stats' => (string) $this->session->get('user_role', '') === 'admin',
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** POST /admin/pointages/corriger */
    public function correct(Request $request): Response
    {
        $techId = $request->int('tech');
        $date = $this->date($request->string('jour')) ?? WorkDayService::today();
        $back = '/admin/pointages?jour=' . $date . '&tech=' . $techId;
        if (!WorkDayService::enabled($this->db) || $techId <= 0 || $date > WorkDayService::today()) {
            return Response::redirect('/admin/pointages');
        }
        $reason = $request->string('reason');
        if (!in_array($reason, self::REASONS, true)) {
            $reason = '';
        }
        $detail = trim($request->string('reason_detail'));
        if ($reason === 'Autre') {
            $reason = $detail;
        } elseif ($reason !== '' && $detail !== '') {
            $reason .= ' — ' . $detail;
        }
        $pauses = [];
        foreach ($request->array('pauses') as $p) {
            if (is_array($p)) {
                $pauses[] = [
                    'start' => (string) ($p['start'] ?? ''), 'end' => (string) ($p['end'] ?? ''),
                    'start_id' => (int) ($p['start_id'] ?? 0), 'end_id' => (int) ($p['end_id'] ?? 0),
                ];
            }
        }
        $form = ['start' => $request->string('start'), 'end' => $request->string('end'), 'pauses' => $pauses];
        try {
            $n = $this->workDays->correct($techId, $date, $form, mb_substr($reason, 0, 255), $this->session->userId());
        } catch (\DomainException $e) {
            $this->session->flash('tc_error', $e->getMessage());
            $this->session->flash('tc_old', $form + ['reason' => $request->string('reason'), 'reason_detail' => $detail]);

            return Response::redirect($back);
        }
        $day = $this->workDays->day($techId, $date);
        $this->session->flash('tc_ok', $n === 0 ? 'Rien n\'a changé.' : 'Journée corrigée' . ($day['state'] === 'ended'
            ? ' : ' . \Keepnew\TimeClock\WorkDayCalculator::hm((int) $day['worked_min']) . ' prestées.' : '.'));

        return Response::redirect($back);
    }

    /** GET /admin/pointages/export?du=AAAA-MM-JJ&au=AAAA-MM-JJ */
    public function export(Request $request): Response
    {
        if (!WorkDayService::enabled($this->db)) {
            return Response::redirect('/admin/pointages');
        }
        $from = $this->date($request->string('du')) ?? TeamService::mondayOf(WorkDayService::today());
        $to = $this->date($request->string('au')) ?? (new \DateTimeImmutable($from))->modify('+6 days')->format('Y-m-d');
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $techs = $this->workDays->technicians(false);
        $tech = $request->int('tech');
        if ($tech > 0) {
            $techs = array_values(array_filter($techs, static fn (array $t): bool => (int) $t['id'] === $tech));
        }

        return Response::html($this->stats->csv($techs, $from, $to))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="pointages-' . $from . '-' . $to . '.csv"');
    }

    /** GET /admin/statistiques?periode=mois|mois-precedent|trimestre|annee&tech=ID */
    public function statistics(Request $request): Response
    {
        if (!WorkDayService::enabled($this->db)) {
            return $this->missing('Statistiques');
        }
        $periods = TimeClockStats::periods();
        $key = $request->string('periode', 'mois');
        if (!isset($periods[$key])) {
            $key = 'mois';
        }
        $p = $periods[$key];
        $all = $this->workDays->technicians();
        $techId = $request->int('tech');
        $techs = $techId > 0 ? array_values(array_filter($all, static fn (array $t): bool => (int) $t['id'] === $techId)) : $all;
        if ($techs === []) {
            [$techs, $techId] = [$all, 0];
        }
        $per = $this->stats->perTechnician($techs, $p['from'], $p['to']);
        $durations = $this->stats->durations($p['from'], $p['to'], $techId > 0 ? $techId : null);

        return $this->view->render('admin/timeclock/stats', [
            'csrf' => $this->csrf->field(),
            'periods' => $periods,
            'period' => $key,
            'techs' => $all,
            'tech_id' => $techId,
            'per' => $per,
            'contract' => $this->stats->contractTable($techs),
            'tolerance' => $this->stats->tolerance(),
            'durations' => $durations,
            'flash' => $this->session->pullFlash('tc_ok'),
            'error' => $this->session->pullFlash('tc_error'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** POST /admin/statistiques/ajuster */
    public function adjust(Request $request): Response
    {
        $back = '/admin/statistiques?' . http_build_query(array_filter(['periode' => $request->string('periode'), 'tech' => $request->int('tech') ?: null]));
        $mode = $request->string('mode') === 'workshop' ? 'workshop' : 'onsite';
        try {
            $what = $this->stats->adjust(
                $request->int('service_id'),
                $request->int('variant_id') > 0 ? $request->int('variant_id') : null,
                $mode,
                $request->int('minutes'),
                $this->session->userId(),
            );
            $this->session->flash('tc_ok', 'Durée de « ' . $what . ' » réglée à ' . \Keepnew\TimeClock\WorkDayCalculator::hm(max(5, $request->int('minutes'))) . '. Les prochains créneaux en tiennent compte.');
        } catch (\DomainException $e) {
            $this->session->flash('tc_error', $e->getMessage());
        }

        return Response::redirect($back);
    }

    private function date(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : null;
    }

    private function missing(string $title): Response
    {
        return $this->view->render('admin/timeclock/missing', [
            'title' => $title,
            'user_name' => $this->session->get('user_name'),
        ]);
    }
}
