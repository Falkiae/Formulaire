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
$initials = mb_strtoupper(mb_substr($first, 0, 1) . mb_substr((string) ($tech['last_name'] ?? ''), 0, 1));
$prev = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
$next = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
$stLabel = ['en_route' => 'En route', 'in_progress' => 'En cours', 'completed' => 'Terminé', 'no_show' => 'Client absent'];
$row = static function (array $s, bool $isDone = false) use ($e, $stLabel): void { ?>
    <a class="tk-row is-<?= $s['type'] ?><?= $isDone ? ' is-done' : '' ?>" href="<?= $e($s['href']) ?>">
        <b class="tk-time"><?= $e($s['start_local'] ?? '—') ?></b>
        <span class="tk-row-body">
            <span class="tk-row-top"><?= Ui::type($s['type']) ?><?php if (isset($stLabel[$s['status']])): ?><span class="tk-st <?= $e($s['status']) ?>"><?= $e($stLabel[$s['status']]) ?></span><?php endif; ?></span>
            <b><?= $e($s['customer']) ?></b>
            <span><?= $e(trim($s['services'] . ($s['place'] !== '' && $s['type'] !== 'atl' ? ' · ' . $s['place'] : ''))) ?></span>
            <?php if (!$isDone && !empty($s['locked'])): ?><span class="tk-note">Tournée à valider par le bureau</span><?php endif; ?>
            <?php if (!$isDone && $s['rugs'] > 0): ?><span><?= (int) $s['rugs'] ?> tapis à emporter</span><?php endif; ?>
            <?php if (!$isDone && $s['notes'] !== ''): ?><span class="tk-note"><?= $e($s['notes']) ?></span><?php endif; ?>
        </span>
        <?= Ui::icon('chev', 18) ?>
    </a>
<?php };

$title = 'Ma journée';
include __DIR__ . '/_head.php';
?>
<body>
    <header class="tk-day-head">
        <div class="tk-day-top">
            <nav class="tk-day-nav" aria-label="Changer de jour">
                <a href="/tech?date=<?= $e($prev) ?>" aria-label="Jour précédent"><?= Ui::icon('back', 18) ?></a>
                <span><?= $e(ucfirst(DateFmt::long($date, false))) ?></span>
                <a href="/tech?date=<?= $e($next) ?>" aria-label="Jour suivant"><?= Ui::icon('chev', 18) ?></a>
                <?php if (!$isToday): ?><a class="tk-today" href="/tech">Aujourd'hui</a><?php endif; ?>
            </nav>
            <details class="tk-menu">
                <summary class="tk-avatar" aria-label="Mon compte"><?= $e($initials ?: '?') ?></summary>
                <div class="tk-menu-pop">
                    <span><?= $e(trim($first . ' ' . ($tech['last_name'] ?? ''))) ?></span>
                    <?php if ($data['cash']): ?><a href="/tech/cash">Mon cash</a><?php endif; ?>
                    <a href="/admin/deconnexion">Se déconnecter</a>
                </div>
            </details>
        </div>
        <h1 class="tk-hello"><?= $isToday ? 'Bonjour ' . $e($first) : $e(ucfirst(DateFmt::long($date, false))) ?></h1>
        <span class="tk-sub"><?= $e($summary) ?></span>
    </header>

    <main class="tk-main">
        <?php include __DIR__ . '/_flash.php'; ?>

        <?php $wd = $data['work_day'] ?? null; ?>
        <?php if ($wd !== null): ?>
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

        <?php $taken = $data['rugs_taken']; $vanBack = '/tech?date=' . $date; include __DIR__ . '/_van.php'; ?>

        <?php foreach ($data['rug_atelier'] as $ra): ?>
            <?php $nb = count($ra['expected']); ?>
            <section class="tk-card tk-presence">
                <div class="tk-now-top"><b>À l'atelier · <?= $e($ra['from']) ?> – <?= $e($ra['to']) ?></b><?= Ui::type('tap') ?></div>
                <span><?= $ra['kind'] === 'pickup' ? 'Retraits de tapis' : 'Dépôts de tapis' ?> : <?= $nb === 0 ? 'aucun client attendu pour l\'instant. Soyez présent pendant ce créneau.' : $e($nb . ' client' . ($nb > 1 ? 's' : '') . ' attendu' . ($nb > 1 ? 's' : '') . ' (' . implode(', ', $ra['expected']) . ')') ?></span>
            </section>
        <?php endforeach; ?>

        <?php if ($stops === [] && $data['rug_atelier'] === []): ?>
            <p class="tk-empty"><?= $isToday ? "Aucun arrêt aujourd'hui." : 'Aucun arrêt ce jour-là.' ?></p>
        <?php endif; ?>

        <?php if ($current !== null): ?>
            <?php $stop = $current; $stopTitle = in_array($current['status'], ['en_route', 'in_progress'], true) ? 'Maintenant' : 'Prochain arrêt'; include __DIR__ . '/_next_stop.php'; ?>
        <?php endif; ?>

        <?php if ($todo !== []): ?>
            <h2 class="tk-label"><?= $current !== null ? 'Ensuite' : 'Arrêts' ?></h2>
            <?php foreach ($todo as $s) { $row($s); } ?>
        <?php endif; ?>

        <?php if ($done !== []): ?>
            <details class="tk-donelist"<?= $current === null && $todo === [] ? ' open' : '' ?>>
                <summary><?= $isToday ? "Terminés aujourd'hui" : 'Terminés' ?> : <?= count($done) ?></summary>
                <?php foreach ($done as $s) { $row($s, true); } ?>
            </details>
        <?php endif; ?>

        <?php $t = $data['tomorrow']; ?>
        <nav class="tk-links" aria-label="Aller à">
            <a href="/tech?date=<?= $e($t['date']) ?>"><?= $isToday ? 'Demain' : 'Jour suivant' ?> : <?= $t['count'] === 0 ? 'aucun arrêt' : (int) $t['count'] . ' arrêt' . ($t['count'] > 1 ? 's' : '') ?><?= Ui::icon('chev', 16) ?></a>
            <?php if ($data['cash']): ?><a href="/tech/cash">Mon cash<?= Ui::icon('chev', 16) ?></a><?php endif; ?>
        </nav>
    </main>
</body>
</html>
