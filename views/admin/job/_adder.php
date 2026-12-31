<?php
/**
 * Encart « Ajouter une prestation » : du catalogue ou sur mesure. Le même à la
 * création et sur la fiche ; admin-adder.js le fait vivre.
 *
 * @var callable $e
 * @var string|null $adMode lieu fixe du rendez-vous (fiche) ; null : choisi dans le formulaire
 * @var bool|null $adAsk    fiche : demander « Oui » à l'eau et l'électricité avant d'ajouter un véhicule
 */
use Keepnew\Tech\Ui;

$adMode ??= null;
$adAsk ??= false;
$adUid = 'ka' . bin2hex(random_bytes(3));
?>
<div class="kn-add" data-kn-adder<?= $adMode !== null ? ' data-mode="' . $e($adMode) . '"' : '' ?><?= $adAsk ? ' data-ask' : '' ?>>
    <div class="kn-add-tabs" role="group" aria-label="Type de prestation">
        <button type="button" data-add-tab="catalog" aria-pressed="true">Du catalogue</button>
        <button type="button" data-add-tab="custom" aria-pressed="false">Sur mesure</button>
    </div>
    <div class="kn-add-pane" data-add-pane="catalog">
        <div class="kn-add-two">
            <div class="kn-field"><label for="<?= $adUid ?>s">Prestation</label>
                <select id="<?= $adUid ?>s" data-add-service><option value="">Chargement du catalogue…</option></select></div>
            <div class="kn-field" data-add-variants hidden><label for="<?= $adUid ?>v">Taille / formule</label>
                <select id="<?= $adUid ?>v" data-add-variant></select></div>
        </div>
        <fieldset class="kn-add-ops" data-add-extras hidden><legend>Options</legend><div></div></fieldset>
    </div>
    <div class="kn-add-pane" data-add-pane="custom" hidden>
        <div class="kn-field"><label for="<?= $adUid ?>n">Nom de la prestation</label>
            <input type="text" id="<?= $adUid ?>n" data-add-name maxlength="120" autocomplete="off" placeholder="Ex. Nettoyage de 12 chaises de bureau">
            <p class="kn-add-help">Le client voit ce nom dans ses messages et sur sa facture.</p></div>
        <div class="kn-add-two">
            <div class="kn-field"><label for="<?= $adUid ?>p">Prix TVA comprise</label>
                <span class="kn-add-unit"><input type="text" id="<?= $adUid ?>p" data-add-price inputmode="decimal" autocomplete="off" placeholder="0,00"><em>€</em></span></div>
            <div class="kn-field"><label for="<?= $adUid ?>h">Durée</label>
                <span class="kn-add-dur"><span class="kn-add-unit"><input type="number" id="<?= $adUid ?>h" data-add-hours min="0" max="12" value="1" aria-label="Durée, heures"><em>h</em></span>
                    <select data-add-minutes aria-label="Durée, minutes"><option value="0">00 min</option><option value="15">15 min</option><option value="30" selected>30 min</option><option value="45">45 min</option></select></span></div>
        </div>
        <label class="kn-add-op" data-add-vehicle-row><input type="checkbox" data-add-vehicle><span>C'est un véhicule : il faut l'eau et l'électricité sur place</span><i class="kn-util-icos"><?= Ui::icon('drop', 18) ?><?= Ui::icon('plug', 18) ?></i></label>
    </div>
    <label class="kn-add-op" data-add-ask hidden><input type="checkbox" data-add-yes><span>Le client fournit l'eau et l'électricité sur place</span></label>
    <p class="kn-add-error" data-add-error role="alert" hidden></p>
    <div class="kn-add-foot">
        <div><span class="kn-add-lab" id="<?= $adUid ?>q">Quantité</span>
            <div class="kn-add-step" role="group" aria-labelledby="<?= $adUid ?>q"><button type="button" data-add-less aria-label="Moins">−</button><output data-add-qty>1</output><button type="button" data-add-more aria-label="Plus">+</button></div></div>
        <button type="button" class="kn-btn kn-add-go" data-add-go disabled>Ajouter</button>
    </div>
</div>
