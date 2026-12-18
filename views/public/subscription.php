<?php
/**
 * Espace client d'un abonnement (/abonnement/{jeton}, sans compte) : solde,
 * nettoyages à planifier, prochain passage (date, voitures), passages
 * suivants, historique, facture, agenda, renouvellement.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Subscription\SubscriptionService as S;

$s = $data['s'] ?? null;
$phone = trim((string) ($data['contact_phone'] ?? ''));
$tel = preg_replace('/[^0-9+]/', '', $phone);
$mail = trim((string) ($data['contact_email'] ?? ''));
$icon = static fn (string $d, int $size = 18): string => '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
$icPhone = $icon('<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>');
$icCal = $icon('<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>');
$icPlus = $icon('<path d="M12 5v14M5 12h14"/>');
$icPin = $icon('<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>');
$icOk = $icon('<path d="M5 12l5 5 9-10"/>');
$icMail = $icon('<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>');
$icDoc = $icon('<path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4"/>');
$monthsFull = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
$months = ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
$weekdays = ['Dimanche', 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Mon abonnement — Keepnew</title>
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

<?php if ($s === null): ?>
    <main class="rdv-main">
        <h1 class="rdv-h1">Lien introuvable</h1>
        <p class="rdv-intro">Ce lien ne correspond à aucun abonnement en cours. Vérifiez le lien reçu par e-mail, ou contactez-nous<?= $phone !== '' ? ' au ' . $e($phone) : '' ?>.</p>
    </main>
<?php else: ?>
<?php
$sub = $s['sub'];
$token = (string) $data['token'];
$c = $s['customer'];
$first = trim((string) ($c['first_name'] ?? ''));
$company = trim((string) ($c['company_name'] ?? ''));
$balance = (int) $s['balance'];
$credited = max(1, (int) $s['credited']);
$used = (int) $s['used'];
$planned = min((int) $s['planned_cars'], max(0, $balance));
$toPlan = (int) $s['to_plan'];
$next = $s['next'];
$upcoming = array_values(array_filter($s['passages'], static fn (array $p): bool => $p['upcoming'] && $p['start'] !== null && ($next === null || $p['booking_id'] !== $next['booking_id'])));
$undated = array_values(array_filter($s['passages'], static fn (array $p): bool => $p['upcoming'] && $p['start'] === null));
$ended = $sub['status'] !== 'active';
$renewAsked = $sub['renewal_requested_at'] !== null;
$csrf = $data['csrf'];
$local = static fn (\DateTimeImmutable $d): \DateTimeImmutable => $d->setTimezone(new \DateTimeZone('Europe/Brussels'));
// Historique lisible : passages décomptés, passages annulés, achats et corrections.
$history = [];
$passageDates = [];
foreach ($s['passages'] as $p) {
    if ($p['start'] !== null) {
        $passageDates[$p['booking_id']] = $p['start'];
    }
}
foreach ($s['ledger'] as $l) {
    $when = $l['kind'] === 'passage' && isset($passageDates[(int) $l['booking_id']])
        ? $passageDates[(int) $l['booking_id']]
        : new \DateTimeImmutable((string) $l['created_at'], new \DateTimeZone('UTC'));
    $d = $local($when);
    $label = match ($l['kind']) {
        'purchase' => 'Achat de ' . S::cleanings((int) $l['delta']),
        'reprise' => (int) $l['delta'] > 0 ? 'Reprise : ' . S::cleanings((int) $l['delta']) : 'Déjà utilisés avant',
        'passage' => S::cars(-(int) $l['delta']),
        default => (string) ($l['note'] ?: 'Correction'),
    };
    $history[] = ['ts' => $d->getTimestamp(), 'date' => (int) $d->format('j') . ' ' . $months[(int) $d->format('n')], 'label' => $label, 'delta' => (int) $l['delta']];
}
foreach ($s['passages'] as $p) {
    if ($p['status'] === 'cancelled' && $p['start'] !== null) {
        $d = $local($p['start']);
        $history[] = ['ts' => $d->getTimestamp(), 'date' => (int) $d->format('j') . ' ' . $months[(int) $d->format('n')], 'label' => 'Passage annulé', 'delta' => null];
    }
}
usort($history, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);
$carsForm = static function (array $p) use ($e, $token, $csrf): string {
    return '<form method="post" action="/abonnement/' . $e($token) . '/passage/' . (int) $p['booking_id'] . '/voitures" class="rdv-ab-cars">'
        . $csrf
        . '<label><span>Voitures</span><input type="number" name="cars" min="1" max="50" value="' . (int) $p['cars'] . '" inputmode="numeric"></label>'
        . '<button type="submit" class="rdv-btn rdv-btn-sec">Enregistrer</button></form>';
};
?>
<main class="rdv-main">
    <?php if (!empty($data['msg'])): ?>
        <p class="rdv-flash <?= $data['msg_type'] === 'ok' ? 'rdv-flash-ok' : 'rdv-flash-error' ?>" role="status"><?= $data['msg_type'] === 'ok' ? $icOk : '' ?><span><?= $e($data['msg']) ?></span></p>
    <?php endif; ?>

    <div>
        <h1 class="rdv-h1">Bonjour<?= $first !== '' ? ' ' . $e($first) : '' ?>,</h1>
        <p class="rdv-intro">Voici votre abonnement <b>nettoyage auto</b><?= $company !== '' ? ' pour ' . $e($company) : '' ?>.</p>
    </div>

    <section class="rdv-when rdv-ab-balance" aria-label="Votre solde">
        <span class="rdv-label">Votre solde</span>
        <p class="rdv-ab-big"><b><?= max(0, $balance) ?></b> <span>nettoyage<?= $balance > 1 ? 's' : '' ?> restant<?= $balance > 1 ? 's' : '' ?> sur <?= $credited ?></span></p>
        <div class="rdv-ab-meter" aria-hidden="true">
            <span class="is-used" style="width:<?= round(100 * min($used, $credited) / $credited, 2) ?>%"></span>
            <span class="is-planned" style="width:<?= round(100 * min($planned, $credited) / $credited, 2) ?>%"></span>
        </div>
        <p class="rdv-hours"><?= $used ?> utilisé<?= $used > 1 ? 's' : '' ?> · <?= $planned ?> planifié<?= $planned > 1 ? 's' : '' ?><?= $toPlan > 0 ? ' · <b class="rdv-ab-hl">' . $toPlan . ' à planifier</b>' : '' ?></p>
        <p class="rdv-hours"><?= $e($sub['label']) ?></p>
    </section>

    <?php if (!$ended && $toPlan > 0 && $undated === []): ?>
        <section class="rdv-card rdv-ab-todo">
            <span class="rdv-label"><?= S::cleanings($toPlan) ?> à planifier</span>
            <p class="rdv-text">Choisissez une date pour ces nettoyages, ou ajoutez des voitures à un passage déjà prévu.</p>
            <form method="post" action="/abonnement/<?= $e($token) ?>/planifier" class="rdv-ab-cars">
                <?= $csrf ?>
                <label><span>Voitures</span><input type="number" name="cars" min="1" max="<?= $toPlan ?>" value="<?= min($toPlan, max(1, (int) ($next['cars'] ?? 1))) ?>" inputmode="numeric"></label>
                <button type="submit" class="rdv-btn rdv-btn-primary"><?= $icCal ?>Choisir une date</button>
            </form>
        </section>
    <?php endif; ?>
    <?php foreach ($undated as $p): ?>
        <section class="rdv-card rdv-ab-todo">
            <span class="rdv-label">Passage à dater · <?= S::cars((int) $p['cars']) ?></span>
            <a class="rdv-btn rdv-btn-primary" href="/rdv/<?= $e($p['manage_token']) ?>"><?= $icCal ?>Choisir la date</a>
        </section>
    <?php endforeach; ?>

    <?php if ($next !== null): ?>
        <section class="rdv-card" aria-label="Prochain passage">
            <span class="rdv-label">Prochain passage</span>
            <?php $d = $local($next['start']); ?>
            <p class="rdv-ab-day"><?= $e($weekdays[(int) $d->format('w')] . ' ' . (int) $d->format('j') . ' ' . $monthsFull[(int) $d->format('n')]) ?></p>
            <p class="rdv-text">Arrivée entre <?= $e(str_replace('–', ' et ', (string) $next['window'])) ?> · <b><?= S::cars((int) $next['cars']) ?></b></p>
            <?php if ($s['address_line'] !== ''): ?>
                <p class="rdv-ab-place"><?= $icPin ?><span><?= $e($s['address_line']) ?></span></p>
            <?php endif; ?>
            <?php if ($next['client_editable']): ?>
                <div class="rdv-actions">
                    <a class="rdv-btn rdv-btn-sec" href="/rdv/<?= $e($next['manage_token']) ?>"><?= $icCal ?>Changer la date</a>
                </div>
                <?= $carsForm($next) ?>
                <a class="rdv-link" href="/rdv/<?= $e($next['manage_token']) ?>">Annuler ce passage</a>
                <p class="rdv-note">Modifiable jusqu'à <?= (int) $data['window_hours'] ?> h avant. Un passage annulé n'est pas décompté : vous pourrez le replanifier.</p>
            <?php else: ?>
                <p class="rdv-note">Le passage est dans moins de <?= (int) $data['window_hours'] ?> h : pour un changement, appelez-nous.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($upcoming !== []): ?>
        <section class="rdv-card" aria-label="Passages suivants">
            <span class="rdv-label">Passages suivants</span>
            <ul class="rdv-ab-list">
                <?php foreach ($upcoming as $i => $p): ?>
                    <?php $d = $local($p['start']); ?>
                    <li<?= $i >= 3 ? ' data-rdv-more hidden' : '' ?>>
                        <span class="rdv-ab-date"><small><?= $e($months[(int) $d->format('n')]) ?></small><b><?= (int) $d->format('j') ?></b></span>
                        <span class="rdv-ab-what"><b><?= $e($weekdays[(int) $d->format('w')]) ?> · <?= $e((string) $p['window']) ?></b><span><?= S::cars((int) $p['cars']) ?></span></span>
                        <?php if ($p['client_editable']): ?>
                            <details class="rdv-ab-edit">
                                <summary>Modifier</summary>
                                <div>
                                    <a class="rdv-btn rdv-btn-sec" href="/rdv/<?= $e($p['manage_token']) ?>"><?= $icCal ?>Changer la date</a>
                                    <?= $carsForm($p) ?>
                                </div>
                            </details>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (count($upcoming) > 3): ?>
                <?php $last = $local($upcoming[count($upcoming) - 1]['start']); $from = $local($upcoming[3]['start']); ?>
                <button type="button" class="rdv-link" data-rdv-show-more>Voir les <?= count($upcoming) - 3 ?> autres (<?= $e($months[(int) $from->format('n')]) ?> → <?= $e($months[(int) $last->format('n')]) ?>)</button>
            <?php endif; ?>
            <a class="rdv-btn rdv-btn-sec" href="/abonnement/<?= $e($token) ?>/agenda"><?= $icPlus ?>Ajouter toutes les dates à mon agenda</a>
        </section>
    <?php elseif ($next !== null): ?>
        <a class="rdv-btn rdv-btn-sec" href="/abonnement/<?= $e($token) ?>/agenda"><?= $icPlus ?>Ajouter à mon agenda</a>
    <?php endif; ?>

    <?php if ($ended || $balance <= (int) $s['threshold']): ?>
        <section class="rdv-card">
            <span class="rdv-label"><?= $ended ? 'Abonnement terminé' : 'Bientôt la fin' ?></span>
            <?php if ($renewAsked): ?>
                <p class="rdv-text">Votre demande de renouvellement est bien reçue : nous vous recontactons rapidement.</p>
            <?php else: ?>
                <p class="rdv-text"><?= $ended ? 'Tous vos nettoyages sont utilisés. Merci pour votre confiance !' : 'Il vous reste ' . S::cleanings(max(0, $balance)) . '.' ?> Envie de continuer ? Un clic et nous préparons la suite.</p>
                <form method="post" action="/abonnement/<?= $e($token) ?>/renouveler">
                    <?= $csrf ?>
                    <button type="submit" class="rdv-btn rdv-btn-primary" style="width:100%;">Je renouvelle mon abonnement</button>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($history !== []): ?>
        <section class="rdv-card" aria-label="Historique">
            <span class="rdv-label">Historique</span>
            <ul class="rdv-ab-hist">
                <?php foreach ($history as $h): ?>
                    <li><span><?= $e($h['date']) ?> · <?= $e($h['label']) ?></span><b class="<?= $h['delta'] === null ? 'is-off' : ($h['delta'] > 0 ? 'is-plus' : '') ?>"><?= $h['delta'] === null ? 'non décompté' : ($h['delta'] > 0 ? '+' . $h['delta'] : '−' . abs($h['delta'])) ?></b></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($data['invoice_url'] !== ''): ?>
                <a class="rdv-btn rdv-btn-sec" href="<?= $e($data['invoice_url']) ?>" target="_blank" rel="noopener"><?= $icDoc ?>Facture PDF</a>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($phone !== '' || $mail !== ''): ?>
        <div class="rdv-actions">
            <?php if ($phone !== ''): ?><a class="rdv-btn rdv-btn-sec" href="tel:<?= $e($tel) ?>"><?= $icPhone ?>Appeler</a><?php endif; ?>
            <?php if ($mail !== ''): ?><a class="rdv-btn rdv-btn-sec" href="mailto:<?= $e($mail) ?>"><?= $icMail ?>Écrire</a><?php endif; ?>
        </div>
    <?php endif; ?>
    <p class="rdv-ref">Lien personnel, sans mot de passe : ne le partagez pas.</p>
</main>
<script>
document.querySelectorAll("[data-rdv-show-more]").forEach(function (b) {
    b.addEventListener("click", function () {
        document.querySelectorAll("[data-rdv-more]").forEach(function (li) { li.hidden = false; });
        b.hidden = true;
    });
});
</script>
<?php endif; ?>
</body>
</html>
