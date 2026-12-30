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
$early = $data['early'] ?? null;
// Tapis prêts sans date de retour : le même écran, sans tournée derrière.
$undated = $s['tour_id'] === null;
$self = $undated ? '/tech/tapis/commande/' . (int) $o['id'] : '/tech/tapis/arret/' . (int) $s['id'];
$tourDay = $undated ? '' : lcfirst(\Keepnew\Rug\RugTourService::dayLabel((string) $s['tour_date']));
$phone = trim((string) ($s['phone'] ?? ''));
$name = trim((string) ($s['company_name'] ?? '')) !== '' ? (string) $s['company_name'] : trim($s['first_name'] . ' ' . $s['last_name']);
$address = trim(($s['street'] ?? '') . ' ' . ($s['number'] ?? '') . ', ' . ($s['postal_code'] ?? '') . ' ' . ($s['city'] ?? ''), ' ,');
$toCollect = array_values(array_filter($rugs, static fn (array $r): bool => $r['status'] === 'to_collect'));
$collected = array_values(array_filter($rugs, static fn (array $r): bool => $r['status'] !== 'to_collect' && (string) $r['number'] !== ''));
$tour = $undated ? '/tech/tapis/prets' : '/tech/tapis/' . (int) $s['tour_id'];
$due = (int) $detail['due'];
$giveBack = !$isPickup && $open;
$closedStop = $s['status'] === 'done' || (!$isPickup && $early === 'done');
$verb = $isPickup ? 'Prendre' : 'Rendre';
$earlyRugs = $isPickup ? $toCollect : $rugs;
$next = $data['next'];
$nextName = $next !== null ? (trim((string) ($next['company_name'] ?? '')) !== '' ? (string) $next['company_name'] : trim($next['first_name'] . ' ' . $next['last_name'])) : '';
$conf = $giveBack ? [
    'kind' => 'rug', 'due' => $due, 'paid' => false, 'threshold' => (int) $data['doc']['threshold'], 'company' => $data['doc']['is_company'], 'always' => $data['doc']['always'] !== null,
    'mail' => $data['doc']['email'] !== '', 'name' => $name, 'later' => false,
    'co' => ['name' => $data['company']['name'], 'iban' => $data['company']['iban'], 'bic' => $data['company']['bic'], 'ref' => 'Tapis commande ' . (int) $o['id']],
] : null;

$title = $isPickup ? 'Enlèvement' : 'Retour';
include __DIR__ . '/_head.php';
$bar = [
    'title' => $name, 'sub' => ($isPickup ? 'Enlèvement' : 'Retour de tapis') . ' · ' . (string) ($s['city'] ?? ''), 'back' => $tour, 'back_label' => $undated ? 'Retour aux tapis prêts' : 'Retour à la tournée',
    'chip' => $early === 'done' ? '<span class="tk-chip is-ok">' . ($isPickup ? 'Emporté' : 'Rendu') . '</span>' : match ($s['status']) { 'done' => '<span class="tk-chip is-ok">Fait</span>', 'absent' => '<span class="tk-chip is-ko">Absent</span>', 'cancelled' => '<span class="tk-chip is-ko">Annulé</span>', default => Ui::type('tap') },
];
?>
<body>
    <?php include __DIR__ . '/_bar.php'; ?>
    <main class="tk-main<?= $open || $closedStop || $early !== null ? ' has-foot' : '' ?>">
        <?php include __DIR__ . '/_flash.php'; ?>
        <?php if ($undated): ?><?php if ($early === 'offer'): ?><p class="tk-flash is-info" role="status">Tapis prêts, aucune date de retour prévue. Vous êtes chez le client ? Touchez « Rendre maintenant ».</p><?php endif; ?>
        <?php elseif ($early === 'offer'): ?><p class="tk-flash is-info" role="status">Tournée prévue le <?= $e($tourDay) ?>. Vous êtes déjà chez le client ? Touchez « <?= $verb ?> en avance ».</p>
        <?php elseif ($early === 'waiting'): ?><p class="tk-flash is-info" role="status">Tournée prévue le <?= $e($tourDay) ?>. Les tapis ne sont pas encore prêts : vous pourrez les rendre en avance dès leur contrôle à l'atelier.</p>
        <?php elseif ($early === 'doing'): ?><p class="tk-flash is-info" role="status"><?= $isPickup ? 'Prise' : 'Retour' ?> en avance : la tournée est prévue le <?= $e($tourDay) ?>.</p>
        <?php elseif ($locked !== null && empty($data['flash_error'])): ?><p class="tk-flash is-error" role="status"><?= $e($locked) ?></p><?php endif; ?>
        <?php if ($s['status'] === 'cancelled' && $early !== 'done'): ?><p class="tk-flash is-error" role="status">Ce client a été retiré de la tournée : ne passez pas chez lui.</p><?php endif; ?>

        <?php if (!$isPickup && $closedStop): ?>
            <?php $doneTitle = 'Tapis rendus'; $doc = $data['document']; $payment = $data['payment']; $fix = $data['payment_fix']; include __DIR__ . '/_done.php'; ?>
            <?php $sat = $data['satisfaction'] ?? null; include __DIR__ . '/_satisfaction.php'; ?>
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

        <?php if ($s['status'] === 'planned') { $history = $data['history'] ?? []; include __DIR__ . '/_history.php'; } ?>

        <?php if ($isPickup && $open && $toCollect !== []): ?>
            <form id="tk-main-form" method="post" action="/tech/tapis/arret/<?= (int) $s['id'] ?>/collecter" enctype="multipart/form-data" data-once>
                <?= $data['csrf'] ?>
                <?php if ($early === 'doing'): ?><input type="hidden" name="avance" value="1"><?php endif; ?>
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
                <form id="tk-main-form" class="tk-stack" method="post" action="<?= $e($self) ?>/rendre" data-end="<?= $e(json_encode($conf, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>">
                    <?= $data['csrf'] ?>
                    <?php if ($early === 'doing'): ?><input type="hidden" name="avance" value="1"><?php endif; ?>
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
            <?php if ($early === 'doing'): ?><a class="tk-link is-center" href="<?= $e($self) ?>">Ne pas <?= lcfirst($verb) ?> maintenant</a><?php else: ?><button type="button" class="tk-link is-center" data-open="tk-absent">Client absent ou problème ?</button><?php endif; ?>
            <?php if ($isPickup): ?>
                <button class="tk-cta" type="submit" form="tk-main-form">Enregistrer <?= count($toCollect) > 1 ? 'les ' . count($toCollect) . ' tapis emportés' : 'le tapis emporté' ?></button>
                <span class="tk-foot-hint">Les numéros à écrire s'affichent ensuite</span>
            <?php else: ?>
                <button class="tk-cta is-go" type="submit" form="tk-main-form" data-submit>Tapis rendus</button>
                <span class="tk-foot-hint" data-hint></span>
            <?php endif; ?>
        </div>
        <?php if ($early === null):
        $absentAction = '/tech/tapis/arret/' . (int) $s['id'] . '/absent';
        $absentPhone = $phone;
        $absentHint = 'L\'arrêt passe « Absent » ; le bureau recontacte le client.';
        $absentUtilities = false;
        include __DIR__ . '/_absent.php';
        endif; ?>
    <?php elseif ($early === 'offer' && $earlyRugs !== []): ?>
        <div class="tk-foot"><button type="button" class="tk-cta" data-open="tk-early"><?= $undated ? 'Rendre maintenant' : $verb . ' en avance' ?></button></div>
        <dialog class="tk-sheet" id="tk-early" aria-labelledby="h-early">
            <div class="tk-sheet-in">
                <div class="tk-sighead">
                    <h2 id="h-early"><?= $verb ?> <?= count($earlyRugs) > 1 ? 'ces ' . count($earlyRugs) . ' tapis' : 'ce tapis' ?> maintenant ?</h2>
                    <button type="button" class="tk-x" data-close aria-label="Fermer"><?= Ui::icon('x', 20, 2.2) ?></button>
                </div>
                <p><b><?= $e($name) ?></b> · <?= $undated ? 'aucune date de retour prévue' : 'tournée prévue le ' . $e($tourDay) ?>.</p>
                <p class="tk-muted"><?= $undated ? 'Le client n\'aura plus à choisir de date.' : 'Le client sortira de cette tournée et ne recevra plus de SMS de passage pour ce' . ($isPickup ? 't enlèvement' : ' retour') . '.' ?><?= $isPickup || $due <= 0 ? '' : ' Vous encaissez ' . $e(Ui::eur($due)) . ' à l\'écran suivant.' ?></p>
                <a class="tk-cta" href="<?= $e($self) ?>?<?= $undated ? 'maintenant' : 'avance' ?>=1">Oui, <?= lcfirst($verb) ?> maintenant</a>
                <button type="button" class="tk-link is-center" data-close><?= $undated ? 'Non, pas maintenant' : 'Non, garder la tournée' ?></button>
            </div>
        </dialog>
    <?php elseif ($early === 'done'): ?>
        <div class="tk-foot"><a class="tk-cta" href="/tech">Retour à ma journée</a></div>
    <?php elseif ($closedStop): ?>
        <div class="tk-foot">
            <?php if ($next !== null): ?><a class="tk-cta" href="/tech/tapis/arret/<?= (int) $next['id'] ?>">Arrêt suivant : <?= $e($nextName) ?></a><?php else: ?><a class="tk-cta" href="<?= $e($tour) ?>">Retour à la tournée</a><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($giveBack): ?><script src="/assets/vendor/qrcode/qrcode.js" defer></script><?php endif; ?>
</body>
</html>
