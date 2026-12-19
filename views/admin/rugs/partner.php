<?php
/**
 * Vue : Tapis → Partenaire (départ du lundi, retours, facture et marge).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService as RS;
use Keepnew\Rug\RugTourService as RT;
use Keepnew\Support\Money;

$_rugTitle = 'Partenaire tapis';
include __DIR__ . '/_top.php';
$csrf = $data['csrf'];
$canEdit = !empty($data['can_edit']);
$days = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
$m2 = static fn (float $v): string => str_replace('.', ',', (string) round($v, 2)) . ' m²';
$atelierM2 = 0.0;
foreach ($data['atelier'] as $r) {
    $atelierM2 += \Keepnew\Rug\RugPricing::m2((int) $r['length_cm'], (int) $r['width_cm']);
}
?>
    <header class="kn-jl-head">
        <div>
            <h1>Partenaire</h1>
            <p class="kn-cl-sub">Le partenaire passe le <?= $e($days[(int) $data['partner_day']] ?? 'lundi') ?> et rend les tapis environ <?= (int) $data['partner_days'] ?> jours plus tard. Tarif : <?= $e(Money::format((int) $data['rate_tvac'])) ?> TVAC, soit <?= $e(Money::format((int) $data['rate_net'])) ?> HTVA le m².</p>
        </div>
    </header>

    <section class="kn-cf-card">
        <h2>À l'atelier, prêts à partir <span class="kn-jl-n"><?= count($data['atelier']) ?></span></h2>
        <?php if ($data['atelier'] === []): ?>
            <p class="kn-jl-empty">Aucun tapis en attente de départ.</p>
        <?php else: ?>
            <form method="post" action="/admin/tapis/partenaire/depart">
                <?= $csrf ?>
                <ul class="kn-rug-pick">
                    <?php foreach ($data['atelier'] as $r): ?>
                        <li><label class="kn-check"><input type="checkbox" name="rugs[]" value="<?= (int) $r['id'] ?>" checked>
                            <b class="kn-rug-num"><?= $e($r['number']) ?></b> <?= $e(RS::customerName($r)) ?> · <?= $e(RS::size($r)) ?>
                            <?php if (trim((string) $r['defects']) !== ''): ?><small class="kn-muted">· <?= $e($r['defects']) ?></small><?php endif; ?>
                        </label></li>
                    <?php endforeach; ?>
                </ul>
                <p class="kn-muted">Total : <?= $e($m2($atelierM2)) ?> · coût estimé <?= $e(Money::format((int) round($atelierM2 * (int) $data['rate_net']))) ?> HTVA</p>
                <?php if ($canEdit): ?>
                    <div class="kn-rug-row">
                        <label class="kn-field kn-rug-grow"><span>Note pour ce lot (facultatif)</span><input type="text" name="note" maxlength="500"></label>
                        <button type="submit" class="kn-btn kn-btn-primary">Remettre les tapis cochés au partenaire</button>
                    </div>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </section>

    <h2 class="kn-rug-h2">Lots</h2>
    <?php if ($data['lots'] === []): ?>
        <p class="kn-jl-empty">Aucun lot pour l'instant.</p>
    <?php endif; ?>
    <?php foreach ($data['lots'] as $l): $lid = (int) $l['id']; ?>
        <section class="kn-cf-card kn-rug-lot">
            <header class="kn-cf-card-head">
                <h3>Lot n° <?= $lid ?> · parti le <?= $e(RT::dayLabel((string) $l['departure_date'])) ?></h3>
                <?php if ((int) $l['in_partner'] > 0): ?>
                    <span class="kn-st kn-st-route"><?= (int) $l['in_partner'] ?> chez le partenaire<?= $l['expected_return'] ? ' · retour prévu ' . $e(RT::dayLabel((string) $l['expected_return'], true)) : '' ?></span>
                <?php else: ?>
                    <span class="kn-st kn-st-done">Revenu</span>
                <?php endif; ?>
            </header>
            <?php if ($l['note']): ?><p class="kn-muted"><?= $e($l['note']) ?></p><?php endif; ?>
            <form method="post" action="/admin/tapis/lot/<?= $lid ?>/retour">
                <?= $csrf ?>
                <ul class="kn-rug-pick">
                    <?php foreach ($l['rugs'] as $r): ?>
                        <li>
                            <?php if ($r['status'] === 'partner' && $canEdit): ?>
                                <label class="kn-check"><input type="checkbox" name="rugs[]" value="<?= (int) $r['id'] ?>"> <b class="kn-rug-num"><?= $e($r['number']) ?></b> <?= $e(RS::size($r)) ?></label>
                            <?php else: ?>
                                <span class="kn-rug-back">✓ <b class="kn-rug-num"><?= $e($r['number']) ?></b> <?= $e(RS::size($r)) ?> · <?= $e(RS::STATUSES[$r['status']] ?? $r['status']) ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ((int) $l['in_partner'] > 0 && $canEdit): ?>
                    <button type="submit" class="kn-btn kn-btn-sm kn-btn-primary">Tapis cochés revenus (à contrôler)</button>
                <?php endif; ?>
            </form>
            <div class="kn-cf-kpis kn-rug-margin">
                <div><span>Surface</span><b><?= $e($m2((float) $l['m2'])) ?></b></div>
                <div><span>Facturé aux clients</span><b><?= $e(Money::format((int) $l['billed_net'])) ?></b><small>HTVA</small></div>
                <div><span><?= $l['partner_invoice_cents'] !== null ? 'Facture partenaire' : 'Coût estimé' ?></span><b><?= $e(Money::format((int) $l['cost'])) ?></b><small>HTVA</small></div>
                <div><span>Marge</span><b class="<?= (int) $l['margin'] < 0 ? 'is-neg' : '' ?>"><?= $e(Money::format((int) $l['margin'])) ?></b><small><?= (int) $l['billed_net'] > 0 ? round((int) $l['margin'] / (int) $l['billed_net'] * 100) . ' %' : '' ?></small></div>
            </div>
            <?php if ($canEdit): ?>
                <details class="kn-ab-pop">
                    <summary class="kn-btn kn-btn-sm kn-btn-ghost"><?= $l['partner_invoice_cents'] !== null ? 'Modifier la facture du partenaire' : 'Encoder la facture du partenaire' ?></summary>
                    <form method="post" action="/admin/tapis/lot/<?= $lid ?>/facture" class="kn-ab-popbox">
                        <?= $csrf ?>
                        <p class="kn-ab-pophead">Facture du partenaire · lot n° <?= $lid ?></p>
                        <label class="kn-field"><span>Montant HTVA (€)</span><input type="text" name="invoice" inputmode="decimal" value="<?= $l['partner_invoice_cents'] !== null ? $e(number_format((int) $l['partner_invoice_cents'] / 100, 2, ',', '')) : '' ?>" placeholder="<?= $e(number_format((int) $l['cost_estimated'] / 100, 2, ',', '')) ?>"></label>
                        <label class="kn-field"><span>Note</span><input type="text" name="note" maxlength="500" value="<?= $e($l['note'] ?? '') ?>"></label>
                        <p class="kn-muted">Videz le montant pour revenir au coût estimé.</p>
                        <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Enregistrer</button>
                    </form>
                </details>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
<?php include __DIR__ . '/_bottom.php'; ?>
