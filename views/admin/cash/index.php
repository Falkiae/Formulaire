<?php
/**
 * Vue : Finances → Cash, le mois en un coup d'œil (ou le démarrage du suivi).
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Cash\CashService;

$eur = CashService::eur(...);
$sign = static fn (int $c): string => $c === 0 ? '<span class="kn-cash-nil">–</span>' : ($c > 0 ? '+ ' : '') . $eur($c);
$m = $data['m'] ?? null;
$back = '/admin/cash' . ($m !== null ? '?mois=' . $m['month'] : '');
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cash — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-cash">
        <header class="kn-cash-head">
            <h1>Cash</h1>
            <?php if ($m !== null): ?>
                <div class="kn-cash-tools">
                    <div class="kn-cash-month">
                        <?php if ($m['prev'] !== null): ?><a href="/admin/cash?mois=<?= $e($m['prev']) ?>" aria-label="Mois précédent">‹</a><?php else: ?><span>‹</span><?php endif; ?>
                        <b><?= $e($m['label']) ?></b>
                        <?php if ($m['next'] !== null): ?><a href="/admin/cash?mois=<?= $e($m['next']) ?>" aria-label="Mois suivant">›</a><?php else: ?><span>›</span><?php endif; ?>
                    </div>
                    <a class="kn-btn kn-btn-ghost" href="/admin/cash/export?mois=<?= $e($m['month']) ?>">Exporter (CSV)</a>
                    <button type="button" class="kn-btn kn-btn-primary" data-cash-open="kn-cash-add">Noter un mouvement</button>
                </div>
            <?php endif; ?>
        </header>

        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <?php if ($data['state'] === 'migration'): ?>
            <p class="kn-alert kn-alert-warning">Importez la migration <b>030_suivi_cash.sql</b> dans phpMyAdmin pour activer le suivi du cash.</p>

        <?php elseif ($data['state'] === 'start'):
            $open = [];
            foreach ($data['opening'] as $o) {
                $open[(int) ($o['technician_id'] ?? 0)] = $o;
            }
            $val = static fn (int $id, string $k): string => isset($open[$id]) && (int) $open[$id][$k] !== 0 ? number_format((int) $open[$id][$k] / 100, 2, ',', '') : '';
            ?>
            <section class="kn-cash-card">
                <h2><?= $data['started'] === null ? 'Démarrer le suivi' : 'Corriger le départ' ?></h2>
                <p class="kn-muted">Choisissez une date et comptez le cash réel de chacun ce jour-là, avant le premier paiement. Les paiements d'avant cette date ne sont pas repris.</p>
                <form method="post" action="/admin/cash/demarrer" class="kn-cash-form">
                    <?= $data['csrf'] ?>
                    <label class="kn-cash-field is-short"><span>Date de départ</span><input type="date" name="date" value="<?= $e($data['started'] ?? $data['today']) ?>" max="<?= $e($data['today']) ?>" required></label>
                    <div class="kn-cash-scroll">
                        <table class="kn-cash-table is-form">
                            <thead><tr><th scope="col">Qui</th><th scope="col">Cash total en poche</th><th scope="col">Dont fond de base</th></tr></thead>
                            <tbody>
                            <?php foreach ($data['balances'] as $id => $b): if ($id === 0) { continue; } ?>
                                <tr>
                                    <th scope="row"><?= $e($b['first']) ?></th>
                                    <td><input type="text" inputmode="decimal" name="cash[<?= (int) $id ?>]" value="<?= $e($val($id, 'amount_cents')) ?>" placeholder="0" aria-label="Cash de <?= $e($b['first']) ?>, en euros"> €</td>
                                    <td><input type="text" inputmode="decimal" name="fond[<?= (int) $id ?>]" value="<?= $e($val($id, 'float_cents')) ?>" placeholder="0" aria-label="Fond de base de <?= $e($b['first']) ?>, en euros"> €</td>
                                </tr>
                            <?php endforeach; ?>
                                <tr>
                                    <th scope="row">Caisse du bureau</th>
                                    <td><input type="text" inputmode="decimal" name="cash[0]" value="<?= $e($val(0, 'amount_cents')) ?>" placeholder="0" aria-label="Cash au bureau, en euros"> €</td>
                                    <td></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="kn-muted">Le fond de base est la monnaie que l'ouvrier garde toujours sur lui : il fait partie du total, mais n'est jamais « à remettre ».</p>
                    <div class="kn-cash-actions">
                        <button type="submit" class="kn-btn kn-btn-primary"><?= $data['started'] === null ? 'Démarrer le suivi' : 'Enregistrer' ?></button>
                        <?php if ($data['started'] !== null): ?><a class="kn-btn kn-btn-ghost" href="/admin/cash">Annuler</a><?php endif; ?>
                    </div>
                </form>
            </section>

        <?php else:
            $t = $m['total'];
            $o = $m['office'];
            $monthName = mb_strtolower($m['label']);
            ?>
            <div class="kn-cash-kpis">
                <div><span>Reçu des clients en cash</span><b class="is-in"><?= $e($eur($m['received'])) ?></b><small><?= $e($monthName) ?>, toutes prestations</small></div>
                <div><span>Déposé en banque</span><b><?= $e($eur($m['bank'])) ?></b><small>par les ouvriers et le bureau</small></div>
                <div><span>Chez les ouvriers</span><b><?= $e($eur($t['balance'])) ?></b><small>dont <?= $e($eur($m['floats'])) ?> de fonds de base</small></div>
                <div><span>Au bureau</span><b><?= $e($eur($o['balance'])) ?></b><small>dans la caisse du bureau</small></div>
            </div>

            <section class="kn-cash-card">
                <div class="kn-cash-card-head"><h2>Cash par ouvrier</h2><span class="kn-muted">Cliquez sur un nom pour voir le détail</span></div>
                <div class="kn-cash-scroll">
                    <table class="kn-cash-table">
                        <thead><tr>
                            <th scope="col">Ouvrier</th><th scope="col" class="r">Report de <?= $e($m['prev_label']) ?></th><th scope="col" class="r">Reçu des clients</th>
                            <th scope="col" class="r">Remis au bureau</th><th scope="col" class="r">Déposé en banque</th><th scope="col" class="r">Dépenses</th>
                            <?php if ($m['other']): ?><th scope="col" class="r">Fond reçu et corrections</th><?php endif; ?>
                            <th scope="col" class="r">En poche</th><th scope="col" class="r">À remettre (sans le fond)</th><th scope="col"><span class="kn-sr">État</span></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($m['rows'] as $r): ?>
                            <tr>
                                <th scope="row"><a href="/admin/cash/<?= (int) $r['id'] ?>?mois=<?= $e($m['month']) ?>"><?= $e($r['first']) ?></a></th>
                                <td class="r"><?= $e($eur($r['report'])) ?></td>
                                <td class="r is-in"><?= $sign($r['received']) ?></td>
                                <td class="r"><?= $sign($r['handover']) ?></td>
                                <td class="r"><?= $sign($r['bank']) ?></td>
                                <td class="r"><?= $sign($r['expense']) ?></td>
                                <?php if ($m['other']): ?><td class="r"><?= $sign($r['other']) ?></td><?php endif; ?>
                                <td class="r is-big"><?= $e($eur($r['balance'])) ?></td>
                                <td class="r"><?= $e($eur($r['due'])) ?></td>
                                <td><?php if ($r['due'] > $data['alert']): ?><span class="kn-cash-pill is-alert">Plus de <?= $e($eur($data['alert'])) ?></span><?php elseif ($r['due'] > 0): ?><span class="kn-cash-pill is-due">À remettre</span><?php elseif ($r['due'] < 0): ?><span class="kn-cash-pill is-alert">À vérifier</span><?php else: ?><span class="kn-cash-pill is-ok">À jour</span><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr>
                            <th scope="row">Total ouvriers</th><td class="r"><?= $e($eur($t['report'])) ?></td><td class="r is-in"><?= $sign($t['received']) ?></td>
                            <td class="r"><?= $sign($t['handover']) ?></td><td class="r"><?= $sign($t['bank']) ?></td><td class="r"><?= $sign($t['expense']) ?></td>
                            <?php if ($m['other']): ?><td class="r"><?= $sign($t['other']) ?></td><?php endif; ?>
                            <td class="r is-big"><?= $e($eur($t['balance'])) ?></td><td class="r"><?= $e($eur($t['due'])) ?></td><td></td>
                        </tr></tfoot>
                    </table>
                </div>
            </section>

            <section class="kn-cash-card">
                <h2>Caisse du bureau</h2>
                <div class="kn-cash-scroll">
                    <table class="kn-cash-table">
                        <thead><tr>
                            <th scope="col">Caisse</th><th scope="col" class="r">Report de <?= $e($m['prev_label']) ?></th><th scope="col" class="r">Reçu des ouvriers</th>
                            <?php if ($o['received'] !== 0): ?><th scope="col" class="r">Reçu des clients</th><?php endif; ?>
                            <th scope="col" class="r">Déposé en banque</th><th scope="col" class="r">Dépenses</th>
                            <?php if ($o['other'] !== 0): ?><th scope="col" class="r">Fonds donnés et corrections</th><?php endif; ?>
                            <th scope="col" class="r">En caisse</th>
                        </tr></thead>
                        <tbody><tr>
                            <th scope="row"><a href="/admin/cash/bureau?mois=<?= $e($m['month']) ?>">Bureau</a></th>
                            <td class="r"><?= $e($eur($o['report'])) ?></td><td class="r is-in"><?= $sign($o['handover']) ?></td>
                            <?php if ($o['received'] !== 0): ?><td class="r is-in"><?= $sign($o['received']) ?></td><?php endif; ?>
                            <td class="r"><?= $sign($o['bank']) ?></td><td class="r"><?= $sign($o['expense']) ?></td>
                            <?php if ($o['other'] !== 0): ?><td class="r"><?= $sign($o['other']) ?></td><?php endif; ?>
                            <td class="r is-big"><?= $e($eur($o['balance'])) ?></td>
                        </tr></tbody>
                    </table>
                </div>
            </section>

            <div class="kn-cash-foot">
                <p class="kn-muted">« Reçu des clients » se remplit tout seul : chaque paiement en cash validé dans l'app technicien arrive ici, au nom de l'ouvrier. Suivi depuis le <?= $e(\Keepnew\Support\DateFmt::eu($data['started'])) ?>. <a href="/admin/cash?demarrage=1">Corriger le départ</a></p>
                <form method="post" action="/admin/cash/seuil">
                    <?= $data['csrf'] ?>
                    <label>Alerte au-dessus de <input type="text" inputmode="decimal" name="amount" value="<?= $e(str_replace([' €', ' '], '', $eur($data['alert']))) ?>"> € à remettre</label>
                    <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Enregistrer</button>
                </form>
            </div>
            <?php $_who = null; include __DIR__ . '/_dialogs.php'; ?>
        <?php endif; ?>
    </main>
</body>
</html>
