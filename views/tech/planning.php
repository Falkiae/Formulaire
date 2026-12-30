<?php
/**
 * Vue : app technicien, « Aujourd'hui » : pointage, l'arrêt du moment avec
 * son action, la suite dans l'ordre, puis ce qu'il ne faut pas oublier. Les
 * autres jours se lisent dans l'agenda.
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
$closed = static fn (array $s): bool => in_array($s['status'], ['completed', 'no_show'], true);
$current = TechController::currentStop($stops);
$todo = array_values(array_filter($stops, static fn (array $s): bool => !$closed($s) && ($current === null || $s['href'] !== $current['href'])));
$done = array_values(array_filter($stops, $closed));
$left = $current !== null || $todo !== [];
// Accueil des tapis à l'atelier : à son heure dans la liste, tant que ce n'est pas passé.
$todo = [...$todo, ...array_filter($data['presence'], static fn (array $s): bool => $s['end_local'] > $data['now'])];
usort($todo, static fn (array $a, array $b): int => ($a['start_local'] ?? '99') <=> ($b['start_local'] ?? '99'));
$active = array_filter($stops, static fn (array $s): bool => $s['status'] !== 'no_show');
$ends = array_filter(array_column($active, 'end_local'));
$n = count($active);
$summary = $n === 0 ? 'Aucun arrêt' : $n . ' arrêt' . ($n > 1 ? 's' : '') . ($ends !== [] ? ', fin prévue vers ' . max($ends) : '');
if ($n > 0 && count($done) === count($stops)) {
    $summary = 'Tous les arrêts sont terminés';
}
$first = trim((string) ($tech['first_name'] ?? ''));
$title = 'Aujourd\'hui';
include __DIR__ . '/_head.php';
?>
<body class="has-tabs" data-refresh>
    <header class="tk-head">
        <div class="tk-top">
            <span class="tk-top-date"><?= $e(ucfirst(DateFmt::long($date, false))) ?></span>
            <?php $bellCount = $data['bell'] ?? null; $bellHref = '/mes-notifications/cloche'; include dirname(__DIR__) . '/push/_bell.php'; ?>
            <?php include __DIR__ . '/_menu.php'; ?>
        </div>
    </header>
    <div class="tk-hello">
        <h1>Bonjour <?= $e($first) ?></h1>
        <span><?= $e($summary) ?></span>
    </div>

    <main class="tk-main">
        <?php if (!$data['rating']) { include __DIR__ . '/_flash.php'; } ?>
        <?php if (!empty($data['push'])) { include dirname(__DIR__) . '/push/_card.php'; } ?>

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
                    : 'Rien à pointer aujourd\'hui.' ?></span>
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
                    <?php $paused = $wd['state'] === 'paused'; $breaks = (int) $wd['pause_taken_min']; ?>
                    <div class="tk-wd-start">
                        <div>
                            <h2 id="h-wd"><?= $paused ? 'En pause depuis ' . $e($hm((int) $wd['open_pause_since'])) : 'Pointé depuis ' . $e($hm((int) $wd['start'])) ?></h2>
                            <span class="tk-muted"><span data-wd-worked data-start="<?= (int) $wd['start'] ?>" data-pause="<?= $breaks ?>" data-now="<?= (int) $data['now_ts'] ?>" data-paused="<?= $paused ? 1 : 0 ?>"><?= $e(\Keepnew\TimeClock\WorkDayCalculator::hm((int) $wd['amplitude_min'] - $breaks)) ?></span> de travail<?= $breaks > 0 ? ', ' . $e(\Keepnew\TimeClock\WorkDayCalculator::hm($breaks)) . ' de pause' : '' ?></span>
                        </div>
                        <form class="tk-inline" method="post" action="/tech/journee/<?= $paused ? 'reprendre' : 'pause' ?>">
                            <?= $data['csrf'] ?>
                            <button class="tk-btn<?= $paused ? ' is-go' : '' ?>" type="submit"><?= $paused ? Ui::icon('play', 16) . ' Reprendre' : 'Pause' ?></button>
                        </form>
                    </div>
                    <?php if ($left): ?>
                        <a class="tk-link" href="/tech/journee">Voir ou terminer ma journée</a>
                    <?php else: ?>
                        <a class="tk-cta" href="/tech/journee">Terminer ma journée</a>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($stops === [] && $todo === [] && !$onLeave): ?>
            <p class="tk-empty">Aucun arrêt aujourd'hui.</p>
        <?php endif; ?>

        <?php if ($current !== null): ?>
            <?php $stop = $current; $stopTitle = in_array($current['status'], ['en_route', 'in_progress'], true) ? 'Maintenant' : 'Prochain arrêt'; include __DIR__ . '/_next_stop.php'; ?>
        <?php endif; ?>

        <?php if ($todo !== []): ?>
            <h2 class="tk-label"><?= $current !== null || $done !== [] ? 'Ensuite' : 'Arrêts' ?></h2>
            <?php foreach ($todo as $s) { $stopHref = $s['href']; $stopSheet = false; $stopMine = true; include __DIR__ . '/_stop.php'; } ?>
        <?php endif; ?>

        <?php if ($done !== []): ?>
            <details class="tk-donelist"<?= $current === null && $todo === [] ? ' open' : '' ?>>
                <summary>Terminés : <?= count($done) ?></summary>
                <?php foreach ($done as $s) { $stopHref = $s['href']; $stopSheet = false; $stopMine = true; include __DIR__ . '/_stop.php'; } ?>
            </details>
        <?php endif; ?>

        <?php $taken = $data['rugs_taken']; $ready = (int) $data['rugs_ready']; ?>
        <?php if ($data['to_rate'] !== [] || $taken !== [] || $ready > 0): ?>
            <h2 class="tk-label" id="a-noter">À ne pas oublier</h2>
            <?php if ($data['rating']) { include __DIR__ . '/_flash.php'; } ?>
            <div class="tk-list">
                <?php include __DIR__ . '/_to_rate.php'; ?>
                <?php $vanBack = '/tech'; $vanLine = true; include __DIR__ . '/_van.php'; ?>
                <?php if ($ready > 0): ?><a class="tk-list-row" href="/tech/tapis/prets"><span>Tapis prêts, sans date : <?= $ready ?> client<?= $ready > 1 ? 's' : '' ?></span><?= Ui::icon('chev', 18) ?></a><?php endif; ?>
            </div>
        <?php endif; ?>

        <?php $t = $data['tomorrow']; ?>
        <a class="tk-go" href="/tech/agenda?date=<?= $e($t['date']) ?>"><span>Demain : <?= $t['count'] === 0 ? 'aucun arrêt' : (int) $t['count'] . ' arrêt' . ($t['count'] > 1 ? 's' : '') ?></span><?= Ui::icon('chev', 20, 2.4) ?></a>
    </main>
    <?php $tab = 'day'; $tabTeam = (bool) $data['team_tab']; $tabDate = ''; include __DIR__ . '/_tabs.php'; ?>
</body>
</html>
