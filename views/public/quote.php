<?php
/**
 * Page client d'un devis (/d/{jeton}, sans compte) — maquette « ClientDevis ».
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Request\QuotePdf;
use Keepnew\Request\QuoteService as QS;
use Keepnew\Request\RequestService as RS;
use Keepnew\Support\Money;

$q = $data['q'] ?? null;
$phone = trim((string) ($data['contact_phone'] ?? ''));
$tel = preg_replace('/[^0-9+]/', '', $phone);
$mail = trim((string) ($data['contact_email'] ?? ''));
$icon = static fn (string $d, int $size = 18): string => '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
$icPhone = $icon('<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>');
$icOk = $icon('<path d="M5 12l5 5 9-10"/>');
$icDoc = $icon('<path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4"/>');
$icPin = $icon('<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>');
$months = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
$longDate = static function (?string $ymd) use ($months): string {
    if ($ymd === null) {
        return '';
    }
    $d = new \DateTimeImmutable($ymd);

    return $d->format('j') . ' ' . $months[(int) $d->format('n')] . ' ' . $d->format('Y');
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Votre devis — Keepnew</title>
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
<?php if ($q === null): ?>
    <h1 class="rdv-h1">Lien introuvable</h1>
    <p class="rdv-intro">Ce lien ne correspond à aucun devis. Vérifiez le lien reçu par e-mail, ou contactez-nous<?= $phone !== '' ? ' au ' . $e($phone) : '' ?>.</p>
<?php else: ?>
<?php
$r = $data['r'] ?? [];
$first = trim((string) ($r['first_name'] ?? ''));
$token = (string) $data['token'];
$csrf = $data['csrf'];
$msg = (string) $data['msg'];
$status = (string) $q['status'];
$place = $r !== [] ? RS::place($r) : '';
$flash = match ($msg) {
    'refused' => ['ok', 'C\'est noté. Merci d\'avoir pris le temps de nous répondre.'],
    'asked' => ['ok', 'Merci, votre question nous est bien parvenue. Nous vous répondons rapidement.'],
    'pref' => ['ok', 'Merci, nous en tenons compte en vous appelant.'],
    'cgv' => ['error', 'Pour accepter le devis, cochez la case des conditions générales.'],
    'option' => ['error', 'Choisissez votre formule avant d\'accepter le devis.'],
    'expired' => ['error', 'Ce devis n\'est plus valable. Contactez-nous pour en recevoir un nouveau.'],
    'empty' => ['error', 'Écrivez votre question avant d\'envoyer.'],
    default => null,
};
?>
    <?php if ($flash !== null): ?>
        <p class="rdv-flash rdv-flash-<?= $flash[0] ?>"><?= $flash[0] === 'ok' ? $icOk : '' ?><?= $e($flash[1]) ?></p>
    <?php endif; ?>

    <?php if ($status === 'accepted'): ?>
        <div>
            <h1 class="rdv-h1">Merci<?= $first !== '' ? ' ' . $e($first) : '' ?>, c'est noté !</h1>
            <p class="rdv-intro">Vous avez accepté le devis <b><?= $e((string) $q['number']) ?></b>. Nous vous appelons <b>sous 2 jours ouvrables</b> pour convenir ensemble de la date.</p>
        </div>
        <?php if (empty($r['preferred_days'])): ?>
            <form method="post" action="/d/<?= $e($token) ?>/preference" class="rdv-card">
                <?= $csrf ?>
                <label class="rdv-field" for="kn-pref">Des jours ou moments qui vous arrangent ? <span class="rdv-note">Facultatif</span></label>
                <input id="kn-pref" class="rdv-q-input" type="text" name="preferred" maxlength="255" placeholder="ex. plutôt le mardi ou le jeudi matin">
                <button type="submit" class="rdv-btn rdv-btn-sec">Envoyer</button>
            </form>
        <?php else: ?>
            <div class="rdv-card"><span class="rdv-label">Vos préférences</span><p class="rdv-text"><?= $e((string) $r['preferred_days']) ?></p></div>
        <?php endif; ?>
    <?php elseif ($status === 'refused'): ?>
        <div>
            <h1 class="rdv-h1">Devis refusé</h1>
            <p class="rdv-intro">Vous avez refusé ce devis. Si vous changez d'avis ou souhaitez une autre proposition, appelez-nous<?= $phone !== '' ? ' au <a href="tel:' . $e($tel) . '">' . $e($phone) . '</a>' : '' ?>.</p>
        </div>
    <?php elseif (!$data['open']): ?>
        <div>
            <h1 class="rdv-h1">Ce devis n'est plus valable</h1>
            <p class="rdv-intro">Sa date de validité est dépassée ou il a été remplacé. Contactez-nous<?= $phone !== '' ? ' au <a href="tel:' . $e($tel) . '">' . $e($phone) . '</a>' : '' ?> pour en recevoir un nouveau.</p>
        </div>
    <?php else: ?>
        <div>
            <h1 class="rdv-h1">Bonjour<?= $first !== '' ? ' ' . $e($first) : '' ?>,</h1>
            <p class="rdv-intro">voici notre proposition pour <b><?= $e((string) ($r['title'] ?? 'votre demande')) ?></b>.</p>
        </div>
    <?php endif; ?>

    <?php
    $sum = QS::summary($q);
    $sets = array_values(array_filter($sum['options'], static fn (array $o): bool => $sum['chosen'] === null || $o['no'] === $sum['chosen']));
    $choose = $status === 'sent' && $data['open'] && count($sets) > 1;
    ?>
    <?php if ($choose): ?>
        <p class="rdv-intro rdv-q-choose">Deux formules vous sont proposées : <b>choisissez la vôtre</b>, puis acceptez le devis.</p>
    <?php endif; ?>
    <?php foreach ($sets as $n => $o): ?>
        <section class="rdv-card<?= $o['no'] !== null ? ' rdv-q-opt' . ($o['recommended'] && $sum['chosen'] === null ? ' is-rec' : '') : '' ?>" aria-label="<?= $o['no'] !== null ? $e($o['label']) : 'Détail du devis' ?>">
            <?php if ($n === 0): ?>
                <div class="rdv-q-head"><span class="rdv-label">Devis <?= $e((string) $q['number']) ?></span><a href="/d/<?= $e($token) ?>/pdf"><?= $icDoc ?> PDF</a></div>
            <?php endif; ?>
            <?php if ($o['no'] !== null): ?>
                <?php if ($choose): ?>
                    <label class="rdv-q-pick"><input type="radio" name="option" value="<?= (int) $o['no'] ?>" form="kn-accept" required<?= $o['recommended'] ? ' checked' : '' ?>>
                        <span><b><?= $e($o['label']) ?></b><?= $o['recommended'] ? ' <em>conseillée</em>' : '' ?></span></label>
                <?php else: ?>
                    <p class="rdv-q-pick"><span><b><?= $sum['chosen'] !== null ? 'Votre formule : ' : '' ?><?= $e($o['label']) ?></b></span></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php foreach ($o['lines'] as $l): ?>
                <div class="rdv-line">
                    <span><?= $e((string) $l['label']) ?><?= (float) $l['quantity'] !== 1.0 ? ' <span class="rdv-note">× ' . $e(QS::qty($l['quantity'])) . '</span>' : '' ?></span>
                    <b><?= (int) $l['total_cents'] === 0 ? 'Offert' : $e(Money::format((int) $l['total_cents'])) ?></b>
                </div>
            <?php endforeach; ?>
            <?php if ($sum['ht']): ?>
                <div class="rdv-total"><span>Total HTVA</span><strong><?= $e(Money::format($o['subtotal'])) ?></strong></div>
                <p class="rdv-note">TVA 21 % <?= $e(Money::format($o['vat'])) ?> · total TVAC <?= $e(Money::format($o['total'])) ?></p>
            <?php else: ?>
                <div class="rdv-total"><span>Total TVAC</span><strong><?= $e(Money::format($o['total'])) ?></strong></div>
                <p class="rdv-note">Dont TVA <?= $e(Money::format($o['vat'])) ?> · paiement après la prestation</p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <p class="rdv-note rdv-q-trust">Prix ferme et sans surprise · déplacement offert</p>

    <?php if ($place !== '' || (int) $q['duration_min'] > 0): ?>
        <section class="rdv-card">
            <?php if ($place !== ''): ?><p class="rdv-ab-place"><?= $icPin ?><span><?= $e($place) ?></span></p><?php endif; ?>
            <?php if ((int) $q['duration_min'] > 0): ?><p class="rdv-text">Durée prévue : <b><?= $e(QuotePdf::duration((int) $q['duration_min'])) ?></b></p><?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if (!empty($q['note'])): ?>
        <section class="rdv-card"><span class="rdv-label">Le mot de l'équipe</span><p class="rdv-text"><?= nl2br($e((string) $q['note'])) ?></p></section>
    <?php endif; ?>

    <?php if ($status === 'sent' && $data['open']): ?>
        <form method="post" action="/d/<?= $e($token) ?>/accepter" class="rdv-q-accept" id="kn-accept">
            <?= $csrf ?>
            <label class="rdv-q-check"><input type="checkbox" name="cgv" value="1" required>
                <span>J'accepte ce devis et les <?= $data['cgv_url'] !== '' ? '<a href="' . $e((string) $data['cgv_url']) . '" target="_blank" rel="noopener">conditions générales</a>' : 'conditions générales' ?> de Keepnew.</span></label>
            <button type="submit" class="rdv-btn rdv-btn-primary"><?= $choose ? 'Accepter le devis avec la formule choisie' : 'Accepter le devis' ?></button>
        </form>
        <p class="rdv-ref">Valable jusqu'au <?= $e($longDate($q['valid_until'])) ?></p>

        <details class="rdv-q-more">
            <summary class="rdv-btn rdv-btn-sec">Poser une question</summary>
            <form method="post" action="/d/<?= $e($token) ?>/question" class="rdv-card">
                <?= $csrf ?>
                <label class="rdv-field" for="kn-q">Votre question</label>
                <textarea id="kn-q" class="rdv-q-input" name="question" rows="4" maxlength="2000" required></textarea>
                <button type="submit" class="rdv-btn rdv-btn-sec">Envoyer ma question</button>
            </form>
        </details>
        <details class="rdv-q-more">
            <summary class="rdv-link">Refuser le devis</summary>
            <form method="post" action="/d/<?= $e($token) ?>/refuser" class="rdv-card">
                <?= $csrf ?>
                <label class="rdv-field" for="kn-refuse">Pouvez-vous nous dire pourquoi ? <span class="rdv-note">Facultatif</span></label>
                <textarea id="kn-refuse" class="rdv-q-input" name="reason" rows="3" maxlength="500"></textarea>
                <button type="submit" class="rdv-btn rdv-btn-danger">Refuser le devis</button>
            </form>
        </details>
    <?php endif; ?>

    <p class="rdv-ref">Une question ? <?= $phone !== '' ? '<a href="tel:' . $e($tel) . '">' . $e($phone) . '</a>' : '' ?><?= $phone !== '' && $mail !== '' ? ' · ' : '' ?><?= $mail !== '' ? '<a href="mailto:' . $e($mail) . '">' . $e($mail) . '</a>' : '' ?></p>
<?php endif; ?>
</main>
</body>
</html>
