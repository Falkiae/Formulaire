<?php
/**
 * « Comment le client paie ? » : quatre modes, QR code, paiement reçu ou non.
 * Comportement : public/assets/tech.js (formulaire [data-end]).
 *
 * @var array{amount:int, ref:string, company:array<string,string>, old:array<string,mixed>} $pay
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$payMethods = [
    'qr' => ['QR code', 'scanné par le client', 'qr'],
    'cash' => ['Cash', 'reçu en main', 'cash'],
    'transfer' => ['Virement', 'le client le fera', 'bank'],
    'invoice' => ['Sur facture', 'facture complète', 'doc'],
];
$payOld = (string) ($pay['old']['method'] ?? '');
$payReceived = (string) ($pay['old']['received'] ?? '');
?>
<fieldset class="tk-card tk-pay">
    <legend>Comment le client paie ?</legend>
    <div class="tk-pay-grid">
        <?php foreach ($payMethods as $key => [$label, $hint, $icon]): ?>
            <label class="tk-choice">
                <input type="radio" name="method" value="<?= $key ?>"<?= $payOld === $key ? ' checked' : '' ?>>
                <span class="tk-choice-ic"><?= Ui::icon($icon, 20) ?></span>
                <b><?= $e($label) ?></b><small><?= $e($hint) ?></small>
                <i class="tk-choice-ok"><?= Ui::icon('check', 12, 3) ?></i>
            </label>
        <?php endforeach; ?>
    </div>
    <div class="tk-qr" data-qr hidden>
        <?php if ($pay['company']['iban'] === ''): ?>
            <p>Le QR code n'est pas encore configuré : le bureau doit ajouter l'IBAN dans <b>Réglages → Entreprise</b>.</p>
        <?php else: ?>
            <div class="tk-qr-box" data-qr-box role="img" aria-label="QR code de paiement"></div>
            <div class="tk-qr-txt">
                <b class="tk-amount"><?= $e(Ui::eur($pay['amount'])) ?></b>
                <span><?= $e($pay['company']['name']) ?></span>
                <?php if ($pay['ref'] !== ''): ?><small>Communication<br><b><?= $e($pay['ref']) ?></b></small><?php endif; ?>
            </div>
            <p>Le client scanne avec l'app de sa banque : montant et communication sont déjà remplis.</p>
        <?php endif; ?>
    </div>
    <div class="tk-received" data-received hidden role="radiogroup" aria-labelledby="h-received">
        <b id="h-received">Le paiement est reçu ?</b>
        <div class="tk-seg">
            <label><input type="radio" name="received" value="1"<?= $payReceived === '1' ? ' checked' : '' ?>><span>✓ Payé</span></label>
            <label><input type="radio" name="received" value="0"<?= $payReceived === '0' ? ' checked' : '' ?>><span>Pas encore</span></label>
        </div>
        <small class="tk-muted">Écrit sur le ticket ou la facture. « Pas encore » : le bureau pointe le paiement à son arrivée.</small>
    </div>
</fieldset>
