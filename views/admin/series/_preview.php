<?php
/**
 * Aperçu des dates (rempli par admin-series.js) et envoi du formulaire.
 *
 * @var string $spKind     create | edit | add
 * @var int    $spSeries   série concernée (0 à la création)
 * @var string $spRows     dates retouchées, après une erreur de saisie
 * @var string $spEmail    texte de la case « e-mail »
 * @var callable $e
 */
?>
<section class="kn-card kn-sp" data-kn-preview data-kind="<?= $e($spKind) ?>" data-series="<?= (int) $spSeries ?>" aria-live="polite">
    <div class="kn-sp-head">
        <h2 data-sp-title>Les rendez-vous</h2>
        <span class="kn-rec">↻ Récurrent</span>
    </div>
    <p class="kn-field-error" data-sp-error hidden></p>
    <ol class="kn-sp-list" data-sp-list></ol>
    <p class="kn-muted kn-sp-foot" data-sp-foot hidden></p>
    <input type="hidden" name="rows_json" data-sp-rows value="<?= $e($spRows) ?>">
</section>
<section class="kn-card kn-sp-send">
    <?php if ($spKind === 'create'): ?>
        <div class="kn-sp-line"><b>Prix par rendez-vous</b><b data-sp-price>—</b></div>
        <div class="kn-sp-line"><span>Paiement</span><span>à chaque visite</span></div>
    <?php endif; ?>
    <label class="kn-check" data-sp-mail><input type="checkbox" name="send_email" value="1" checked> <span><?= $spEmail ?></span></label>
    <p class="kn-muted" data-sp-nomail hidden>Pas d'adresse e-mail pour ce client : prévenez-le par téléphone.</p>
    <button type="submit" class="kn-btn kn-btn-primary kn-btn-full" data-sp-submit>Enregistrer</button>
</section>
