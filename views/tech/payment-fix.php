<?php
/**
 * Vue : app technicien, « Corriger le paiement ». Premier écran : le mode et
 * reçu ou pas (public/assets/payment-fix.js). Deuxième écran, seulement vers
 * « sur facture » : le nom et l'adresse (tech.js, comme à la fin).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Invoice\PaymentCorrection;
use Keepnew\Tech\Ui;

$f = $data['fix'];
$doc = $data['doc'];
$title = 'Corriger le paiement';
include __DIR__ . '/_head.php';
$bar = ['title' => $title, 'sub' => $f['customer'] . ' · ' . $f['eur'], 'back' => $doc !== null ? $data['url'] : $data['back'], 'close' => true];
$end = $doc !== null ? [
    'kind' => 'bill', 'due' => $f['amount'], 'paid' => false, 'threshold' => (int) $doc['threshold'], 'company' => $doc['is_company'], 'always' => $doc['always'] !== null,
    'mail' => $doc['email'] !== '', 'name' => $f['customer'], 'later' => false,
] : null;
$json = static fn (array $v): string => $e(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
?>
<body>
    <?php include __DIR__ . '/_bar.php'; ?>
    <?php if ($doc !== null): ?>
        <form method="post" action="<?= $e($data['url']) ?>" data-end="<?= $json($end) ?>">
            <?= $data['csrf'] ?>
            <input type="hidden" name="etape" value="facture">
            <input type="hidden" name="method" value="invoice">
            <input type="hidden" name="seen" value="<?= $e($f['seen']) ?>">
            <main class="tk-main has-foot">
                <?php include __DIR__ . '/_flash.php'; ?>
                <?php $docOld = $data['old']; include __DIR__ . '/_document.php'; ?>
            </main>
            <div class="tk-foot">
                <button class="tk-cta" type="submit" data-submit>Enregistrer la correction</button>
                <span class="tk-foot-hint" data-hint></span>
            </div>
        </form>
    <?php else: ?>
        <form method="post" action="<?= $e($data['url']) ?>" data-payfix="<?= $json($f['conf']) ?>" data-pf-method="<?= $e($f['method']) ?>">
            <?= $data['csrf'] ?>
            <input type="hidden" name="seen" value="<?= $e($f['seen']) ?>">
            <main class="tk-main has-foot">
                <?php include __DIR__ . '/_flash.php'; ?>
                <p class="tk-pf-noted"><span class="tk-muted">Noté à <?= $e($f['noted_time']) ?> :</span> <b><?= $e($f['label']) ?></b></p>
                <fieldset class="tk-card tk-pay">
                    <legend>Le client a payé comment ?</legend>
                    <div class="tk-pay-grid">
                        <?php foreach (PaymentCorrection::CHOICES as $key => [$label, $hint, $icon]): ?>
                            <label class="tk-choice">
                                <input type="radio" name="method" value="<?= $key ?>"<?= $f['method'] === $key ? ' checked' : '' ?>>
                                <span class="tk-choice-ic"><?= Ui::icon($icon, 20) ?></span>
                                <b><?= $e($label) ?></b><small><?= $e($hint) ?></small>
                                <i class="tk-choice-ok"><?= Ui::icon('check', 12, 3) ?></i>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="tk-received" data-pf-received hidden role="radiogroup" aria-labelledby="h-received">
                        <b id="h-received">Le paiement est reçu ?</b>
                        <div class="tk-seg">
                            <label><input type="radio" name="received" value="1"<?= $f['paid'] ? ' checked' : '' ?>><span>Payé</span></label>
                            <label><input type="radio" name="received" value="0"<?= $f['paid'] ? '' : ' checked' ?>><span>Pas encore</span></label>
                        </div>
                    </div>
                </fieldset>
                <section class="tk-card tk-pf-changes" data-pf-changes aria-live="polite" hidden>
                    <h2>Ce qui change</h2>
                    <ul data-pf-list></ul>
                </section>
                <?php if ($f['conf']['short'] !== ''): ?><p class="tk-flash is-warn" data-pf-short hidden><?= $e($f['conf']['short']) ?></p><?php endif; ?>
                <p class="tk-muted tk-pf-hint" data-pf-none>Changez ce qui n'est pas juste : vous verrez ici ce que ça modifie.</p>
                <p class="tk-muted tk-pf-hint" data-pf-next hidden>Ensuite, vous notez le nom et l'adresse pour la facture, comme à la fin d'une prestation.</p>
            </main>
            <div class="tk-foot"><button class="tk-cta" type="submit" data-pf-save disabled>Enregistrer la correction</button></div>
        </form>
        <script src="<?= $e($tkAsset('/assets/payment-fix.js')) ?>" defer></script>
    <?php endif; ?>
</body>
</html>
