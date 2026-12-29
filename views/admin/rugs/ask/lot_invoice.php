<?php
/**
 * Fenêtre : encoder la facture du partenaire pour un passage.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugWords;
use Keepnew\Tech\Ui;

$l = $data['lot'];
$_ask = [
    'title' => 'Facture du partenaire',
    'sub' => count($l['rugs']) . ' tapis emportés le ' . RugWords::date((string) $l['departure_date'], null, true) . ' · ' . RugWords::m2((float) $l['m2']) . ' · coût estimé ' . Ui::eur((int) $l['cost_estimated']) . ' hors TVA',
    'action' => '/admin/tapis/lot/' . (int) $l['id'] . '/facture',
];
include __DIR__ . '/_open.php';
?>
            <label class="kn-field"><span>Montant hors TVA (€)</span><input type="text" name="invoice" inputmode="decimal" value="<?= $l['partner_invoice_cents'] !== null ? $e(number_format((int) $l['partner_invoice_cents'] / 100, 2, ',', '')) : '' ?>"></label>
            <label class="kn-field"><span>Note (facultatif)</span><input type="text" name="note" maxlength="500" value="<?= $e($l['note'] ?? '') ?>"></label>
            <p class="kn-tp-hint">Videz le montant pour revenir au coût estimé.</p>
<?php $_go = 'Enregistrer';
include __DIR__ . '/_close.php'; ?>
