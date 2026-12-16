<?php
/**
 * Vue : app technicien, écran 1 « Ma journée ».
 * Le rendez-vous en cours (ou le prochain) en grand, avec une seule action,
 * puis la suite de la journée. Les rendez-vous terminés passent en bas.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;

$tech = $data['tech'];
$jobs = $data['jobs'];
$date = (string) $data['date'];
$isToday = (bool) $data['is_today'];
$closed = ['completed', 'cancelled', 'no_show'];
$labels = ['scheduled' => 'Planifié', 'en_route' => 'En route', 'in_progress' => 'En cours', 'completed' => 'Terminé', 'no_show' => 'Client absent', 'cancelled' => 'Annulé', 'unscheduled' => 'À planifier'];

// Le rendez-vous « maintenant » : celui en route / en cours, sinon le prochain à faire.
$current = null;
if ($isToday) {
    foreach ($jobs as $j) {
        if (in_array($j['status'], ['en_route', 'in_progress'], true)) {
            $current = $j;
            break;
        }
    }
    if ($current === null) {
        foreach ($jobs as $j) {
            if (!in_array($j['status'], $closed, true)) {
                $current = $j;
                break;
            }
        }
    }
}
$todo = array_values(array_filter($jobs, static fn (array $j): bool => !in_array($j['status'], $closed, true) && ($current === null || $j['id'] !== $current['id'])));
$done = array_values(array_filter($jobs, static fn (array $j): bool => in_array($j['status'], $closed, true)));

$active = array_filter($jobs, static fn (array $j): bool => !in_array($j['status'], ['cancelled', 'no_show'], true));
$lastEnd = null;
foreach ($active as $j) {
    $lastEnd = $j['end_local'] ?? $lastEnd;
}
$n = count($active);
$summary = $n === 0 ? 'Aucun rendez-vous' : $n . ' rendez-vous' . ($lastEnd !== null ? ' · fin prévue vers ' . $lastEnd : '');
if ($isToday && $n > 0 && count($done) === count($jobs)) {
    $summary = 'Journée terminée · ' . $n . ' rendez-vous';
}

$first = trim((string) ($tech['first_name'] ?? ''));
$initials = strtoupper(mb_substr($first, 0, 1) . mb_substr((string) ($tech['last_name'] ?? ''), 0, 1));
$prev = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
$next = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
$tel = static fn (?string $p): string => 'tel:' . preg_replace('/[^\d+]/', '', (string) $p);
$maps = static fn (array $j): string => 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode(($j['lat'] && $j['lng']) ? ($j['lat'] . ',' . $j['lng']) : (string) $j['address']);
$place = static fn (array $j): string => $j['mode'] === 'workshop' ? 'Atelier' : (string) ($j['city'] ?? '');

$title = 'Ma journée';
include __DIR__ . '/_head.php';
?>
<body>
    <header class="tk-day-head">
        <div class="tk-day-top">
            <nav class="tk-day-nav" aria-label="Changer de jour">
                <a href="/tech?date=<?= $e($prev) ?>" aria-label="Jour précédent">‹</a>
                <span><?= $e(ucfirst(DateFmt::long($date, false))) ?></span>
                <a href="/tech?date=<?= $e($next) ?>" aria-label="Jour suivant">›</a>
                <?php if (!$isToday): ?><a class="tk-today" href="/tech">Aujourd'hui</a><?php endif; ?>
            </nav>
            <details class="tk-menu">
                <summary class="tk-avatar" aria-label="Mon compte"><?= $e($initials ?: '?') ?></summary>
                <div class="tk-menu-pop">
                    <span><?= $e(trim($first . ' ' . ($tech['last_name'] ?? ''))) ?></span>
                    <a href="/admin/deconnexion">Se déconnecter</a>
                </div>
            </details>
        </div>
        <h1 class="tk-hello"><?= $isToday ? 'Bonjour ' . $e($first) : $e(ucfirst(DateFmt::long($date, false))) ?></h1>
        <span class="tk-sub"><?= $e($summary) ?></span>
    </header>

    <main class="tk-main">
        <?php if (!empty($data['flash'])): ?>
            <p class="tk-flash" role="status"><?= $e($data['flash']) ?></p>
        <?php endif; ?>

        <?php if ($jobs === []): ?>
            <p class="tk-empty"><?= $isToday ? "Aucun rendez-vous aujourd'hui." : 'Aucun rendez-vous ce jour-là.' ?></p>
        <?php endif; ?>

        <?php if ($current !== null): ?>
            <?php $s = $current['status']; ?>
            <section class="tk-card tk-now" aria-labelledby="h-now">
                <div class="tk-now-top">
                    <h2 id="h-now"><?= in_array($s, ['en_route', 'in_progress'], true) ? 'Maintenant' : 'Prochain rendez-vous' ?></h2>
                    <span class="tk-st <?= $e($s) ?>"><?= $e($labels[$s] ?? $s) ?></span>
                </div>
                <a class="tk-now-link" href="/tech/job/<?= (int) $current['id'] ?>">
                    <span class="tk-big"><?= $e($current['start_local'] ?? '—') ?> · <?= $e($current['customer']) ?></span>
                    <span><?= $e($current['services'] ?: 'Prestation') ?></span>
                    <span><?= $e($current['mode'] === 'workshop' ? 'À l\'atelier' : $current['address']) ?></span>
                    <?php if ($current['notes'] !== ''): ?><span class="tk-note">Note : <?= $e($current['notes']) ?></span><?php endif; ?>
                </a>
                <div class="tk-btns">
                    <?php if ($current['mode'] !== 'workshop'): ?>
                        <a class="tk-btn" href="<?= $e($maps($current)) ?>" target="_blank" rel="noopener">Itinéraire</a>
                    <?php endif; ?>
                    <?php if (!empty($current['phone'])): ?>
                        <a class="tk-btn" href="<?= $e($tel($current['phone'])) ?>">Appeler</a>
                    <?php endif; ?>
                </div>
                <?php if ($s === 'in_progress'): ?>
                    <a class="tk-cta" href="/tech/job/<?= (int) $current['id'] ?>">Reprendre l'intervention</a>
                <?php else: ?>
                    <form class="tk-inline" method="post" action="/tech/job/<?= (int) $current['id'] ?>/statut">
                        <?= $data['csrf'] ?>
                        <?php if ($s === 'en_route' || $current['mode'] === 'workshop'): ?>
                            <input type="hidden" name="status" value="in_progress">
                            <button class="tk-cta" type="submit"><?= $current['mode'] === 'workshop' ? 'Commencer' : 'Je suis arrivé' ?></button>
                        <?php else: ?>
                            <input type="hidden" name="status" value="en_route">
                            <input type="hidden" name="back" value="day">
                            <button class="tk-cta" type="submit">Je pars</button>
                        <?php endif; ?>
                    </form>
                    <?php if ($s === 'scheduled' && $current['mode'] !== 'workshop'): ?>
                        <p class="tk-muted" style="margin:0;text-align:center;">Le client reçoit un SMS quand vous partez.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($todo !== []): ?>
            <h2 class="tk-label"><?= $current !== null ? 'Ensuite' : 'Rendez-vous' ?></h2>
            <?php foreach ($todo as $j): ?>
                <a class="tk-row" href="/tech/job/<?= (int) $j['id'] ?>">
                    <b><?= $e($j['start_local'] ?? '—') ?></b>
                    <span class="tk-row-body">
                        <b><?= $e($j['customer']) ?></b>
                        <span><?= $e(trim(($j['services'] ?: 'Prestation') . ' · ' . $place($j), ' ·')) ?></span>
                        <?php if ($j['notes'] !== ''): ?><span class="tk-note">Note : <?= $e($j['notes']) ?></span><?php endif; ?>
                    </span>
                    <?php if ($j['status'] !== 'scheduled'): ?><span class="tk-st <?= $e($j['status']) ?>"><?= $e($labels[$j['status']] ?? $j['status']) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($done !== []): ?>
            <h2 class="tk-label">Terminés</h2>
            <?php foreach ($done as $j): ?>
                <a class="tk-row is-done" href="/tech/job/<?= (int) $j['id'] ?>">
                    <b><?= $e($j['start_local'] ?? '—') ?></b>
                    <span class="tk-row-body">
                        <b><?= $e($j['customer']) ?></b>
                        <span><?= $e(trim(($j['services'] ?: 'Prestation') . ' · ' . $place($j), ' ·')) ?></span>
                    </span>
                    <span class="tk-st <?= $e($j['status']) ?>"><?= $e($labels[$j['status']] ?? $j['status']) ?></span>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php $t = $data['tomorrow']; ?>
        <h2 class="tk-label"><?= $isToday ? 'Demain' : 'Jour suivant' ?></h2>
        <a class="tk-muted" href="/tech?date=<?= $e($t['date']) ?>" style="text-decoration:none;color:#3B4560;font-size:15px;">
            <?php if ($t['count'] === 0): ?>
                Aucun rendez-vous prévu.
            <?php else: ?>
                <?= (int) $t['count'] ?> rendez-vous, premier à <?= $e($t['first']) ?><?= $t['city'] ? ' à ' . $e($t['city']) : '' ?>.
            <?php endif; ?>
            <span style="color:var(--kn-accent-ink);font-weight:600;">Voir ›</span>
        </a>
    </main>

    <script>
        if ("serviceWorker" in navigator) {
            navigator.serviceWorker.register("/tech-sw.js").catch(function () {});
        }
        document.addEventListener("click", function (ev) {
            document.querySelectorAll("details.tk-menu[open]").forEach(function (d) { if (!d.contains(ev.target)) d.removeAttribute("open"); });
        });
    </script>
</body>
</html>
