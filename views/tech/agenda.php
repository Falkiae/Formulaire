<?php
/**
 * Vue : app technicien, « Agenda » (ma semaine) et « Équipe » (la journée de
 * tous, ou la semaine d'un collègue).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;
use Keepnew\Tech\AgendaService;
use Keepnew\Tech\Ui;

$date = (string) $data['date'];
$today = (string) $data['today'];
$now = (int) $data['now'];
$view = (string) $data['view'];
$me = (int) $data['access']['me'];
$person = $data['person'];
$team = $data['team'];
$url = static fn (string $day, string $q): string => '/tech/agenda?date=' . $day . $q;
$heading = static function (string $day) use ($today): string {
    $short = implode(' ', array_slice(explode(' ', DateFmt::long($day, false)), 0, 2));

    return $day === $today ? 'Aujourd\'hui, ' . $short : ucfirst($short);
};
$stopsLabel = static fn (int $n): string => $n . ' arrêt' . ($n > 1 ? 's' : '');
$avatar = static function (array $t) use ($e): string {
    $c = TechColor::of((int) $t['id']);

    return '<i class="tk-av" style="background:' . $c['bg'] . ';color:' . $c['fg'] . '" aria-hidden="true">' . $e(TechColor::initials($t['first'], $t['last'])) . '</i>';
};
// Messages : à côté du jour affiché, pour rester visibles quand la liste s'y place.
$notices = static function () use ($data, $e): void {
    include __DIR__ . '/_flash.php';
    if (is_array($data['moved'])): ?>
        <div class="tk-flash is-moved" role="status"><?= Ui::icon('check', 20, 2.4) ?><span><b><?= $e($data['moved']['title']) ?></b> <?= $e($data['moved']['text']) ?></span></div>
        <?php if ($data['moved']['phone'] !== ''): ?><a class="tk-btn" href="tel:<?= $e((string) preg_replace('/[^\d+]/', '', $data['moved']['phone'])) ?>"><?= Ui::icon('phone') ?> Appeler le client</a><?php endif; ?>
    <?php endif;
};

$title = $view === 'moi' ? 'Agenda' : ($person !== null ? 'Agenda de ' . $person['first'] : 'Équipe');
include __DIR__ . '/_head.php';
?>
<body class="has-tabs" data-refresh data-agenda="<?= $e($date) ?>" data-today="<?= $e($today) ?>" data-mode="<?= $view === 'equipe' ? 'day' : 'week' ?>">
    <header class="tk-head">
        <div class="tk-top">
            <?php if ($person !== null): ?><a class="tk-back" href="<?= $e($url($date, '&qui=equipe')) ?>" data-keep-day aria-label="Retour à l'équipe"><?= Ui::icon('back', 26, 2.4) ?></a><?php endif; ?>
            <h1><?php if ($person !== null): ?><?= $avatar($person) ?><span><?= $e($person['first']) ?></span><?php else: ?><?= $e($title) ?><?php endif; ?></h1>
            <a class="tk-now-btn" href="<?= $e($url($today, $data['query'])) ?>" data-goto="<?= $e($today) ?>" data-swap="now"<?= $date === $today ? ' hidden' : '' ?>>Aujourd'hui</a>
            <?php if ($person !== null): ?>
                <?php if ($person['phone'] !== ''): ?><a class="tk-back" href="tel:<?= $e((string) preg_replace('/[^\d+]/', '', $person['phone'])) ?>" aria-label="Appeler <?= $e($person['first']) ?>"><?= Ui::icon('phone', 22) ?></a><?php endif; ?>
            <?php else: ?>
                <?php $bellCount = $data['bell'] ?? null; $bellHref = '/mes-notifications/cloche'; include dirname(__DIR__) . '/push/_bell.php'; ?>
                <?php include __DIR__ . '/_menu.php'; ?>
            <?php endif; ?>
        </div>
        <?php include __DIR__ . '/_datebar.php'; ?>
    </header>

    <main class="tk-main is-agenda" data-swap="list">
        <?php if ($view === 'equipe'): ?>
            <?php
            $perTech = [];
            foreach ($data['days'][$date] ?? [] as $s) {
                $perTech[$s['tech']][] = $s;
            }
            $lo = 480;
            $hi = 1080;
            $total = $present = 0;
            $bars = false; // au moins une frise : l'échelle des heures s'affiche
            foreach ($team as $t) {
                $sched = $data['schedules'][$t['id']][$date];
                $own = array_filter($perTech[$t['id']] ?? [], AgendaService::counts(...));
                $total += count($own);
                $present += $sched['windows'] !== [] || $own !== [] ? 1 : 0;
                foreach ($sched['windows'] as [$a, $b]) {
                    $lo = min($lo, $a);
                    $hi = max($hi, $b);
                }
                $busy = array_filter($perTech[$t['id']] ?? [], static fn (array $s): bool => $s['type'] === 'bloc');
                $bars = $bars || $own !== [] || $busy !== [];
                foreach ([...$own, ...$busy] as $s) {
                    $lo = min($lo, AgendaService::min($s['start_local']));
                    $hi = max($hi, AgendaService::min($s['end_local'] ?? $s['start_local']));
                }
            }
            $lo = intdiv($lo, 120) * 120;
            $hi = min(1440, (int) ceil($hi / 120) * 120);
            $pct = static fn (int $m): string => round(100 * (min($hi, max($lo, $m)) - $lo) / ($hi - $lo), 2) . '%';
            $notices();
            ?>
            <div class="tk-dayhead"><h2><?= $e($heading($date)) ?></h2><span><?= $e(($total > 0 ? $stopsLabel($total) : 'Aucun arrêt') . ', ' . ($present === 0 ? 'personne' : $present . ' présent' . ($present > 1 ? 's' : ''))) ?></span></div>
            <?php if ($bars): ?><div class="tk-hoursline" aria-hidden="true"><?php for ($h = $lo; $h <= $hi; $h += 120): ?><span><?= intdiv($h, 60) ?> h</span><?php endfor; ?></div><?php endif; ?>
            <?php foreach ($team as $t): ?>
                <?php
                $stops = $perTech[$t['id']] ?? [];
                $own = array_values(array_filter($stops, AgendaService::counts(...)));
                $sched = $data['schedules'][$t['id']][$date];
                $state = AgendaService::state($stops, $sched, $date, $today, $now);
                $gaps = $date < $today || $sched['windows'] === [] ? null : AgendaService::gaps($sched['windows'], $stops, $date === $today ? $now : 0);
                $busy = array_values(array_filter($stops, static fn (array $s): bool => $s['type'] === 'bloc'));
                $n = $own === [] ? 'Aucun arrêt' : $stopsLabel(count($own));
                $line = match (true) {
                    $own === [] && $sched['windows'] === [] => $state,
                    $own === [] && $busy === [] => 'Journée libre',
                    $gaps === null => $n,
                    $gaps === [] => $n . ($own === [] ? ', plus de temps libre' : ', journée complète'),
                    $gaps[0][2] => $n . ', libre dès ' . AgendaService::hm($gaps[0][0]),
                    default => $n . ', libre de ' . AgendaService::hm($gaps[0][0]) . ' à ' . AgendaService::hm($gaps[0][1]),
                };
                $c = TechColor::of($t['id']);
                ?>
                <a class="tk-mate" href="<?= $e($url($date, $t['id'] === $me ? '' : '&qui=' . $t['id'])) ?>">
                    <span class="tk-mate-top">
                        <?= $avatar($t) ?>
                        <span class="tk-mate-l"><b><?= $e($t['first']) ?><?= $t['id'] === $me ? ' (moi)' : '' ?></b><span><?= $e($line) ?></span><?php if ($own !== [] && ($date === $today || $sched['off'])): ?><span class="is-state"><?= $e($state) ?></span><?php endif; ?></span>
                        <?= Ui::icon('chev', 18) ?>
                    </span>
                    <?php if ($own !== [] || $busy !== []): ?>
                        <span class="tk-daybar" aria-hidden="true">
                            <?php foreach ($sched['windows'] as [$a, $b]): ?><i class="is-open" style="left:<?= $pct($a) ?>;right:calc(100% - <?= $pct($b) ?>)"></i><?php endforeach; ?>
                            <?php foreach ($busy as $s): ?><i class="is-block" style="left:<?= $pct(AgendaService::min($s['start_local'])) ?>;right:calc(100% - <?= $pct(AgendaService::min($s['end_local'])) ?>)"></i><?php endforeach; ?>
                            <?php foreach ($own as $s): ?><i class="is-job" style="left:<?= $pct(AgendaService::min($s['start_local'])) ?>;right:calc(100% - <?= $pct($s['end_local'] !== null ? AgendaService::min($s['end_local']) : $hi) ?>);background:<?= $c['fg'] ?>"></i><?php endforeach; ?>
                            <?php if ($date === $today && $now > $lo && $now < $hi): ?><i class="is-now" style="left:<?= $pct($now) ?>"></i><?php endif; ?>
                        </span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php else: ?>
            <?php $who = $data['shown'][0]; $n = 0; ?>
            <?php foreach (array_keys($data['week']) as $day): ?>
                <?php
                $stops = $data['days'][$day] ?? [];
                $sched = $data['schedules'][$who][$day];
                $count = $data['week'][$day]['n'];
                $rows = array_map(static fn (array $s): array => ['at' => AgendaService::min((string) $s['start_local']), 'stop' => $s], $stops);
                if ($day >= $today && ($count > 0 || in_array('bloc', array_column($stops, 'type'), true))) {
                    foreach (AgendaService::gaps($sched['windows'], $stops, $day === $today ? $now : 0) as $g) {
                        $rows[] = ['at' => $g[0], 'to' => $g[1]];
                    }
                }
                usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
                $right = match (true) {
                    $sched['off'] && $count > 0 && $day >= $today => AgendaService::state($stops, $sched, $day, $today, $now),
                    $count > 0 => $stopsLabel($count),
                    $sched['off'] => $view === 'moi' ? 'En congé' : 'Absent',
                    $rows === [] => 'Rien de prévu',
                    default => '',
                };
                // Samedi et dimanche sans rien : absents de la liste, sauf si on les touche.
                $empty = $rows === [] && (int) date('N', strtotime($day)) > 5;
                ?>
                <section class="tk-day" data-day="<?= $e($day) ?>" aria-labelledby="j-<?= $e($day) ?>"<?= $empty ? ' data-empty' . ($day !== $date ? ' hidden' : '') : '' ?>>
                    <?php if ($day === $date) { $notices(); } ?>
                    <div class="tk-dayhead"><h2 id="j-<?= $e($day) ?>"><?= $e($heading($day)) ?></h2><span><?= $e($right) ?></span></div>
                    <?php foreach ($rows as $r): ?>
                        <?php if (isset($r['to'])): ?>
                            <p class="tk-free">Libre de <?= AgendaService::hm($r['at']) ?> à <?= AgendaService::hm($r['to']) ?></p>
                        <?php else: ?>
                            <?php
                            $s = $r['stop'];
                            $stopMine = $view === 'moi';
                            $stopSheet = !$stopMine;
                            // La tournée tapis d'un collègue ne s'ouvre pas : elle se gère au bureau.
                            $stopHref = match (true) {
                                $s['href'] === null || (!$stopMine && $s['type'] === 'tap') => null,
                                $stopMine => $s['href'] . ($s['type'] === 'tap' ? '' : '?de=agenda'),
                                default => '/tech/agenda/rdv/' . (int) $s['id'],
                            };
                            include __DIR__ . '/_stop.php';
                            ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
            <?php
            $next = AgendaService::weekStart((new DateTimeImmutable(AgendaService::monday($date)))->modify('+7 days')->format('Y-m-d'), $today);
            $name = AgendaService::weekName($next, $today);
            $words = explode(' ', DateFmt::long(AgendaService::monday($next), false));
            ?>
            <a class="tk-go" href="<?= $e($url($next, $data['query'])) ?>" data-week="1"><span><?= $e(in_array($name, ['Cette semaine', 'Semaine prochaine'], true) ? $name : 'Semaine du ' . $words[1] . ' ' . $words[2]) ?></span><?= Ui::icon('chev', 20, 2.4) ?></a>
        <?php endif; ?>
    </main>

    <dialog class="tk-sheet" id="tk-agsheet" aria-label="Agenda"></dialog>
    <?php $tab = $view === 'moi' ? 'agenda' : 'team'; $tabTeam = $data['access']['sees_team'] && count($team) > 1; $tabDate = $date; include __DIR__ . '/_tabs.php'; ?>
</body>
</html>
