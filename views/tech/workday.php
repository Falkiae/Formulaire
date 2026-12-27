<?php
/**
 * Vue : app technicien, « Terminer ma journée » (aperçu avant de dépointer)
 * ou résumé de la journée terminée.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Tech\Ui;
use Keepnew\TimeClock\WorkDayCalculator;

$day = $data['day'];
$ended = $day['state'] === 'ended' && empty($day['preview']);
$hm = static fn (int $ts): string => Clock::format(new DateTimeImmutable('@' . $ts), 'G:i');
$h = static fn (int $m): string => WorkDayCalculator::hm($m);
$count = count($day['jobs']);
$parts = [
    ['chantier', 'Sur chantier', (int) $day['chantier_min']],
    ['route', 'Route', (int) $day['route_min']],
    ['attente', 'Attente', (int) $day['wait_min']],
    ['pause', 'Pause', (int) $day['pause_taken_min']],
];
$total = max(1, array_sum(array_column($parts, 2)));

$title = $ended ? 'Ma journée' : 'Terminer ma journée';
include __DIR__ . '/_head.php';
?>
<body>
    <?php $bar = ['title' => $title, 'sub' => ucfirst(DateFmt::long((string) $day['date'], false)), 'back' => '/tech', 'back_label' => 'Retour à ma journée']; include __DIR__ . '/_bar.php'; ?>

    <main class="tk-main<?= $ended ? '' : ' has-foot' ?>">
        <?php include __DIR__ . '/_flash.php'; ?>
        <?php if (!$ended && $data['running'] > 0): ?>
            <p class="tk-flash is-error" role="alert">Une intervention est encore en cours : terminez-la avant de quitter le dernier chantier.</p>
        <?php endif; ?>

        <section class="tk-card tk-wd-sum">
            <span class="tk-muted">Heures prestées aujourd'hui</span>
            <p class="tk-wd-hero"><?= $e($h((int) $day['worked_min'])) ?></p>
            <span class="tk-muted"><?= $count ?> intervention<?= $count > 1 ? 's' : '' ?><?php if ($day['last_job_end']): ?> · dernière terminée à <?= $e($hm((int) $day['last_job_end'])) ?><?php endif; ?></span>
            <div class="tk-wd-rows">
                <div><span>Début</span><b><?= $e($hm((int) $day['start'])) ?></b></div>
                <div><span>Fin<?= $ended ? '' : ' (maintenant)' ?></span><b><?= $e($hm((int) $day['end'])) ?></b></div>
                <div><span>Pause prise</span><b><?= $e($h((int) $day['pause_taken_min'])) ?></b></div>
                <?php if ((int) $day['pause_added_min'] > 0): ?>
                    <div class="is-added"><span>Pause complétée à <?= (int) $data['min_break'] ?> min</span><b>− <?= $e($h((int) $day['pause_added_min'])) ?></b></div>
                <?php endif; ?>
                <div class="is-total"><span>Heures prestées</span><b><?= $e($h((int) $day['worked_min'])) ?></b></div>
            </div>
        </section>

        <?php $docs = $data['documents']; $van = $data['rugs_taken']; ?>
        <section class="tk-card" aria-labelledby="h-before">
            <h2 id="h-before"><?= $ended ? 'Bilan' : 'Avant de partir' ?></h2>
            <ul class="tk-checks">
                <li class="<?= $data['stops_open'] === 0 ? 'is-ok' : 'is-todo' ?>"><?= Ui::icon($data['stops_open'] === 0 ? 'check' : 'warn', 18, 2.4) ?><span><?= (int) $data['stops_done'] ?> arrêt<?= $data['stops_done'] > 1 ? 's' : '' ?> terminé<?= $data['stops_done'] > 1 ? 's' : '' ?><?= $data['stops_open'] > 0 ? ', ' . (int) $data['stops_open'] . ' pas encore fait' . ($data['stops_open'] > 1 ? 's' : '') : '' ?></span></li>
                <?php if ($docs['tickets'] + $docs['drafts'] > 0): ?><li class="is-ok"><?= Ui::icon('check', 18, 2.4) ?><span><?= $e(implode(', ', array_filter([$docs['tickets'] > 0 ? $docs['tickets'] . ' ticket' . ($docs['tickets'] > 1 ? 's' : '') . ' créé' . ($docs['tickets'] > 1 ? 's' : '') : '', $docs['drafts'] > 0 ? $docs['drafts'] . ' facture' . ($docs['drafts'] > 1 ? 's' : '') . ' au bureau' : '']))) ?></span></li><?php endif; ?>
                <?php if ($van === []): ?><li class="is-ok"><?= Ui::icon('check', 18, 2.4) ?><span>Aucun tapis dans la camionnette</span></li><?php endif; ?>
            </ul>
            <?php $taken = $van; $vanBack = '/tech/journee'; include __DIR__ . '/_van.php'; ?>
        </section>

        <section class="tk-card" aria-labelledby="h-till">
            <h2 id="h-till">Caisse</h2>
            <div class="tk-line"><span>Cash reçu aujourd'hui</span><b class="tk-amount"><?= $e(Ui::eur((int) $data['cash_today'])) ?></b></div>
            <?php if ((int) $data['cash_today'] > 0): ?><small class="tk-muted">À remettre au bureau.</small><?php endif; ?>
            <?php if ($data['cash']): ?><a class="tk-link" href="/tech/cash">Voir mon cash</a><?php endif; ?>
        </section>

        <section class="tk-card">
            <h2>Ma journée en un coup d'œil</h2>
            <div class="tk-wd-bar" role="img" aria-label="<?= $e(implode(', ', array_map(static fn (array $p): string => $p[1] . ' ' . WorkDayCalculator::hm($p[2]), $parts))) ?>">
                <?php foreach ($parts as [$k, , $m]): ?>
                    <?php if ($m > 0): ?><i class="kc-<?= $e($k) ?>" style="flex-grow: <?= $m ?>"></i><?php endif; ?>
                <?php endforeach; ?>
            </div>
            <ul class="tk-wd-legend">
                <?php foreach ($parts as [$k, $label, $m]): ?>
                    <li><i class="kc-<?= $e($k) ?>"></i><span><?= $e($label) ?></span><b><?= $e($h($m)) ?></b></li>
                <?php endforeach; ?>
            </ul>
        </section>

        <h2 class="tk-label">Détail</h2>
        <section class="tk-card">
            <?php include __DIR__ . '/_workday_timeline.php'; ?>
        </section>

        <p class="tk-muted" style="text-align:center;margin:4px 0 0;">Une erreur ? Le bureau peut corriger l'heure ; chaque correction reste tracée.</p>
    </main>

    <?php if (!$ended): ?>
        <footer class="tk-foot">
            <form class="tk-inline" method="post" action="/tech/journee/terminer">
                <?= $data['csrf'] ?>
                <button class="tk-cta" type="submit">Je quitte le dernier chantier</button>
            </form>
            <span class="tk-foot-hint">L'heure de fin est enregistrée quand vous touchez le bouton</span>
        </footer>
    <?php endif; ?>
</body>
</html>
