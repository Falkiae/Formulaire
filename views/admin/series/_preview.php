<?php
/**
 * Aperçu des dates (rempli par admin-series.js) et envoi du formulaire.
 *
 * @var string $spKind     create | edit | add (série), sub-new | sub-edit (abonnement)
 * @var int    $spSeries   série concernée (0 à la création)
 * @var string $spRows     dates retouchées, après une erreur de saisie
 * @var string $spEmail    texte de la case « e-mail »
 * @var string $spUrl      calcul des dates
 * @var bool   $spMuted    notifications au client coupées : pas de case « e-mail »
 * @var list<array<string,mixed>> $spTechs id et name, ou first_name et last_name
 * @var callable $e
 */
$spSub = str_starts_with($spKind, 'sub-');
$spUrl ??= '/admin/series/apercu';
$spMuted ??= false;
$spNames = [];
foreach ($spTechs as $t) {
    $spNames[] = ['id' => (int) $t['id'], 'name' => (string) ($t['name'] ?? trim(($t['first_name'] ?? '') . ' ' . ($t['last_name'] ?? '')))];
}
?>
<section class="kn-card kn-sp" data-kn-preview data-kind="<?= $e($spKind) ?>" data-series="<?= (int) $spSeries ?>" data-url="<?= $e($spUrl) ?>" data-techs="<?= $e((string) json_encode($spNames, JSON_UNESCAPED_UNICODE)) ?>" aria-live="polite">
    <div class="kn-sp-head">
        <h2 data-sp-title>Les <?= $spSub ? 'passages' : 'rendez-vous' ?></h2>
        <?php if (!$spSub): ?><span class="kn-rec">↻ Récurrent</span><?php endif; ?>
    </div>
    <p class="kn-field-error" data-sp-error hidden></p>
    <p class="kn-muted" data-sp-hint hidden></p>
    <ol class="kn-sp-list" data-sp-list></ol>
    <p class="kn-muted kn-sp-foot" data-sp-foot hidden></p>
    <input type="hidden" name="rows_json" data-sp-rows value="<?= $e($spRows) ?>">
</section>
<section class="kn-card kn-sp-send">
    <?php if ($spKind === 'create'): ?>
        <div class="kn-sp-line"><b>Prix par rendez-vous</b><b data-sp-price>—</b></div>
        <div class="kn-sp-line"><span>Paiement</span><span>à chaque visite</span></div>
    <?php endif; ?>
    <?php if ($spKind === 'sub-new'): ?>
        <?php if (!empty($spCanMute)) {
            $nfOn = $spNotify;
            $nfTextOn = 'E-mail de bienvenue, rappels, changements de date.';
            $nfTextOff = 'Ni bienvenue, ni rappel, ni changement de date. Vous prévenez le client vous-même.';
            include dirname(__DIR__) . '/_notify_field.php';
        } ?>
    <?php elseif ($spMuted): ?>
        <p class="kn-muted">Notifications au client coupées : il ne reçoit rien. Prévenez-le vous-même.</p>
    <?php else: ?>
        <label class="kn-check" data-sp-mail><input type="checkbox" name="send_email" value="1" checked> <span><?= $spEmail ?></span></label>
        <p class="kn-muted" data-sp-nomail hidden>Pas d'adresse e-mail pour ce client : prévenez-le par téléphone.</p>
        <p data-sp-muted hidden><span class="kn-ntf-chip">Client non prévenu</span></p>
    <?php endif; ?>
    <button type="submit" class="kn-btn kn-btn-primary kn-btn-full" data-sp-submit>Enregistrer</button>
</section>
