<?php
/**
 * Ligne du temps d'une journée pointée : début, chantiers, route, attente,
 * pauses, fin.
 *
 * @var array<string,mixed> $day
 * @var callable $e
 */
use Keepnew\Support\Clock;
use Keepnew\TimeClock\WorkDayCalculator;

$tlTime = static fn (int $ts): string => Clock::format(new DateTimeImmutable('@' . $ts), 'G:i');
$tlJobs = [];
foreach ($day['jobs'] as $j) {
    $tlJobs[$j['id']] = $j;
}
$tlRows = [['at' => (int) $day['start'], 'type' => 'start', 'label' => 'Début de journée' . (!empty($day['auto_start']) ? ' (avec « En route »)' : ''), 'detail' => '']];
$seenJob = [];
foreach ($day['segments'] as $s) {
    $dur = intdiv($s['to'] - $s['from'] + 30, 60);
    if ($s['type'] === 'job') {
        $j = $tlJobs[$s['job']] ?? null;
        if (isset($seenJob[$s['job']])) {
            continue; // chrono repris : une seule ligne par chantier
        }
        $seenJob[$s['job']] = true;
        $detail = $j === null ? '' : ($j['running'] ? 'en cours · ' . WorkDayCalculator::hm($j['real_min']) : WorkDayCalculator::hm($j['real_min']) . ' sur place')
            . ($j !== null && $j['planned_min'] > 0 ? ' · prévu ' . WorkDayCalculator::hm($j['planned_min']) : '');
        $tlRows[] = ['at' => $s['from'], 'type' => 'job', 'label' => $j['label'] ?? 'Chantier', 'detail' => $detail];
    } elseif ($dur >= 1) {
        $tlRows[] = ['at' => $s['from'], 'type' => $s['type'], 'label' => ['route' => 'Route', 'wait' => 'Attente', 'pause' => 'Pause'][$s['type']], 'detail' => WorkDayCalculator::hm($dur)];
    }
}
if (!empty($day['end'])) {
    $tlRows[] = ['at' => (int) $day['end'], 'type' => 'end', 'label' => 'Fin de journée', 'detail' => ''];
}
?>
<ol class="tk-tl">
    <?php foreach ($tlRows as $r): ?>
        <li class="tk-tl-row is-<?= $e($r['type']) ?>">
            <b><?= $e($tlTime($r['at'])) ?></b>
            <i aria-hidden="true"></i>
            <span><?= $e($r['label']) ?><?php if ($r['detail'] !== ''): ?><small><?= $e($r['detail']) ?></small><?php endif; ?></span>
        </li>
    <?php endforeach; ?>
</ol>
