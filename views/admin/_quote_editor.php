<?php
/**
 * Vue partielle : éditeur du brouillon de devis (fiche demande).
 *
 *   1. « Chiffrer » : aide propre au type de demande (terrasse, polissage,
 *      camping-car, abonnement), préremplie avec les réponses du client.
 *      Elle génère les lignes marquées « auto ».
 *   2. Lignes du devis, modifiables, avec la formule de chaque ligne quand le
 *      devis propose deux formules au choix.
 *   3. Envoi : validité, durée, mot pour le client, et aperçu de ce que le
 *      client recevra.
 *
 * Attend : $r, $draft, $latest, $lines, $data, $e, $euro, $first, $csrf, $id.
 */
use Keepnew\Request\QuotePdf;
use Keepnew\Request\QuoteService as QS;
use Keepnew\Support\Money;

$helper = $data['helper'] ?? null;
$v2 = !empty($data['v2']);
$opts = QS::optionsOf($draft);
// Brouillon jamais retouché : aucune ligne, ou la seule ligne posée à la création
// (titre de la demande). Le chiffrage le remplace alors à l'ouverture.
$draftLines = $draft['lines'] ?? [];
$fresh = $opts === [] && trim((string) ($draft['note'] ?? '')) === '' && (
    $draftLines === []
    || (count($draftLines) === 1 && in_array(trim((string) $draftLines[0]['label']), ['', trim((string) $r['title'])], true))
);
$isHt = !empty($draft['prices_ht']) || ($helper !== null && $helper['type'] === 'fleet' && $fresh);
$validDays = (int) $data['valid_days'];
$type = $helper['type'] ?? 'other';
$notes = match ($type) {
    'terrace' => ['Terrasse' => "Bonjour {first}, merci pour votre demande. Voici notre proposition pour le nettoyage de votre terrasse. Le prix est ferme : pas de surprise le jour de la prestation."],
    'polish' => ['Polissage' => "Bonjour {first}, merci pour les informations sur votre véhicule. Voici notre proposition de polissage à l'atelier de Visé. Le prix est ferme : pas de surprise le jour de la prestation."],
    'caravan' => ['Camping-car' => "Bonjour {first}, merci pour votre demande. Voici notre proposition pour le nettoyage de votre véhicule. Nous apportons notre matériel."],
    'fleet' => ['Abonnement' => "Bonjour {first}, merci pour votre demande. Voici notre proposition d'abonnement pour votre flotte. Les prix sont hors TVA ; le planning des passages se fixe ensemble."],
    default => [],
} + [
    'Après visite' => "Bonjour {first}, merci pour votre accueil lors de notre passage. Comme convenu, voici notre proposition.",
    'Photos à compléter' => "Bonjour {first}, voici une première proposition sur base de votre demande. Si vous pouvez nous envoyer une ou deux photos en réponse à cet e-mail, nous l'ajusterons si besoin.",
];
$rowsOut = $lines;
?>
<form method="post" action="/admin/demande/<?= $id ?>/devis/<?= (int) $draft['id'] ?>" class="kn-rq-editor" data-kn-quote
      data-vat="<?= (int) ($data['vat_bp'] ?? 2100) ?>" data-first="<?= $e($first) ?>" data-fresh="<?= $fresh ? '1' : '0' ?>"
      data-helper="<?= $e((string) json_encode($helper, JSON_UNESCAPED_UNICODE)) ?>">
    <?= $csrf ?>

    <?php if ($helper !== null): ?>
        <div class="kn-qh" data-kn-helper>
            <div class="kn-qh-head">
                <h3>Chiffrer</h3>
                <span class="kn-muted"><?= $type === 'polish' ? 'prix du catalogue · atelier' : ($type === 'fleet' ? 'chiffrage du calculateur du site · HTVA' : ($type === 'caravan' ? 'pas de grille : prix à la main' : 'prérempli avec les réponses du client')) ?></span>
            </div>

            <?php if ($type === 'terrace'): ?>
                <ol class="kn-qh-steps">
                    <li><span class="kn-qh-n">1</span><div><b>Revêtement</b>
                        <div class="kn-qh-chips">
                            <?php foreach ($helper['surfaces'] as $i => $s): ?>
                                <label class="kn-qh-chip"><input type="radio" name="_surface" value="<?= $i ?>" data-rate="<?= (int) $s['rate'] ?>" data-label="<?= $e($s['label']) ?>"<?= $helper['chosen'] === $i ? ' checked' : '' ?>>
                                    <span><?= $e($s['label']) ?><?php if (!str_contains((string) $s['label'], '€')): ?> <small><?= $e(rtrim(rtrim(number_format($s['rate'] / 100, 2, ',', ''), '0'), ',')) ?> €/m²</small><?php endif; ?></span>
                                    <?php if ($helper['chosen'] === $i): ?><em>choix du client</em><?php endif; ?>
                                </label>
                            <?php endforeach; ?>
                        </div></div></li>
                    <li><span class="kn-qh-n">2</span><div><b>Surface</b>
                        <label class="kn-qh-m2"><input type="text" inputmode="decimal" name="_m2" value="<?= $helper['m2'] > 0 ? $e(QS::qty($helper['m2'])) : '' ?>" aria-label="Surface en m²"> m²</label>
                        <small class="kn-muted">Indiquée par le client. Minimum facturé : <?= $e(Money::format((int) $helper['min'])) ?> (moins de <?= (int) $helper['min_m2'] ?> m²).</small></div></li>
                    <li><span class="kn-qh-n">3</span><div><b>Options</b>
                        <label class="kn-check"><input type="checkbox" name="_antimoss" value="1"<?= $helper['antimoss'] ? ' checked' : '' ?>> Anti-mousse longue durée <small class="kn-muted">+ <?= $e(rtrim(rtrim(number_format($helper['antimoss_rate'] / 100, 2, ',', ''), '0'), ',')) ?> €/m²<?= $helper['antimoss'] ? ' · demandé par le client' : '' ?></small></label></div></li>
                </ol>
                <div class="kn-qh-calc" data-kn-calc aria-live="polite"></div>

            <?php elseif ($type === 'polish'): ?>
                <ol class="kn-qh-steps">
                    <li><span class="kn-qh-n">1</span><div><b>Gabarit</b><?php if ($helper['vehicle'] !== ''): ?> <small class="kn-muted">le client a écrit « <?= $e($helper['vehicle']) ?> »</small><?php endif; ?>
                        <div class="kn-qh-chips">
                            <?php foreach ($helper['gabarits'] as $i => $g): ?>
                                <label class="kn-qh-chip"><input type="radio" name="_gabarit" value="<?= $i ?>" data-cire="<?= (int) $g['cire'] ?>" data-ceramique="<?= (int) $g['ceramique'] ?>" data-label="<?= $e($g['label']) ?>"<?= $i === (int) ($helper['chosen'] ?? 0) ? ' checked' : '' ?>><span><?= $e($g['label']) ?></span></label>
                            <?php endforeach; ?>
                        </div></div></li>
                    <li><span class="kn-qh-n">2</span><div><b>Formule</b>
                        <label class="kn-check kn-qh-two"><input type="checkbox" name="_two" value="1"<?= $helper['formula'] === 'conseil' ? ' checked' : '' ?>> Proposer les 2 formules au choix<?php if ($helper['formula'] === 'conseil'): ?> <small class="kn-muted">— le client a coché « Conseillez-moi » : il choisira sur son devis</small><?php endif; ?></label>
                        <div class="kn-qh-formulas">
                            <?php foreach (['cire' => 'Éclat retrouvé, micro-rayures légères atténuées', 'ceramique' => 'Même polissage + protection longue durée'] as $k => $hint): ?>
                                <label class="kn-qh-formula"><input type="radio" name="_formula" value="<?= $k ?>"<?= ($helper['formula'] === $k || ($helper['formula'] === 'conseil' && $k === 'ceramique')) ? ' checked' : '' ?>>
                                    <span><b><?= $e($helper['names'][$k]) ?></b> <output data-kn-fprice="<?= $k ?>">—</output><small><?= $e($hint) ?></small></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <small class="kn-muted" data-kn-two-hint>Avec deux formules, la formule cochée est mise en avant comme « conseillée » ; le client choisit en acceptant.</small></div></li>
                    <?php if ($helper['state'] !== ''): ?>
                        <li><span class="kn-qh-n">3</span><div><b>État de la peinture</b> <span><?= $e($helper['state']) ?></span>
                            <small class="kn-muted">Un supplément (retouche, jantes, phares…) : ajoutez une ligne libre, elle s'applique aux deux formules.</small></div></li>
                    <?php endif; ?>
                </ol>
                <div class="kn-qh-calc" data-kn-calc aria-live="polite"></div>

            <?php elseif ($type === 'caravan'): ?>
                <?php if ($helper['facts'] !== []): ?>
                    <ul class="kn-qh-facts">
                        <?php foreach ($helper['facts'] as [$k, $v]): ?>
                            <?php $no = preg_match('/^non/i', $v) === 1; ?>
                            <li class="<?= $no ? 'is-warn' : 'is-ok' ?>"><?= $e($k) ?> : <?= $e(mb_strtolower($v)) ?><?= $no ? ' · à prévoir' : '' ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <p class="kn-muted">Le camping-car n'a pas encore de grille de prix : la ligne reprend le véhicule du client, il ne reste qu'à saisir le prix TVAC<?= $helper['options'] !== [] ? ' (et les options demandées)' : '' ?>.</p>

            <?php elseif ($type === 'fleet'): ?>
                <table class="kn-rq-lines kn-qh-fleet">
                    <thead><tr><th>Véhicules</th><th>Nombre</th><th>Prix / passage HTVA</th></tr></thead>
                    <tbody>
                    <?php foreach ($helper['vehicles'] as $v): ?>
                        <tr><td><?= $e($v['label']) ?></td><td><?= (int) $v['qty'] ?></td><td><?= $e(Money::format((int) $v['unit_cents'])) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <ul class="kn-qh-facts">
                    <li class="is-ok"><?= (int) $helper['count'] ?> véhicules · <?= $e($helper['freq_label'] ?: $helper['per_month'] . ' passage(s) par mois') ?></li>
                    <li class="is-ok"><?php $engL = (string) ($helper['eng_label'] ?: 'Sans engagement'); ?><?= $e($engL) ?><?= str_contains($engL, (string) $helper['months']) ? '' : ' · ' . (int) $helper['months'] . ' mois' ?> · <?= (int) $helper['passages'] ?> passage<?= $helper['passages'] > 1 ? 's' : '' ?></li>
                    <?php if ($helper['fleet_pct'] > 0): ?><li class="is-ok">Remise flotte −<?= $e(QS::qty($helper['fleet_pct'])) ?> %</li><?php endif; ?>
                    <?php if ($helper['eng_pct'] > 0): ?><li class="is-ok">Remise engagement −<?= $e(QS::qty($helper['eng_pct'])) ?> %</li><?php endif; ?>
                </ul>
                <p class="kn-qh-sum"><b><?= $e(Money::format((int) $helper['per_month_ht'])) ?> HTVA / mois</b> · <?= $e(Money::format((int) $helper['total_ht'])) ?> HTVA sur <?= (int) $helper['months'] ?> mois, comme annoncé par le calculateur du site.</p>
            <?php endif; ?>

            <?php if ($type !== 'fleet'): ?>
                <p class="kn-qh-apply"><button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-apply>Recalculer les lignes « auto »</button></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="kn-qh-head kn-mt-sm">
        <h3>Lignes du devis</h3>
        <span class="kn-muted">Brouillon<?= $latest !== null ? ' (révision du devis ' . $e((string) $latest['number']) . ')' : '' ?> · le numéro est donné à l'envoi</span>
    </div>
    <?php if ($v2): ?>
        <div class="kn-qh-modes">
            <label class="kn-check"><input type="checkbox" name="prices_ht" value="1" data-kn-ht-toggle<?= $isHt ? ' checked' : '' ?>> Prix HTVA (professionnel) : la TVA 21 % s'ajoute au total</label>
            <label class="kn-check"><input type="checkbox" name="opt_on" value="1" data-kn-opt-toggle<?= $opts !== [] ? ' checked' : '' ?>> Deux formules au choix</label>
        </div>
        <div class="kn-qh-opts" data-kn-opts<?= $opts === [] ? ' hidden' : '' ?>>
            <?php for ($no = 1; $no <= 2; $no++): $o = $opts[$no - 1] ?? ['label' => '', 'recommended' => false]; ?>
                <label class="kn-field"><span>Formule <?= $no ?></span>
                    <input type="text" name="opt_label[]" value="<?= $e($o['label']) ?>" maxlength="120" placeholder="<?= $no === 1 ? 'ex. Polissage + cire' : 'ex. Polissage + céramique' ?>" data-kn-opt-label="<?= $no ?>">
                </label>
                <label class="kn-check kn-qh-rec"><input type="radio" name="opt_rec" value="<?= $no ?>"<?= !empty($o['recommended']) ? ' checked' : '' ?>> conseillée</label>
            <?php endfor; ?>
            <small class="kn-muted">Chaque ligne s'applique aux deux formules, ou à une seule. Le client choisit sa formule en acceptant le devis.</small>
        </div>
    <?php endif; ?>
    <div class="kn-rq-edit-head" aria-hidden="true"><span>Prestation</span><span>Qté</span><span data-kn-price-head><?= $isHt ? 'Prix HTVA' : 'Prix TVAC' ?></span><span>Total</span><span></span></div>
    <div data-kn-lines>
        <?php foreach ($rowsOut as $l): ?>
            <?php $on = $l['option_no'] ?? null; ?>
            <div class="kn-rq-edit-row" data-kn-line<?= $fresh && $helper !== null ? ' data-auto="1"' : '' ?>>
                <input type="text" name="label[]" value="<?= $e((string) $l['label']) ?>" placeholder="Libellé de la prestation" aria-label="Libellé" maxlength="255">
                <input type="text" name="qty[]" value="<?= $e(QS::qty($l['quantity'])) ?>" inputmode="decimal" aria-label="Quantité">
                <input type="text" name="price[]" value="<?= (int) $l['unit_price_cents'] !== 0 ? $e($euro((int) $l['unit_price_cents'])) : ((string) $l['label'] !== '' ? '0' : '') ?>" inputmode="decimal" placeholder="0,00" aria-label="Prix unitaire">
                <output data-kn-total>—</output>
                <button type="button" class="kn-rq-del" data-kn-del aria-label="Retirer la ligne">×</button>
                <select name="option[]" class="kn-qh-lineopt" aria-label="Formule de la ligne" data-kn-lineopt<?= $opts === [] ? ' hidden' : '' ?>>
                    <option value="0"<?= $on === null ? ' selected' : '' ?>>Les deux formules</option>
                    <option value="1"<?= (int) $on === 1 ? ' selected' : '' ?>>Formule 1 seulement</option>
                    <option value="2"<?= (int) $on === 2 ? ' selected' : '' ?>>Formule 2 seulement</option>
                </select>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="kn-ab-actions kn-qh-add">
        <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-add>+ Ligne libre</button>
        <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-add-discount>+ Remise</button>
        <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-add-travel>+ Déplacement offert</button>
    </div>
    <div data-kn-totals class="kn-qh-totals" aria-live="polite"></div>

    <div class="kn-qh-head kn-mt-sm"><h3>Envoi</h3></div>
    <div class="kn-ab-grid2">
        <div class="kn-field"><span>Valable jusqu'au</span>
            <div class="kn-qh-chips kn-qh-valid">
                <?php foreach ([15, 30, 60] as $d): ?>
                    <button type="button" class="kn-qh-chip" data-kn-valid="<?= $d ?>"><?= $d ?> jours</button>
                <?php endforeach; ?>
                <input type="date" name="valid_until" value="<?= $e((string) ($draft['valid_until'] ?? '')) ?>" aria-label="Date de fin de validité">
            </div>
            <small class="kn-muted">Vide : <?= $validDays ?> jours à partir de l'envoi.</small>
        </div>
        <label class="kn-field"><span>Durée prévue</span>
            <input type="text" name="duration" value="<?= (int) $draft['duration_min'] > 0 ? $e(QuotePdf::duration((int) $draft['duration_min'])) : (isset($helper['duration']) && $fresh ? $e(QuotePdf::duration((int) $helper['duration'])) : '') ?>" placeholder="ex. 2 h 30">
        </label>
    </div>
    <div class="kn-field"><span>Mot pour le client (sur le devis)<?php if ($notes !== []): ?> <small class="kn-muted">— modèles :</small>
        <?php foreach ($notes as $label => $text): ?><button type="button" class="kn-qh-tpl" data-kn-tpl="<?= $e($text) ?>"><?= $e($label) ?></button><?php endforeach; ?><?php endif; ?></span>
        <textarea name="note" rows="3" maxlength="2000" placeholder="Bonjour, voici notre proposition…" aria-label="Mot pour le client"><?= $e((string) ($draft['note'] ?? '')) ?></textarea>
    </div>

    <div class="kn-qh-preview" data-kn-preview aria-live="polite">
        <p class="kn-qh-preview-title">Ce que <?= $e($first) ?> recevra <small class="kn-muted">aperçu</small></p>
        <div data-kn-preview-body></div>
    </div>

    <div class="kn-ab-actions">
        <?php if (trim((string) $r['email']) !== ''): ?>
            <button type="submit" name="action" value="send" class="kn-btn kn-btn-primary" onclick="return confirm('Envoyer le devis à <?= $e(addslashes($first)) ?> (<?= $e(addslashes((string) $r['email'])) ?>) ?')">Envoyer le devis à <?= $e($first) ?></button>
        <?php else: ?>
            <span class="kn-muted">Pas d'e-mail : <a href="/admin/client/<?= (int) $r['customer_id'] ?>">ajoutez-le sur la fiche client</a> pour envoyer le devis.</span>
        <?php endif; ?>
        <button type="submit" name="action" value="preview" formtarget="_blank" class="kn-btn kn-btn-ghost">Aperçu du PDF</button>
        <button type="submit" name="action" value="save" class="kn-btn kn-btn-ghost">Enregistrer</button>
    </div>
    <p class="kn-muted kn-qh-foot">Relances automatiques à 3 et 10 jours si le client ne répond pas.</p>
</form>
