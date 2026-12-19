<?php
/**
 * Vue : Équipe → Statistiques — heures par rapport au contrat, répartition
 * d'une journée, productivité et durée réelle des prestations.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\TimeClock\WorkDayCalculator;
use Keepnew\TimeClock\WorkDayService;

$today = WorkDayService::today();

$hm = static fn (int $m, bool $signed = false): string => WorkDayCalculator::hm($m, $signed);
$pct = static fn (float $p, bool $signed = true): string => ($signed && $p > 0 ? '+' : ($p < 0 ? '−' : ''))
    . number_format(abs($p), abs($p) < 10 && round(abs($p), 1) !== round(abs($p)) ? 1 : 0, ',', ' ') . ' %';
$eur = static fn (int $c): string => number_format($c / 100, 0, ',', ' ') . ' €';
$dec = static fn (float $v): string => number_format($v, 1, ',', ' ');
$shortName = static fn (array $t): string => trim($t['first_name'] . ' ' . ($t['last_name'] !== '' ? mb_substr((string) $t['last_name'], 0, 1) . '.' : ''));
$weekly = static function (array $t): string {
    $h = (float) $t['weekly_hours'];

    return (floor($h) == $h ? (string) (int) $h : str_replace('.', ',', rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.'))) . ' h / sem.';
};

$periods = $data['periods'];
$p = $periods[$data['period']];
$techQs = $data['tech_id'] > 0 ? '&tech=' . (int) $data['tech_id'] : '';
$per = $data['per'];

// Totaux de l'équipe (ou du technicien choisi).
$tot = ['days' => 0, 'worked' => 0, 'chantier' => 0, 'route' => 0, 'wait' => 0, 'pause' => 0, 'jobs' => 0, 'revenue' => 0];
foreach ($per as $r) {
    foreach ($tot as $k => $_) {
        $tot[$k] += (int) $r[$k];
    }
}
$durReal = 0.0;
$durPlan = 0.0;
foreach ($data['durations'] as $d) {
    $durReal += $d['real'] * $d['units'];
    $durPlan += $d['catalog'] * $d['units'];
}
$durGap = $durPlan > 0 ? ($durReal - $durPlan) / $durPlan * 100 : null;
$endShown = min($p['to'], $today);
$verdicts = [
    'over' => ['▲', 'Au-dessus', 'is-over'],
    'under' => ['▼', 'En dessous', 'is-under'],
    'ok' => ['✓', 'Dans la norme', 'is-ok'],
];
$colHeads = ['mois' => $periods['mois']['label'], 'trimestre' => $periods['trimestre']['label'], 'annee' => $periods['annee']['label']];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Statistiques — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-tc">
        <header class="kn-jl-head">
            <div>
                <h1>Statistiques</h1>
                <p class="kn-cl-sub">Calculées à partir du pointage et du chrono des techniciens.</p>
            </div>
        </header>

        <?php if ($data['flash']): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if ($data['error']): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <div class="kn-tc-tools">
            <div class="kn-tc-chips" role="group" aria-label="Période">
                <?php foreach ($periods as $k => $pp): ?>
                    <a class="kn-tc-pchip<?= $k === $data['period'] ? ' is-on' : '' ?>" href="/admin/statistiques?periode=<?= $e($k) ?><?= $e($techQs) ?>"<?= $k === $data['period'] ? ' aria-current="true"' : '' ?>><?= $e($pp['label']) ?></a>
                <?php endforeach; ?>
            </div>
            <form method="get" action="/admin/statistiques" class="kn-tc-tools-right">
                <input type="hidden" name="periode" value="<?= $e($data['period']) ?>">
                <label><span class="kn-visually-hidden">Technicien</span>
                    <select name="tech" onchange="this.form.submit()">
                        <option value="">Toute l'équipe</option>
                        <?php foreach ($data['techs'] as $t): ?><option value="<?= (int) $t['id'] ?>"<?= (int) $t['id'] === (int) $data['tech_id'] ? ' selected' : '' ?>><?= $e($shortName($t)) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <noscript><button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Afficher</button></noscript>
                <a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/pointages/export?du=<?= $e($p['from']) ?>&amp;au=<?= $e($endShown >= $p['from'] ? $endShown : $p['to']) ?><?= $e($techQs) ?>">Exporter les heures (CSV)</a>
            </form>
        </div>
        <p class="kn-tc-muted">
            <?= $e($p['label']) ?>, du <?= $e(DateFmt::eu($p['from'])) ?> au <?= $e(DateFmt::eu($endShown >= $p['from'] ? $endShown : $p['to'])) ?>
            · <?= count($per) ?> technicien<?= count($per) > 1 ? 's' : '' ?> · <?= (int) $tot['days'] ?> journée<?= $tot['days'] > 1 ? 's' : '' ?> pointée<?= $tot['days'] > 1 ? 's' : '' ?>
        </p>

        <div class="kn-tc-kpis">
            <div><span>Heures prestées</span><b><?= $e($hm($tot['worked'])) ?></b><small>pause minimum déduite</small></div>
            <div><span>Prestations</span><b><?= (int) $tot['jobs'] ?></b><small><?= $tot['days'] > 0 ? $e($dec($tot['jobs'] / $tot['days'])) . ' par jour et par technicien' : 'aucune journée pointée' ?></small></div>
            <div><span>Chiffre d'affaires par heure</span><b><?= $tot['worked'] > 0 ? $e($eur((int) round($tot['revenue'] / ($tot['worked'] / 60)))) : '—' ?></b><small>HTVA, <?= $e($eur($tot['revenue'])) ?> réalisés</small></div>
            <div><span>Durée réelle vs prévue</span><b><?= $durGap !== null ? $e($pct($durGap)) : '—' ?></b><small><?= $durGap === null ? 'pas encore de chrono' : ($durGap > 3 ? 'les chantiers durent un peu plus' : ($durGap < -3 ? 'les chantiers durent un peu moins' : 'conforme au catalogue')) ?></small></div>
        </div>

        <section class="kn-set-card kn-tc-sec" aria-labelledby="h-contrat">
            <div class="kn-tc-card-head">
                <h2 id="h-contrat">Heures prestées par rapport au contrat</h2>
                <span class="kn-tc-muted">Tolérance ± <?= $e(str_replace('.', ',', (string) $data['tolerance'])) ?> %</span>
            </div>
            <div class="kn-tc-scroll">
                <table class="kn-tc-table kn-tc-contract">
                    <thead>
                        <tr><th scope="col" rowspan="2">Technicien</th>
                            <?php foreach ($colHeads as $k => $label): ?><th scope="colgroup" colspan="2"><?= $e($label) ?><?= $k === 'mois' && $periods['mois']['to'] > $today ? ' (au ' . (int) substr($today, 8, 2) . ')' : '' ?></th><?php endforeach; ?>
                        </tr>
                        <tr><?php foreach ($colHeads as $_): ?><th scope="col">Prestées / dues</th><th scope="col">Écart</th><?php endforeach; ?></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($data['contract'] as $row): ?>
                        <tr>
                            <th scope="row"><?= $e($shortName($row['tech'])) ?><br><small class="kn-tc-muted"><?= $e($weekly($row['tech'])) ?></small></th>
                            <?php foreach (array_keys($colHeads) as $k): ?>
                                <?php $c = $row['cells'][$k]; ?>
                                <?php if ($c['due'] <= 0 && $c['worked'] <= 0): ?>
                                    <td class="kn-tc-num kn-tc-muted">—</td><td></td>
                                <?php else: ?>
                                    <td class="kn-tc-num"><?= $e($hm((int) $c['worked'])) ?> <small class="kn-tc-muted">/ <?= $e($hm((int) $c['due'])) ?></small></td>
                                    <td class="kn-tc-num">
                                        <b><?= $e($c['diff'] === 0 ? '0' : $hm((int) $c['diff'], true)) ?><?= $c['due'] > 0 ? ' (' . $e($pct((float) $c['pct'])) . ')' : '' ?></b>
                                        <?php if (isset($verdicts[$c['verdict']])): ?><br><span class="kn-tc-verdict <?= $verdicts[$c['verdict']][2] ?>"><span aria-hidden="true"><?= $verdicts[$c['verdict']][0] ?></span> <?= $verdicts[$c['verdict']][1] ?></span><?php endif; ?>
                                        <?php if ($c['review'] > 0): ?><br><small class="kn-tc-warn"><?= (int) $c['review'] ?> jour<?= $c['review'] > 1 ? 's' : '' ?> à vérifier</small><?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="kn-tc-note">Heures dues : heures de contrat ÷ 5 par jour ouvrable, à partir du premier pointage du technicien, sans les congés, les absences encodées et les jours fériés, jusqu'à hier (ou aujourd'hui si la journée est terminée). Les heures par semaine se changent sur la fiche du technicien. Sur l'Accueil, une alerte apparaît quand un technicien sort de la tolérance sur le trimestre.</p>
        </section>

        <section class="kn-set-card kn-tc-sec" aria-labelledby="h-rep">
            <div class="kn-tc-card-head">
                <h2 id="h-rep">Répartition d'une journée moyenne</h2>
                <ul class="kn-tc-legend">
                    <li><i class="kc-chantier"></i>Sur chantier</li><li><i class="kc-route"></i>Route</li><li><i class="kc-attente"></i>Attente</li><li><i class="kc-pause"></i>Pause</li>
                </ul>
            </div>
            <?php $any = false; ?>
            <?php foreach ($per as $r): ?>
                <?php if ($r['days'] <= 0) { continue; } $any = true; ?>
                <?php
                $n = (int) $r['days'];
                $parts = [
                    ['chantier', 'Sur chantier', (int) round($r['chantier'] / $n)],
                    ['route', 'Route', (int) round($r['route'] / $n)],
                    ['attente', 'Attente', (int) round($r['wait'] / $n)],
                    ['pause', 'Pause', (int) round($r['pause'] / $n)],
                ];
                $span = array_sum(array_column($parts, 2));
                $aria = $shortName($r['tech']) . ' : ' . implode(', ', array_map(static fn (array $x): string => mb_strtolower($x[1]) . ' ' . WorkDayCalculator::hm($x[2]), $parts));
                ?>
                <div class="kn-tc-rep">
                    <b><?= $e($shortName($r['tech'])) ?></b>
                    <div class="kn-tc-rep-bar" role="img" aria-label="<?= $e($aria) ?>">
                        <?php foreach ($parts as [$cls, $label, $min]): ?>
                            <?php if ($min > 0): ?><span class="kc-<?= $cls ?>" style="flex: <?= $min ?> 1 0" title="<?= $e($label . ' ' . $hm($min)) ?>"><?= $span > 0 && $min / $span >= 0.12 ? $e($hm($min)) : '' ?></span><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    <span title="Du début à la fin de journée"><?= $e($hm($span)) ?></span>
                </div>
            <?php endforeach; ?>
            <?php if (!$any): ?><p class="kn-tc-muted">Aucune journée pointée et terminée sur la période.</p><?php endif; ?>
            <p class="kn-tc-note">Route : du départ « En route » au lancement du chrono. Attente : sur place sans chrono, ou entre deux chantiers sans trajet. À droite : du pointage d'arrivée au départ. Survolez une barre pour les valeurs.</p>
        </section>

        <div class="kn-tc-two">
            <section class="kn-set-card kn-tc-sec" aria-labelledby="h-prod">
                <h2 id="h-prod">Productivité</h2>
                <div class="kn-tc-scroll">
                    <table class="kn-tc-table">
                        <thead><tr><th scope="col">Technicien</th><th scope="col">Jours</th><th scope="col">Heures</th><th scope="col">Prest. / jour</th><th scope="col">CA HTVA</th><th scope="col">CA / heure</th></tr></thead>
                        <tbody>
                        <?php foreach ($per as $r): ?>
                            <tr>
                                <th scope="row"><?= $e($shortName($r['tech'])) ?></th>
                                <td class="kn-tc-num"><?= (int) $r['days'] ?></td>
                                <td class="kn-tc-num"><?= $e($hm((int) $r['worked'])) ?></td>
                                <td class="kn-tc-num"><?= $r['days'] > 0 ? $e($dec($r['jobs'] / $r['days'])) : '—' ?></td>
                                <td class="kn-tc-num"><?= $e($eur((int) $r['revenue'])) ?></td>
                                <td class="kn-tc-num"><b><?= $r['worked'] > 0 ? $e($eur((int) round($r['revenue'] / ($r['worked'] / 60)))) : '—' ?></b></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <?php if (count($per) > 1): ?>
                            <tfoot><tr>
                                <th scope="row">Équipe</th>
                                <td class="kn-tc-num"><?= (int) $tot['days'] ?></td>
                                <td class="kn-tc-num"><?= $e($hm($tot['worked'])) ?></td>
                                <td class="kn-tc-num"><?= $tot['days'] > 0 ? $e($dec($tot['jobs'] / $tot['days'])) : '—' ?></td>
                                <td class="kn-tc-num"><?= $e($eur($tot['revenue'])) ?></td>
                                <td class="kn-tc-num"><?= $tot['worked'] > 0 ? $e($eur((int) round($tot['revenue'] / ($tot['worked'] / 60)))) : '—' ?></td>
                            </tr></tfoot>
                        <?php endif; ?>
                    </table>
                </div>
                <p class="kn-tc-note">Prestations terminées sur la période. Les passages d'abonnement comptent à la valeur d'un nettoyage de l'abonnement.</p>
            </section>

            <section class="kn-set-card kn-tc-sec" aria-labelledby="h-dur">
                <div class="kn-tc-card-head">
                    <h2 id="h-dur">Durée réelle vs prévue</h2>
                    <span class="kn-tc-muted">Chrono du technicien · au moins 5 prestations</span>
                </div>
                <?php if ($data['durations'] === []): ?>
                    <p class="kn-tc-muted">Pas encore de chrono sur la période.</p>
                <?php else: ?>
                    <div class="kn-tc-scroll">
                        <table class="kn-tc-table">
                            <thead><tr><th scope="col">Prestation</th><th scope="col">Nb</th><th scope="col">Prévue</th><th scope="col">Réelle (moy.)</th><th scope="col">Écart</th><th scope="col"><span class="kn-visually-hidden">Action</span></th></tr></thead>
                            <tbody>
                            <?php foreach ($data['durations'] as $d): ?>
                                <tr class="<?= $d['enough'] ? '' : 'is-few' ?>">
                                    <th scope="row"><?= $e($d['label']) ?><br><small class="kn-tc-muted"><?= $e($d['mode_label']) ?></small></th>
                                    <td class="kn-tc-num"><?= (int) $d['units'] ?></td>
                                    <td class="kn-tc-num"><?= $e($hm((int) $d['catalog'])) ?></td>
                                    <td class="kn-tc-num"><b><?= $e($hm((int) $d['real'])) ?></b></td>
                                    <td class="kn-tc-num <?= abs($d['gap_pct']) > 10 ? 'kn-tc-warn' : '' ?>"><?= $e($pct((float) $d['gap_pct'])) ?></td>
                                    <td>
                                        <?php if ($d['suggest'] !== null): ?>
                                            <form method="post" action="/admin/statistiques/ajuster" onsubmit="return confirm('Régler la durée de « <?= $e(addslashes($d['label'])) ?> » à <?= $e($hm((int) $d['suggest'])) ?> ? Les prochains créneaux proposés en tiendront compte.')">
                                                <?= $data['csrf'] ?>
                                                <input type="hidden" name="service_id" value="<?= (int) $d['service_id'] ?>">
                                                <input type="hidden" name="variant_id" value="<?= (int) ($d['variant_id'] ?? 0) ?>">
                                                <input type="hidden" name="mode" value="<?= $e($d['mode']) ?>">
                                                <input type="hidden" name="minutes" value="<?= (int) $d['suggest'] ?>">
                                                <input type="hidden" name="periode" value="<?= $e($data['period']) ?>">
                                                <input type="hidden" name="tech" value="<?= (int) $data['tech_id'] ?>">
                                                <button type="submit" class="kn-tc-link">Ajuster à <?= $e($hm((int) $d['suggest'])) ?></button>
                                            </form>
                                        <?php elseif (!$d['enough']): ?>
                                            <small class="kn-tc-muted">trop peu</small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <p class="kn-tc-note">Au-delà de 10 % d'écart (sur au moins 5 prestations), un bouton propose la nouvelle durée, arrondie à 5 min. Elle s'applique aux prochaines réservations. Les interventions avec une ligne libre ne sont pas comptées.</p>
            </section>
        </div>
    </main>
</body>
</html>
