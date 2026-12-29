<?php
/**
 * Vue : planning du mois. Chaque jour montre son nombre de rendez-vous et
 * sa charge (temps réservé / temps de travail prévu) ; un clic ouvre le jour.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\TechColor;

include __DIR__ . '/_leave_parts.php';
$qs = $data['filter_qs'];
$techById = array_column($data['technicians'], null, 'id');
$data['base_path'] = '/admin/calendrier';
$initials = static fn (string $first, string $last): string => \Keepnew\Support\TechColor::initials($first, $last);
$avatarColor = static fn (int $techId): string => \Keepnew\Support\TechColor::of($techId)['bg'];

$dur = static function (int $min): string {
    $h = intdiv($min, 60);
    $m = $min % 60;

    return $h > 0 ? ($m > 0 ? $h . ' h ' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : $h . ' h') : $m . ' min';
};
$link = static function (array $over) use ($data): string {
    $p = array_filter([
        'date' => $data['current'],
        'mode' => $data['filters']['mode'] ?: null,
        'tech' => $data['filters']['technician_id'] ?: null,
        'zone_id' => $data['filters']['zone_id'] ?: null,
        'location_id' => $data['filters']['location_id'] ?: null,
    ], static fn ($v): bool => $v !== null && $v !== '' && $v !== 0);

    return '/admin/calendrier?' . http_build_query(array_merge($p, $over));
};
$activeFilters = ($data['filters']['mode'] !== '' ? 1 : 0)
    + ((int) $data['filters']['technician_id'] > 0 ? 1 : 0)
    + ((int) $data['filters']['zone_id'] > 0 || (int) $data['filters']['location_id'] > 0 ? 1 : 0);

$monthJobs = 0;
$monthMin = 0;
foreach ($data['weeks'] as $week) {
    foreach ($week as $cell) {
        if ($cell['in_month']) {
            $monthJobs += $cell['count'];
            $monthMin += $cell['booked_min'];
        }
    }
}
$dayNames = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= $e($data['csrf_token']) ?>">
    <title>Planning du mois — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php
    $_knTabLinks = [
        '/admin/dispatch'           => $data['day_link'],
        '/admin/calendrier/semaine' => '/admin/calendrier/semaine?date=' . $data['week_of'] . $qs,
    ];
    include dirname(__DIR__) . '/_nav.php';
    ?>

    <main class="kn-wrap kn-plan-wrap">
        <header class="kn-plan-head">
            <div class="kn-plan-nav">
                <a class="kn-plan-iconbtn" href="<?= $e($link(['date' => $data['prev']])) ?>" aria-label="Mois précédent" title="Mois précédent">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
                </a>
                <a class="kn-plan-btn<?= $data['current'] === $data['this_month'] ? ' is-current' : '' ?>" href="<?= $e($link(['date' => $data['this_month']])) ?>">Ce mois-ci</a>
                <a class="kn-plan-iconbtn" href="<?= $e($link(['date' => $data['next']])) ?>" aria-label="Mois suivant" title="Mois suivant">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </a>
            </div>
            <h1><?= $e($data['label']) ?></h1>
            <span class="kn-plan-sum"><?= $monthJobs ?> rendez-vous · <?= $e($dur($monthMin)) ?></span>
            <div class="kn-plan-tools">
                <?php if ($data['can_edit']) { $leaveButton(max($data['today'], $data['current'] . '-01'), (int) $data['filters']['technician_id']); } ?>
                <button type="button" class="kn-plan-btn" data-kn-toggle="kn-plan-filters" aria-expanded="<?= $activeFilters > 0 ? 'true' : 'false' ?>" aria-controls="kn-plan-filters">
                    Filtrer<?= $activeFilters > 0 ? ' <span class="kn-plan-count">' . $activeFilters . '</span>' : '' ?>
                </button>
            </div>
        </header>

        <div class="kn-plan-filters" id="kn-plan-filters"<?= $activeFilters > 0 ? '' : ' hidden' ?>>
            <?php include __DIR__ . '/_sidebar.php'; ?>
        </div>

        <section class="kn-month" aria-label="<?= $e($data['label']) ?>">
            <div class="kn-month-head" aria-hidden="true">
                <?php foreach ($data['day_labels'] as $dl): ?>
                    <span><?= $e($dl) ?></span>
                <?php endforeach; ?>
            </div>
            <div class="kn-month-grid">
                <?php foreach ($data['weeks'] as $week): ?>
                    <?php foreach ($week as $i => $cell): ?>
                        <?php
                        if (!$cell['in_month']) {
                            echo '<span class="kn-month-cell is-out" aria-hidden="true"><span class="kn-month-num">' . (int) $cell['day'] . '</span></span>';
                            continue;
                        }
                        $rugTours = array_values(array_filter($cell['tours'], static fn (array $t): bool => $t['agenda_kind'] === 'tour'));
                        $atelier = array_values(array_filter($cell['tours'], static fn (array $t): bool => $t['agenda_kind'] === 'atelier'));
                        $nobody = array_filter($atelier, static fn (array $t): bool => $t['technician_id'] === null) !== [];
                        $cap = (int) $cell['capacity_min'];
                        $booked = (int) $cell['booked_min'];
                        $offNames = array_map(static fn (int $id): string => (string) ($techById[$id]['first_name'] ?? ''), $cell['off']);
                        $closed = $cap === 0 && $cell['count'] === 0 && $cell['tours'] === [] && $cell['off'] === [];
                        $pct = $cap > 0 ? (int) min(100, round($booked / $cap * 100)) : ($booked > 0 ? 100 : 0);
                        $full = !$closed && !$cell['is_past'] && $pct >= 90;
                        $free = max(0, $cap - $booked);
                        $state = match (true) {
                            $closed => 'Fermé',
                            $cell['is_past'] => 'Passé',
                            $full => 'Presque complet',
                            $cap > 0 => $dur($free) . ' libres',
                            default => '',
                        };
                        $aria = $dayNames[$i] . ' ' . $cell['day'] . ' : ' . ($cell['off'] !== [] ? 'en congé ' . implode(', ', $offNames) . ', ' : '') . ($cell['to_entrust'] > 0 ? $cell['to_entrust'] . ' à confier, ' : '') . ($closed ? 'fermé' : $cell['count'] . ' rendez-vous' . ($rugTours !== [] ? ', ' . count($rugTours) . ' tournée' . (count($rugTours) > 1 ? 's' : '') . ' tapis' : '') . ($nobody ? ', personne à l\'atelier pour accueillir les tapis' : ($atelier !== [] ? ', présence à l\'atelier' : '')) . ($state !== '' && !$cell['is_past'] ? ', ' . mb_strtolower($state) : ''));
                        ?>
                        <a class="kn-month-cell<?= $cell['is_today'] ? ' is-today' : '' ?><?= $cell['is_past'] ? ' is-past' : '' ?><?= $closed ? ' is-closed' : '' ?><?= $full ? ' is-full' : '' ?>"
                           href="/admin/dispatch?date=<?= $e($cell['date']) . $qs ?>" aria-label="<?= $e($aria) ?>">
                            <span class="kn-month-top">
                                <span class="kn-month-num"><?= (int) $cell['day'] ?></span>
                                <?php if ($cell['count'] > 0): ?><span class="kn-month-count"><?= (int) $cell['count'] ?> RDV</span><?php endif; ?>
                            </span>
                            <?php if (!$closed): ?>
                                <span class="kn-plan-bar" aria-hidden="true"><span style="width: <?= $pct ?>%"<?= $full ? ' class="is-full"' : '' ?>></span></span>
                            <?php endif; ?>
                            <?php if ($rugTours !== []): ?>
                                <span class="kn-month-tour"><?= count($rugTours) > 1 ? count($rugTours) . ' tournées tapis' : 'Tournée tapis ' . $e($rugTours[0]['start_local']) ?></span>
                            <?php endif; ?>
                            <?php if ($nobody): ?>
                                <span class="kn-month-tour is-alert">Atelier : personne</span>
                            <?php elseif ($atelier !== []): ?>
                                <span class="kn-month-tour is-atelier">Atelier tapis <?= $e($atelier[0]['start_local']) ?></span>
                            <?php endif; ?>
                            <?php if ($cell['off'] !== [] || $cell['to_entrust'] > 0): ?>
                                <span class="kn-month-off">
                                    <?php if ($cell['off'] !== []): ?><span class="kn-month-offcap"><?= $offIcon(13) ?>En congé</span><?php endif; ?>
                                    <?php foreach ($cell['off'] as $n => $id): ?>
                                        <?php $c = TechColor::of($id); ?>
                                        <span class="kn-month-offwho"><span class="kn-plan-avatar is-xs" style="background: <?= $e($c['bg']) ?>; color: <?= $e($c['fg']) ?>"><?= $e(TechColor::initials((string) ($techById[$id]['first_name'] ?? ''), (string) ($techById[$id]['last_name'] ?? ''))) ?></span><span><?= $e($offNames[$n]) ?></span></span>
                                    <?php endforeach; ?>
                                    <?php if ($cell['to_entrust'] > 0): ?><span class="kn-plan-chip kn-plan-chip-entrust"><?= (int) $cell['to_entrust'] ?><span> à confier</span></span><?php endif; ?>
                                </span>
                            <?php endif; ?>
                            <span class="kn-month-state"><?= $e($state) ?></span>
                        </a>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </div>
            <p class="kn-month-legend">
                <span><span class="kn-plan-bar" aria-hidden="true"><span style="width: 45%"></span></span> Temps réservé sur le temps de travail prévu</span>
                <span><span class="kn-plan-bar" aria-hidden="true"><span class="is-full" style="width: 92%"></span></span> Presque complet (90 % ou plus)</span>
                <span>Cliquez sur un jour pour l'ouvrir.</span>
            </p>
        </section>
    </main>

    <?php if ($data['can_edit']): ?>
        <?php include __DIR__ . '/_leave_dialogs.php'; ?>
    <?php endif; ?>
    <div class="kn-plan-toast" id="kn-plan-toast" role="status" aria-live="polite" hidden></div>

    <script src="/assets/admin-planning.js"></script>
    <script src="/assets/admin-leave.js"></script>
</body>
</html>
