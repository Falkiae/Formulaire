<?php
/**
 * Vue : Tapis → Partenaire. Le passage (ce qu'il emporte, ce qu'il rapporte),
 * puis ce que chaque passage a coûté.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugPricing;
use Keepnew\Rug\RugWords;
use Keepnew\Support\Money;
use Keepnew\Tech\Ui;

$_rugTitle = 'Passage du partenaire';
include __DIR__ . '/_top.php';
$p = $data['p'];
$today = $data['today'];
$csrf = $data['csrf'];
$canEdit = !empty($data['can_edit']);
$m2of = static fn (array $r): float => RugPricing::m2((int) ($r['length_cm'] ?? $r['announced_length_cm']), (int) ($r['width_cm'] ?? $r['announced_width_cm']));
$by = static function (array $rugs): array {
    $out = [];
    foreach ($rugs as $r) {
        $out[$r['order_id']][] = $r;
    }

    return $out;
};
$out = $p['out'];
$back = array_merge($p['control'], $p['back']);
$left = array_values(array_unique(array_filter(array_column($p['back'], 'departure_date'))));
sort($left);
$sum = array_sum(array_map($m2of, $out));
?>
    <header class="kn-tp-head">
        <div>
            <h1>Passage du partenaire</h1>
            <p class="kn-tp-sub"><?= $e(RugWords::day($p['date'], $today, true)) ?> · <?= $p['is_today'] ? 'prochain passage' : 'le suivant' ?> <?= $e(RugWords::date($p['next'], $today)) ?></p>
        </div>
    </header>

    <?php if ($out !== [] && $back !== []): ?>
        <div class="kn-tp-tabs" role="tablist" aria-label="Ce passage">
            <button type="button" role="tab" aria-controls="emporte" aria-selected="true" data-rug-tab="emporte"><?= Ui::icon('right', 18) ?>Emporte <?= count($out) + count($p['van']) ?></button>
            <button type="button" role="tab" aria-controls="rapporte" aria-selected="false" data-rug-tab="rapporte"><?= Ui::icon('left', 18) ?>Rapporte <?= count($back) ?></button>
        </div>
    <?php endif; ?>

    <div class="kn-tp-pass" data-tab="<?= $out === [] && $back !== [] ? 'rapporte' : 'emporte' ?>">
        <section class="kn-tp-side" id="emporte" aria-labelledby="kn-tp-out">
            <header><span class="kn-tp-round"><?= Ui::icon('right', 22) ?></span><div><h2 id="kn-tp-out"><?= $out === [] ? 'Rien à emporter' : 'Il emporte ' . count($out) . ' tapis' ?></h2><?php if ($out !== []): ?><p>En attente à l'atelier</p><?php endif; ?></div></header>
            <?php if ($out === [] && $p['van'] === []): ?><p class="kn-tp-none">Aucun tapis n'attend à l'atelier.</p><?php endif; ?>
            <?php if ($p['van'] !== []): ?>
                <?php foreach ($by($p['van']) as $oid => $rugs): $who = trim((string) $rugs[0]['van']); ?>
                    <div class="kn-tp-wait"><div><b><?= $e($rugs[0]['client'] . ', ' . RugWords::numbers(array_column($rugs, 'number'))) ?></b><p>Encore dans <?= $who !== '' ? 'la camionnette de ' . $e($who) : 'une camionnette' ?></p></div>
                        <?php if ($canEdit): ?><form method="post" action="/admin/tapis/commande/<?= (int) $oid ?>/deposer"><?= $csrf ?><input type="hidden" name="back" value="/admin/tapis/partenaire"><button type="submit" class="kn-btn kn-btn-ghost">Tapis arrivé<?= count($rugs) > 1 ? 's' : '' ?></button></form><?php endif; ?></div>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if ($out !== []): ?>
                <form method="post" action="/admin/tapis/partenaire/depart" data-rug-send data-rate="<?= (int) $data['rate'] ?>"><?= $csrf ?>
                    <?php foreach ($by($out) as $rugs): ?>
                        <fieldset class="kn-tp-give"><legend><?= $e($rugs[0]['client']) ?></legend>
                            <?php foreach ($rugs as $r): $m = $m2of($r); ?>
                                <label><input type="checkbox" name="rugs[]" value="<?= (int) $r['id'] ?>" data-m2="<?= $m ?>" checked<?= $canEdit ? '' : ' disabled' ?>><b><?= $e($r['number']) ?></b><span>· <?= $e(RugWords::size($r)) ?></span><i><?= $e(RugWords::m2($m)) ?></i></label>
                                <?php if (trim((string) $r['anomaly']) !== ''): ?><p class="kn-tp-rug-bad"><?= Ui::icon('alert', 16) ?><?= $e($r['anomaly']) ?></p><?php endif; ?>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endforeach; ?>
                    <?php if ($canEdit): ?>
                        <details class="kn-tp-later"><summary>Ajouter une note pour ce départ</summary><label class="kn-field"><span class="kn-visually-hidden">Note</span><input type="text" name="note" maxlength="500" placeholder="Une consigne pour le partenaire…"></label></details>
                        <footer><p><b data-send-m2><?= $e(RugWords::m2($sum)) ?></b>environ <span data-send-cost><?= $e(Money::format((int) round($sum * $data['rate']))) ?></span> hors TVA</p><button type="submit" class="kn-btn kn-btn-primary"><span>Donner <span data-send-n><?= count($out) ?></span> tapis</span></button></footer>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </section>

        <section class="kn-tp-side" id="rapporte" aria-labelledby="kn-tp-in">
            <header id="controle"><span class="kn-tp-round"><?= Ui::icon('left', 22) ?></span><div><h2 id="kn-tp-in"><?= $p['back'] === [] ? 'Rien à rapporter' : 'Il rapporte ' . count($p['back']) . ' tapis' ?></h2><p><?= $left === [] ? '' : 'Partis le ' . $e(RugWords::join(array_map(static fn (string $d): string => RugWords::date($d, $today, true), $left))) ?><?= $p['control'] !== [] ? ($left !== [] ? ' · ' : '') . count($p['control']) . ' déjà revenu' . (count($p['control']) > 1 ? 's' : '') . ', à contrôler' : '' ?></p></div>
                <?php if ($back !== [] && $canEdit): ?><button type="button" class="kn-btn kn-btn-ghost kn-tp-allok" data-rug-allok hidden>Tout est OK</button><?php endif; ?></header>
            <?php if ($back === []): ?><p class="kn-tp-none">Rien à contrôler.</p><?php else: ?>
                <form method="post" action="/admin/tapis/partenaire/retour" enctype="multipart/form-data" data-rug-back><?= $csrf ?>
                    <?php foreach ($back as $r): $rid = (int) $r['id']; ?>
                        <fieldset class="kn-tp-check" data-client="<?= $e($r['client']) ?>" data-order="<?= (int) $r['order_id'] ?>">
                            <legend class="kn-visually-hidden"><?= $e($r['client'] . ', ' . $r['number']) ?></legend>
                            <input type="hidden" name="all[]" value="<?= $rid ?>">
                            <div class="kn-tp-check-who"><b><?= $e($r['client']) ?></b><p><?= $e($r['number'] . ' · ' . RugWords::size($r)) ?><?php if ($r['status'] === 'control'): ?> · déjà revenu<?php else: ?><span class="kn-tp-notback"> · pas revenu</span><?php endif; ?></p></div>
                            <?php if ($canEdit): ?>
                                <div class="kn-tp-okpb"><label class="is-ok"><input type="radio" name="r[<?= $rid ?>]" value="ok"><span><?= Ui::icon('check', 18) ?>OK</span></label><label class="is-pb"><input type="radio" name="r[<?= $rid ?>]" value="pb"><span>Problème</span></label></div>
                                <div class="kn-tp-def kn-tp-if-pb"><label class="kn-field"><span class="kn-visually-hidden">Quel problème ?</span><input type="text" name="pb[<?= $rid ?>]" maxlength="250" placeholder="Quel problème ?"></label><label class="kn-btn kn-btn-ghost kn-tp-photo"><?= Ui::icon('camera', 18) ?><span data-rug-photo-name>Photo</span><input type="file" name="photo_<?= $rid ?>" accept="image/*" capture="environment"></label></div>
                            <?php endif; ?>
                        </fieldset>
                    <?php endforeach; ?>
                    <?php if ($canEdit): ?>
                        <p class="kn-tp-hint" data-rug-back-help>Touchez «&nbsp;OK&nbsp;» ou «&nbsp;Problème&nbsp;» pour chaque tapis. Un tapis sans réponse reste chez le partenaire.</p>
                        <div class="kn-tp-box kn-tp-told" data-rug-told hidden aria-live="polite"><p data-told-now></p><p data-told-later></p></div>
                        <footer><button type="submit" class="kn-linkbtn" name="later" value="1" data-rug-later formnovalidate>Contrôler plus tard</button><button type="button" class="kn-btn kn-btn-ghost kn-tp-allok-foot" data-rug-allok hidden>Tout est OK</button><button type="submit" class="kn-btn kn-btn-primary">Enregistrer le retour</button></footer>
                    <?php endif; ?>
                </form>
                <script type="application/json" id="kn-tp-waiting"><?= json_encode((object) $data['waiting']) ?></script>
            <?php endif; ?>
            <?php if ($p['later'] !== []): ?>
                <details class="kn-tp-later"><summary><?= count($p['later']) ?> tapis revien<?= count($p['later']) > 1 ? 'nent' : 't' ?> plus tard</summary><ul class="kn-tp-laterlist"><?php foreach ($p['later'] as $r): ?><li><b><?= $e($r['client']) ?></b> <?= $e($r['number'] . ' · ' . RugWords::size($r) . ' · ' . RugWords::date((string) $r['back_on'], $today)) ?>
                    <?php if ($canEdit): ?><form method="post" action="/admin/tapis/lot/<?= (int) $r['lot_id'] ?>/retour"><?= $csrf ?><input type="hidden" name="rugs[]" value="<?= (int) $r['id'] ?>"><button type="submit" class="kn-linkbtn">Il est déjà revenu</button></form><?php endif; ?></li><?php endforeach; ?></ul></details>
            <?php endif; ?>
        </section>
    </div>

    <?php if ($data['lots'] !== []): ?>
        <section class="kn-tp-cost">
            <h2>Ce que coûte le partenaire</h2>
            <p class="kn-tp-sub">Montants hors TVA. Le coût est estimé tant que sa facture n'est pas encodée.</p>
            <div class="kn-tp-table is-cost" role="table" aria-label="Ce que coûte le partenaire">
                <div class="kn-tp-th" role="row"><span role="columnheader">Tapis emportés le</span><span role="columnheader">Où ils sont</span><span role="columnheader">Vos clients paient</span><span role="columnheader">Le partenaire coûte</span><span role="columnheader">Il vous reste</span><span role="columnheader"><span class="kn-visually-hidden">Facture</span></span></div>
                <?php foreach ($data['lots'] as $l): $away = (int) $l['in_partner']; $billed = $l['partner_invoice_cents'] !== null; ?>
                    <div class="kn-tp-row" role="row">
                        <span role="cell" class="kn-tp-c-name"><b><?= $e(ucfirst(RugWords::date((string) $l['departure_date'], $today, true))) ?></b><small><?= count($l['rugs']) ?> tapis · <?= $e(RugWords::m2((float) $l['m2'])) ?></small><?php if (trim((string) $l['note']) !== ''): ?><small><?= $e($l['note']) ?></small><?php endif; ?></span>
                        <span role="cell" class="kn-tp-c-chip"><?php if ($away === 0): ?><i class="kn-st kn-st-done">Tous revenus</i><?php else: $late = $l['back_on'] !== null && $l['back_on'] < $today; ?><i class="kn-st <?= $late ? 'kn-st-late' : ($l['back_on'] === $today ? 'kn-st-live' : 'kn-st-route') ?>"><?= $away < count($l['rugs']) ? $away . ' pas revenu' . ($away > 1 ? 's' : '') : ($late ? 'Attendus ' . $e(RugWords::date($l['back_on'], $today)) : 'Reviennent' . ($l['back_on'] !== null ? ' ' . $e(RugWords::soon($l['back_on'], $today)) : ' plus tard')) ?></i><?php endif; ?></span>
                        <span role="cell"><i class="kn-tp-narrow">Vos clients paient </i><?= $e(Money::format((int) $l['billed_net'])) ?></span>
                        <span role="cell"><i class="kn-tp-narrow">Le partenaire coûte </i><?= $e(Money::format((int) $l['cost'])) ?> <small><?= $billed ? 'facturé' : 'estimé' ?></small></span>
                        <span role="cell"><i class="kn-tp-narrow">Il vous reste </i><b class="<?= (int) $l['margin'] < 0 ? 'is-neg' : '' ?>"><?= $e(Money::format((int) $l['margin'])) ?></b></span>
                        <span role="cell" class="kn-tp-c-bill"><?php if ($canEdit): ?><a class="<?= $billed ? '' : 'kn-btn kn-btn-sm kn-btn-ghost' ?>" href="/admin/tapis/lot/<?= (int) $l['id'] ?>/facture?back=/admin/tapis/partenaire" data-ask><?= $billed ? 'Modifier la facture' : 'Encoder sa facture' ?></a><?php endif; ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
<?php include __DIR__ . '/_bottom.php'; ?>
