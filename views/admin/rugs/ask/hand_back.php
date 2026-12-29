<?php
/**
 * Fenêtre : rendre les tapis et encaisser.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$o = $data['o'];
$n = count($o['rugs']);
$_ask = [
    'title' => 'Rendre et encaisser',
    'sub' => $o['home'] ? $n . ' tapis rapporté' . ($n > 1 ? 's' : '') . ' chez ' . $o['name'] : $o['name'] . ' vient chercher ' . $n . ' tapis',
    'action' => '/admin/tapis/commande/' . $o['id'] . '/rendu',
];
include __DIR__ . '/_open.php';
$icons = ['cash' => 'cash', 'qr' => 'qr', 'transfer' => 'bank', 'invoice' => 'doc'];
?>
            <div class="kn-tp-box kn-tp-price"><div><p>À encaisser, TVA comprise</p></div><strong><?= $e(Ui::eur($o['due'])) ?></strong></div>
            <fieldset>
                <legend>Payé comment ?</legend>
                <div class="kn-tp-pay">
                    <?php foreach ($data['methods'] as $key => $label): ?>
                        <label><input type="radio" name="method" value="<?= $e($key) ?>" required><span><?= Ui::icon($icons[$key] ?? 'doc', 22) ?><?= $e($label) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <?php $_cash = ['choices' => $data['cash_holders'], 'selected' => null];
            include dirname(__DIR__, 2) . '/_cash_holder.php'; ?>
            <?php if ($data['ticket']): ?>
                <p class="kn-tp-hint kn-tp-if-paid">Le ticket TVA part tout de suite par e-mail.</p>
                <p class="kn-tp-hint kn-tp-if-bill">Un brouillon de facture vous attend ensuite dans Finances : relisez-le avant de l'envoyer.</p>
            <?php else: ?>
                <p class="kn-tp-hint">C'est une facture complète : un brouillon vous attend ensuite dans Finances, à relire avant l'envoi.</p>
            <?php endif; ?>
<?php $_go = 'Tapis rendus';
include __DIR__ . '/_close.php'; ?>
