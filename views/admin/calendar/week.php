<?php
/**
 * Vue : planning de la semaine.
 * - Un technicien choisi : sa semaine sur une grille horaire, un jour par
 *   colonne, avec « À placer » à côté (glisser une carte sur un jour).
 * - Tous : chaque jour en liste, chaque carte à la teinte du technicien.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\TechColor;
use Keepnew\Technician\Leave;

include __DIR__ . '/_leave_parts.php';
$qs = $data['filter_qs'];
$data['base_path'] = '/admin/calendrier/semaine';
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
$hour = static fn (int $min): string => intdiv($min, 60) . ':' . str_pad((string) ($min % 60), 2, '0', STR_PAD_LEFT);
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

$techId = (int) $data['filters']['technician_id'];
$techById = [];
foreach ($data['technicians'] as $t) {
    $techById[(int) $t['id']] = $t;
}
$single = $techId > 0 && isset($techById[$techId]);
$tech = $single ? $techById[$techId] : null;
$tint = TechColor::of($single ? $techId : null);
$canDrag = $single && $data['can_edit'];

$weekJobs = array_merge(...array_map(static fn (array $d): array => $d['jobs'], $data['days']));
// Rendez-vous, tournées tapis et temps bloqué d'un jour, dans l'ordre de l'heure.
foreach ($data['days'] as &$day) {
    $day['tours'] ??= [];
    $day['items'] = array_merge($day['jobs'], $day['tours'], $day['blocks']);
    usort($day['items'], static fn (array $a, array $b): int => strcmp((string) $a['start_local'], (string) $b['start_local']));
}
unset($day);
$weekTours = array_values(array_filter(
    array_merge(...array_map(static fn (array $d): array => $d['tours'], $data['days'])),
    static fn (array $t): bool => $t['agenda_kind'] === 'tour',
));
$dayCount = static function (array $d): string {
    $n = count(array_filter($d['tours'], static fn (array $t): bool => $t['agenda_kind'] === 'tour'));

    return count($d['jobs']) . ' RDV' . ($n > 0 ? ' · ' . $n . ' tournée' . ($n > 1 ? 's' : '') : '');
};
/** Pour qui le temps est bloqué : « Équipe », sinon les prénoms (ou les initiales). */
$blockWho = static function (array $b, bool $short = false) use ($techById): string {
    if (count($techById) > 1 && count($b['techs']) === count($techById)) {
        return $short ? 'Équipe' : 'Toute l\'équipe';
    }
    if ($short && count($b['techs']) > 3) {
        return count($b['techs']) . ' pers.';
    }

    return $short
        ? implode(' ', array_map(static fn (int $id): string => isset($techById[$id]) ? TechColor::initials($techById[$id]['first_name'], $techById[$id]['last_name']) : '', $b['techs']))
        : \Keepnew\Technician\TimeBlocks::names(array_map(static fn (int $id): string => (string) ($techById[$id]['first_name'] ?? ''), $b['techs']));
};
// Bandeaux de congé (vue de toute l'équipe) : jours d'absence qui se suivent.
$bands = [];
foreach ($single ? [] : $techById as $id => $t) {
    $run = null;
    foreach ([...$data['days'], null] as $i => $d) {
        $off = $d !== null ? ($data['leave'][$id][$d['date']] ?? null) : null;
        $off = $off !== null && $off['full'] ? $off : null;
        if ($off !== null && $off['works']) {
            $run ??= ['id' => $id, 'from' => $i + 1, 'to' => $i + 2, 'text' => 'en congé ' . Leave::span($off['since'], $off['until']) . ($off['reason'] !== '' ? ' · ' . $off['reason'] : '')];
            $run['to'] = $i + 2;
        }
        if ($off === null && $run !== null) {
            $bands[] = $run;
            $run = null;
        }
    }
}
$weekMin = array_sum(array_map(static fn (array $j): int => (int) $j['active_duration_min'], $weekJobs));

// Un jour sans horaire ni rendez-vous est « fermé » : colonne étroite. Un jour
// de congé, lui, reste affiché comme tel.
$isClosed = static fn (array $d): bool => $d['capacity_min'] === 0 && $d['jobs'] === [] && $d['tours'] === [] && $d['off'] === [] && $d['blocks'] === [];
$dayState = static fn (array $d): string => $isClosed($d) ? 'Fermé' : ($single && $d['off'] !== [] && $d['jobs'] === [] ? 'En congé' : $dayCount($d));

// Plage horaire de la grille (vue d'un technicien).
$startMin = 8 * 60;
$endMin = 18 * 60;
foreach (array_merge($weekJobs, ...array_map(static fn (array $d): array => array_merge($d['tours'], $d['blocks']), $data['days'])) as $j) {
    if ($j['start_local'] !== null) {
        $startMin = min($startMin, intdiv($hm($j['start_local']), 60) * 60);
        $endMin = max($endMin, (int) ceil(max($hm($j['end_local'] ?? $j['start_local']), $hm($j['start_local']) + 30) / 60) * 60);
    }
}
$endMin = min($endMin, 24 * 60);
$pxPerHour = 64;
$top = static fn (int $min): int => (int) round(($min - $startMin) / 60 * $pxPerHour);
$colTemplate = '56px ' . implode(' ', array_map(static fn (array $d): string => $isClosed($d) ? '84px' : 'minmax(130px, 1fr)', $data['days']));
$listTemplate = implode(' ', array_map(static fn (array $d): string => $isClosed($d) ? '84px' : 'minmax(150px, 1fr)', $data['days']));
$load = static fn (array $d): int => $d['capacity_min'] > 0 ? (int) min(100, round($d['booked_min'] / $d['capacity_min'] * 100)) : ($d['booked_min'] > 0 ? 100 : 0);

$link = static function (array $over) use ($data): string {
    $p = array_filter([
        'date' => $data['current'],
        'mode' => $data['filters']['mode'] ?: null,
        'tech' => $data['filters']['technician_id'] ?: null,
        'zone_id' => $data['filters']['zone_id'] ?: null,
        'location_id' => $data['filters']['location_id'] ?: null,
    ], static fn ($v): bool => $v !== null && $v !== '' && $v !== 0);

    return '/admin/calendrier/semaine?' . http_build_query(array_filter(array_merge($p, $over), static fn ($v): bool => $v !== null));
};
$activeFilters = ($data['filters']['mode'] !== '' ? 1 : 0)
    + ((int) $data['filters']['zone_id'] > 0 || (int) $data['filters']['location_id'] > 0 ? 1 : 0);
$toPlace = $data['unassigned'];
$trayDraggable = $canDrag;
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= $e($data['csrf_token']) ?>">
    <title>Planning de la semaine — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <link rel="stylesheet" href="/assets/vendor/leaflet/leaflet.css">
</head>
<body>
    <?php
    $_knTabLinks = [
        '/admin/dispatch'   => $data['day_link'],
        '/admin/calendrier' => '/admin/calendrier?date=' . $data['month_of'] . $qs,
    ];
    include dirname(__DIR__) . '/_nav.php';
    ?>

    <main class="kn-wrap kn-plan-wrap">
        <header class="kn-plan-head">
            <div class="kn-plan-nav">
                <a class="kn-plan-iconbtn" href="<?= $e($link(['date' => $data['prev']])) ?>" aria-label="Semaine précédente" title="Semaine précédente">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
                </a>
                <a class="kn-plan-btn<?= $data['current'] === $data['this_week'] ? ' is-current' : '' ?>" href="<?= $e($link(['date' => $data['this_week']])) ?>">Cette semaine</a>
                <a class="kn-plan-iconbtn" href="<?= $e($link(['date' => $data['next']])) ?>" aria-label="Semaine suivante" title="Semaine suivante">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </a>
            </div>
            <h1><?= $e($data['label']) ?></h1>
            <span class="kn-plan-sum"><?= count($weekJobs) ?> rendez-vous · <?= $e($dur($weekMin)) ?><?= $weekTours !== [] ? ' · ' . count($weekTours) . ' tournée' . (count($weekTours) > 1 ? 's' : '') . ' tapis' : '' ?></span>
            <div class="kn-plan-tools">
                <?php if ($data['can_edit']) { $leaveButton(max($data['today'], $data['current']), $single ? $techId : 0); } ?>
                <button type="button" class="kn-plan-btn" data-kn-toggle="kn-plan-filters" aria-expanded="<?= $activeFilters > 0 ? 'true' : 'false' ?>" aria-controls="kn-plan-filters">
                    Filtrer<?= $activeFilters > 0 ? ' <span class="kn-plan-count">' . $activeFilters . '</span>' : '' ?>
                </button>
            </div>
        </header>

        <nav class="kn-plan-techs" aria-label="Technicien affiché">
            <span class="kn-plan-techs-label">Afficher :</span>
            <a class="kn-plan-techbtn" href="<?= $e($link(['tech' => null])) ?>"<?= $single ? '' : ' aria-current="true"' ?>>
                Tous <span><?= (int) $data['total_week'] ?> RDV</span>
            </a>
            <?php foreach ($data['technicians'] as $t): ?>
                <?php $c = TechColor::of((int) $t['id']); ?>
                <a class="kn-plan-techbtn" href="<?= $e($link(['tech' => (int) $t['id']])) ?>"<?= $techId === (int) $t['id'] ? ' aria-current="true"' : '' ?>>
                    <span class="kn-plan-avatar is-sm" style="background: <?= $e($c['bg']) ?>; color: <?= $e($c['fg']) ?>" aria-hidden="true"><?= $e(TechColor::initials($t['first_name'], $t['last_name'])) ?></span>
                    <?= $e(TechColor::shortName($t['first_name'], $t['last_name'])) ?>
                    <span><?= (int) ($data['per_tech'][(int) $t['id']] ?? 0) ?> RDV</span>
                    <?php $offs = array_filter($data['leave'][(int) $t['id']] ?? [], static fn (array $o): bool => $o['full'] && $o['works']); ?>
                    <?php if ($offs !== []): ?><span class="kn-plan-offchip">congé <?= $e(implode(', ', array_unique(array_map(static fn (array $o): string => Leave::short($o['since'], $o['until']), $offs)))) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="kn-plan-filters" id="kn-plan-filters"<?= $activeFilters > 0 ? '' : ' hidden' ?>>
            <?php include __DIR__ . '/_sidebar.php'; ?>
        </div>

        <div class="kn-cal-main kn-plan-body">
            <?php if ($canDrag): ?>
                <?php include __DIR__ . '/_tray.php'; ?>
            <?php endif; ?>

            <section class="kn-plan-board" aria-label="<?= $e($single ? 'Semaine de ' . TechColor::shortName($tech['first_name'], $tech['last_name']) : 'Semaine de toute l\'équipe') ?>">
                <?php if ($single): ?>
                    <div class="kn-plan-scroll">
                        <div class="kn-plan-grid" style="--hour: <?= $pxPerHour ?>px; min-width: 860px">
                            <div class="kn-plan-cols-head" style="grid-template-columns: <?= $e($colTemplate) ?>">
                                <span></span>
                                <?php foreach ($data['days'] as $d): ?>
                                    <a class="kn-plan-dayhead<?= $d['is_today'] ? ' is-today' : '' ?>" href="/admin/dispatch?date=<?= $e($d['date']) . $qs ?>">
                                        <span class="kn-plan-dayhead-top"><b><?= $e($d['label']) ?></b><span><?= $e($dayState($d)) ?></span></span>
                                        <?php if (!$isClosed($d)): ?>
                                            <span class="kn-plan-bar" aria-hidden="true"><span style="width: <?= $load($d) ?>%"<?= $load($d) >= 90 ? ' class="is-full"' : '' ?>></span></span>
                                        <?php endif; ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                            <div class="kn-plan-rows" style="grid-template-columns: <?= $e($colTemplate) ?>; height: <?= (int) (($endMin - $startMin) / 60 * $pxPerHour) ?>px">
                                <div class="kn-plan-hours" aria-hidden="true">
                                    <?php for ($m = $startMin; $m < $endMin; $m += 60): ?>
                                        <span style="top: <?= $top($m) ?>px"><?= $e($hour($m)) ?></span>
                                    <?php endfor; ?>
                                </div>
                                <?php foreach ($data['days'] as $d): ?>
                                    <?php $off = $data['leave'][$techId][$d['date']] ?? null; $off = $off !== null && ($off['works'] || !$isClosed($d)) ? $off : null; ?>
                                    <div class="kn-plan-col<?= $off !== null && $off['full'] ? ' is-off' : '' ?><?= $d['is_today'] ? ' is-today' : '' ?><?= $isClosed($d) ? ' is-closed' : '' ?><?= $d['date'] < $data['today'] ? ' is-past' : '' ?>"
                                         <?php if ($canDrag && !$isClosed($d) && $d['date'] >= $data['today']): ?>data-kn-drop data-tech-id="<?= $techId ?>" data-tech-name="<?= $e(TechColor::shortName($tech['first_name'], $tech['last_name'])) ?>" data-date="<?= $e($d['date']) ?>"<?php endif; ?><?= $offAttrs($off, $d['date'], (string) $tech['first_name']) ?>
                                         aria-label="<?= $e($d['label'] . ($off !== null && $off['full'] ? ', en congé' : '')) ?>">
                                        <?php $offColumn($off, $d['date'], $data['can_edit'] ? $techId : 0, $d['items'], $startMin, $endMin, $pxPerHour); ?>
                                        <?php [$lane, $laneCount] = $lanes($d['items']); ?>
                                        <?php foreach ($d['items'] as $i => $j): ?>
                                            <?php
                                            $s = $hm($j['start_local']);
                                            $en = max($hm($j['end_local'] ?? $j['start_local']), $s + 30);
                                            if (!empty($j['is_block'])) {
                                                $h = max(24, $top($en) - $top($s) - 4);
                                                $blockCell($j, 'top: ' . ($top($s) + 2) . 'px; height: ' . $h . 'px; left: calc(' . $lane[$i] * $w . '% + 4px); width: calc(' . $w . '% - 8px)', $h);
                                                continue;
                                            }
                                            [$chipLabel, $chipKind] = $chip($j);
                                            $h = $top($en) - $top($s);
                                            $workshop = $j['mode'] === 'workshop';
                                            $isTour = !empty($j['is_tour']);
                                            $drag = $canDrag && !$workshop && !$isTour && $j['status'] === 'scheduled' && $d['date'] >= $data['today'];
                                            ?>
                                            <a class="kn-plan-job<?= $workshop ? ' is-workshop' : '' ?><?= $isTour ? ' is-tour' : '' ?><?= ($j['agenda_kind'] ?? '') === 'atelier' ? ' is-rug-atelier' : '' ?><?= $isTour && $j['technician_id'] === null ? ' is-alert' : '' ?><?= $j['entrust'] ? ' is-entrust' : '' ?><?= in_array($j['status'], ['completed', 'no_show'], true) ? ' is-done' : '' ?><?= $h < 56 ? ' is-short' : '' ?>"
                                               href="<?= $e($j['href'] ?? '/admin/job/' . (int) $j['id']) ?>"
                                               style="top: <?= $top($s) + 2 ?>px; height: <?= max(24, $h - 4) ?>px; left: calc(<?= $lane[$i] * $w ?>% + 4px); width: calc(<?= $w ?>% - 8px); --bg: <?= $e($tint['bg']) ?>; --fg: <?= $e($tint['fg']) ?>"
                                               <?php if ($drag): ?>data-kn-drag data-job-id="<?= (int) $j['id'] ?>" data-duration="<?= max(30, (int) $j['active_duration_min']) ?>" data-label="<?= $e($j['customer']) ?>"<?= !empty($j['muted']) ? ' data-muted="1"' : '' ?> data-scheduled="1" data-from="<?= $e($j['start_local']) ?>" data-tech-id="<?= $techId ?>" data-date="<?= $e($d['date']) ?>"<?php endif; ?>>
                                                <span class="kn-plan-job-top">
                                                    <span class="kn-plan-job-time"><?= $e(($j['start_local'] ?? '') . ($chipLabel === '' ? ' – ' . ($j['end_local'] ?? '') : '')) ?></span>
                                                    <?php if ($chipLabel !== ''): ?><span class="kn-plan-chip kn-plan-chip-<?= $e($chipKind) ?>"<?= $chipKind === 'entrust' && empty($j['is_tour']) && $data['can_edit'] ? ' data-kn-entrust="' . (int) $j['id'] . '" title="Confier à quelqu\'un"' : '' ?>><?= $e($chipLabel) ?></span><?php endif; ?>
                                                </span>
                                                <span class="kn-plan-job-who"><?= $e($j['customer']) ?><?php if (!empty($j['recurring'])): ?> <span class="kn-rec-ic" title="Rendez-vous récurrent" aria-label="Rendez-vous récurrent">↻</span><?php endif; ?></span>
                                                <span class="kn-plan-job-where"><?= $e($place($j)) ?></span>
                                            </a>
                                        <?php endforeach; ?>
                                        <?php $nowMin = $hm($data['now_local']); ?>
                                        <?php if ($d['is_today'] && $nowMin >= $startMin && $nowMin <= $endMin): ?>
                                            <div class="kn-plan-now" style="top: <?= $top($nowMin) ?>px" role="img" aria-label="Maintenant, <?= $e($data['now_local']) ?>"></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="kn-plan-scroll">
                        <div class="kn-plan-week" style="grid-template-columns: <?= $e($listTemplate) ?>">
                            <?php foreach ($data['days'] as $d): ?>
                                <a class="kn-plan-dayhead<?= $d['is_today'] ? ' is-today' : '' ?><?= $isClosed($d) ? ' is-closed' : '' ?>" href="/admin/dispatch?date=<?= $e($d['date']) . $qs ?>">
                                    <span class="kn-plan-dayhead-top"><b><?= $e($d['label']) ?></b><span><?= $e($dayState($d)) ?></span></span>
                                    <?php if (!$isClosed($d)): ?>
                                        <span class="kn-plan-bar" aria-hidden="true"><span style="width: <?= $load($d) ?>%"<?= $load($d) >= 90 ? ' class="is-full"' : '' ?>></span></span>
                                    <?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                            <?php if ($bands !== []): ?>
                                <!-- Congés : un bandeau par personne, sur ses jours d'absence. -->
                                <div class="kn-plan-bands" style="grid-template-columns: <?= $e($listTemplate) ?>">
                                    <?php foreach ($bands as $b): ?>
                                        <?php $c = TechColor::of($b['id']); $t = $techById[$b['id']]; ?>
                                        <div class="kn-plan-band" style="grid-column: <?= $b['from'] ?> / <?= $b['to'] ?>" title="<?= $e($t['first_name'] . ' ' . $b['text']) ?>">
                                            <span class="kn-plan-avatar is-xs" style="background: <?= $e($c['bg']) ?>; color: <?= $e($c['fg']) ?>" aria-hidden="true"><?= $e(TechColor::initials($t['first_name'], $t['last_name'])) ?></span>
                                            <b><?= $e($t['first_name']) ?></b>
                                            <span><?= $e($b['to'] - $b['from'] > 1 ? $b['text'] : 'en congé') ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <?php foreach ($data['days'] as $d): ?>
                                <div class="kn-plan-weekday<?= $d['is_today'] ? ' is-today' : '' ?><?= $isClosed($d) ? ' is-closed' : '' ?>">
                                    <div class="kn-plan-weekday-list">
                                        <?php foreach ($d['items'] as $j): ?>
                                            <?php if (!empty($j['is_block'])): ?>
                                                <?php $tag = $data['can_edit'] ? 'button' : 'div'; ?>
                                                <<?= $tag ?><?= $data['can_edit'] ? ' type="button"' . $blockAttrs($j) : '' ?> class="kn-plan-mini is-block" title="<?= $e($j['start_local'] . ' – ' . $j['end_local'] . ' · ' . $j['title'] . ' · ' . $blockWho($j)) ?>">
                                                    <span class="kn-plan-mini-top"><b><?= $e($j['start_local']) ?></b><span><?= $e($blockWho($j, true)) ?></span></span>
                                                    <span class="kn-plan-mini-block"><?= $lockIcon(13) ?><?= $e($j['title']) ?></span>
                                                </<?= $tag ?>>
                                                <?php continue; ?>
                                            <?php endif; ?>
                                            <?php $c = TechColor::of($j['technician_id'] !== null ? (int) $j['technician_id'] : null); $t = $techById[(int) ($j['technician_id'] ?? 0)] ?? null; ?>
                                            <a class="kn-plan-mini<?= in_array($j['status'], ['completed', 'no_show'], true) ? ' is-done' : '' ?><?= $j['mode'] === 'workshop' ? ' is-workshop' : '' ?><?= !empty($j['is_tour']) ? ' is-tour' : '' ?><?= ($j['agenda_kind'] ?? '') === 'atelier' ? ' is-rug-atelier' : '' ?><?= !empty($j['is_tour']) && $j['technician_id'] === null ? ' is-alert' : '' ?><?= $j['entrust'] ? ' is-entrust' : '' ?>" href="<?= $e($j['href'] ?? '/admin/job/' . (int) $j['id']) ?>" style="--bg: <?= $e($c['bg']) ?>; --fg: <?= $e($c['fg']) ?>"
                                               title="<?= $e(($j['start_local'] ?? '') . ' · ' . $j['customer'] . ' · ' . $j['services']) ?>">
                                                <span class="kn-plan-mini-top"><b><?= $e($j['start_local'] ?? '') ?></b><span><?= $e($t ? TechColor::initials($t['first_name'], $t['last_name']) : '—') ?></span></span>
                                                <span class="kn-plan-mini-who"><?= $e($j['customer']) ?><?php if (!empty($j['recurring'])): ?> <span class="kn-rec-ic" title="Rendez-vous récurrent" aria-label="Rendez-vous récurrent">↻</span><?php endif; ?></span>
                                                <span class="kn-plan-mini-where"><?= $e($place($j)) ?></span>
                                                <?php if ($j['entrust']): ?><span class="kn-plan-chip kn-plan-chip-entrust"<?= empty($j['is_tour']) && $data['can_edit'] ? ' data-kn-entrust="' . (int) $j['id'] . '" title="Confier à quelqu\'un"' : '' ?>>À confier</span><?php endif; ?>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Téléphone : la semaine en liste, jour par jour. -->
                <div class="kn-plan-list">
                    <?php foreach ($data['days'] as $d): ?>
                        <?php if ($isClosed($d)) { continue; } ?>
                        <section class="kn-plan-list-tech">
                            <h2><?= $e($d['label']) ?><?= $d['is_today'] ? ' · aujourd\'hui' : '' ?> <span><?= $e($dayState($d)) ?></span></h2>
                            <?php if ($d['off'] !== []): ?>
                                <p class="kn-plan-offline"><?= $offIcon(20) ?><span>En congé<?= $single ? $e(($data['leave'][$techId][$d['date']]['until'] > $d['date'] ? ' ' : ', ') . Leave::label($data['leave'][$techId][$d['date']], $d['date'])) : ' : ' . $e(implode(', ', array_map(static fn (int $id): string => (string) ($techById[$id]['first_name'] ?? ''), $d['off']))) ?></span></p>
                            <?php endif; ?>
                            <?php foreach ($d['items'] as $j): ?>
                                <?php if (!empty($j['is_block'])) { $blockRow($j, $single ? '' : $blockWho($j)); continue; } ?>
                                <?php $c = TechColor::of($j['technician_id'] !== null ? (int) $j['technician_id'] : null); [$chipLabel, $chipKind] = $chip($j); $t = $techById[(int) ($j['technician_id'] ?? 0)] ?? null; ?>
                                <a class="kn-plan-list-job<?= !empty($j['is_tour']) ? ' is-tour' : '' ?><?= ($j['agenda_kind'] ?? '') === 'atelier' ? ' is-rug-atelier' : '' ?><?= in_array($j['status'], ['completed', 'no_show'], true) ? ' is-done' : '' ?><?= $j['entrust'] ? ' is-entrust' : '' ?>" href="<?= $e($j['href'] ?? '/admin/job/' . (int) $j['id']) ?>" style="--fg: <?= $e($c['fg']) ?>">
                                    <span class="kn-plan-list-time"><?= $e($j['start_local'] ?? '') ?><small><?= $e($j['end_local'] ?? '') ?></small></span>
                                    <span class="kn-plan-list-body">
                                        <strong><?= $e($j['customer']) ?><?php if (!empty($j['recurring'])): ?> <span class="kn-rec-ic" title="Rendez-vous récurrent" aria-label="Rendez-vous récurrent">↻</span><?php endif; ?></strong>
                                        <span><?= $e(trim(($t && !$single ? TechColor::shortName($t['first_name'], $t['last_name']) . ' · ' : '') . $place($j), ' ·')) ?></span>
                                    </span>
                                    <?php if ($chipLabel !== ''): ?><span class="kn-plan-chip kn-plan-chip-<?= $e($chipKind) ?>"<?= $chipKind === 'entrust' && empty($j['is_tour']) && $data['can_edit'] ? ' data-kn-entrust="' . (int) $j['id'] . '"' : '' ?>><?= $e($chipLabel) ?></span><?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        </section>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>
        <?php if (!$single && $data['can_edit']): ?>
            <p class="kn-plan-foot">Choisissez un technicien pour voir sa semaine heure par heure et y glisser les rendez-vous à placer.</p>
        <?php endif; ?>
    </main>

    <?php if ($canDrag): ?>
        <?php include __DIR__ . '/_place_dialog.php'; ?>
    <?php endif; ?>
    <?php if ($data['can_edit']): ?>
        <?php include __DIR__ . '/_leave_dialogs.php'; ?>
    <?php endif; ?>
    <div class="kn-plan-toast" id="kn-plan-toast" role="status" aria-live="polite" hidden></div>

    <script>window.KN_PLAN = <?= json_encode(['date' => $data['current'], 'start' => $startMin, 'end' => $endMin, 'hour' => $pxPerHour], JSON_UNESCAPED_UNICODE) ?>;</script>
    <script src="/assets/vendor/leaflet/leaflet.js"></script>
    <script src="/assets/admin-adder.js"></script>
    <script src="/assets/admin-job-panel.js"></script>
    <script src="/assets/payment-fix.js" defer></script>
    <script src="/assets/admin-reschedule.js"></script>
    <script src="/assets/admin-planning.js"></script>
    <script src="/assets/admin-leave.js"></script>
</body>
</html>
