<?php
/**
 * Champs « Facturer à » (partagés : app technicien et fiche prestation).
 * Préremplis par Keepnew\Customer\BillingProfile::forBooking() ; enregistrés
 * par BillingProfile::save() (champs bill_*).
 *
 * @var array<string,mixed> $bill
 * @var string $fieldClass   classe des champs (tk-field côté technicien)
 * @var string $billId       préfixe d'identifiants, unique dans la page
 * @var callable $e
 */
$isCo = $bill['kind'] === 'entreprise';
?>
<div class="kn-bill">
    <input type="hidden" name="bill_edit" value="1">
    <div class="kn-bill-kind" role="radiogroup" aria-label="Facturer à">
        <label><input type="radio" name="bill_kind" value="particulier"<?= $isCo ? '' : ' checked' ?>> Particulier</label>
        <label><input type="radio" name="bill_kind" value="entreprise"<?= $isCo ? ' checked' : '' ?>> Entreprise</label>
    </div>
    <div class="kn-bill-co">
        <label class="<?= $e($fieldClass) ?>"><span>Nom de l'entreprise</span>
            <input type="text" name="bill_company" id="<?= $e($billId) ?>-co" value="<?= $e((string) $bill['company']) ?>" autocomplete="organization" maxlength="190">
        </label>
        <label class="<?= $e($fieldClass) ?>"><span>N° de TVA <small>(facultatif)</small></span>
            <input type="text" name="bill_vat" value="<?= $e((string) $bill['vat']) ?>" placeholder="BE 0417.497.106" autocomplete="off" maxlength="20" autocapitalize="characters">
        </label>
    </div>
    <div class="kn-bill-addr">
        <label class="<?= $e($fieldClass) ?> is-street"><span>Rue</span>
            <input type="text" name="bill_street" value="<?= $e((string) $bill['street']) ?>" autocomplete="address-line1" maxlength="255">
        </label>
        <label class="<?= $e($fieldClass) ?> is-num"><span>N°</span>
            <input type="text" name="bill_number" value="<?= $e((string) $bill['number']) ?>" maxlength="20">
        </label>
        <label class="<?= $e($fieldClass) ?> is-postal"><span>Code postal</span>
            <input type="text" name="bill_postal" value="<?= $e((string) $bill['postal']) ?>" inputmode="numeric" autocomplete="postal-code" maxlength="12">
        </label>
        <label class="<?= $e($fieldClass) ?> is-city"><span>Ville</span>
            <input type="text" name="bill_city" value="<?= $e((string) $bill['city']) ?>" autocomplete="address-level2" maxlength="120">
        </label>
    </div>
    <?php if (($billAlways ?? null) !== null): ?>
        <input type="hidden" name="bill_full" value="<?= !empty($bill['full']) ? '1' : '' ?>">
        <p class="kn-bill-full"><?= $e($billAlways) ?> : toujours une facture complète.</p>
    <?php else: ?>
    <label class="kn-bill-full">
        <input type="checkbox" name="bill_full" value="1"<?= !empty($bill['full']) ? ' checked' : '' ?>>
        <span>Le client veut une facture complète <small>(même pour un petit montant ; sinon il reçoit un ticket)</small></span>
    </label>
    <?php endif; ?>
    <label class="<?= $e($fieldClass) ?>"><span>E-mail pour la facture <small>(si différent)</small></span>
        <input type="email" name="bill_email" value="<?= $e((string) $bill['billing_email']) ?>" placeholder="<?= $e((string) ($bill['customer_email'] ?? 'compta@entreprise.be')) ?>" autocomplete="off" maxlength="190">
    </label>
</div>
