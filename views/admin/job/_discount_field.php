<?php
/**
 * Montant de la remise et son unité (€ ou %), en prix client TVA comprise.
 *
 * Variables : $discId, $discName, $discUnit (noms des champs), $discValue, $discPct.
 */
?>
<span class="kn-disc-in">
    <input type="text" id="<?= $e($discId) ?>" name="<?= $e($discName) ?>" value="<?= $e($discValue) ?>" inputmode="decimal" autocomplete="off" maxlength="12">
    <span class="kn-disc-unit" role="radiogroup" aria-label="Unité de la remise">
        <label><input type="radio" name="<?= $e($discUnit) ?>" value="amount"<?= $discPct ? '' : ' checked' ?>><span>€</span></label>
        <label><input type="radio" name="<?= $e($discUnit) ?>" value="percent"<?= $discPct ? ' checked' : '' ?>><span>%</span></label>
    </span>
</span>
