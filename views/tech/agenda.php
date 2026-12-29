<?php
/**
 * Vue : app technicien, « Agenda » : mon planning, l'équipe ou un collègue.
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
$view = (string) $data['view'];
$me = (int) $data['access']['me'];
$person = $data['person'];
$team = $data['team'];
$d = new DateTimeImmutable($date);
$quiParam = $view === 'equipe' ? '&qui=equipe' : ($person !== null ? '&qui=' . (int) $person['id'] : '');
$url = static fn (string $day, string $q): string => '/tech/agenda?date=' . $day . $q;
$month = [1 => 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'][(int) $d->format('n')] . ' ' . $d->format('Y');
$heading = static fn (string $day): string => ($day === $today ? 'Aujourd\'hui, ' : '') . ($day === $today ? AgendaService::day($day) : ucfirst(AgendaService::day($day)));
$stopsLabel = static fn (int $n): string => $n === 0 ? 'Aucun arrêt' : $n . ' arrêt' . ($n > 1 ? 's' : '');
$avatar = static function (array $t) use ($e): string {
    $c = TechColor::of((int) $t['id']);

    return '<i class="tk-av" style="background:' . $c['bg'] . ';color:' . $c['fg'] . '" aria-hidden="true">' . $e(TechColor::initials($t['first'], $t['last'])) . '</i>';
};
$letters = ['lun', 'mar', 'mer', 'jeu', 'ven', 'sam', 'dim'];

$title = 'Agenda';
include __DIR__ . '/_head.php';
?>
<body class="has-tabs">
    <header class="tk-ag-head">
        <div class="tk-ag-top">
            <h1>Agenda</h1>
            <nav aria-label="Changer de semaine">
                <a href="<?= $e($url($d->modify('-7 days')->format('Y-m-d'), $quiParam)) ?>" aria-label="Semaine précédente"><?= Ui::icon('back', 20) ?></a>
                <span><?= $e(ucfirst($month)) ?></span>
                <a href="<?= $e($url($d->modify('+7 days')->format('Y-m-d'), $quiParam)) ?>" aria-label="Semaine suivante"><?= Ui::icon('chev', 20) ?></a>
            </nav>
            <?php $bellCount = $data['bell'] ?? null; $bellHref = '/mes-notifications/cloche'; include dirname(__DIR__) . '/push/_bell.php'; ?>
            <?php include __DIR__ . '/_menu.php'; ?>
        </div>
        <nav class="tk-week" aria-label="Choisir un jour">
            <?php $i = 0; foreach ($data['week'] as $day => $n): ?>
                <a href="<?= $e($url($day, $quiParam)) ?>" class="<?= $day === $today ? 'is-today' : '' ?>"<?= $day === $date ? ' aria-current="date"' : '' ?> aria-label="<?= $e(DateFmt::long($day, false) . ', ' . mb_strtolower($stopsLabel($n))) ?>">
                    <span><?= $letters[$i++] ?></span><b><?= (int) substr($day, 8) ?></b><small><?= $n === 0 ? '–' : $n ?></small>
                </a>
            <?php endforeach; ?>
        </nav>
        <?php if (!isset($data['week'][$today])): ?><a class="tk-ag-today" href="<?= $e($url($today, $quiParam)) ?>">Revenir à aujourd'hui</a><?php endif; ?>
    </header>

    <?php if ($data['access']['sees_team'] && count($team) > 1): ?>
        <nav class="tk-who" aria-label="Agenda de">
            <a href="<?= $e($url($date, '')) ?>"<?= $view === 'moi' ? ' aria-current="true"' : '' ?>>Moi</a>
            <a href="<?= $e($url($date, '&qui=equipe')) ?>"<?= $view === 'equipe' ? ' aria-current="true"' : '' ?>>Équipe</a>
            <span aria-hidden="true"></span>
            <?php foreach ($team as $t): ?>
                <?php if ($t['id'] === $me) { continue; } ?>
                <a class="has-av" href="<?= $e($url($date, '&qui=' . $t['id'])) ?>"<?= $person !== null && $person['id'] === $t['id'] ? ' aria-current="true"' : '' ?>><?= $avatar($t) ?><?= $e($t['first']) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <main class="tk-main is-agenda">
        <?php include __DIR__ . '/_flash.php'; ?>
        <?php if (is_array($data['moved'])): ?>
            <div class="tk-flash is-moved" role="status"><?= Ui::icon('check', 20, 2.4) ?><span><b><?= $e($data['moved']['title']) ?></b> <?= $e($data['moved']['text']) ?></span></div>
            <?php if ($data['moved']['phone'] !== ''): ?><a class="tk-btn" href="tel:<?= $e((string) preg_replace('/[^\d+]/', '', $data['moved']['phone'])) ?>"><?= Ui::icon('phone') ?> Appeler le client</a><?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'equipe'): ?>
            <?php
            $perTech = [];
            foreach ($data['days'][$date] ?? [] as $s) {
                $perTech[$s['tech']][] = $s;
            }
            $lo = 480;
            $hi = 1080;
            $total = $present = 0;
            foreach ($team as $t) {
                $sched = $data['schedules'][$t['id']][$date];
                $own = array_filter($perTech[$t['id']] ?? [], AgendaService::counts(...));
                $total += count($own);
                $present += $sched['windows'] !== [] || $own !== [] ? 1 : 0;
                foreach ($sched['windows'] as [$a, $b]) {
                    $lo = min($lo, $a);
                    $hi = max($hi, $b);
                }
                foreach ($own as $s) {
                    $lo = min($lo, AgendaService::min($s['start_local']));
                    $hi = max($hi, AgendaService::min($s['end_local'] ?? $s['start_local']));
                }
            }
            $lo = intdiv($lo, 120) * 120;
            $hi = (int) ceil($hi / 120) * 120;
            $hi = min(1440, $hi === 1080 || $hi > 1080 ? $hi : 1080);
            $pct = static fn (int $m): string => round(100 * (min($hi, max($lo, $m)) - $lo) / ($hi - $lo), 2) . '%';
            ?>
            <div class="tk-dayhead"><h2><?= $e($heading($date)) ?></h2><span><?= $e($stopsLabel($total)) ?> · <?= $present ?> présent<?= $present > 1 ? 's' : '' ?></span></div>
            <div class="tk-hoursline" aria-hidden="true"><?php for ($h = $lo; $h <= $hi; $h += 120): ?><span><?= intdiv($h, 60) ?> h</span><?php endfor; ?></div>
            <?php foreach ($team as $t): ?>
                <?php
                $stops = $perTech[$t['id']] ?? [];
                $own = array_values(array_filter($stops, AgendaService::counts(...)));
                $sched = $data['schedules'][$t['id']][$date];
                $gaps = $date < $today ? [] : AgendaService::gaps($sched['windows'], $stops, $date === $today ? (int) $data['now'] : 0);
                $free = match (true) {
                    $sched['windows'] === [] || $date < $today => '',
                    $gaps === [] => $own !== [] ? 'Journée complète' : '',
                    $own === [] => 'Journée libre',
                    $gaps[0][2] => 'Libre dès ' . AgendaService::hm($gaps[0][0]),
                    default => 'Libre ' . AgendaService::hm($gaps[0][0]) . ' – ' . AgendaService::hm($gaps[0][1]),
                };
                $c = TechColor::of($t['id']);
                ?>
                <a class="tk-mate" href="<?= $e($url($date, $t['id'] === $me ? '' : '&qui=' . $t['id'])) ?>">
                    <span class="tk-mate-top">
                        <?= $avatar($t) ?>
                        <span class="tk-mate-l"><b><?= $e($t['first']) ?><?= $t['id'] === $me ? ' (moi)' : '' ?></b><span><?= $e(AgendaService::state($stops, $sched, $date, $today, (int) $data['now'])) ?></span></span>
                        <span class="tk-mate-r"><?php if ($own !== []): ?><b><?= $e($stopsLabel(count($own))) ?></b><?php endif; ?><?php if ($free !== ''): ?><em class="<?= $free === 'Journée complète' ? 'is-full' : '' ?>"><?= $e($free) ?></em><?php endif; ?></span>
                        <?= Ui::icon('chev', 18) ?>
                    </span>
                    <span class="tk-daybar" aria-hidden="true">
                        <?php foreach ($sched['windows'] as [$a, $b]): ?><i class="is-open" style="left:<?= $pct($a) ?>;right:calc(100% - <?= $pct($b) ?>)"></i><?php endforeach; ?>
                        <?php foreach ($own as $s): ?>
                            <?php $a = AgendaService::min($s['start_local']); $b = $s['end_local'] !== null ? AgendaService::min($s['end_local']) : $hi; ?>
                            <i class="is-job" style="left:<?= $pct($a) ?>;right:calc(100% - <?= $pct($b) ?>);background:<?= $c['bg'] ?>;color:<?= $c['fg'] ?>;border-color:<?= $c['fg'] ?>55"><?= ($b - $a) / ($hi - $lo) >= .12 ? $e($s['type'] === 'tap' ? 'Tapis' : $s['place']) : '' ?></i>
                        <?php endforeach; ?>
                        <?php if ($own === [] && $sched['windows'] === []): ?><i class="is-off"><?= $sched['off'] ? 'Absent' : 'Ne travaille pas' ?></i><?php endif; ?>
                        <?php if ($date === $today && $data['now'] > $lo && $data['now'] < $hi): ?><i class="is-now" style="left:<?= $pct((int) $data['now']) ?>"></i><?php endif; ?>
                    </span>
                </a>
            <?php endforeach; ?>
        <?php else: ?>
            <?php $who = $person !== null ? (int) $person['id'] : $me; ?>
            <?php if ($person !== null): ?>
                <section class="tk-card tk-person">
                    <?= $avatar($person) ?>
                    <span><b><?= $e($person['first']) ?></b><span><?= $e(AgendaService::state($data['days'][$date] ?? [], $data['schedules'][$who][$date], $date, $today, (int) $data['now'])) ?></span></span>
                    <?php if ($person['phone'] !== ''): ?><a class="tk-btn" href="tel:<?= $e((string) preg_replace('/[^\d+]/', '', $person['phone'])) ?>"><?= Ui::icon('phone') ?> Appeler</a><?php endif; ?>
                </section>
            <?php endif; ?>
            <?php for ($day = $date; $day <= $data['until']; $day = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')): ?>
                <?php
                $stops = $data['days'][$day] ?? [];
                if ($stops === [] && $day !== $date) {
                    continue; // les jours vides de la suite ne prennent pas de place
                }
                $sched = $data['schedules'][$who][$day];
                $rows = array_map(static fn (array $s): array => ['at' => AgendaService::min((string) $s['start_local']), 'stop' => $s], $stops);
                if ($day >= $today) {
                    foreach (AgendaService::gaps($sched['windows'], $stops, $day === $today ? (int) $data['now'] : 0) as $g) {
                        $rows[] = ['at' => $g[0], 'to' => $g[1]];
                    }
                }
                usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
                ?>
                <div class="tk-dayhead"><h2><?= $e($heading($day)) ?></h2><span><?= $e($stopsLabel(count(array_filter($stops, AgendaService::counts(...))))) ?></span></div>
                <?php if ($stops === [] && $sched['windows'] === []): ?><p class="tk-empty"><?= $e(AgendaService::state([], $sched, $day, $today)) ?>.</p><?php endif; ?>
                <?php foreach ($rows as $r): ?>
                    <?php if (isset($r['to'])): ?>
                        <div class="tk-free"><b><?= AgendaService::hm($r['at']) ?></b><span>Libre jusqu'à <?= AgendaService::hm($r['to']) ?></span></div>
                    <?php else: ?>
                        <?php
                        $s = $r['stop'];
                        $stopMine = $view === 'moi';
                        $stopSheet = !$stopMine;
                        // La tournée tapis d'un collègue ne s'ouvre pas : elle se gère au bureau.
                        $stopHref = $stopMine ? $s['href'] . ($s['type'] === 'tap' ? '' : '?de=agenda') : ($s['type'] === 'tap' ? null : '/tech/agenda/rdv/' . (int) $s['id']);
                        include __DIR__ . '/_stop.php';
                        ?>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endfor; ?>
        <?php endif; ?>
    </main>

    <dialog class="tk-sheet" id="tk-agsheet" aria-label="Rendez-vous"></dialog>
    <?php $tab = 'agenda'; include __DIR__ . '/_tabs.php'; ?>
</body>
</html>
