<?php
/**
 * Vue : app technicien, un arrêt de tournée tapis.
 * Enlèvement : mesurer, photographier, numéroter. Retour : rendre les tapis,
 * encaisser, envoyer le ticket ou préparer la facture.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService;
use Keepnew\Tech\Ui;

$s = $data['stop'];
$o = $data['order'];
$rugs = array_values(array_filter($data['rugs'], static fn (array $r): bool => $r['status'] !== 'cancelled'));
$detail = $data['detail'];
$isPickup = $s['kind'] === 'pickup';
$locked = $data['locked'] ?? null;
// Actions possibles : arrêt prévu, dans une tournée validée du jour.
$open = $s['status'] === 'planned' && $locked === null;
$phone = trim((string) ($s['phone'] ?? ''));
$name = trim((string) ($s['company_name'] ?? '')) !== '' ? (string) $s['company_name'] : trim($s['first_name'] . ' ' . $s['last_name']);
$address = trim(($s['street'] ?? '') . ' ' . ($s['number'] ?? '') . ', ' . ($s['postal_code'] ?? '') . ' ' . ($s['city'] ?? ''), ' ,');
$toCollect = array_values(array_filter($rugs, static fn (array $r): bool => $r['status'] === 'to_collect'));
$collected = array_values(array_filter($rugs, static fn (array $r): bool => $r['status'] !== 'to_collect' && (string) $r['number'] !== ''));
$tour = '/tech/tapis/' . (int) $s['tour_id'];
$due = (int) $detail['due'];
$giveBack = !$isPickup && $open;
$closedStop = $s['status'] === 'done';
$next = $data['next'];
$nextName = $next !== null ? (trim((string) ($next['company_name'] ?? '')) !== '' ? (string) $next['company_name'] : trim($next['first_name'] . ' ' . $next['last_name'])) : '';
$conf = $giveBack ? [
    'kind' => 'rug', 'due' => $due, 'paid' => false, 'threshold' => (int) $data['doc']['threshold'], 'company' => $data['doc']['is_company'],
    'mail' => $data['doc']['email'] !== '', 'name' => $name, 'later' => false,
    'co' => ['name' => $data['company']['name'], 'iban' => $data['company']['iban'], 'bic' => $data['company']['bic'], 'ref' => 'Tapis commande ' . (int) $o['id']],
] : null;

$title = $isPickup ? 'Enlèvement' : 'Retour';
include __DIR__ . '/_head.php';
$bar = [
    'title' => $name, 'sub' => ($isPickup ? 'Enlèvement' : 'Retour de tapis') . ' · ' . (string) ($s['city'] ?? ''), 'back' => $tour, 'back_label' => 'Retour à la tournée',
    'chip' => match ($s['status']) { 'done' => '<span class="tk-chip is-ok">Fait</span>', 'absent' => '<span class="tk-chip is-ko">Absent</span>', 'cancelled' => '<span class="tk-chip is-ko">Annulé</span>', default => Ui::type('tap') },
];
?>
<body>
    <?php include __DIR__ . '/_bar.php'; ?>
    <main class="tk-main<?= $open || $closedStop ? ' has-foot' : '' ?>">
        <?php include __DIR__ . '/_flash.php'; ?>
        <?php if ($locked !== null && empty($data['flash_error'])): ?><p class="tk-flash is-error" role="status"><?= $e($locked) ?></p><?php endif; ?>
        <?php if ($s['status'] === 'cancelled'): ?><p class="tk-flash is-error" role="status">Ce client a été retiré de la tournée : ne passez pas chez lui.</p><?php endif; ?>

        <?php if (!$isPickup && $closedStop): ?>
            <?php if ($data['document'] !== null): ?>
                <?php $doneTitle = 'Tapis rendus'; $doc = $data['document']; $payment = $data['payment']; include __DIR__ . '/_done.php'; ?>
            <?php else: ?>
                <p class="tk-flash">Tapis rendus.<?php if ($data['payment'] !== null): ?> <?= $e(Ui::eur((int) $data['payment']['amount_cents']) . ' · ' . (Ui::METHODS[$data['payment']['method']] ?? $data['payment']['method']) . ' · ' . ($data['payment']['status'] === 'paid' ? 'payé' : 'pas encore payé')) ?><?php endif; ?></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($isPickup && $collected !== []): ?>
            <?php include __DIR__ . '/_rug_numbers.php'; ?>
            <section class="tk-card"><div class="tk-line"><span>Total revu, à payer au retour</span><b><?= $e(Ui::eur($due)) ?></b></div></section>
        <?php endif; ?>

        <?php if ($s['status'] === 'planned'): ?>
        <section class="tk-card">
            <span class="tk-address"><?= $e($address) ?></span>
            <?php if (trim((string) ($s['access_notes'] ?? '')) !== ''): ?><span class="tk-note">Accès : <?= $e($s['access_notes']) ?></span><?php endif; ?>
            <?php if (trim((string) ($o['notes'] ?? '')) !== ''): ?><span class="tk-note">Note : <?= $e($o['notes']) ?></span><?php endif; ?>
            <div class="tk-btns">
                <a class="tk-btn" href="https://www.google.com/maps/dir/?api=1&amp;destination=<?= $e(urlencode(($s['lat'] && $s['lng']) ? $s['lat'] . ',' . $s['lng'] : $address)) ?>" target="_blank" rel="noopener"><?= Ui::icon('nav') ?> Itinéraire</a>
                <?php if ($phone !== ''): ?><a class="tk-btn" href="tel:<?= $e((string) preg_replace('/[^\d+]/', '', $phone)) ?>"><?= Ui::icon('phone') ?> Appeler</a><?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($isPickup && $open && $toCollect !== []): ?>
            <form id="tk-main-form" method="post" action="/tech/tapis/arret/<?= (int) $s['id'] ?>/collecter" enctype="multipart/form-data" data-once>
                <?= $data['csrf'] ?>
                <?php $pricing = $data['pricing']; include __DIR__ . '/_rug_fields.php'; ?>
            </form>
        <?php endif; ?>

        <?php if (!$isPickup): ?>
            <section class="tk-card" aria-labelledby="h-rugs">
                <h2 id="h-rugs"><?= $closedStop ? 'Tapis rendus' : 'Tapis à rendre' ?></h2>
                <?php foreach ($rugs as $r): ?>
                    <div class="tk-line"><span><b><?= $e((string) $r['number']) ?></b> · <?= $e(RugService::size($r)) ?></span><b><?= $e(Ui::eur((int) $r['price_cents'])) ?></b></div>
                <?php endforeach; ?>
                <?php if ((int) $detail['minimum'] > 0): ?><div class="tk-line"><span>Minimum de commande</span><b>+ <?= $e(Ui::eur((int) $detail['minimum'])) ?></b></div><?php endif; ?>
                <?php $less = (int) $detail['multi'] + (int) $detail['discount'] + (int) $detail['coupon']; ?>
                <?php if ($less > 0): ?><div class="tk-line"><span>Remise</span><b class="is-in">− <?= $e(Ui::eur($less)) ?></b></div><?php endif; ?>
                <?php if ((int) $detail['fee'] > 0): ?><div class="tk-line"><span>Frais de déplacement</span><b>+ <?= $e(Ui::eur((int) $detail['fee'])) ?></b></div><?php endif; ?>
                <div class="tk-total"><b>Total TVAC</b><b class="tk-amount is-xl"><?= $e(Ui::eur($due)) ?></b></div>
            </section>
            <?php if ($giveBack): ?>
                <form id="tk-main-form" class="tk-stack" method="post" action="/tech/tapis/arret/<?= (int) $s['id'] ?>/rendre" data-end="<?= $e(json_encode($conf, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>">
                    <?= $data['csrf'] ?>
                    <?php $pay = ['amount' => $due, 'ref' => $conf['co']['ref'], 'company' => $data['company'], 'old' => $data['old']]; include __DIR__ . '/_payment.php'; ?>
                    <div class="tk-stack" data-after-method hidden>
                        <?php $doc = $data['doc']; $docOld = $data['old']; include __DIR__ . '/_document.php'; ?>
                    </div>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </main>

    <?php if ($open && (!$isPickup || $toCollect !== [])): ?>
        <div class="tk-foot">
            <button type="button" class="tk-link is-center" data-open="tk-absent">Client absent ou problème ?</button>
            <?php if ($isPickup): ?>
                <button class="tk-cta" type="submit" form="tk-main-form">Enregistrer <?= count($toCollect) > 1 ? 'les ' . count($toCollect) . ' tapis emportés' : 'le tapis emporté' ?></button>
                <span class="tk-foot-hint">Les numéros à écrire s'affichent ensuite</span>
            <?php else: ?>
                <button class="tk-cta is-go" type="submit" form="tk-main-form" data-submit>Tapis rendus</button>
                <span class="tk-foot-hint" data-hint></span>
            <?php endif; ?>
        </div>
        <?php
        $absentAction = '/tech/tapis/arret/' . (int) $s['id'] . '/absent';
        $absentPhone = $phone;
        $absentHint = 'L\'arrêt passe « Absent » ; le bureau recontacte le client.';
        include __DIR__ . '/_absent.php';
        ?>
    <?php elseif ($closedStop): ?>
        <div class="tk-foot">
            <?php if ($next !== null): ?><a class="tk-cta" href="/tech/tapis/arret/<?= (int) $next['id'] ?>">Arrêt suivant : <?= $e($nextName) ?></a><?php else: ?><a class="tk-cta" href="<?= $e($tour) ?>">Retour à la tournée</a><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($giveBack): ?><script src="/assets/vendor/qrcode/qrcode.js" defer></script><?php endif; ?>
</body>
</html>
