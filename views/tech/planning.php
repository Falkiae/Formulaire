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
        <?php if (!empty($data['flash_error'])): ?>
            <p class="tk-flash is-error" role="alert"><?= $e($data['flash_error']) ?></p>
        <?php endif; ?>

        <?php $taken = $data['rugs_taken'] ?? []; ?>
        <?php if ($taken !== []): ?>
            <section class="tk-card tk-rugvan" aria-labelledby="h-van">
                <h2 id="h-van"><?= count($taken) ?> tapis dans la camionnette</h2>
                <span class="tk-muted">À déposer à l'atelier</span>
                <details>
                    <summary class="tk-btn">J'ai déposé…</summary>
                    <form method="post" action="/tech/tapis/deposer">
                        <?= $data['csrf'] ?>
                        <input type="hidden" name="back" value="/tech?date=<?= $e((string) $data['date']) ?>">
                        <p class="tk-label" style="margin:8px 0 4px;">Cochez les tapis que vous déposez maintenant</p>
                        <?php foreach ($taken as $r): ?>
                            <label class="tk-rug-skip"><input type="checkbox" name="rug_ids[]" value="<?= (int) $r['id'] ?>" checked> <b><?= $e((string) $r['number']) ?></b> · <?= (int) $r['length_cm'] ?> × <?= (int) $r['width_cm'] ?> cm · <?= $e(trim(($r['company_name'] ?: '') !== '' ? (string) $r['company_name'] : $r['first_name'] . ' ' . $r['last_name'])) ?></label>
                        <?php endforeach; ?>
                        <button class="tk-cta" type="submit">J'ai déposé les tapis cochés</button>
                        <p class="tk-muted" style="margin:4px 0 0;">Ils passent à « À l'atelier » avec l'heure et votre nom.</p>
                    </form>
                </details>
            </section>
        <?php endif; ?>

        <?php $wd = $data['work_day'] ?? null; ?>
        <?php if ($wd !== null): ?>
            <?php $hm = static fn (int $ts): string => \Keepnew\Support\Clock::format(new DateTimeImmutable('@' . $ts), 'G:i'); ?>
            <section class="tk-card tk-wd is-<?= $e($wd['state']) ?>" aria-labelledby="h-wd">
                <?php if ($wd['state'] === 'none'): ?>
                    <h2 id="h-wd">Vous n'avez pas encore pointé</h2>
                    <p class="tk-muted" style="margin:0;">Pointez en arrivant sur le premier chantier ou au point de rendez-vous.</p>
                    <form class="tk-inline" method="post" action="/tech/journee/commencer">
                        <?= $data['csrf'] ?>
                        <button class="tk-cta is-go" type="submit">▶&nbsp; Commencer ma journée</button>
                    </form>
                    <p class="tk-wd-hint">Il est <?= $e($hm((int) $data['now_ts'])) ?>. L'heure est enregistrée telle quelle.</p>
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
                            <button class="tk-btn<?= $paused ? ' is-resume' : '' ?>" type="submit" style="width:100%;"><?= $paused ? '▶&nbsp; Reprendre' : '❚❚&nbsp; Pause' ?></button>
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

        <?php foreach ($data['rug_tours'] ?? [] as $rt): ?>
            <a class="tk-card tk-rug-link" href="/tech/tapis/<?= (int) $rt['id'] ?>">
                <span class="tk-rug-kind is-pickup">Tournée tapis</span>
                <b><?= $e(substr((string) $rt['window_from'], 0, 5)) ?> – <?= $e(substr((string) $rt['window_to'], 0, 5)) ?></b>
                <?php if ((int) $rt['pickups'] + (int) $rt['returns_n'] === 0): ?>
                    <span>Aucun client pour l'instant · plage réservée<?= $rt['status'] === 'open' ? ', réservations ouvertes' : '' ?></span>
                <?php else: ?>
                    <span><?= (int) $rt['pickups'] ?> enlèvement<?= (int) $rt['pickups'] > 1 ? 's' : '' ?> · <?= (int) $rt['returns_n'] ?> retour<?= (int) $rt['returns_n'] > 1 ? 's' : '' ?><?= (int) $rt['done_n'] > 0 ? ' · ' . (int) $rt['done_n'] . ' fait' . ((int) $rt['done_n'] > 1 ? 's' : '') : '' ?><?= in_array($rt['status'], ['open', 'closed'], true) ? ' · à valider par le bureau' : '' ?></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>

        <?php foreach ($data['rug_atelier'] ?? [] as $ra): ?>
            <?php $n = count($ra['expected']); ?>
            <section class="tk-card tk-rug-link is-atelier">
                <span class="tk-rug-kind is-atelier">Atelier · <?= $ra['kind'] === 'pickup' ? 'retraits tapis' : 'dépôts tapis' ?></span>
                <b><?= $e($ra['from']) ?> – <?= $e($ra['to']) ?></b>
                <span><?= $n === 0 ? 'Aucun client attendu pour l\'instant. Soyez présent à l\'atelier pendant ce créneau.' : $e($n . ' client' . ($n > 1 ? 's' : '') . ' attendu' . ($n > 1 ? 's' : '') . ' : ' . implode(', ', $ra['expected'])) ?></span>
            </section>
        <?php endforeach; ?>

        <?php if ($jobs === [] && empty($data['rug_tours']) && empty($data['rug_atelier'])): ?>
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
        (function () {
            var el = document.querySelector("[data-wd-worked]");
            if (!el || el.dataset.paused === "1") return;
            var offset = Date.now() / 1000 - Number(el.dataset.now);
            function tick() {
                var now = Date.now() / 1000 - offset;
                var m = Math.max(0, Math.round((now - Number(el.dataset.start)) / 60) - Number(el.dataset.pause));
                el.textContent = m < 60 ? m + " min" : Math.floor(m / 60) + " h " + String(m % 60).padStart(2, "0");
            }
            tick();
            setInterval(tick, 30000);
        })();
        document.addEventListener("click", function (ev) {
            document.querySelectorAll("details.tk-menu[open]").forEach(function (d) { if (!d.contains(ev.target)) d.removeAttribute("open"); });
        });
    </script>
</body>
</html>
