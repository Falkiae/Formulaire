<?php
/**
 * Fenêtre « Corriger le paiement » (fiche prestation, planning, Factures),
 * chargée au clic par public/assets/payment-fix.js.
 *
 * @var array<string,mixed> $data fix = PaymentCorrection::screen(), action, back, csrf
 * @var callable $e
 */
use Keepnew\Invoice\PaymentCorrection;
use Keepnew\Tech\Ui;

$f = $data['fix'];
$choices = PaymentCorrection::CHOICES;
if ($f['booking_id'] === null) {
    // Facture d'abonnement : elle est déjà une facture complète.
    unset($choices['invoice']);
}
$received = $f['paid'];
?>
<dialog class="kn-payfix" aria-labelledby="kn-pf-title">
    <form method="post" action="<?= $e($data['action']) ?>" data-payfix="<?= $e(json_encode($f['conf'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>" data-pf-method="<?= $e($f['method']) ?>">
        <?= $data['csrf'] ?>
        <input type="hidden" name="seen" value="<?= $e($f['seen']) ?>">
        <?php if ($data['back'] !== ''): ?><input type="hidden" name="back" value="<?= $e($data['back']) ?>"><?php endif; ?>
        <header>
            <div>
                <h2 id="kn-pf-title">Corriger le paiement</h2>
                <p><?= $e(implode(' · ', array_filter([$f['customer'], $f['what']]))) ?></p>
            </div>
            <button type="button" class="kn-pf-x" data-pf-close aria-label="Fermer"><?= Ui::icon('x', 20) ?></button>
        </header>
        <div class="kn-pf-body">
            <p class="kn-pf-noted"><span>Noté pour l'instant :</span> <b><?= $e($f['eur'] . ', ' . $f['label']) ?></b><br><span><?= $e($f['noted']) ?></span></p>
            <fieldset>
                <legend>Le client a payé comment ?</legend>
                <div class="kn-pf-grid">
                    <?php foreach ($choices as $key => [$label, $hint, $icon]): ?>
                        <label class="kn-pf-card">
                            <input type="radio" name="method" value="<?= $key ?>"<?= $f['method'] === $key ? ' checked' : '' ?>>
                            <?= Ui::icon($icon, 20) ?>
                            <b><?= $e($label) ?></b><small><?= $e($hint) ?></small>
                            <i aria-hidden="true"><?= Ui::icon('check', 12, 3) ?></i>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <fieldset data-pf-received hidden>
                <legend>Le paiement est reçu ?</legend>
                <div class="kn-pf-seg">
                    <label><input type="radio" name="received" value="1"<?= $received ? ' checked' : '' ?>><span>Payé</span></label>
                    <label><input type="radio" name="received" value="0"<?= $received ? '' : ' checked' ?>><span>Pas encore</span></label>
                </div>
            </fieldset>
            <div class="kn-pf-more" data-pf-more hidden>
                <?php if ($f['holders'] !== []): ?>
                    <label data-pf-holder hidden>Qui a l'argent ?
                        <select name="cash_holder">
                            <?php foreach ($f['holders'] as $id => $name): ?>
                                <option value="<?= (int) $id ?>"<?= (int) $id === $f['default_holder'] ? ' selected' : '' ?>><?= $e($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <label data-pf-date>Reçu le <input type="date" name="paid_on" value="<?= $e($f['date'] !== '' ? $f['date'] : $f['today']) ?>" max="<?= $e($f['today']) ?>"></label>
            </div>
            <section class="kn-pf-changes" data-pf-changes aria-live="polite" hidden>
                <h3>Ce qui change</h3>
                <ul data-pf-list></ul>
            </section>
            <p class="kn-pf-none" data-pf-none>Changez ce qui n'est pas juste : vous verrez ici ce que ça modifie.</p>
            <?php if ($f['conf']['short'] !== ''): ?>
                <p class="kn-pf-warn" data-pf-short hidden><?= Ui::icon('warn', 19) ?><span><?= $e($f['conf']['short']) ?></span></p>
            <?php endif; ?>
            <?php if ($f['conf']['month'] !== ''): ?>
                <p class="kn-pf-warn" data-pf-month hidden><?= Ui::icon('warn', 19) ?><span><b><?= $e(mb_strtoupper(mb_substr($f['conf']['month'], 0, 1)) . mb_substr($f['conf']['month'], 1)) ?> est terminé.</b> Si le récap <?= $e((preg_match('/^[ao]/', $f['conf']['month']) === 1 ? 'd\'' : 'de ') . $f['conf']['month']) ?> est déjà chez votre comptable, exportez-le à nouveau après la correction.</span></p>
            <?php endif; ?>
            <?php if ($f['mail_label'] !== ''): ?>
                <label class="kn-pf-mail" data-pf-mail hidden><input type="checkbox" name="resend" value="1"><span><?= $e($f['mail_label']) ?></span></label>
            <?php endif; ?>
        </div>
        <footer>
            <button type="button" class="kn-btn kn-btn-ghost" data-pf-close>Annuler</button>
            <button type="submit" class="kn-btn kn-btn-primary" data-pf-save disabled>Enregistrer la correction</button>
        </footer>
    </form>
</dialog>
