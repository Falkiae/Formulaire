<?php
/**
 * « Ticket ou facture » : ce qui part, ce qui manque, facture demandée.
 * Règle : Keepnew\Tech\EndDocument. Affichage en direct : tech.js.
 *
 * @var array<string,mixed> $doc   EndDocument::view()
 * @var array<string,mixed> $docOld saisie refusée, à remettre
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$docBill = $doc['bill'];
$docV = static fn (string $k, string $v): string => (string) (array_key_exists($k, $docOld) ? $docOld[$k] : $v);
$docKind = $docV('bill_kind', $docBill['kind']) === 'entreprise' ? 'entreprise' : 'particulier';
$docField = static function (string $name, string $label, string $value, array $o = []) use ($e): string {
    return '<label class="tk-field' . (!empty($o['class']) ? ' ' . $o['class'] : '') . '"><span>' . $label
        . (!empty($o['req']) ? ' <i class="tk-req" aria-hidden="true">*</i><em class="tk-missing">Manquant</em>' : '') . '</span><input name="' . $name . '" type="' . ($o['type'] ?? 'text')
        . '" value="' . $e($value) . '" maxlength="' . ($o['max'] ?? 190) . '" autocomplete="off"' . (!empty($o['req']) ? ' data-need="' . $e($o['req']) . '"' : '')
        . (!empty($o['ph']) ? ' placeholder="' . $e($o['ph']) . '"' : '') . ($o['attr'] ?? '') . '></label>';
};
?>
<div class="tk-doc is-warn" data-force="amount" hidden>
    <i><?= Ui::icon('warn', 20) ?></i>
    <?php if ($doc['always'] !== null): ?>
        <div><b><?= $e($doc['always']) ?> : toujours une facture complète</b><span>Même pour un petit montant. Vérifiez le nom et l'adresse.</span></div>
    <?php else: ?>
        <div><b><?= $e(Ui::eur((int) $doc['threshold'])) ?> ou plus : facture complète obligatoire</b><span>Pas de ticket possible. Vérifiez le nom et l'adresse du client.</span></div>
    <?php endif; ?>
</div>
<section class="tk-doc is-ticket" data-doc="ticket" hidden>
    <i><?= Ui::icon('receipt', 20) ?></i>
    <div>
        <b>Ticket TVA</b>
        <span data-mail-known<?= $doc['email'] === '' ? ' hidden' : '' ?>>Envoyé automatiquement par e-mail à <?= $e($doc['masked']) ?> dès que vous terminez.</span>
        <span data-mail-none<?= $doc['email'] === '' ? '' : ' hidden' ?>>Il manque l'adresse e-mail du client pour l'envoyer.</span>
        <span data-mention></span>
    </div>
</section>
<?php if ($doc['email'] === ''): ?>
    <section class="tk-card" data-doc="ticket" data-mail hidden>
        <?= $docField('client_email', 'E-mail du client', $docV('client_email', ''), ['type' => 'email', 'req' => 'l\'e-mail', 'attr' => ' inputmode="email" autocapitalize="off"']) ?>
        <label class="tk-check"><input type="checkbox" name="no_email" value="1"<?= $docV('no_email', '') === '1' ? ' checked' : '' ?>><span>Le client n'a pas d'e-mail</span></label>
        <small class="tk-muted" data-no-mail hidden>Le ticket est créé et numéroté : le bureau l'imprime ou l'envoie plus tard.</small>
    </section>
<?php endif; ?>
<label class="tk-card tk-toggle" data-wants>
    <span><b>Le client veut une facture</b><small>Particulier ou entreprise : nom, adresse, n° de TVA</small></span>
    <input type="checkbox" role="switch" name="wants_invoice" value="1"<?= $docV('wants_invoice', !empty($docBill['full']) ? '1' : '') === '1' ? ' checked' : '' ?>><i aria-hidden="true"></i>
</label>
<section class="tk-card" data-doc="full" aria-labelledby="h-bill" hidden>
    <h2 id="h-bill">Facturer à</h2>
    <div class="tk-seg" role="radiogroup" aria-label="Type de client">
        <label><input type="radio" name="bill_kind" value="particulier"<?= $docKind === 'particulier' ? ' checked' : '' ?>><span><?= Ui::icon('user', 16) ?> Particulier</span></label>
        <label><input type="radio" name="bill_kind" value="entreprise"<?= $docKind === 'entreprise' ? ' checked' : '' ?>><span><?= Ui::icon('building', 16) ?> Entreprise</span></label>
    </div>
    <div class="tk-fields" data-kind="entreprise">
        <?= $docField('bill_company', 'Nom de la société', $docV('bill_company', (string) $docBill['company']), ['req' => 'le nom de la société']) ?>
        <?= $docField('bill_vat', 'N° de TVA', $docV('bill_vat', (string) $docBill['vat']), ['req' => 'le n° de TVA', 'max' => 20, 'ph' => 'BE 0123.456.789', 'attr' => ' autocapitalize="characters"']) ?>
    </div>
    <div class="tk-fields is-two" data-kind="particulier">
        <?= $docField('bill_first', 'Prénom', $docV('bill_first', $doc['first']), ['max' => 120]) ?>
        <?= $docField('bill_last', 'Nom', $docV('bill_last', $doc['last']), ['req' => 'le nom du client', 'max' => 120]) ?>
    </div>
    <div class="tk-fields is-addr">
        <?= $docField('bill_street', 'Rue', $docV('bill_street', (string) $docBill['street']), ['req' => 'la rue', 'max' => 255, 'class' => 'is-street']) ?>
        <?= $docField('bill_number', 'N°', $docV('bill_number', (string) $docBill['number']), ['req' => 'le numéro', 'max' => 20, 'class' => 'is-num']) ?>
        <?= $docField('bill_postal', 'Code postal', $docV('bill_postal', (string) $docBill['postal']), ['req' => 'le code postal', 'max' => 12, 'class' => 'is-postal', 'attr' => ' inputmode="numeric"']) ?>
        <?= $docField('bill_city', 'Ville', $docV('bill_city', (string) $docBill['city']), ['req' => 'la ville', 'max' => 120, 'class' => 'is-city']) ?>
    </div>
    <small class="tk-muted">Adresse déjà connue : modifiable si la facture va ailleurs.</small>
    <?= $docField('bill_email', 'E-mail pour la facture <small>(si différent)</small>', $docV('bill_email', (string) $docBill['billing_email']), ['type' => 'email', 'ph' => $doc['email'], 'attr' => ' inputmode="email" autocapitalize="off"']) ?>
</section>
<section class="tk-doc is-invoice" data-doc="full" hidden>
    <i><?= Ui::icon('doc', 20) ?></i>
    <div><b>Facture complète, préparée pour le bureau</b><span>Le bureau la vérifie puis l'envoie au client. <span data-mention></span></span></div>
</section>
