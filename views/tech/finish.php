<?php
/**
 * Vue : app technicien, fin d'intervention. Deux étapes dans un seul
 * formulaire : « Montant et paiement », puis « Ticket ou facture ». Un passage
 * d'abonnement n'a qu'un écran : le nombre de voitures.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$j = $data['job'];
$id = (int) $j['id'];
$due = (int) $j['total_cents'];
$bp = (int) $data['vat_bp'];
$tvac = static fn (int $ht): int => $ht + \Keepnew\Support\Money::vat($ht, $bp);
$paid = $data['paid'];
$changes = $data['changes'];
$old = $data['old'];
$passage = $data['passage'] ?? null;
$companyName = trim((string) ($j['company_name'] ?? ''));
$name = $companyName !== '' ? $companyName : trim($j['first_name'] . ' ' . $j['last_name']);
$later = (int) $data['other_visits'] > 0;

$title = 'Fin';
include __DIR__ . '/_head.php';
$bar = ['title' => $passage !== null ? 'Passage du jour' : 'Fin de la prestation', 'sub' => $name, 'back' => '/tech/job/' . $id, 'back_label' => 'Retour au rendez-vous'];

if ($passage !== null) {
    $debited = (int) $passage['debited'];
    $balance = max(0, (int) $passage['balance']);
    $cars = $debited > 0 ? $debited : (int) ($old['cars'] ?? min($balance, (int) $passage['planned']));
    $extra = $debited > 0 ? 0 : (int) ($old['cars_extra'] ?? max(0, (int) $passage['planned'] - $balance));
    $conf = ['kind' => 'abo', 'balance' => $balance, 'debited' => $debited, 'unitHt' => (int) $passage['unit_ht'], 'unit' => $tvac((int) $passage['unit_ht'])];
} else {
    $conf = [
        'kind' => 'end', 'due' => $due, 'paid' => $paid !== null, 'paidBy' => $paid !== null ? (Ui::METHODS[$paid['method']] ?? '') : '',
        'threshold' => (int) $data['doc']['threshold'], 'company' => $data['doc']['is_company'], 'always' => $data['doc']['always'] !== null, 'mail' => $data['doc']['email'] !== '',
        'name' => $name, 'later' => $later, 'step' => ($old['method'] ?? '') !== '' || ($paid !== null && $old !== []) ? 1 : 0,
        'co' => ['name' => $data['company']['name'], 'iban' => $data['company']['iban'], 'bic' => $data['company']['bic'], 'ref' => (string) $j['reference']],
    ];
}
$counter = static function (string $field, int $value, string $label) use ($e): void { ?>
    <span class="tk-ed-step" data-counter>
        <button type="button" data-step="-1" aria-label="Une voiture de moins">−</button>
        <input type="number" name="<?= $field ?>" min="0" max="50" value="<?= $value ?>" inputmode="numeric" aria-label="<?= $e($label) ?>">
        <button type="button" data-step="1" aria-label="Une voiture de plus">+</button>
    </span>
<?php };
?>
<body>
    <?php include __DIR__ . '/_bar.php'; ?>
    <form method="post" action="/tech/job/<?= $id ?>/terminer" data-end="<?= $e(json_encode($conf, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>">
        <?= $data['csrf'] ?>

        <?php if ($passage !== null): ?>
        <main class="tk-main has-foot">
            <?php include __DIR__ . '/_flash.php'; ?>
            <section class="tk-card" aria-labelledby="h-abo">
                <div class="tk-now-top"><h2 id="h-abo">Voitures nettoyées</h2><?= Ui::type('abo') ?></div>
                <span class="tk-muted"><?= $e($passage['label']) ?></span>
                <div class="tk-count">
                    <div><b>Voitures de l'abonnement</b><small><?= (int) $passage['planned'] ?> prévue<?= (int) $passage['planned'] > 1 ? 's' : '' ?> · solde après : <span data-rest><?= max(0, $balance - $cars) ?></span></small></div>
                    <?php if ($debited > 0): ?><b><?= $debited ?></b><input type="hidden" name="cars" value="<?= $debited ?>"><?php else: $counter('cars', $cars, 'Voitures de l\'abonnement'); endif; ?>
                </div>
                <?php if ($debited > 0): ?>
                    <small class="tk-muted">Déjà décompté du solde.</small>
                <?php else: ?>
                    <p class="tk-note" data-empty hidden>Le solde est épuisé : ajoutez les autres dans « Voitures en plus ».</p>
                    <div class="tk-count">
                        <div><b>Voitures en plus</b><small>hors abonnement · <?= $e(Ui::eur((int) $passage['unit_ht'])) ?> HTVA l'une</small></div>
                        <?php $counter('cars_extra', $extra, 'Voitures en plus'); ?>
                    </div>
                <?php endif; ?>
            </section>
            <section class="tk-doc is-none" data-abo-none><i><?= Ui::icon('check', 20) ?></i><div><b><span data-abo-n></span> : rien à facturer</b><span>Déjà payé par la facture de l'abonnement. Le client reçoit son décompte par e-mail.</span></div></section>
            <section class="tk-doc is-invoice" data-abo-extra hidden><i><?= Ui::icon('doc', 20) ?></i><div><b><span data-abo-x></span> : facture complète au bureau</b><span><span data-abo-amount></span>. Le bureau la vérifie puis l'envoie à <?= $e($name) ?>.</span></div></section>
            <?php $signOptional = true; include __DIR__ . '/_signature.php'; ?>
        </main>
        <?php else: ?>
        <div data-page="0">
            <?= Ui::steps(['Montant et paiement', 'Ticket ou facture'], 0) ?>
            <main class="tk-main has-foot">
                <?php include __DIR__ . '/_flash.php'; ?>
                <section class="tk-card" aria-labelledby="h-total">
                    <div class="tk-sighead"><h2 id="h-total"><?= $paid !== null || $due === 0 ? 'Montant' : 'À payer' ?></h2><?php if ($changes !== null): ?><span class="tk-ed-badge">Modifiée sur place</span><?php endif; ?></div>
                    <?php foreach ($data['items'] as $it): ?>
                        <div class="tk-line"><span><?= (int) $it['quantity'] > 1 ? (int) $it['quantity'] . ' × ' : '' ?><?= $e($it['label_snapshot'] ?: 'Prestation') ?><?php foreach ($changes['tags'][(int) $it['id']] ?? [] as $t): ?> <span class="tk-ed-tag<?= $t === 'ajouté' ? ' is-new' : '' ?>"><?= $e($t) ?></span><?php endforeach; ?></span><b><?= $e(Ui::eur($tvac((int) $it['line_total_cents']))) ?></b></div>
                    <?php endforeach; ?>
                    <?php foreach ($changes['removed'] ?? [] as $r): ?>
                        <div class="tk-line is-removed"><span><s><?= (int) $r['qty'] > 1 ? (int) $r['qty'] . ' × ' : '' ?><?= $e($r['label']) ?></s> <span class="tk-ed-tag">retiré</span></span><s><?= $e(Ui::eur($tvac((int) $r['line_total']))) ?></s></div>
                    <?php endforeach; ?>
                    <div class="tk-total"><b>Total TVAC</b><span><?php if ($changes !== null && (int) $changes['total'] !== $due): ?><small class="tk-muted">prévu : <s><?= $e(Ui::eur((int) $changes['total'])) ?></s></small><?php endif; ?><b class="tk-amount is-xl"><?= $e(Ui::eur($due)) ?></b></span></div>
                    <?php if ($paid !== null): ?>
                        <p class="tk-flash">Déjà payé : <?= $e(Ui::eur((int) $paid['amount_cents'])) ?>.<?= (int) $paid['amount_cents'] < $due ? ' Reste ' . $e(Ui::eur($due - (int) $paid['amount_cents'])) . ' : le bureau s\'en occupe.' : ' Rien à encaisser.' ?></p>
                    <?php endif; ?>
                    <?php if ($data['locked'] === null): ?><a class="tk-link is-center" href="/tech/job/<?= $id ?>/modifier?depuis=fin">Modifier la prestation</a><?php endif; ?>
                </section>
                <?php if ($paid === null && $due > 0): ?>
                    <?php $pay = ['amount' => $due, 'ref' => (string) $j['reference'], 'company' => $data['company'], 'old' => $old]; include __DIR__ . '/_payment.php'; ?>
                <?php endif; ?>
            </main>
            <div class="tk-foot">
                <button class="tk-cta" type="button" data-next>Continuer</button>
                <span class="tk-foot-hint" data-next-hint>Étape suivante : ticket ou facture</span>
            </div>
        </div>
        <div data-page="1" hidden>
            <?= Ui::steps(['Montant et paiement', 'Ticket ou facture'], 1) ?>
            <main class="tk-main has-foot">
                <?php include __DIR__ . '/_flash.php'; ?>
                <?php if ($due === 0): ?>
                    <section class="tk-doc is-none"><i><?= Ui::icon('check', 20) ?></i><div><b>Rien à facturer</b><span>Montant à 0 € : aucun ticket ni facture.</span></div></section>
                <?php else: ?>
                    <?php if ($later): ?><p class="tk-flash is-info">Cette commande a encore un autre rendez-vous : le ticket ou la facture partira après le dernier.</p><?php endif; ?>
                    <?php $doc = $data['doc']; $docOld = $old; include __DIR__ . '/_document.php'; ?>
                <?php endif; ?>
                <?php $signOptional = false; include __DIR__ . '/_signature.php'; ?>
            </main>
        </div>
        <?php endif; ?>

        <div class="tk-foot" data-submit-foot<?= $passage === null ? ' hidden' : '' ?>>
            <button class="tk-cta is-go" type="submit" data-submit>Terminer</button>
            <span class="tk-foot-hint" data-hint></span>
        </div>
    </form>
    <script src="/assets/vendor/qrcode/qrcode.js" defer></script>
</body>
</html>
