<?php

declare(strict_types=1);

namespace Keepnew\TimeClock;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * Statistiques du pointage : heures par rapport au contrat, répartition de la
 * journée, productivité et durée réelle des prestations par rapport au
 * catalogue.
 */
final class TimeClockStats
{
    /** Écart toléré (en %) avant de proposer d'ajuster une durée du catalogue. */
    public const ADJUST_GAP_PCT = 10;
    /** Nombre minimum d'unités mesurées pour comparer une durée. */
    public const MIN_UNITS = 5;

    public function __construct(
        private readonly Database $db,
        private readonly WorkDayService $workDays,
    ) {
    }

    /**
     * Périodes proposées, relatives à aujourd'hui.
     *
     * @return array<string, array{label:string, from:string, to:string}>
     */
    public static function periods(?string $today = null): array
    {
        $t = new \DateTimeImmutable($today ?? WorkDayService::today());
        $month = $t->modify('first day of this month');
        $prev = $month->modify('-1 month');
        $q = intdiv((int) $t->format('n') - 1, 3);
        $qStart = $t->setDate((int) $t->format('Y'), $q * 3 + 1, 1);
        $months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $ord = ['1er', '2e', '3e', '4e'];

        return [
            'mois' => ['label' => ucfirst($months[(int) $month->format('n') - 1]), 'from' => $month->format('Y-m-d'), 'to' => $month->modify('last day of this month')->format('Y-m-d')],
            'mois-precedent' => ['label' => ucfirst($months[(int) $prev->format('n') - 1]), 'from' => $prev->format('Y-m-d'), 'to' => $prev->modify('last day of this month')->format('Y-m-d')],
            'trimestre' => ['label' => $ord[$q] . ' trimestre', 'from' => $qStart->format('Y-m-d'), 'to' => $qStart->modify('+2 months')->modify('last day of this month')->format('Y-m-d')],
            'annee' => ['label' => 'Année ' . $t->format('Y'), 'from' => $t->format('Y') . '-01-01', 'to' => $t->format('Y') . '-12-31'],
        ];
    }

    /** Tolérance (en %) autour des heures dues. */
    public function tolerance(): float
    {
        return (float) max(0, $this->workDays->setting('timeclock.tolerance_pct', 3));
    }

    /**
     * Heures prestées / dues sur le mois, le trimestre et l'année en cours.
     *
     * @param list<array<string,mixed>> $techs
     * @return list<array{tech:array<string,mixed>, cells:array<string, array{worked:int,due:int,diff:int,pct:float,review:int,verdict:string}>}>
     */
    public function contractTable(array $techs): array
    {
        $periods = self::periods();
        $tol = $this->tolerance();
        $out = [];
        foreach ($techs as $t) {
            $cells = [];
            foreach (['mois', 'trimestre', 'annee'] as $k) {
                $c = $this->workDays->contract($t, $periods[$k]['from'], $periods[$k]['to']);
                $c['verdict'] = $c['due'] <= 0 ? 'none' : ($c['pct'] > $tol ? 'over' : ($c['pct'] < -$tol ? 'under' : 'ok'));
                $cells[$k] = $c;
            }
            $out[] = ['tech' => $t, 'cells' => $cells];
        }

        return $out;
    }

    /**
     * Alertes de l'Accueil : technicien hors tolérance sur le trimestre, dès
     * que deux semaines d'heures dues sont passées.
     *
     * @return list<array{tech:array<string,mixed>, worked:int, due:int, diff:int, pct:float}>
     */
    public function quarterAlerts(): array
    {
        $p = self::periods()['trimestre'];
        $tol = $this->tolerance();
        $out = [];
        foreach ($this->workDays->technicians() as $t) {
            $c = $this->workDays->contract($t, $p['from'], $p['to']);
            $twoWeeks = (int) round(((float) $t['weekly_hours']) * 60 * 2);
            if ($c['due'] >= $twoWeeks && abs($c['pct']) > $tol) {
                $out[] = ['tech' => $t] + $c;
            }
        }

        return $out;
    }

    /**
     * Par technicien : jours pointés, heures, répartition, prestations et
     * chiffre d'affaires HTVA sur la période.
     *
     * @param list<array<string,mixed>> $techs
     * @return list<array<string,mixed>>
     */
    public function perTechnician(array $techs, string $from, string $to): array
    {
        $to = min($to, WorkDayService::today());
        $out = [];
        foreach ($techs as $t) {
            $row = ['tech' => $t, 'days' => 0, 'worked' => 0, 'chantier' => 0, 'route' => 0, 'wait' => 0, 'pause' => 0, 'jobs' => 0, 'revenue' => 0];
            if ($to >= $from) {
                foreach ($this->workDays->days((int) $t['id'], $from, $to) as $d) {
                    if ($d['state'] !== 'ended') {
                        continue;
                    }
                    $row['days']++;
                    $row['worked'] += $d['worked_min'];
                    $row['chantier'] += $d['chantier_min'];
                    $row['route'] += $d['route_min'];
                    $row['wait'] += $d['wait_min'];
                    $row['pause'] += $d['pause_taken_min'];
                }
                [$row['jobs'], $row['revenue']] = $this->jobsAndRevenue((int) $t['id'], $from, $to);
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Prestations terminées et chiffre d'affaires HTVA d'un technicien.
     * Un passage d'abonnement vaut le prix de l'abonnement ÷ nombre de
     * nettoyages (HTVA) × voitures décomptées.
     *
     * @return array{0:int, 1:int}
     */
    private function jobsAndRevenue(int $technicianId, string $from, string $to): array
    {
        [$a, $b] = $this->utcRange($from, $to);
        $row = $this->db->selectOne(
            "SELECT COUNT(DISTINCT j.id) AS n, COALESCE(SUM(bi.line_total_cents), 0) AS cents
               FROM jobs j LEFT JOIN booking_items bi ON bi.job_id = j.id
              WHERE j.technician_id = :t AND j.status = 'completed' AND j.scheduled_start >= :a AND j.scheduled_start < :b",
            ['t' => $technicianId, 'a' => $a, 'b' => $b],
        ) ?? ['n' => 0, 'cents' => 0];
        $cents = (int) $row['cents'];
        try {
            $subs = $this->db->scalar(
                "SELECT COALESCE(SUM(-l.delta * s.price_cents / NULLIF(s.total_cleanings, 0)), 0)
                   FROM subscription_ledger l
                   JOIN subscriptions s ON s.id = l.subscription_id
                   JOIN jobs j ON j.booking_id = l.booking_id
                  WHERE l.kind = 'passage' AND j.technician_id = :t AND j.status = 'completed'
                    AND j.scheduled_start >= :a AND j.scheduled_start < :b",
                ['t' => $technicianId, 'a' => $a, 'b' => $b],
            );
            $cents += (int) round(((float) $subs) / 1.21);
        } catch (\PDOException) {
            // Abonnements pas encore installés (migration 021).
        }

        return [(int) $row['n'], $cents];
    }

    /**
     * Durée réelle par unité, par prestation (service, taille, mode), comparée
     * à la durée actuelle du catalogue. Le chrono d'une intervention est
     * réparti entre ses lignes au prorata de leur durée prévue.
     *
     * @return list<array<string,mixed>>
     */
    public function durations(string $from, string $to, ?int $technicianId = null): array
    {
        [$a, $b] = $this->utcRange($from, $to);
        $params = ['a' => $a, 'b' => $b];
        $techSql = '';
        if ($technicianId !== null) {
            $techSql = ' AND j.technician_id = :t';
            $params['t'] = $technicianId;
        }
        $entries = $this->db->select(
            "SELECT t.job_id, t.entry_type, t.occurred_at FROM time_entries t JOIN jobs j ON j.id = t.job_id
              WHERE j.status = 'completed' AND j.scheduled_start >= :a AND j.scheduled_start < :b{$techSql}
                AND NOT EXISTS (SELECT 1 FROM time_entries x WHERE x.corrects_id = t.id)
              ORDER BY t.job_id, t.occurred_at, t.id",
            $params,
        );
        $real = [];
        $open = [];
        foreach ($entries as $e) {
            $jid = (int) $e['job_id'];
            $ts = (new \DateTimeImmutable((string) $e['occurred_at'], new \DateTimeZone('UTC')))->getTimestamp();
            if (in_array($e['entry_type'], ['start', 'resume'], true)) {
                $open[$jid] ??= $ts;
            } elseif (isset($open[$jid])) {
                $real[$jid] = ($real[$jid] ?? 0) + max(0, $ts - $open[$jid]);
                unset($open[$jid]);
            }
        }
        $real = array_filter($real, static fn (int $s): bool => $s >= 60);
        if ($real === []) {
            return [];
        }

        $ids = implode(',', array_map('intval', array_keys($real)));
        $items = $this->db->select(
            "SELECT bi.job_id, bi.service_id, bi.variant_id, bi.mode, bi.quantity, bi.unit_duration_min,
                    s.name AS service, s.base_duration_min, v.label AS variant, v.duration_delta_min, v.duration_override_min,
                    dm.active_duration_min AS mode_duration
               FROM booking_items bi
               JOIN services s ON s.id = bi.service_id
               LEFT JOIN service_variants v ON v.id = bi.variant_id
               LEFT JOIN service_delivery_modes dm ON dm.service_id = bi.service_id AND dm.mode = bi.mode
              WHERE bi.job_id IN ({$ids})",
        );
        // Jobs dont une ligne est hors catalogue : impossible de répartir.
        $byJob = [];
        foreach ($items as $it) {
            $byJob[(int) $it['job_id']][] = $it;
        }
        $custom = [];
        foreach ($this->db->select("SELECT DISTINCT job_id FROM booking_items WHERE job_id IN ({$ids}) AND service_id IS NULL") as $r) {
            $custom[(int) $r['job_id']] = true;
        }

        $groups = [];
        foreach ($byJob as $jid => $list) {
            if (isset($custom[$jid])) {
                continue;
            }
            $weights = array_map(static fn (array $it): int => max(1, (int) $it['unit_duration_min']) * max(1, (int) $it['quantity']), $list);
            $sum = array_sum($weights);
            foreach ($list as $i => $it) {
                $key = $it['service_id'] . '-' . ($it['variant_id'] ?? 0) . '-' . $it['mode'];
                $base = $it['mode_duration'] !== null ? (int) $it['mode_duration'] : (int) $it['base_duration_min'];
                $catalog = $it['variant_id'] === null ? $base
                    : ($it['duration_override_min'] !== null ? (int) $it['duration_override_min'] : $base + (int) $it['duration_delta_min']);
                $groups[$key] ??= [
                    'service_id' => (int) $it['service_id'],
                    'variant_id' => $it['variant_id'] !== null ? (int) $it['variant_id'] : null,
                    'mode' => (string) $it['mode'],
                    'label' => (string) $it['service'] . ($it['variant'] ? ' — ' . $it['variant'] : ''),
                    'mode_label' => $it['mode'] === 'workshop' ? 'Atelier' : 'À domicile',
                    'base' => $base,
                    'catalog' => max(1, $catalog),
                    'units' => 0,
                    'seconds' => 0.0,
                ];
                $groups[$key]['units'] += max(1, (int) $it['quantity']);
                $groups[$key]['seconds'] += $real[$jid] * $weights[$i] / $sum;
            }
        }
        $out = [];
        foreach ($groups as $g) {
            $g['real'] = (int) round($g['seconds'] / 60 / max(1, $g['units']));
            $g['gap_pct'] = ($g['real'] - $g['catalog']) / $g['catalog'] * 100;
            $g['enough'] = $g['units'] >= self::MIN_UNITS;
            $g['suggest'] = $g['enough'] && abs($g['gap_pct']) > self::ADJUST_GAP_PCT ? max(5, (int) (round($g['real'] / 5) * 5)) : null;
            if ($g['suggest'] === $g['catalog']) {
                $g['suggest'] = null;
            }
            unset($g['seconds']);
            $out[] = $g;
        }
        usort($out, static fn (array $x, array $y): int => [!$x['enough'], -$x['units'], $x['label']] <=> [!$y['enough'], -$y['units'], $y['label']]);

        return $out;
    }

    /**
     * Applique une durée mesurée au catalogue : la taille (écart par rapport à
     * la base), sinon la durée du mode, sinon la durée de base du service.
     */
    public function adjust(int $serviceId, ?int $variantId, string $mode, int $minutes, ?int $userId): string
    {
        $minutes = max(5, min(1440, $minutes));
        $service = $this->db->selectOne('SELECT id, name, base_duration_min FROM services WHERE id = :id', ['id' => $serviceId]);
        if ($service === null) {
            throw new \DomainException('Service introuvable.');
        }
        $modeRow = $this->db->selectOne(
            'SELECT id, active_duration_min FROM service_delivery_modes WHERE service_id = :s AND mode = :m',
            ['s' => $serviceId, 'm' => $mode],
        );
        $base = $modeRow !== null && $modeRow['active_duration_min'] !== null ? (int) $modeRow['active_duration_min'] : (int) $service['base_duration_min'];
        if ($variantId !== null) {
            $variant = $this->db->selectOne('SELECT id, label FROM service_variants WHERE id = :v AND service_id = :s', ['v' => $variantId, 's' => $serviceId]);
            if ($variant === null) {
                throw new \DomainException('Taille introuvable.');
            }
            $this->db->run(
                'UPDATE service_variants SET duration_delta_min = :d, duration_override_min = NULL WHERE id = :v',
                ['d' => $minutes - $base, 'v' => $variantId],
            );
            $what = $service['name'] . ' — ' . $variant['label'];
        } elseif ($modeRow !== null && $modeRow['active_duration_min'] !== null) {
            $this->db->run('UPDATE service_delivery_modes SET active_duration_min = :d WHERE id = :id', ['d' => $minutes, 'id' => (int) $modeRow['id']]);
            $what = (string) $service['name'];
        } else {
            $this->db->run('UPDATE services SET base_duration_min = :d WHERE id = :id', ['d' => $minutes, 'id' => $serviceId]);
            $what = (string) $service['name'];
        }
        $this->db->insert('audit_log', [
            'user_id' => $userId,
            'action' => 'catalog.duration_from_stats',
            'entity_type' => 'service',
            'entity_id' => $serviceId,
            'new_values' => json_encode(['variant_id' => $variantId, 'mode' => $mode, 'minutes' => $minutes], JSON_UNESCAPED_UNICODE),
        ]);

        return $what;
    }

    /**
     * CSV des heures, une ligne par technicien et par jour pointé.
     *
     * @param list<array<string,mixed>> $techs
     */
    public function csv(array $techs, string $from, string $to): string
    {
        $to = min($to, WorkDayService::today());
        $time = static fn (?int $ts): string => $ts !== null ? Clock::format(new \DateTimeImmutable('@' . $ts), 'H:i') : '';
        $dec = static fn (int $m): string => number_format($m / 60, 2, ',', '');
        $rows = [['Technicien', 'Date', 'Début', 'Fin', 'Pause prise (min)', 'Pause retenue (min)', 'Heures prestées', 'Heures (décimal)', 'Statut']];
        foreach ($techs as $t) {
            if ($to < $from) {
                break;
            }
            $name = trim($t['first_name'] . ' ' . $t['last_name']);
            $total = 0;
            foreach ($this->workDays->days((int) $t['id'], $from, $to) as $date => $d) {
                if (in_array($d['status'], ['none', 'holiday'], true)) {
                    continue;
                }
                $ended = $d['state'] === 'ended';
                $total += $ended ? $d['worked_min'] : 0;
                $rows[] = [
                    $name, (new \DateTimeImmutable($date))->format('d/m/Y'), $time($d['start']), $time($d['end']),
                    $ended ? (string) $d['pause_taken_min'] : '', $ended ? (string) $d['pause_retained_min'] : '',
                    $ended ? WorkDayCalculator::hm($d['worked_min']) : '', $ended ? $dec($d['worked_min']) : '',
                    WorkDayService::STATUS_LABELS[$d['status']] ?? $d['status'],
                ];
            }
            $due = $this->workDays->dueMinutes($t, $from, $to);
            $rows[] = [$name, 'Total', '', '', '', '', WorkDayCalculator::hm($total), $dec($total), 'Dû : ' . WorkDayCalculator::hm($due) . ' (' . $dec($due) . ')'];
        }
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            fputcsv($fh, $r, ';', '"', '');
        }
        rewind($fh);

        return (string) stream_get_contents($fh);
    }

    /** @return array{0:string, 1:string} bornes UTC [début, lendemain de fin[ */
    private function utcRange(string $from, string $to): array
    {
        return [
            Clock::fromDisplay($from . ' 00:00:00')->format('Y-m-d H:i:s'),
            Clock::fromDisplay((new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00')->format('Y-m-d H:i:s'),
        ];
    }
}
