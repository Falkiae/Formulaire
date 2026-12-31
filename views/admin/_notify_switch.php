<?php
/**
 * Interrupteur « Notifications au client » d'une fiche (abonnement, série) :
 * enregistré tout de suite.
 *
 * @var string $nsAction  adresse du formulaire
 * @var bool   $nsMuted   notifications coupées
 * @var string $nsOn      texte quand elles sont actives
 * @var string $nsOff     texte quand elles sont coupées
 * @var string $csrf      champ caché (déjà échappé)
 * @var callable $e
 */
?>
<form method="post" action="<?= $e($nsAction) ?>" class="kn-ntf<?= $nsMuted ? ' is-off' : '' ?>">
    <?= $csrf ?>
    <input type="hidden" name="notify" value="<?= $nsMuted ? '1' : '0' ?>">
    <span><b>Notifications au client</b><small><?= $e($nsMuted ? $nsOff : $nsOn) ?></small></span>
    <button type="submit" class="kn-switch" role="switch" aria-checked="<?= $nsMuted ? 'false' : 'true' ?>" aria-label="Notifications au client"><i></i></button>
</form>
