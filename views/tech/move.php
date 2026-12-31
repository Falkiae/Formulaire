<?php
/**
 * Vue : app technicien, « Déplacer le rendez-vous » : un jour, une heure, puis
 * la confirmation que le client est d'accord.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Tech\AgendaService;
use Keepnew\Tech\Ui;

$j = $data['job'];
$s = $j['stop'];
$id = (int) $j['id'];
$mine = (int) $j['technician_id'] === (int) $data['access']['me'];
$first = trim((string) $j['tech_first']);
$min = (int) $j['active_duration_min'];
$duration = $min < 60 ? $min . ' min' : intdiv($min, 60) . ' h' . ($min % 60 > 0 ? ' ' . sprintf('%02d', $min % 60) : '');
$month = new DateTimeImmutable($data['month'] . '-01');
$free = array_flip($data['free']);
$picked = $data['hours']['date'] ?? '';
$prev = $month->modify('-1 month')->format('Y-m');
$next = $month->modify('+1 month')->format('Y-m');
$monthName = implode(' ', array_slice(explode(' ', DateFmt::long($month->format('Y-m-d'))), 2));
$now = AgendaService::day($s['date']) . ', ' . $s['start_local'];

$title = 'Déplacer le rendez-vous';
include __DIR__ . '/_head.php';
$bar = ['title' => $title, 'sub' => implode(' · ', array_filter([$s['customer'], $s['place'], $duration])), 'back' => $data['back'], 'close' => true];
?>
<body>
    <?php include __DIR__ . '/_bar.php'; ?>
    <form method="post" action="/tech/job/<?= $id ?>/deplacer" data-once data-move>
        <?= $data['csrf'] ?>
        <main class="tk-main has-foot">
            <?php include __DIR__ . '/_flash.php'; ?>
            <?php if (!$mine): ?><p class="tk-flash is-info">Rendez-vous de <?= $e($first) ?> : ce sont ses heures libres.</p><?php endif; ?>
            <div class="tk-line"><span class="tk-muted">Prévu pour l'instant</span><b><?= $e($now) ?></b></div>
            <?php if (!empty($j['series_id'])): ?><small class="tk-muted">Rendez-vous récurrent : seule cette date change.</small><?php endif; ?>

            <section class="tk-card tk-cal" aria-label="Choisir un jour">
                <div class="tk-cal-top">
                    <?php if ($prev >= substr((string) $data['today'], 0, 7)): ?><a href="?mois=<?= $prev ?>" aria-label="Mois précédent"><?= Ui::icon('back', 20) ?></a><?php else: ?><span></span><?php endif; ?>
                    <b><?= $e(ucfirst($monthName)) ?></b>
                    <a href="?mois=<?= $next ?>" aria-label="Mois suivant"><?= Ui::icon('chev', 20) ?></a>
                </div>
                <div class="tk-cal-grid">
                    <?php foreach (['lu', 'ma', 'me', 'je', 've', 'sa', 'di'] as $l): ?><i aria-hidden="true"><?= $l ?></i><?php endforeach; ?>
                    <?php for ($i = 1; $i < (int) $month->format('N'); $i++): ?><span></span><?php endfor; ?>
                    <?php for ($n = 1; $n <= (int) $month->format('t'); $n++): ?>
                        <?php $day = $month->format('Y-m-') . sprintf('%02d', $n); $cls = $day === $data['today'] ? 'is-today' : ''; ?>
                        <?php if (isset($free[$day])): ?><a class="is-free <?= $cls ?>" href="?mois=<?= $e($data['month']) ?>&amp;jour=<?= $day ?>" data-day="<?= $day ?>"<?= $day === $picked ? ' aria-current="date"' : '' ?> aria-label="<?= $e(DateFmt::long($day, false)) ?>, de la place"><?= $n ?></a><?php else: ?><span class="<?= $cls ?>"><?= $n ?></span><?php endif; ?>
                    <?php endfor; ?>
                </div>
                <?php if ($data['free'] === []): ?>
                    <small class="tk-muted">Aucune place ce mois-ci. Regardez le mois suivant.</small>
                <?php else: ?>
                    <small class="tk-cal-key"><i></i><?= $mine ? 'Vous avez' : $e($first) . ' a' ?> de la place, trajet compris</small>
                <?php endif; ?>
            </section>

            <div class="tk-stack" data-hours aria-live="polite"><?php include __DIR__ . '/_move_hours.php'; ?></div>
        </main>

        <div class="tk-foot"><button class="tk-cta" type="button" data-open="tk-ok" data-next disabled>Continuer</button></div>

        <dialog class="tk-sheet" id="tk-ok" aria-labelledby="h-ok">
            <div class="tk-sheet-in">
                <button type="button" class="tk-x is-round" data-close aria-label="Fermer"><?= Ui::icon('x', 20, 2.2) ?></button>
                <div><h2 class="tk-sheet-name" id="h-ok">Le client est d'accord ?</h2><span class="tk-muted"><?= $e($s['customer'] . ' · ' . $s['services']) ?></span></div>
                <div class="tk-swap">
                    <div class="tk-line"><span class="tk-muted">Avant</span><s><?= $e($now) ?></s></div>
                    <div class="tk-line"><span>Nouveau</span><b data-new></b></div>
                </div>
                <fieldset class="tk-tags">
                    <legend><b>Pourquoi ?</b> Pour le bureau, facultatif</legend>
                    <?php foreach (AgendaService::REASONS as $r): ?><label><input type="radio" name="raison" value="<?= $e($r) ?>"><span><?= $e($r) ?></span></label><?php endforeach; ?>
                </fieldset>
                <?php if ($s['phone']): ?><a class="tk-btn" href="tel:<?= $e((string) preg_replace('/[^\d+]/', '', (string) $s['phone'])) ?>"><?= Ui::icon('phone') ?> Appeler le client</a><?php endif; ?>
                <button class="tk-cta" type="submit"><?= Ui::icon('check', 20, 2.4) ?> Oui, déplacer</button>
                <span class="tk-foot-hint"><?= (int) ($data['job']['notify_client'] ?? 1) === 0 ? 'Client non prévenu : dites-lui la nouvelle date. Le bureau la voit aussi.' : 'Le client reçoit la nouvelle date, le bureau la voit aussi.' ?></span>
            </div>
        </dialog>
    </form>
</body>
</html>
