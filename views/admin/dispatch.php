<?php
/**
 * Vue : planning du jour — une colonne par technicien sur une grille horaire,
 * la liste « À placer » à côté. Glisser une carte sur une colonne la place
 * (admin-planning.js). Sur téléphone, la même journée en liste.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;
use Keepnew\Technician\Leave;

include __DIR__ . '/calendar/_leave_parts.php';
$qs = $data['filter_qs'];
$data['base_path'] = '/admin/dispatch';
$data['current'] = $data['date'];
// Requis par calendar/_sidebar.php (filtres).
$initials = static fn (string $first, string $last): string => TechColor::initials($first, $last);
$avatarColor = static fn (int $techId): string => TechColor::of($techId)['bg'];

$hm = static fn (?string $t): int => $t === null ? 0 : ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
$dur = static function (int $min): string {
    if ($min <= 0) {
        return '—';
    }
    $h = intdiv($min, 60);
    $m = $min % 60;

    return $h > 0 ? ($m > 0 ? $h . ' h ' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : $h . ' h') : $m . ' min';
};
$euro = static fn (int $cents): string => number_format($cents / 100, 0, ',', ' ') . ' €';
$hour = static fn (int $min): string => intdiv($min, 60) . ':' . str_pad((string) ($min % 60), 2, '0', STR_PAD_LEFT);

$isToday = $data['date'] === $data['today'];
$jobs = $data['jobs'];
$summary = $data['summary'];

// --- Colonnes : techniciens actifs (ou celui du filtre), puis « Sans
// technicien » si un rendez-vous planifié n'a personne.
$techFilter = (int) $data['filters']['technician_id'];
$columns = [];
foreach ($data['technicians'] as $t) {
    if ($techFilter > 0 && (int) $t['id'] !== $techFilter) {
        continue;
    }
    $columns[(int) $t['id']] = [
        'id' => (int) $t['id'],
        'name' => TechColor::shortName($t['first_name'], $t['last_name']),
        'initials' => TechColor::initials($t['first_name'], $t['last_name']),
        'tint' => TechColor::of((int) $t['id']),
        'first' => (string) $t['first_name'],
        // Congé ce jour-là (voir Leave::days), ou null.
        'off' => $data['leave'][(int) $t['id']][$data['date']] ?? null,
        'jobs' => [],
    ];
}
foreach ($jobs as $j) {
    $tid = (int) ($j['technician_id'] ?? 0);
    if (!isset($columns[$tid])) {
        if ($tid > 0) {
            continue; // technicien inactif ou hors filtre
        }
        $columns[0] ??= ['id' => 0, 'name' => 'Sans technicien', 'initials' => '?', 'tint' => TechColor::of(null), 'jobs' => []];
    }
    $columns[$tid]['jobs'][] = $j;
}
// Tournées tapis : un bloc dans la colonne du technicien (lien vers la tournée).
$tours = $data['tours'] ?? [];
foreach ($tours as $t) {
    $tid = (int) ($t['technician_id'] ?? 0);
    if (!isset($columns[$tid])) {
        if ($tid > 0) {
            continue;
        }
        $columns[0] ??= ['id' => 0, 'name' => 'Sans technicien', 'initials' => '?', 'tint' => TechColor::of(null), 'jobs' => []];
    }
    $columns[$tid]['jobs'][] = $t;
}
if ($tours !== []) {
    foreach ($columns as &$col) {
        usort($col['jobs'], static fn (array $a, array $b): int => strcmp((string) $a['start_local'], (string) $b['start_local']));
    }
    unset($col);
}
// Temps bloqué : à côté des rendez-vous, sans compter comme tel.
foreach ($columns as $id => $c) {
    $columns[$id]['cells'] = array_merge($c['jobs'], $data['blocks'][$id][$data['date']] ?? []);
    usort($columns[$id]['cells'], static fn (array $a, array $b): int => strcmp((string) $a['start_local'], (string) $b['start_local']));
}
if (isset($columns[0])) {
    $none = $columns[0];
    unset($columns[0]);
    $columns[0] = $none;
}

// --- Plage horaire : 8 h – 18 h, élargie aux rendez-vous qui débordent.
$startMin = 8 * 60;
$endMin = 18 * 60;
foreach (array_merge($jobs, $tours, ...array_values(array_map(static fn (array $c): array => $c['cells'], $columns))) as $j) {
    if ($j['start_local'] !== null) {
        $startMin = min($startMin, intdiv($hm($j['start_local']), 60) * 60);
        $endMin = max($endMin, (int) ceil(max($hm($j['end_local'] ?? $j['start_local']), $hm($j['start_local']) + 30) / 60) * 60);
    }
}
$endMin = min($endMin, 24 * 60);
$pxPerHour = 64;
$gridHeight = (int) (($endMin - $startMin) / 60 * $pxPerHour);
$top = static fn (int $min): int => (int) round(($min - $startMin) / 60 * $pxPerHour);

$chip = static fn (array $j): array => match (true) {
    !empty($j['entrust']) => ['À confier', 'entrust'],
    isset($j['tour_chip']) => $j['tour_chip'],
    $j['status'] === 'en_route' => ['En route', 'route'],
    $j['status'] === 'in_progress' => ['En cours', 'live'],
    $j['status'] === 'completed' => ['Terminé', 'done'],
    $j['status'] === 'no_show' => ['Absent', 'off'],
    $j['status_variant'] === 'late' => ['À clôturer', 'late'],
    default => ['', ''],
};
$place = static function (array $j): string {
    if (!empty($j['is_tour'])) {
        return (string) $j['where'];
    }
    if ($j['mode'] !== 'workshop') {
        return (string) ($j['city'] ?? '');
    }
    $name = trim((string) ($j['location_name'] ?? ''));

    return $name === '' ? 'Atelier' : (stripos($name, 'atelier') === 0 ? $name : 'Atelier de ' . $name);
};

$mapJobs = [];
foreach ($jobs as $j) {
    if ($j['lat'] !== null && $j['lng'] !== null) {
        $mapJobs[] = ['lat' => (float) $j['lat'], 'lng' => (float) $j['lng'], 'label' => trim(($j['start_local'] ?? '') . ' · ' . $j['customer'])];
    }
}
$activeFilters = ($data['filters']['mode'] !== '' ? 1 : 0) + ($techFilter > 0 ? 1 : 0)
    + ((int) $data['filters']['zone_id'] > 0 || (int) $data['filters']['location_id'] > 0 ? 1 : 0);
$toPlace = $data['unassigned'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= $e($data['csrf_token']) ?>">
    <title>Planning — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <link rel="stylesheet" href="/assets/vendor/leaflet/leaflet.css">
</head>
<body>
    <?php
    // Onglets Planning conscients de la période et des filtres affichés.
    $_knTabLinks = [
        '/admin/calendrier/semaine' => '/admin/calendrier/semaine?date=' . $data['week_of'] . $qs,
        '/admin/calendrier'         => '/admin/calendrier?date=' . $data['month_of'] . $qs,
    ];
    include __DIR__ . '/_nav.php';
    ?>

    <main class="kn-wrap kn-plan-wrap">
        <header class="kn-plan-head">
            <div class="kn-plan-nav">
                <a class="kn-plan-iconbtn" href="/admin/dispatch?date=<?= $e($data['prev']) . $qs ?>" aria-label="Jour précédent" title="Jour précédent">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
                </a>
                <a class="kn-plan-btn<?= $isToday ? ' is-current' : '' ?>" href="/admin/dispatch?date=<?= $e($data['today']) . $qs ?>">Aujourd'hui</a>
                <a class="kn-plan-iconbtn" href="/admin/dispatch?date=<?= $e($data['next']) . $qs ?>" aria-label="Jour suivant" title="Jour suivant">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </a>
            </div>
            <h1><?= $e(ucfirst(mb_strtolower(DateFmt::long($data['date'], false)))) ?></h1>
            <span class="kn-plan-sum">
                <?php if ($summary['job_count'] === 0): ?>
                    Aucun rendez-vous
                <?php else: ?>
                    <?= (int) $summary['job_count'] ?> rendez-vous · <?= $e($dur((int) $summary['total_duration_min'])) ?> · <?= $e($euro((int) $summary['total_tvac_cents'])) ?>
                <?php endif; ?>
                <?php $nRugTours = count(array_filter($tours, static fn (array $t): bool => $t['agenda_kind'] === 'tour')); ?>
                <?php if ($nRugTours > 0): ?> · <?= $nRugTours ?> tournée<?= $nRugTours > 1 ? 's' : '' ?> tapis<?php endif; ?>
            </span>
            <div class="kn-plan-tools">
                <?php $leaveButton($data['date']); ?>
                <?php if ($summary['route_url'] !== null): ?>
                    <a class="kn-plan-btn" href="<?= $e($summary['route_url']) ?>" target="_blank" rel="noopener">Itinéraire</a>
                <?php endif; ?>
                <?php if ($mapJobs !== []): ?>
                    <button type="button" class="kn-plan-btn" data-kn-toggle="kn-plan-map-box" aria-expanded="false" aria-controls="kn-plan-map-box">Carte</button>
                <?php endif; ?>
                <button type="button" class="kn-plan-btn" data-kn-toggle="kn-plan-filters" aria-expanded="<?= $activeFilters > 0 ? 'true' : 'false' ?>" aria-controls="kn-plan-filters">
                    Filtrer<?= $activeFilters > 0 ? ' <span class="kn-plan-count">' . $activeFilters . '</span>' : '' ?>
                </button>
            </div>
        </header>

        <div class="kn-plan-filters" id="kn-plan-filters"<?= $activeFilters > 0 ? '' : ' hidden' ?>>
            <?php include __DIR__ . '/calendar/_sidebar.php'; ?>
        </div>

        <?php foreach ($columns as $c) {
            if ($c['off'] ?? null) {
                $leaveBar($c['first'], array_filter($c['jobs'], static fn (array $j): bool => $j['entrust']));
            }
        } ?>

        <?php if ($mapJobs !== []): ?>
            <div class="kn-plan-mapbox" id="kn-plan-map-box" hidden>
                <div class="kn-schedule-map" id="kn-schedule-map" data-lazy="1" data-jobs="<?= $e(json_encode($mapJobs, JSON_UNESCAPED_UNICODE)) ?>"></div>
            </div>
        <?php endif; ?>

        <div class="kn-dispatch kn-plan-body">
            <?php $trayDraggable = true; include __DIR__ . '/calendar/_tray.php'; ?>

            <section class="kn-plan-board" aria-label="Rendez-vous par technicien">
                <?php if ($columns === []): ?>
                    <p class="kn-plan-empty">Aucun technicien actif. Ajoutez-en dans Équipe et zones.</p>
                <?php else: ?>
                    <div class="kn-plan-scroll">
                        <div class="kn-plan-grid" style="--cols: <?= count($columns) ?>; --hour: <?= $pxPerHour ?>px">
                            <div class="kn-plan-cols-head">
                                <span></span>
                                <?php foreach ($columns as $c): ?>
                                    <?php $load = array_sum(array_map(static fn (array $j): int => (int) $j['active_duration_min'], $c['jobs'])); ?>
                                    <?php $off = $c['off'] ?? null; $fullOff = $off !== null && $off['full']; ?>
                                    <div class="kn-plan-colhead<?= $fullOff ? ' is-off' : '' ?>">
                                        <span class="kn-plan-avatar" style="background: <?= $e($c['tint']['bg']) ?>; color: <?= $e($c['tint']['fg']) ?>" aria-hidden="true"><?= $e($c['initials']) ?></span>
                                        <span class="kn-plan-colname">
                                            <strong><?= $e($c['name']) ?></strong>
                                            <?php if ($fullOff): ?>
                                                <span class="kn-plan-offhead"><?= $offIcon(14) ?>En congé</span>
                                            <?php else: ?>
                                                <span><?= $c['jobs'] === [] ? ($off !== null ? '' : ($c['cells'] !== [] ? 'Aucun RDV' : 'Libre')) : $e(count($c['jobs']) . ' RDV · ' . $dur($load)) ?><?= $off !== null ? ($c['jobs'] !== [] ? ' · ' : '') . 'absent ' . $e(Leave::label($off, $data['date'])) : '' ?></span>
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="kn-plan-rows" style="height: <?= $gridHeight ?>px">
                                <div class="kn-plan-hours" aria-hidden="true">
                                    <?php for ($m = $startMin; $m < $endMin; $m += 60): ?>
                                        <span style="top: <?= $top($m) ?>px"><?= $e($hour($m)) ?></span>
                                    <?php endfor; ?>
                                </div>
                                <?php foreach ($columns as $c): ?>
                                    <?php [$lane, $laneCount] = $lanes($c['cells']); ?>
                                    <?php $off = $c['off'] ?? null; ?>
                                    <div class="kn-plan-col<?= $c['id'] > 0 ? ' is-drop' : '' ?><?= $off !== null && $off['full'] ? ' is-off' : '' ?>"<?= $offAttrs($off, $data['date'], (string) ($c['first'] ?? '')) ?>
                                         <?php if ($c['id'] > 0): ?>data-kn-drop data-tech-first="<?= $e($c['first'] ?? '') ?>" data-tech-id="<?= $c['id'] ?>" data-tech-name="<?= $e($c['name']) ?>"<?php endif; ?>
                                         aria-label="<?= $e($c['name'] . ($off !== null && $off['full'] ? ', en congé ' . Leave::label($off, $data['date']) : '')) ?>">
                                        <?php $offColumn($off, $data['date'], $c['id'], $c['cells'], $startMin, $endMin, $pxPerHour); ?>
                                        <?php foreach ($c['cells'] as $i => $j): ?>
                                            <?php
                                            $s = $hm($j['start_local']);
                                            $en = max($hm($j['end_local'] ?? $j['start_local']), $s + 30);
                                            if (!empty($j['is_block'])) {
                                                $w = 100 / $laneCount[$i];
                                                $h = max(24, $top($en) - $top($s) - 4);
                                                $blockCell($j, 'top: ' . ($top($s) + 2) . 'px; height: ' . $h . 'px; left: calc(' . $lane[$i] * $w . '% + 4px); width: calc(' . $w . '% - 8px)', $h);
                                                continue;
                                            }
                                            [$chipLabel, $chipKind] = $chip($j);
                                            $h = $top($en) - $top($s);
                                            $workshop = $j['mode'] === 'workshop';
                                            $isTour = !empty($j['is_tour']);
                                            // Aussi depuis « Sans technicien » : on glisse la carte sur un technicien pour l'assigner.
                                            $canDrag = !$workshop && !$isTour && in_array($j['status'], ['scheduled'], true);
                                            $w = 100 / $laneCount[$i];
                                            ?>
                                            <a class="kn-plan-job<?= $workshop ? ' is-workshop' : '' ?><?= $isTour ? ' is-tour' : '' ?><?= ($j['agenda_kind'] ?? '') === 'atelier' ? ' is-rug-atelier' : '' ?><?= $isTour && $j['technician_id'] === null ? ' is-alert' : '' ?><?= $j['entrust'] ? ' is-entrust' : '' ?><?= in_array($j['status'], ['completed', 'no_show'], true) ? ' is-done' : '' ?><?= $h < 56 ? ' is-short' : '' ?>"
                                               href="<?= $e($j['href'] ?? '/admin/job/' . (int) $j['id']) ?>"
                                               style="top: <?= $top($s) + 2 ?>px; height: <?= max(24, $h - 4) ?>px; left: calc(<?= $lane[$i] * $w ?>% + 4px); width: calc(<?= $w ?>% - 8px); --bg: <?= $e($c['tint']['bg']) ?>; --fg: <?= $e($c['tint']['fg']) ?>"
                                               <?php if ($canDrag): ?>data-kn-drag data-job-id="<?= (int) $j['id'] ?>" data-duration="<?= max(30, (int) $j['active_duration_min']) ?>" data-label="<?= $e($j['customer']) ?>"<?= !empty($j['muted']) ? ' data-muted="1"' : '' ?> data-scheduled="1" data-from="<?= $e($j['start_local']) ?>" data-tech-id="<?= (int) $c['id'] ?>"<?php endif; ?>>
                                                <span class="kn-plan-job-top">
                                                    <span class="kn-plan-job-time"><?= $e(($j['start_local'] ?? '') . ($chipLabel === '' ? ' – ' . ($j['end_local'] ?? '') : '')) ?></span>
                                                    <?php if ($chipLabel !== ''): ?><span class="kn-plan-chip kn-plan-chip-<?= $e($chipKind) ?>"<?= $chipKind === 'entrust' && empty($j['is_tour']) ? ' data-kn-entrust="' . (int) $j['id'] . '" title="Confier à quelqu\'un"' : '' ?>><?= $e($chipLabel) ?></span><?php endif; ?>
                                                </span>
                                                <span class="kn-plan-job-who"><?= $e($j['customer']) ?><?php if (!empty($j['recurring'])): ?> <span class="kn-rec-ic" title="Rendez-vous récurrent" aria-label="Rendez-vous récurrent">↻</span><?php endif; ?></span>
                                                <span class="kn-plan-job-where"><?= $e($place($j)) ?></span>
                                                <?php if ($h >= 90): ?><span class="kn-plan-job-what"><?= $e($j['services']) ?></span><?php endif; ?>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endforeach; ?>
                                <?php
                                $nowMin = $hm($data['now_local']);
                                if ($isToday && $nowMin >= $startMin && $nowMin <= $endMin): ?>
                                    <div class="kn-plan-now" style="top: <?= $top($nowMin) ?>px" role="img" aria-label="Maintenant, <?= $e($data['now_local']) ?>"></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Téléphone : la journée en liste, technicien par technicien. -->
                    <div class="kn-plan-list">
                        <?php foreach ($columns as $c): ?>
                            <section class="kn-plan-list-tech">
                                <h2>
                                    <span class="kn-plan-avatar" style="background: <?= $e($c['tint']['bg']) ?>; color: <?= $e($c['tint']['fg']) ?>" aria-hidden="true"><?= $e($c['initials']) ?></span>
                                    <?= $e($c['name']) ?>
                                    <?php
                                    $nTours = count(array_filter($c['jobs'], static fn (array $j): bool => ($j['agenda_kind'] ?? '') === 'tour'));
                                    $nAtelier = count(array_filter($c['jobs'], static fn (array $j): bool => ($j['agenda_kind'] ?? '') === 'atelier'));
                                    $nJobs = count($c['jobs']) - $nTours - $nAtelier;
                                    $bits = array_filter([$nJobs > 0 ? $nJobs . ' RDV' : '', $nTours > 0 ? 'tournée tapis' : '', $nAtelier > 0 ? 'atelier tapis' : '']);
                                    ?>
                                    <?php $off = $c['off'] ?? null; ?>
                                    <span><?= $off !== null && $off['full'] ? 'En congé' : ($c['jobs'] === [] ? ($c['cells'] !== [] ? 'Aucun RDV' : 'Libre') : $e(implode(' · ', $bits))) ?></span>
                                </h2>
                                <?php if ($off !== null): ?>
                                    <a class="kn-plan-offline" href="/admin/techniciens/<?= $c['id'] ?>#conges"><?= $offIcon(20) ?><span><?= $e(ucfirst(($off['full'] ? '' : 'absent ') . Leave::label($off, $data['date']))) ?><?php if ($off['reason'] !== ''): ?><i> · <?= $e($off['reason']) ?></i><?php endif; ?></span></a>
                                <?php endif; ?>
                                <?php foreach ($c['cells'] as $j): ?>
                                    <?php if (!empty($j['is_block'])) { $blockRow($j); continue; } ?>
                                    <?php [$chipLabel, $chipKind] = $chip($j); ?>
                                    <a class="kn-plan-list-job<?= !empty($j['is_tour']) ? ' is-tour' : '' ?><?= ($j['agenda_kind'] ?? '') === 'atelier' ? ' is-rug-atelier' : '' ?><?= in_array($j['status'], ['completed', 'no_show'], true) ? ' is-done' : '' ?><?= $j['entrust'] ? ' is-entrust' : '' ?>" href="<?= $e($j['href'] ?? '/admin/job/' . (int) $j['id']) ?>" style="--fg: <?= $e($c['tint']['fg']) ?>">
                                        <span class="kn-plan-list-time"><?= $e($j['start_local'] ?? '') ?><small><?= $e($j['end_local'] ?? '') ?></small></span>
                                        <span class="kn-plan-list-body">
                                            <strong><?= $e($j['customer']) ?><?php if (!empty($j['recurring'])): ?> <span class="kn-rec-ic" title="Rendez-vous récurrent" aria-label="Rendez-vous récurrent">↻</span><?php endif; ?></strong>
                                            <span><?= $e(trim($place($j) . ' · ' . $j['services'], ' ·')) ?></span>
                                        </span>
                                        <?php if ($chipLabel !== ''): ?><span class="kn-plan-chip kn-plan-chip-<?= $e($chipKind) ?>"<?= $chipKind === 'entrust' && empty($j['is_tour']) ? ' data-kn-entrust="' . (int) $j['id'] . '"' : '' ?>><?= $e($chipLabel) ?></span><?php endif; ?>
                                    </a>
                                <?php endforeach; ?>
                            </section>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </main>

    <?php include __DIR__ . '/calendar/_place_dialog.php'; ?>
    <?php include __DIR__ . '/calendar/_leave_dialogs.php'; ?>
    <div class="kn-plan-toast" id="kn-plan-toast" role="status" aria-live="polite" hidden></div>

    <script>window.KN_PLAN = <?= json_encode(['date' => $data['date'], 'start' => $startMin, 'end' => $endMin, 'hour' => $pxPerHour], JSON_UNESCAPED_UNICODE) ?>;</script>
    <script src="/assets/vendor/leaflet/leaflet.js"></script>
    <script src="/assets/admin-schedule-map.js"></script>
    <script src="/assets/admin-adder.js"></script>
    <script src="/assets/admin-job-panel.js"></script>
    <script src="/assets/payment-fix.js" defer></script>
    <script src="/assets/admin-reschedule.js"></script>
    <script src="/assets/admin-planning.js"></script>
    <script src="/assets/admin-leave.js"></script>
</body>
</html>
