<?php
/**
 * Bureau : « Le client peut-il fournir l'eau et l'électricité ? » Oui / Non.
 * Même bloc à la création, au choix d'une date, pour une série et un
 * abonnement. Tant que la réponse n'est pas « Oui », rien ne se réserve.
 *
 * @var string      $uaName    nom du champ (vide : le script s'en charge)
 * @var string|null $uaTitle   question
 * @var string|null $uaValue   'yes' | 'no' | null
 * @var callable    $e
 */
use Keepnew\Tech\Ui;

$uaTitle ??= 'Le client peut-il fournir l\'eau et l\'électricité ?';
$uaValue ??= null;
$uaName = ($uaName ?? '') !== '' ? $uaName : 'kn-util-answer';
?>
<fieldset class="kn-util-ask" data-util-ask>
    <legend><span class="kn-util-icos"><?= Ui::icon('drop', 18) ?><?= Ui::icon('plug', 18) ?></span><?= $e($uaTitle) ?></legend>
    <div class="kn-util-yn">
        <label><input type="radio" name="<?= $e($uaName) ?>" value="yes" <?= $uaValue === 'yes' ? 'checked' : '' ?>><span><b>Oui</b><small>Un robinet et une prise sur place</small></span></label>
        <label><input type="radio" name="<?= $e($uaName) ?>" value="no" <?= $uaValue === 'no' ? 'checked' : '' ?>><span><b>Non</b><small>L'un ou l'autre manque</small></span></label>
    </div>
    <div class="kn-util-no" data-util-no hidden></div>
</fieldset>
