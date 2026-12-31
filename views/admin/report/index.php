<?php
/**
 * Vue : Finances → Chiffres.
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Admin\FinanceService;

$p = $data['p'];
$r = $data['r'];
$eur = static fn (int $c): string => number_format((int) round($c / 100), 0, ',', ' ') . ' €';
$k = static fn (int $c): string => number_format($c / 100000, 1, ',', ' ');
$link = static fn (string $period, string $anchor): string => '/admin/rapports?' . http_build_query(['periode' => $period, 'du' => $anchor]);
$year = (int) $p['year'];

// Échelle du graphique : un maximum « rond » en milliers d'euros.
$max = 0;
foreach ($r['by_month'] as $m) {
    $max = max($max, (int) $m['revenue']);
}
$maxK = $max / 100000;
$stepK = $maxK <= 2 ? 0.5 : ($maxK <= 5 ? 1 : ($maxK <= 10 ? 2 : ($maxK <= 25 ? 5 : ($maxK <= 50 ? 10 : ($maxK <= 100 ? 20 : 50)))));
$topK = max($stepK, ceil($maxK / $stepK) * $stepK);
$ticks = [];
for ($t = 0.0; $t <= $topK + 1e-9; $t += $stepK) {
    $ticks[] = $t;
}
$fmtTick = static fn (float $t): string => rtrim(rtrim(number_format($t, 1, ',', ''), '0'), ',');
$peakMonth = $max > 0 ? array_reduce($r['by_month'], static fn ($c, $m) => $c === null || $m['revenue'] > $c['revenue'] ? $m : $c) : null;

$catMax = max(1, ...array_map(static fn ($x) => (int) $x['revenue'], $r['by_category'] ?: [['revenue' => 1]]));
$techMax = max(1, ...array_map(static fn ($x) => (int) $x['revenue'], $r['by_technician'] ?: [['revenue' => 1]]));
$caLabel = $p['period'] === 'annee' ? 'Chiffre d\'affaires ' . $year : 'Chiffre d\'affaires';
$conv = $r['carts'] > 0 ? (int) round($r['carts_ok'] / $r['carts'] * 100) : null;
$cancelPct = $r['bookings_made'] > 0 ? (int) round($r['bookings_cancelled'] / $r['bookings_made'] * 100) : null;
$inPeriodLabel = match ($p['period']) {
    'annee' => 'de l\'année',
    'trimestre' => 'du trimestre',
    default => 'du mois',
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chiffres — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-rp">
        <header class="kn-jl-head kn-rp-head">
            <div>
                <h1>Chiffres</h1>
                <p class="kn-cl-sub">Prestations terminées, à la date de la prestation. Montants TVA comprise.</p>
            </div>
            <div class="kn-rp-period">
                <div class="kn-rp-seg" role="group" aria-label="Période">
                    <?php foreach (FinanceService::PERIODS as $key => $label): ?>
                        <a href="<?= $e($link($key, $p['anchor'])) ?>"<?= $key === $p['period'] ? ' aria-current="true"' : '' ?>><?= $e($label) ?></a>
                    <?php endforeach; ?>
                </div>
                <div class="kn-rp-nav">
                    <a href="<?= $e($link($p['period'], $p['prev'])) ?>" aria-label="Période précédente">‹</a>
                    <b><?= $e($p['label']) ?></b>
                    <a href="<?= $e($link($p['period'], $p['next'])) ?>" aria-label="Période suivante">›</a>
                </div>
            </div>
        </header>

        <div class="kn-fi-kpis kn-rp-kpis">
            <div class="kn-fi-kpi">
                <span><?= $e($caLabel) ?></span>
                <b><?= $e($eur((int) $r['revenue'])) ?></b>
                <small>
                    <?php if ($r['growth'] !== null): ?>
                        <span class="kn-rp-trend"><?= $r['growth'] >= 0 ? '▲' : '▼' ?> <?= abs((int) $r['growth']) ?> %</span> sur la même période en <?= $year - 1 ?>
                    <?php else: ?>
                        Pas de chiffre en <?= $year - 1 ?> pour comparer
                    <?php endif; ?>
                </small>
            </div>
            <div class="kn-fi-kpi">
                <span>Prestations</span>
                <b><?= number_format((int) $r['count'], 0, ',', ' ') ?></b>
                <?php if ((int) $r['booked_count'] > 0): ?>
                    <small>+ <?= (int) $r['booked_count'] ?> déjà réservée<?= $r['booked_count'] > 1 ? 's' : '' ?> (<?= $e($eur((int) $r['booked'])) ?>) d'ici la fin <?= $e($inPeriodLabel) ?></small>
                <?php endif; ?>
            </div>
            <div class="kn-fi-kpi">
                <span>Panier moyen</span>
                <b><?= (int) $r['count'] > 0 ? $e($eur((int) $r['avg'])) : '—' ?></b>
            </div>
            <div class="kn-fi-kpi">
                <span>Clients revenus</span>
                <b><?= $r['returning_pct'] !== null ? (int) $r['returning_pct'] . ' %' : '—' ?></b>
                <?php if ($r['returning_pct'] !== null): ?><small>déjà servis avant cette période</small><?php endif; ?>
            </div>
        </div>

        <section class="kn-fi-card kn-rp-chart" aria-labelledby="h-month">
            <div class="kn-fi-card-head">
                <h2 id="h-month">Chiffre d'affaires par mois en <?= $year ?>, en milliers d'euros</h2>
            </div>
            <?php if ($max === 0): ?>
                <div class="kn-jl-empty"><p>Aucune prestation terminée en <?= $year ?>.</p></div>
            <?php else: ?>
                <div class="kn-rp-plot">
                    <div class="kn-rp-grid" aria-hidden="true">
                        <?php foreach ($ticks as $t): ?>
                            <span style="bottom: <?= round($t / $topK * 100, 2) ?>%"><i><?= $e($fmtTick($t)) ?></i></span>
                        <?php endforeach; ?>
                    </div>
                    <ol class="kn-rp-bars">
                        <?php foreach ($r['by_month'] as $m): ?>
                            <?php
                            $h = $m['revenue'] > 0 ? max(1.5, round($m['revenue'] / ($topK * 100000) * 100, 2)) : 0;
                            $tip = ucfirst($m['name']) . ' ' . $year . ' : ' . $eur((int) $m['revenue']) . ' · ' . $m['count'] . ' prestation' . ($m['count'] > 1 ? 's' : '') . ($m['current'] ? ' (mois en cours)' : '');
                            $showValue = $m['revenue'] > 0 && ($m['in_period'] && $p['period'] !== 'annee' || ($peakMonth !== null && $m['month'] === $peakMonth['month']));
                            $cls = ($m['in_period'] ? 'is-in' : 'is-out') . ($m['current'] ? ' is-now' : '');
                            ?>
                            <li class="<?= $cls ?>">
                                <a href="<?= $e($link('mois', sprintf('%d-%02d', $year, $m['month']))) ?>" data-tip="<?= $e($tip) ?>" aria-label="<?= $e($tip) ?>">
                                    <span class="kn-rp-col">
                                        <?php if ($showValue): ?><em style="bottom: calc(<?= $h ?>% + 4px)"><?= $e($k((int) $m['revenue'])) ?></em><?php endif; ?>
                                        <span class="kn-rp-bar" style="height: <?= $h ?>%"></span>
                                    </span>
                                    <span class="kn-rp-m"><span class="kn-rp-m-long"><?= $e($m['label']) ?></span><span class="kn-rp-m-short"><?= $e(mb_strtoupper(mb_substr($m['name'], 0, 1))) ?></span></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <div class="kn-rp-tip" role="status" hidden></div>
                </div>
                <p class="kn-fi-note">
                    <?php if ($p['period'] !== 'annee'): ?>En foncé : <?= $e($p['label']) ?>. <?php endif; ?>Survolez un mois pour voir le montant et le nombre de prestations ; cliquez dessus pour l'ouvrir.
                </p>
                <details class="kn-rp-table">
                    <summary>Voir les chiffres en tableau</summary>
                    <table class="kn-table">
                        <thead><tr><th>Mois</th><th class="kn-num">Prestations</th><th class="kn-num">Chiffre d'affaires</th></tr></thead>
                        <tbody>
                            <?php foreach ($r['by_month'] as $m): ?>
                                <tr><td><?= $e(ucfirst($m['name'])) ?><?= $m['current'] ? ' (en cours)' : '' ?></td><td class="kn-num"><?= (int) $m['count'] ?></td><td class="kn-num"><?= $e($eur((int) $m['revenue'])) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            <?php endif; ?>
        </section>

        <div class="kn-rp-split">
            <section class="kn-fi-card" aria-labelledby="h-cat">
                <div class="kn-fi-card-head"><h2 id="h-cat">Par service</h2></div>
                <?php if ($r['by_category'] === []): ?>
                    <p class="kn-fi-note">Aucune prestation terminée sur la période.</p>
                <?php else: ?>
                    <ul class="kn-rp-hb">
                        <?php foreach ($r['by_category'] as $c): ?>
                            <li>
                                <span class="kn-rp-hb-l"><?= $e($c['name']) ?></span>
                                <span class="kn-rp-hb-t"><span style="width: <?= max(1, round($c['revenue'] / $catMax * 100, 1)) ?>%"></span></span>
                                <span class="kn-rp-hb-v"><?= $e($eur((int) $c['revenue'])) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
            <section class="kn-fi-card" aria-labelledby="h-tech">
                <div class="kn-fi-card-head"><h2 id="h-tech">Par technicien</h2></div>
                <?php if ($r['by_technician'] === []): ?>
                    <p class="kn-fi-note">Aucune prestation terminée sur la période.</p>
                <?php else: ?>
                    <ul class="kn-rp-hb">
                        <?php foreach ($r['by_technician'] as $t): ?>
                            <li>
                                <span class="kn-rp-hb-l"><?= $e($t['name']) ?> <small><?= (int) $t['jobs'] ?> RDV</small></span>
                                <span class="kn-rp-hb-t"><span style="width: <?= max(1, round($t['revenue'] / $techMax * 100, 1)) ?>%"></span></span>
                                <span class="kn-rp-hb-v"><?= $e($eur((int) $t['revenue'])) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        </div>

        <section class="kn-fi-card" aria-labelledby="h-online">
            <div class="kn-fi-card-head"><h2 id="h-online">Réservation en ligne sur la période</h2><?php if (($_SESSION['user_role'] ?? '') === 'admin'): ?><a href="/admin/parcours">Voir le parcours</a><?php endif; ?></div>
            <ul class="kn-rp-facts">
                <li><b><?= $conv !== null ? $conv . ' %' : '—' ?></b><span><?= $r['carts'] > 0 ? 'des paniers commencés vont jusqu\'à la réservation (' . (int) $r['carts_ok'] . ' sur ' . (int) $r['carts'] . ')' : 'Aucun panier commencé sur la période' ?></span></li>
                <li><b><?= $cancelPct !== null ? $cancelPct . ' %' : '—' ?></b><span><?= $r['bookings_made'] > 0 ? 'des commandes passées sur la période ont été annulées (' . (int) $r['bookings_cancelled'] . ' sur ' . (int) $r['bookings_made'] . ')' : 'Aucune commande passée sur la période' ?></span></li>
            </ul>
        </section>
    </main>
    <script>
        (function () {
            var plot = document.querySelector(".kn-rp-plot");
            if (!plot) { return; }
            var tip = plot.querySelector(".kn-rp-tip");
            function show(a) {
                tip.textContent = a.getAttribute("data-tip");
                tip.hidden = false;
                var pr = plot.getBoundingClientRect(), r = a.getBoundingClientRect();
                var x = r.left + r.width / 2 - pr.left;
                x = Math.max(tip.offsetWidth / 2, Math.min(pr.width - tip.offsetWidth / 2, x));
                tip.style.left = x + "px";
            }
            plot.querySelectorAll("a[data-tip]").forEach(function (a) {
                a.addEventListener("mouseenter", function () { show(a); });
                a.addEventListener("focus", function () { show(a); });
                a.addEventListener("mouseleave", function () { tip.hidden = true; });
                a.addEventListener("blur", function () { tip.hidden = true; });
            });
        })();
    </script>
</body>
</html>
