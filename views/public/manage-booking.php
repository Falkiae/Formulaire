<?php
/**
 * Page client « Mon rendez-vous » (/rdv/{jeton}, sans compte) : le rendez-vous,
 * le lieu, les prestations ; changer la date, l'ajouter à l'agenda, annuler.
 * Passé le délai réglé avant le rendez-vous, la page invite à appeler.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$p = $data['page'] ?? null;
$eur = static function (int $c): string {
    $s = number_format(abs($c) / 100, 2, ',', ' ');
    $s = str_ends_with($s, ',00') ? substr($s, 0, -3) : $s;

    return ($c < 0 ? '−' : '') . $s . ' €';
};
$phone = trim((string) ($data['contact_phone'] ?? ''));
$tel = preg_replace('/[^0-9+]/', '', $phone);
$icon = static fn (string $d, int $size = 18): string => '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
$icPhone = $icon('<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>');
$icCal = $icon('<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>');
$icPlus = $icon('<path d="M12 5v14M5 12h14"/>');
$icPin = $icon('<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>');
$icOk = $icon('<path d="M5 12l5 5 9-10"/>');
$icBack = $icon('<path d="M15 18l-6-6 6-6"/>', 20);
$icNext = $icon('<path d="M9 18l6-6-6-6"/>', 20);

$status = $p['status'] ?? '';
$moved = $p !== null && ($data['moved_from'] ?? null) !== null && $status === 'confirmed';
[$badge, $badgeClass] = match (true) {
    $p === null => ['', ''],
    $moved => ['Nouvelle date', 'ok'],
    $p['awaiting'] => ['À planifier', 'wait'],
    $status === 'confirmed' => ['Confirmé', 'ok'],
    $status === 'in_progress' => ['En cours', 'ok'],
    $status === 'completed' => ['Terminé', 'ok'],
    $status === 'cancelled' => ['Annulé', 'off'],
    default => ['En attente', 'wait'],
};
$intro = match (true) {
    $p === null => '',
    $p['awaiting'] => 'Votre prestation est prête, il ne reste qu\'à choisir la date.',
    $status === 'cancelled' => 'Votre rendez-vous est annulé.',
    $status === 'completed' => 'Merci pour votre confiance !',
    $status === 'in_progress' => 'Votre prestation est en cours.',
    $p['workshop'] => 'On vous attend à l\'atelier. Voici votre rendez-vous.',
    default => 'Tout est prêt pour votre nettoyage. Voici votre rendez-vous.',
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Mon rendez-vous — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/rdv.css">
</head>
<body class="rdv">
<header class="rdv-top">
    <span class="rdv-logo" data-rdv-logo>Keepnew</span>
    <button type="button" class="rdv-back" data-rdv-close hidden><?= $icBack ?>Mon rendez-vous</button>
    <?php if ($phone !== ''): ?>
        <a class="rdv-phone" href="tel:<?= $e($tel) ?>"><?= $icPhone ?><?= $e($phone) ?></a>
    <?php endif; ?>
</header>

<?php if ($p === null): ?>
    <main class="rdv-main">
        <h1 class="rdv-h1">Lien introuvable</h1>
        <p class="rdv-intro">Ce lien ne correspond à aucune réservation. Vérifiez le lien reçu par e-mail, ou contactez-nous<?= $phone !== '' ? ' au ' . $e($phone) : '' ?>.</p>
    </main>
<?php else: ?>
<main class="rdv-main" data-rdv-home>
    <?php if ($moved): ?>
        <p class="rdv-flash rdv-flash-ok" role="status"><?= $icOk ?><span>C'est noté<?= $p['first_name'] !== '' ? ', ' . $e($p['first_name']) : '' ?>. Votre rendez-vous est déplacé. La confirmation part par e-mail<?= $p['workshop'] ? '' : ' et SMS' ?>.</span></p>
    <?php elseif (!empty($data['msg'])): ?>
        <p class="rdv-flash <?= $data['msg_type'] === 'ok' ? 'rdv-flash-ok' : 'rdv-flash-error' ?>" role="status"><?= $data['msg_type'] === 'ok' ? $icOk : '' ?><span><?= $e($data['msg']) ?></span></p>
    <?php endif; ?>

    <div>
        <h1 class="rdv-h1">Bonjour<?= $p['first_name'] !== '' ? ' ' . $e($p['first_name']) : '' ?>,</h1>
        <p class="rdv-intro"><?= $e($intro) ?></p>
    </div>

    <section class="rdv-when<?= $status === 'cancelled' ? ' is-off' : '' ?>" aria-label="Votre rendez-vous">
        <div class="rdv-when-head">
            <span class="rdv-label">Votre rendez-vous</span>
            <span class="rdv-badge rdv-badge-<?= $e($badgeClass) ?>"><span class="rdv-dot"></span><?= $e($badge) ?></span>
        </div>
        <?php if ($p['awaiting'] || $p['day'] === ''): ?>
            <p class="rdv-day">Date à choisir</p>
            <p class="rdv-hours">Choisissez le moment qui vous arrange, en une minute.</p>
        <?php else: ?>
            <p class="rdv-day"><?= $e($p['day']) ?></p>
            <p class="rdv-hours"><?= $e($p['hours']) ?></p>
        <?php endif; ?>
        <?php if ($p['place_line'] !== ''): ?>
            <div class="rdv-place">
                <span class="rdv-place-ic"><?= $icPin ?></span>
                <div>
                    <strong><?= $e($p['place_title']) ?></strong>
                    <span><?= $e($p['place_line']) ?></span>
                    <?php if ($p['map_url'] !== ''): ?>
                        <a href="<?= $e($p['map_url']) ?>" target="_blank" rel="noopener">Itinéraire ↗</a>
                    <?php elseif (!$p['workshop'] && $p['can_change'] && $phone !== ''): ?>
                        <a href="tel:<?= $e($tel) ?>">Changer d'adresse ? Appelez-nous</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($moved): ?>
        <p class="rdv-old">Ancienne date : <s><?= $e($data['moved_from']) ?></s></p>
    <?php endif; ?>

    <?php if ($p['can_change'] && $p['utilities'] !== null): $q = $p['utilities']; ?>
        <section class="rdv-card" aria-label="Eau et électricité">
            <?php if (empty($data['utilities_no'])): ?>
                <h2 class="rdv-h2"><?= $e($q['question']) ?></h2>
                <p class="rdv-intro"><?= $e($q['help']) ?></p>
                <form method="post" action="/rdv/<?= $e($data['token']) ?>/eau">
                    <?= $data['csrf'] ?>
                    <input type="hidden" name="reponse" value="oui">
                    <button type="submit" class="rdv-btn rdv-btn-primary" style="width:100%">Oui, j'ai les deux</button>
                </form>
                <a class="rdv-btn rdv-btn-sec" href="/rdv/<?= $e($data['token']) ?>?eau=non">Non, il me manque l'un ou l'autre</a>
            <?php elseif ($q['offer']['possible']): ?>
                <h2 class="rdv-h2">Venez plutôt à notre atelier</h2>
                <p class="rdv-intro"><?= $e($q['no']) ?></p>
                <?php if ($q['offer']['then_cents'] !== $q['offer']['now_cents']): ?>
                    <p class="rdv-intro">Prix à l'atelier : <b><?= $e(\Keepnew\Support\Money::format($q['offer']['then_cents'])) ?></b> au lieu de <?= $e(\Keepnew\Support\Money::format($q['offer']['now_cents'])) ?>.</p>
                <?php endif; ?>
                <form method="post" action="/rdv/<?= $e($data['token']) ?>/eau">
                    <?= $data['csrf'] ?>
                    <input type="hidden" name="reponse" value="atelier">
                    <button type="submit" class="rdv-btn rdv-btn-primary" style="width:100%">Passer à l'atelier</button>
                </form>
                <a class="rdv-btn rdv-btn-sec" href="/rdv/<?= $e($data['token']) ?>">Revenir en arrière</a>
            <?php else: ?>
                <h2 class="rdv-h2">Parlons-en</h2>
                <p class="rdv-intro">Sans eau ni électricité, nous ne pouvons pas nettoyer votre véhicule chez vous. Appelez-nous : nous trouvons une solution ensemble.</p>
                <?php if ($phone !== ''): ?>
                    <a class="rdv-btn rdv-btn-primary" href="tel:<?= $e($tel) ?>"><?= $e($phone) ?></a>
                <?php endif; ?>
                <a class="rdv-btn rdv-btn-sec" href="/rdv/<?= $e($data['token']) ?>">Revenir en arrière</a>
            <?php endif; ?>
        </section>
    <?php elseif ($p['can_change'] && $p['awaiting']): ?>
        <button type="button" class="rdv-btn rdv-btn-primary" data-rdv-open>Choisir ma date</button>
    <?php elseif ($p['can_change'] || $p['calendar_url'] !== ''): ?>
        <div class="rdv-actions">
            <?php if ($p['can_change']): ?>
                <button type="button" class="rdv-btn rdv-btn-sec" data-rdv-open><?= $icCal ?>Changer la date</button>
            <?php endif; ?>
            <?php if ($p['calendar_url'] !== ''): ?>
                <a class="rdv-btn rdv-btn-sec" href="<?= $e($p['calendar_url']) ?>"><?= $icPlus ?>Agenda</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (in_array($status, ['cancelled', 'completed'], true) && $p['rebook_url'] !== ''): ?>
        <a class="rdv-btn rdv-btn-primary" href="<?= $e($p['rebook_url']) ?>"><?= $status === 'completed' ? 'Reprendre le même rendez-vous' : 'Reprendre rendez-vous' ?></a>
    <?php endif; ?>

    <?php if ($p['lines'] !== []): ?>
        <section class="rdv-card" aria-label="Prestations">
            <span class="rdv-label">Prestations</span>
            <?php $isPassage = ($p['subscription_url'] ?? '') !== ''; ?>
            <?php foreach ($p['lines'] as [$label, $cents]): ?>
                <div class="rdv-line"><span><?= $e($label) ?></span><b><?= $isPassage && (int) $cents === 0 ? 'Inclus' : $e($eur((int) $cents)) ?></b></div>
            <?php endforeach; ?>
            <?php if ($isPassage && (int) $p['total_cents'] === 0): ?>
                <p class="rdv-note">Inclus dans votre abonnement prépayé : rien à régler. Un passage annulé n'est pas décompté.</p>
            <?php else: ?>
            <div class="rdv-total"><span>Total TVAC</span><strong><?= $e($eur((int) $p['total_cents'])) ?></strong></div>
            <?php if (in_array($status, ['pending', 'confirmed'], true)): ?>
                <p class="rdv-note"><?= $e($p['pay_note']) ?></p>
            <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if (!empty($p['other_dates'])): ?>
        <section class="rdv-card" aria-label="Vos autres dates">
            <span class="rdv-label">Vos autres dates</span>
            <?php foreach ($p['other_dates'] as $o): ?>
                <a class="rdv-line rdv-line-link" href="<?= $e($o['url']) ?>"><span><?= $e($o['label']) ?></span><b><?= $e($o['hour']) ?> ›</b></a>
            <?php endforeach; ?>
            <p class="rdv-note">Touchez une date pour la changer ou l'annuler : les autres ne bougent pas. Pour tout arrêter, <?= $phone !== '' ? 'appelez-nous au ' . $e($phone) : 'contactez-nous' ?>.</p>
        </section>
    <?php endif; ?>

    <?php if ($p['tips'] !== []): ?>
        <section class="rdv-tips" aria-label="Conseils de préparation">
            <span class="rdv-label"><?= $p['workshop'] ? 'Avant votre visite' : 'Avant notre passage' ?></span>
            <?php foreach ($p['tips'] as $group): ?>
                <?php if ($group['title'] !== ''): ?>
                    <p class="rdv-tips-group"><?= $e($group['title']) ?></p>
                <?php endif; ?>
                <ul>
                    <?php foreach ($group['tips'] as $tip): ?>
                        <li><span aria-hidden="true">✦</span><span><?= $e($tip) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if (!$p['can_change'] && in_array($status, ['pending', 'confirmed'], true)): ?>
        <section class="rdv-card">
            <span class="rdv-label">Un changement ?</span>
            <p class="rdv-text">Le rendez-vous est trop proche pour être modifié en ligne. Appelez-nous, on trouve une solution.</p>
            <?php if ($phone !== ''): ?>
                <a class="rdv-btn rdv-btn-sec" href="tel:<?= $e($tel) ?>"><?= $icPhone ?>Appeler le <?= $e($phone) ?></a>
            <?php elseif (!empty($data['contact_email'])): ?>
                <a class="rdv-btn rdv-btn-sec" href="mailto:<?= $e($data['contact_email']) ?>">Nous écrire</a>
            <?php endif; ?>
            <?php if (!empty($data['terms_url'])): ?>
                <p class="rdv-note">Une annulation tardive peut être facturée, voir nos <a href="<?= $e($data['terms_url']) ?>" target="_blank" rel="noopener">conditions générales</a>.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($p['can_change']): ?>
        <button type="button" class="rdv-link" data-rdv-cancel>Annuler mon rendez-vous</button>
    <?php endif; ?>

    <?php if (($p['subscription_url'] ?? '') !== ''): ?>
        <a class="rdv-btn rdv-btn-sec" href="<?= $e($p['subscription_url']) ?>">Mon abonnement : solde et passages</a>
    <?php endif; ?>
    <p class="rdv-ref">Réservation <?= $e($p['reference']) ?></p>
</main>

<?php if ($p['can_change'] && $p['job_id'] !== null && $p['utilities'] === null): ?>
<section class="rdv-main rdv-change" data-rdv-change hidden
         data-token="<?= $e($data['token']) ?>" data-job-id="<?= (int) $p['job_id'] ?>"
         data-current="<?= $e($p['current_date']) ?>" data-month="<?= $e($p['current_month']) ?>"
         data-workshop="<?= $p['workshop'] ? '1' : '0' ?>">
    <h1 class="rdv-h1 rdv-h1-sm"><?= $p['awaiting'] ? 'Choisir la date' : 'Choisir une autre date' ?></h1>
    <?php if ($p['current'] !== '' && !$p['awaiting']): ?>
        <p class="rdv-intro">Actuellement : <b><?= $e($p['current']) ?></b></p>
    <?php endif; ?>
    <div class="rdv-month">
        <button type="button" class="rdv-round" data-rdv-prev aria-label="Mois précédent"><?= $icBack ?></button>
        <span data-rdv-month-label></span>
        <button type="button" class="rdv-round" data-rdv-next aria-label="Mois suivant"><?= $icNext ?></button>
    </div>
    <div class="rdv-cal" data-rdv-cal role="group"></div>
    <div data-rdv-slots aria-live="polite"></div>

    <form method="post" action="/rdv/<?= $e($data['token']) ?>/replanifier" class="rdv-bar" data-rdv-form>
        <?= $data['csrf'] ?>
        <input type="hidden" name="job_id" value="<?= (int) $p['job_id'] ?>">
        <input type="hidden" name="date" data-rdv-date>
        <input type="hidden" name="time" data-rdv-time>
        <div class="rdv-bar-text">
            <?php if ($p['current'] !== '' && !$p['awaiting']): ?>
                <span class="rdv-bar-old">Avant : <s><?= $e($p['current']) ?></s></span>
            <?php endif; ?>
            <span class="rdv-bar-new" data-rdv-new>Choisissez un jour, puis une heure.</span>
        </div>
        <button type="submit" class="rdv-btn rdv-btn-primary" data-rdv-submit disabled><?= $p['awaiting'] ? 'Confirmer ce rendez-vous' : 'Confirmer la nouvelle date' ?></button>
    </form>
</section>

<div class="rdv-sheet-backdrop" data-rdv-sheet hidden>
    <form method="post" action="/rdv/<?= $e($data['token']) ?>/annuler" class="rdv-sheet" role="dialog" aria-modal="true" aria-labelledby="rdv-cancel-title">
        <?= $data['csrf'] ?>
        <span class="rdv-grip" aria-hidden="true"></span>
        <h2 id="rdv-cancel-title" class="rdv-h2"><?= $p['day'] !== '' && !$p['awaiting'] ? 'Annuler le rendez-vous du ' . $e(mb_strtolower(preg_replace('/^(Aujourd\'hui|Demain), /u', '', $p['day']))) . ' ?' : 'Annuler cette réservation ?' ?></h2>
        <p class="rdv-text">Un autre moment vous arrangerait mieux ? Vous pouvez simplement <button type="button" class="rdv-inline" data-rdv-switch>changer la date</button>, sans frais.</p>
        <label class="rdv-field">Une raison ? (facultatif)
            <select name="raison">
                <option value="">Choisir…</option>
                <option>J'ai un empêchement</option>
                <option>Je n'en ai plus besoin</option>
                <option>J'ai trouvé une autre solution</option>
                <option>Le prix</option>
                <option>Autre</option>
            </select>
        </label>
        <button type="submit" class="rdv-btn rdv-btn-danger">Oui, annuler</button>
        <button type="button" class="rdv-link rdv-link-strong" data-rdv-keep>Non, garder mon rendez-vous</button>
    </form>
</div>
<script src="/assets/manage-booking.js"></script>
<?php endif; ?>
<?php endif; ?>
</body>
</html>
