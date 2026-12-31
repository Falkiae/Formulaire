<?php
/**
 * Interrupteur « Notifications au client » d'un formulaire de création : la
 * valeur part avec le formulaire (notify = 1 ou 0).
 *
 * @var bool   $nfOn     activées au départ
 * @var string $nfTextOn texte quand elles sont actives (le texte « coupées » est posé par admin-notify.js)
 * @var string $nfTextOff
 * @var callable $e
 */
?>
<label class="kn-ntf<?= $nfOn ? '' : ' is-off' ?>" data-kn-notify data-on="<?= $e($nfTextOn) ?>" data-off="<?= $e($nfTextOff) ?>">
    <input type="hidden" name="notify" value="0">
    <span><b>Notifications au client</b><small data-ntf-text><?= $e($nfOn ? $nfTextOn : $nfTextOff) ?></small></span>
    <input type="checkbox" class="kn-switch-box" role="switch" name="notify" value="1" aria-label="Notifications au client"<?= $nfOn ? ' checked' : '' ?>>
</label>
