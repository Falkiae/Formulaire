<?php
/**
 * Vue : app technicien, « Ma journée » : pointage, l'arrêt du moment avec son
 * action, puis la suite dans l'ordre (rendez-vous et tournées tapis).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Tech\TechController;
use Keepnew\Tech\Ui;

$tech = $data['tech'];
$stops = $data['stops'];
$date = (string) $data['date'];
$isToday = (bool) $data['is_today'];
$closed = static fn (array $s): bool => in_array($s['status'], ['completed', 'no_show'], true);
$current = $isToday ? TechController::currentStop($stops) : null;
$todo = array_values(array_filter($stops, static fn (array $s): bool => !$closed($s) && ($current === null || $s['href'] !== $current['href'])));
$done = array_values(array_filter($stops, $closed));
$active = array_filter($stops, static fn (array $s): bool => $s['status'] !== 'no_show');
$ends = array_filter(array_column($active, 'end_local'));
$n = count($active);
$summary = $n === 0 ? 'Aucun arrêt' : $n . ' arrêt' . ($n > 1 ? 's' : '') . ($ends !== [] ? ' · fin prévue vers ' . max($ends) : '');
if ($isToday && $n > 0 && count($done) === count($stops)) {
    $summary = 'Tous les arrêts sont terminés';
}
$first = trim((string) ($tech['first_name'] ?? ''));
$prev = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
$next = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
$title = 'Ma journée';
include __DIR__ . '/_head.php';
?>
<body class="has-tabs">
    <header class="tk-day-head">
        <div class="tk-day-top">
            <nav class="tk-day-nav" aria-label="Changer de jour">
                <a href="/tech?date=<?= $e($prev) ?>" aria-label="Jour précédent"><?= Ui::icon('back', 18) ?></a>
                <?php if ($isToday): ?><span><?= $e(ucfirst(DateFmt::long($date, false))) ?></span><?php else: ?><a class="tk-today" href="/tech">Aujourd'hui</a><?php endif; ?>
                <a href="/tech?date=<?= $e($next) ?>" aria-label="Jour suivant"><?= Ui::icon('chev', 18) ?></a>
            </nav>
            <?php $bellCount = $data['bell'] ?? null; $bellHref = '/mes-notifications/cloche'; include dirname(__DIR__) . '/push/_bell.php'; ?>
            <?php include __DIR__ . '/_menu.php'; ?>
        </div>
        <h1 class="tk-hello"><?= $isToday ? 'Bonjour ' . $e($first) : $e(ucfirst(DateFmt::long($date, false))) ?></h1>
        <span class="tk-sub"><?= $e($summary) ?></span>
    </header>

    <main class="tk-main">
        <?php include __DIR__ . '/_flash.php'; ?>
        <?php if ($isToday && !empty($data['push'])) { include dirname(__DIR__) . '/push/_card.php'; } ?>

        <?php if ($data['changes'] !== []): ?>
            <section class="tk-card tk-changes" aria-labelledby="h-chg" data-changes="<?= $e(max(array_column($data['changes'], 'at'))) ?>">
                <div class="tk-sighead"><h2 id="h-chg">Votre planning a changé</h2><button type="button" class="tk-link" data-seen>J'ai vu</button></div>
                <?php foreach ($data['changes'] as $c): ?>
                    <?php $mineNow = $c['to_tech'] === (int) $tech['id']; ?>
                    <p><b><?= $e($c['customer']) ?></b> : <?= match (true) {
                        $c['action'] === 'tech.assign' && $mineNow => 'pour vous, ' . $e($c['to']) . ' (avant : ' . $e($c['from_name']) . ')',
                        $c['action'] === 'tech.assign' => $e($c['to']) . ', confié à ' . $e($c['to_name']),
                        default => '<s>' . $e($c['from']) . '</s> → ' . $e($c['to']),
                    } ?><small>Par <?= $e($c['by']) ?><?= $c['reason'] !== '' ? ' · ' . $e(mb_strtolower($c['reason'])) : '' ?></small></p>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <?php
        // En congé : rien à commencer ni à pointer, mais on peut dépanner.
        $leave = !empty($data['leave']['full']) ? $data['leave'] : null;
        $wd = $data['work_day'] ?? null;
        $onLeave = $leave !== null && ($wd === null || $wd['state'] === 'none');
        $toHandOver = count(array_filter($stops, static fn (array $s): bool => $s['status'] === 'scheduled'));
        ?>
        <?php if ($onLeave): ?>
            <section class="tk-card tk-wd is-none" aria-labelledby="h-leave">
                <h2 id="h-leave">Vous êtes en congé<?= $leave['until'] > $date ? ' ' . $e(\Keepnew\Technician\Leave::label($leave, $date)) : '' ?></h2>
                <span class="tk-muted"><?= $toHandOver > 0
                    ? ($toHandOver > 1 ? $toHandOver . ' arrêts sont encore à votre nom : ils doivent' : '1 arrêt est encore à votre nom : il doit') . ' être confié' . ($toHandOver > 1 ? 's' : '') . ' à quelqu\'un d\'autre, voyez avec le bureau.'
                    : 'Rien à pointer ' . ($isToday ? 'aujourd\'hui' : 'ce jour-là') . '.' ?></span>
                <?php if ($wd !== null): ?>
                    <form class="tk-inline" method="post" action="/tech/journee/commencer">
                        <?= $data['csrf'] ?>
                        <button class="tk-link" type="submit">Je travaille quand même : pointer</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if ($wd !== null && !$onLeave): ?>
            <?php $hm = static fn (int $ts): string => \Keepnew\Support\Clock::format(new DateTimeImmutable('@' . $ts), 'G:i'); ?>
            <section class="tk-card tk-wd is-<?= $e($wd['state']) ?>" aria-labelledby="h-wd">
                <?php if ($wd['state'] === 'none'): ?>
                    <div class="tk-wd-start">
                        <div><h2 id="h-wd">Journée pas encore commencée</h2><span class="tk-muted">À pointer en arrivant au premier chantier</span></div>
                        <form class="tk-inline" method="post" action="/tech/journee/commencer">
                            <?= $data['csrf'] ?>
                            <button class="tk-btn is-go" type="submit"><?= Ui::icon('play', 16) ?> Commencer</button>
                        </form>
                    </div>
                <?php elseif ($wd['state'] === 'ended'): ?>
                    <div class="tk-wd-top"><h2 id="h-wd">Journée terminée</h2><span class="tk-wd-chip">✓ Pointée</span></div>
                    <p class="tk-wd-big"><?= $e(\Keepnew\TimeClock\WorkDayCalculator::hm((int) $wd['worked_min'])) ?> <small>prestées · <?= $e($hm((int) $wd['start'])) ?> → <?= $e($hm((int) $wd['end'])) ?></small></p>
                    <a class="tk-link" href="/tech/journee">Voir le détail de ma journée ›</a>
                <?php else: ?>
                    <?php $paused = $wd['state'] === 'paused'; ?>
                    <div class="tk-wd-top">
                        <h2 id="h-wd"><?= $paused ? 'En pause depuis ' . $e($hm((int) $wd['open_pause_since'])) : '● Pointé depuis ' . $e($hm((int) $wd['start'])) ?></h2>
                    </div>
                    <p class="tk-wd-big"><span data-wd-worked data-start="<?= (int) $wd['start'] ?>" data-pause="<?= (int) $wd['pause_taken_min'] ?>" data-now="<?= (int) $data['now_ts'] ?>" data-paused="<?= $paused ? 1 : 0 ?>"><?= $e(\Keepnew\TimeClock\WorkDayCalculator::hm((int) $wd['amplitude_min'] - (int) $wd['pause_taken_min'])) ?></span> <small>de travail · pause prise : <?= $e(\Keepnew\TimeClock\WorkDayCalculator::hm((int) $wd['pause_taken_min'])) ?></small></p>
                    <div class="tk-btns">
                        <form class="tk-inline" method="post" action="/tech/journee/<?= $paused ? 'reprendre' : 'pause' ?>">
                            <?= $data['csrf'] ?>
                            <button class="tk-btn<?= $paused ? ' is-go' : '' ?>" type="submit"><?= $paused ? Ui::icon('play', 16) . ' Reprendre' : Ui::icon('pause', 16) . ' Pause' ?></button>
                        </form>
                        <a class="tk-btn" href="/tech/journee">Terminer ma journée</a>
                    </div>
                    <?php if ($wd['segments'] !== []): ?>
                        <details class="tk-wd-more">
                            <summary>Ma journée jusqu'ici</summary>
                            <?php $day = $wd; include __DIR__ . '/_workday_timeline.php'; ?>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php include __DIR__ . '/_to_rate.php'; ?>

        <?php $taken = $data['rugs_taken']; $vanBack = '/tech?date=' . $date; include __DIR__ . '/_van.php'; ?>

        <?php foreach ($data['rug_atelier'] as $ra): ?>
            <?php $nb = count($ra['expected']); ?>
            <section class="tk-card tk-presence">
                <div class="tk-now-top"><b>À l'atelier · <?= $e($ra['from']) ?> – <?= $e($ra['to']) ?></b><?= Ui::type('tap') ?></div>
                <span><?= $ra['kind'] === 'pickup' ? 'Retraits de tapis' : 'Dépôts de tapis' ?> : <?= $nb === 0 ? 'aucun client attendu pour l\'instant. Soyez présent pendant ce créneau.' : $e($nb . ' client' . ($nb > 1 ? 's' : '') . ' attendu' . ($nb > 1 ? 's' : '') . ' (' . implode(', ', $ra['expected']) . ')') ?></span>
            </section>
        <?php endforeach; ?>

        <?php if ($stops === [] && $data['rug_atelier'] === [] && !$onLeave): ?>
            <p class="tk-empty"><?= $isToday ? "Aucun arrêt aujourd'hui." : 'Aucun arrêt ce jour-là.' ?></p>
        <?php endif; ?>

        <?php if ($current !== null): ?>
            <?php $stop = $current; $stopTitle = in_array($current['status'], ['en_route', 'in_progress'], true) ? 'Maintenant' : 'Prochain arrêt'; include __DIR__ . '/_next_stop.php'; ?>
        <?php endif; ?>

        <?php if ($todo !== []): ?>
            <h2 class="tk-label"><?= $current !== null ? 'Ensuite' : 'Arrêts' ?></h2>
            <?php foreach ($todo as $s) { $stopHref = $s['href']; $stopSheet = false; $stopMine = true; include __DIR__ . '/_stop.php'; } ?>
        <?php endif; ?>

        <?php if ($done !== []): ?>
            <details class="tk-donelist"<?= $current === null && $todo === [] ? ' open' : '' ?>>
                <summary><?= $isToday ? "Terminés aujourd'hui" : 'Terminés' ?> : <?= count($done) ?></summary>
                <?php foreach ($done as $s) { $stopHref = $s['href']; $stopSheet = false; $stopMine = true; include __DIR__ . '/_stop.php'; } ?>
            </details>
        <?php endif; ?>

        <?php $t = $data['tomorrow']; ?>
        <nav class="tk-links" aria-label="Aller à">
            <a href="/tech?date=<?= $e($t['date']) ?>"><?= $isToday ? 'Demain' : 'Jour suivant' ?> : <?= $t['count'] === 0 ? 'aucun arrêt' : (int) $t['count'] . ' arrêt' . ($t['count'] > 1 ? 's' : '') ?><?= Ui::icon('chev', 16) ?></a>
            <?php $ready = (int) ($data['rugs_ready'] ?? 0); if ($ready > 0): ?><a href="/tech/tapis/prets">Tapis prêts, sans date : <?= $ready ?> client<?= $ready > 1 ? 's' : '' ?><?= Ui::icon('chev', 16) ?></a><?php endif; ?>
            <?php if ($data['cash']): ?><a href="/tech/cash">Mon cash<?= Ui::icon('chev', 16) ?></a><?php endif; ?>
        </nav>
    </main>
    <?php $tab = 'day'; include __DIR__ . '/_tabs.php'; ?>
</body>
</html>
