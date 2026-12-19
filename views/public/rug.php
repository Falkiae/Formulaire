<?php
/**
 * Page client d'une commande de tapis (/tapis/{jeton}, sans compte).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService as RS;
use Keepnew\Rug\RugTourService as RT;
use Keepnew\Support\Money;

$o = $data['o'] ?? null;
$phone = trim((string) ($data['contact_phone'] ?? ''));
$tel = preg_replace('/[^0-9+]/', '', $phone);
$icon = static fn (string $d, int $size = 18): string => '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
$icPhone = $icon('<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>');
$icOk = $icon('<path d="M5 12l5 5 9-10"/>');
$icPin = $icon('<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>');
$callUs = $phone !== '' ? ' au <a href="tel:' . $e($tel) . '">' . $e($phone) . '</a>' : '';
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Vos tapis — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/rdv.css">
</head>
<body class="rdv">
<header class="rdv-top">
    <span class="rdv-logo">Keepnew</span>
    <?php if ($phone !== ''): ?>
        <a class="rdv-phone" href="tel:<?= $e($tel) ?>"><?= $icPhone ?><?= $e($phone) ?></a>
    <?php endif; ?>
</header>

<main class="rdv-main">
<?php if ($o === null): ?>
    <h1 class="rdv-h1">Lien introuvable</h1>
    <p class="rdv-intro">Ce lien ne correspond à aucune commande de tapis. Vérifiez le lien reçu, ou appelez-nous<?= $callUs ?>.</p>
<?php else: ?>
<?php
$rugs = $data['rugs'];
$detail = $data['detail'];
$first = trim((string) ($o['first_name'] ?? ''));
$home = $o['mode'] === 'home';
$return = $data['return'];
$pickup = $data['pickup'];
$msg = (string) $data['msg'];
$flash = match ($msg) {
    'ok' => ['ok', 'C\'est noté ! Votre retour est planifié.'],
    'full' => ['error', 'Ce créneau vient d\'être pris. Choisissez-en un autre.'],
    'empty' => ['error', 'Choisissez un créneau avant de confirmer.'],
    default => null,
};
// Étape globale, pour le titre.
$statuses = array_column($rugs, 'status');
$allReady = $rugs !== [] && count(array_filter($statuses, static fn (string $s): bool => $s === 'ready')) === count($rugs);
$collected = $rugs !== [] && !in_array('to_collect', $statuses, true);
$slotLabel = static function (?array $stop): string {
    if ($stop === null || $stop['status'] !== 'planned' || $stop['eta'] === null || $stop['notified_at'] === null) {
        return '';
    }
    $slot = (string) ($stop['notified_slot'] ?: RT::halfHour((string) $stop['eta']));

    return RT::dayLabel((string) $stop['tour_date']) . ', ' . RT::halfHourLabel($slot);
};
$when = static fn (string $col): string => $o[$col . '_on'] !== null ? RT::whenLabel((string) $o[$col . '_on'], (string) $o[$col . '_from'], (string) $o[$col . '_to']) : '';
$step = match (true) {
    $o['status'] === 'returned' => ['Vos tapis vous ont été rendus', 'Merci pour votre confiance' . ($first !== '' ? ', ' . $first : '') . ' !'],
    $o['status'] === 'cancelled' => ['Commande annulée', 'Une question ? Appelez-nous' . ($phone !== '' ? ' au ' . $phone : '') . '.'],
    $o['return_on'] !== null => ['Vos tapis sont prêts', $home ? 'Nous vous les rapportons ' . $when('return') . '.' : 'Vous pouvez venir les chercher ' . $when('return') . '.'],
    $allReady => ['Vos tapis sont propres !', $home ? 'Choisissez le jour où nous vous les rapportons.' : 'Choisissez quand venir les chercher à l\'atelier.'],
    $collected => ['Vos tapis sont entre de bonnes mains', 'Le nettoyage prend environ une à deux semaines. Nous vous prévenons dès qu\'ils sont prêts.'],
    default => [$home ? 'Nous passons chercher vos tapis' : 'Nous vous attendons à l\'atelier', $o['dropoff_on'] !== null ? ($home ? 'Passage prévu ' : 'Dépôt prévu ') . $when('dropoff') . '.' : 'Nous vous appelons pour fixer le jour.'],
};
$pickupSlot = $slotLabel($pickup);
$returnSlot = $slotLabel($return);
?>
    <?php if ($flash !== null): ?>
        <p class="rdv-flash rdv-flash-<?= $flash[0] ?>"><?= $flash[0] === 'ok' ? $icOk : '' ?><?= $e($flash[1]) ?></p>
    <?php endif; ?>

    <div>
        <h1 class="rdv-h1">Bonjour<?= $first !== '' ? ' ' . $e($first) : '' ?>,</h1>
        <p class="rdv-intro"><b><?= $e($step[0]) ?>.</b> <?= $e($step[1]) ?></p>
    </div>

    <?php if ($pickupSlot !== '' && !$collected): ?>
        <section class="rdv-card"><span class="rdv-label">Heure de passage</span><p class="rdv-text"><b><?= $e(ucfirst($pickupSlot)) ?></b></p></section>
    <?php endif; ?>
    <?php if ($returnSlot !== ''): ?>
        <section class="rdv-card"><span class="rdv-label">Heure de retour</span><p class="rdv-text"><b><?= $e(ucfirst($returnSlot)) ?></b></p></section>
    <?php endif; ?>

    <?php if ($data['can_choose']): ?>
        <form method="post" action="/tapis/<?= $e((string) $data['token']) ?>/retour" class="rdv-card">
            <?= $data['csrf'] ?>
            <span class="rdv-label"><?= $home ? 'Jour de retour à domicile' : 'Retrait à l\'atelier' ?></span>
            <?php if ($data['slots'] === []): ?>
                <p class="rdv-text">Aucun créneau libre en ligne pour l'instant. Appelez-nous<?= $callUs ?> et nous trouvons un moment ensemble.</p>
            <?php else: ?>
                <div class="rdv-rug-choices">
                    <?php foreach ($data['slots'] as $i => $s): ?>
                        <label class="rdv-rug-choice"><input type="radio" name="choice" value="<?= $e($s['value']) ?>" required<?= $i === 0 ? ' checked' : '' ?>> <span><?= $e(ucfirst($s['label'])) ?></span></label>
                    <?php endforeach; ?>
                </div>
                <?php if ($home): ?><p class="rdv-note">Vous recevrez l'heure précise (à la demi-heure près) par SMS la veille.</p><?php endif; ?>
                <button type="submit" class="rdv-btn rdv-btn-primary">Confirmer ce créneau</button>
                <p class="rdv-note">Aucun ne vous convient ? Appelez-nous<?= $callUs ?>.</p>
            <?php endif; ?>
        </form>
    <?php endif; ?>

    <?php if (!$home && $data['atelier'] !== null && $o['status'] === 'open'): ?>
        <?php $a = $data['atelier']; ?>
        <section class="rdv-card">
            <span class="rdv-label">Adresse de l'atelier</span>
            <p class="rdv-ab-place"><?= $icPin ?><span><?= $e(trim(($a['name'] ?? 'Atelier Keepnew') . ' · ' . trim(($a['street'] ?? '') . ' ' . ($a['number'] ?? '') . ', ' . ($a['postal_code'] ?? '') . ' ' . ($a['city'] ?? ''), ' ,'), ' ·')) ?></span></p>
        </section>
    <?php endif; ?>

    <section class="rdv-card" aria-label="Vos tapis">
        <span class="rdv-label">Vos tapis</span>
        <?php foreach ($rugs as $r): ?>
            <div class="rdv-line">
                <span><?= $r['number'] ? '<b>' . $e((string) $r['number']) . '</b> · ' : 'Tapis ' . (int) $r['position'] . ' · ' ?><?= $e(RS::size($r)) ?> <span class="rdv-note"><?= $e(RS::STATUSES[$r['status']] ?? $r['status']) ?></span></span>
                <b><?= $e(Money::format((int) ($r['price_cents'] ?: $r['announced_cents']))) ?></b>
            </div>
        <?php endforeach; ?>
        <?php if ((int) $detail['minimum'] > 0): ?><div class="rdv-line"><span>Complément minimum de commande</span><b><?= $e(Money::format((int) $detail['minimum'])) ?></b></div><?php endif; ?>
        <?php if ((int) $detail['discount'] > 0): ?><div class="rdv-line"><span>Dépôt et retrait à l'atelier</span><b>− <?= $e(Money::format((int) $detail['discount'])) ?></b></div><?php endif; ?>
        <?php if ((int) $detail['fee'] > 0): ?><div class="rdv-line"><span>Frais de déplacement</span><b><?= $e(Money::format((int) $detail['fee'])) ?></b></div><?php endif; ?>
        <div class="rdv-total"><span><?= $o['status'] === 'returned' ? 'Total payé' : 'À régler au retour' ?></span><strong><?= $e(Money::format((int) $detail['due'])) ?></strong></div>
        <?php if (!$collected): ?><p class="rdv-note">Prix selon vos mesures. Nous mesurons chaque tapis à l'enlèvement et vous prévenons si le prix change.</p><?php endif; ?>
    </section>

    <?php if ($o['status'] === 'open' && $home && trim((string) ($o['street'] ?? '')) !== ''): ?>
        <section class="rdv-card"><p class="rdv-ab-place"><?= $icPin ?><span><?= $e(RS::place($o)) ?></span></p></section>
    <?php endif; ?>

    <p class="rdv-ref">Un imprévu ? Appelez-nous<?= $callUs ?>.</p>
<?php endif; ?>
</main>
</body>
</html>
