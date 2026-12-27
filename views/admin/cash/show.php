<?php
/**
 * Vue : le cash d'un ouvrier (ou du bureau), ligne par ligne.
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Cash\CashService;
use Keepnew\Support\DateFmt;

$eur = CashService::eur(...);
$l = $data['l'];
$holder = (int) $data['holder'];
$isOffice = $holder === CashService::OFFICE;
$slug = $isOffice ? 'bureau' : (string) $holder;
$back = '/admin/cash/' . $slug . '?mois=' . $l['month'];
$now = $data['balances'][$holder];
$tone = ['payment' => 'is-ok', 'handover' => 'is-due', 'bank' => 'is-info', 'correction' => 'is-alert'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cash, <?= $e($data['name']) ?> — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-cash">
        <header class="kn-cash-head">
            <div>
                <a class="kn-cash-back" href="/admin/cash?mois=<?= $e($l['month']) ?>">‹ Cash, tous les ouvriers</a>
                <h1><?= $isOffice ? 'Caisse du bureau' : 'Cash de ' . $e($data['name']) ?></h1>
            </div>
            <div class="kn-cash-tools">
                <div class="kn-cash-month">
                    <?php if ($l['prev'] !== null): ?><a href="/admin/cash/<?= $slug ?>?mois=<?= $e($l['prev']) ?>" aria-label="Mois précédent">‹</a><?php else: ?><span>‹</span><?php endif; ?>
                    <b><?= $e($l['label']) ?></b>
                    <?php if ($l['next'] !== null): ?><a href="/admin/cash/<?= $slug ?>?mois=<?= $e($l['next']) ?>" aria-label="Mois suivant">›</a><?php else: ?><span>›</span><?php endif; ?>
                </div>
                <a class="kn-btn kn-btn-ghost" href="/admin/cash/export?mois=<?= $e($l['month']) ?>&amp;qui=<?= $slug ?>">Exporter (CSV)</a>
            </div>
        </header>

        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <div class="kn-cash-cols">
            <aside>
                <section class="kn-cash-card">
                    <span class="kn-cash-lab"><?= $isOffice ? 'En caisse aujourd\'hui' : 'Cash de ' . $e($data['first']) . ' aujourd\'hui' ?></span>
                    <b class="kn-cash-big"><?= $e($eur($now['balance'])) ?></b>
                    <?php if (!$isOffice): ?>
                        <p class="kn-cash-line"><span>Fond de base</span><span><?= $e($eur($now['float'])) ?></span></p>
                        <p class="kn-cash-line is-strong"><span>À remettre</span><span><?= $e($eur($now['due'])) ?></span></p>
                    <?php endif; ?>
                    <button type="button" class="kn-btn kn-btn-primary kn-btn-full" data-cash-open="kn-cash-add">Noter un mouvement</button>
                    <button type="button" class="kn-btn kn-btn-ghost kn-btn-full" data-cash-open="kn-cash-count">Compter la caisse</button>
                </section>
                <?php if (!$isOffice): ?>
                    <section class="kn-cash-card">
                        <h2>Portefeuille</h2>
                        <p class="kn-cash-line"><span>Fond de base</span><span><?= $e($eur($now['float'])) ?></span></p>
                        <p class="kn-muted">La monnaie qui reste toujours sur l'ouvrier. Elle n'est pas à remettre.</p>
                        <button type="button" class="kn-cash-link" data-cash-open="kn-cash-float">Modifier le fond de base</button>
                    </section>
                <?php endif; ?>
                <section class="kn-cash-card">
                    <h2>Mois par mois</h2>
                    <?php foreach ($data['history'] as $h): ?>
                        <p class="kn-cash-line<?= $h['month'] === $l['month'] ? ' is-strong' : '' ?>"><a href="/admin/cash/<?= $slug ?>?mois=<?= $e($h['month']) ?>"><?= $e($h['label']) ?></a><span><?= $e($eur($isOffice ? $h['balance'] : $h['due'])) ?><?= $isOffice ? '' : ' à remettre' ?></span></p>
                    <?php endforeach; ?>
                </section>
            </aside>

            <section class="kn-cash-card">
                <h2>Mouvements de <?= $e(mb_strtolower($l['label'])) ?></h2>
                <div class="kn-cash-scroll">
                    <table class="kn-cash-table is-ledger">
                        <thead><tr><th scope="col">Date</th><th scope="col">Mouvement</th><th scope="col">Détail</th><th scope="col" class="r">Montant</th><th scope="col" class="r">Solde</th><th scope="col"><span class="kn-sr">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($l['lines'] as $x):
                            $detail = $x['detail'];
                            if ($isOffice && $x['technician_id'] !== null) {
                                $who = $data['balances'][$x['technician_id']]['first'] ?? '';
                                $detail = trim($who . ($detail !== '' ? ' · ' . $detail : ''));
                            }
                            ?>
                            <tr<?= $x['cancelled'] ? ' class="is-void"' : '' ?>>
                                <td data-l="Date"><?= $e(substr(DateFmt::eu($x['date']), 0, 5)) ?></td>
                                <td data-l="Mouvement"><span class="kn-cash-pill <?= $tone[$x['kind']] ?? 'is-none' ?>"><?= $e($isOffice && $x['kind'] === 'handover' ? 'Reçu d\'un ouvrier' : $x['label']) ?></span></td>
                                <td data-l="Détail"><?php if ($x['job_id'] !== null): ?><a href="/admin/job/<?= (int) $x['job_id'] ?>"><?= $e($detail) ?></a><?php else: ?><?= $e($detail) ?><?php endif; ?>
                                    <?php if ($x['receipt']): ?> <a href="/admin/cash/justificatif/<?= (int) $x['movement_id'] ?>" target="_blank" rel="noopener">Justificatif</a><?php endif; ?>
                                    <?php if ($x['cancelled']): ?> <b>Annulé</b><?php endif; ?></td>
                                <td data-l="Montant" class="r<?= $x['cents'] > 0 && !$x['cancelled'] ? ' is-in' : '' ?>"><?= $x['cents'] === 0 ? ($x['float'] !== 0 ? 'fond ' . ($x['float'] > 0 ? '+ ' : '') . $e($eur($x['float'])) : '–') : ($x['cents'] > 0 ? '+ ' : '') . $e($eur($x['cents'])) ?></td>
                                <td data-l="Solde" class="r"><?= $x['cancelled'] ? '' : $e($eur($x['balance'])) ?></td>
                                <td class="r"><?php if ($x['movement_id'] !== null && !$x['cancelled'] && $x['kind'] !== 'opening'): ?>
                                    <form method="post" action="/admin/cash/mouvement/<?= (int) $x['movement_id'] ?>/annuler" onsubmit="return confirm('Annuler ce mouvement ? Il restera visible, barré.');">
                                        <?= $data['csrf'] ?><input type="hidden" name="back" value="<?= $e($back) ?>">
                                        <button type="submit" class="kn-cash-link">Annuler</button>
                                    </form>
                                <?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                            <tr class="is-report"><td data-l="Date"><?= $e(substr(DateFmt::eu($l['from']), 0, 5)) ?></td><td colspan="3">Report de <?= $e($l['prev_label']) ?></td><td data-l="Solde" class="r"><?= $e($eur($l['report'])) ?></td><td></td></tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
        <?php $_who = $holder; include __DIR__ . '/_dialogs.php'; ?>
    </main>
</body>
</html>
