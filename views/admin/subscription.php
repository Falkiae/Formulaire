<?php
/**
 * Vue : fiche abonnement — solde, passages, historique du solde, paiement,
 * messages au client et actions de l'équipe.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Booking\SeriesService;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

$s = $data['s'];
$sub = $s['sub'];
$canEdit = !empty($data['can_edit']);
$active = $sub['status'] !== 'cancelled';
$balance = (int) $s['balance'];
$credited = max(1, (int) $s['credited']);
$usedPct = max(0, min(100, (int) round(100 * (int) $s['used'] / $credited)));
$plannedPct = max(0, min(100 - $usedPct, (int) round(100 * min((int) $s['planned_cars'], $balance) / $credited)));
$fmtDay = static function (string $ymd): string {
    $d = new \DateTimeImmutable($ymd);

    return DateFmt::long($d, $d->format('Y') !== date('Y'));
};
$fmtUtc = static function (?string $utc): string {
    if ($utc === null) {
        return '';
    }
    $d = Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC'));

    return $d->format('j/m');
};
$eur = static fn (int $c): string => number_format($c / 100, 2, ',', ' ') . ' €';
$cars = static fn (int $n): string => $n . ' voiture' . ($n > 1 ? 's' : '');
$rhythm = SubscriptionService::rhythmLabel((string) $sub['rhythm'], SubscriptionService::anchorOf($sub, $s['next']['start'] ?? null));
$window = SeriesService::hour((string) $sub['arrival_from']) . ' – ' . SeriesService::hour((string) $sub['arrival_to']);
[$stLabel, $stClass] = match (true) {
    $sub['status'] === 'cancelled' => ['Arrêté', 'kn-st-off'],
    $sub['status'] === 'finished' => ['Terminé', 'kn-st-done'],
    $balance <= (int) $s['threshold'] => ['Bientôt épuisé', 'kn-st-wait'],
    default => ['En cours', 'kn-st-plan'],
};
$events = [
    'subscription_welcome' => 'Bienvenue et espace client',
    'subscription_usage' => 'Décompte après passage',
    'subscription_low' => '« Bientôt la fin »',
    'subscription_ended' => 'Abonnement épuisé',
    'subscription_updated' => 'Nouvelles dates de passage',
    'appointment_reminder' => 'Rappel avant passage',
    'booking_confirmed' => 'Passage confirmé',
    'booking_rescheduled' => 'Date changée',
    'booking_cancelled' => 'Passage annulé',
];
$ledgerKinds = ['purchase' => 'Achat', 'reprise' => 'Reprise de l\'ancien outil', 'adjustment' => 'Correction', 'passage' => 'Passage'];
$techName = $s['technician'] !== null ? trim($s['technician']['first_name'] . ' ' . mb_substr((string) $s['technician']['last_name'], 0, 1) . '.') : '';
$today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
$lastStart = null;
foreach ($s['passages'] as $p) {
    if ($p['start'] !== null && $p['status'] !== 'cancelled') {
        $lastStart = $p['start'];
    }
}
$nextFirst = $lastStart !== null ? Clock::toDisplay($lastStart)->modify('+1 month')->format('Y-m-d') : $today;
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($s['customer_name']) ?> — Abonnement — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap kn-ab">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <a class="kn-cf-back" href="/admin/abonnements">‹ Abonnements</a>
        <header class="kn-ab-head">
            <div>
                <p class="kn-ab-tags">
                    <span class="kn-st <?= $stClass ?>"><?= $e($stLabel) ?></span>
                    <?php if ($sub['kind'] === 'reprise'): ?><span class="kn-cl-tag">Repris de l'ancien outil</span><?php endif; ?>
                    <?php if (!empty($data['muted'])): ?><span class="kn-ntf-chip">Client non prévenu</span><?php endif; ?>
                    <?php if ($sub['renewal_requested_at'] !== null && $sub['renewed_to_id'] === null): ?><span class="kn-st kn-st-late">Le client veut renouveler</span><?php endif; ?>
                </p>
                <h1>Abonnement <?= (int) $sub['total_cleanings'] ?> nettoyages</h1>
                <p class="kn-cl-sub">
                    <a href="/admin/client/<?= (int) $sub['customer_id'] ?>"><?= $e($s['customer_name']) ?></a>
                    · <?= $e((string) $sub['label']) ?>
                    · depuis le <?= $e($fmtDay((string) $sub['start_date'])) ?>
                    · <?= $sub['limit_date'] !== null ? 'jusqu\'au ' . $e($fmtDay((string) $sub['limit_date'])) : 'sans date de fin' ?>
                </p>
            </div>
            <?php if ($canEdit && $active): ?>
                <div class="kn-ab-actions">
                    <details class="kn-ab-pop">
                        <summary class="kn-btn kn-btn-ghost">Corriger le solde</summary>
                        <form method="post" action="/admin/abonnement/<?= (int) $sub['id'] ?>/solde" class="kn-ab-popbox">
                            <?= $data['csrf'] ?>
                            <p class="kn-ab-pophead">Corriger le solde</p>
                            <div class="kn-ab-inline">
                                <select name="sens" aria-label="Ajouter ou retirer">
                                    <option value="plus">Ajouter</option>
                                    <option value="moins">Retirer</option>
                                </select>
                                <input type="number" name="nombre" min="1" max="999" value="1" required aria-label="Nombre de nettoyages">
                                <span>nettoyage(s)</span>
                            </div>
                            <label class="kn-field">
                                <span>Raison (gardée dans l'historique)</span>
                                <input type="text" name="raison" maxlength="255" required placeholder="Geste commercial, erreur de saisie…">
                            </label>
                            <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Enregistrer</button>
                        </form>
                    </details>
                    <a class="kn-btn kn-btn-ghost" href="/admin/abonnements/nouveau?renouveler=<?= (int) $sub['id'] ?>">Renouveler</a>
                    <details class="kn-ab-pop">
                        <summary class="kn-btn kn-btn-primary">+ Planifier des passages</summary>
                        <form method="post" action="/admin/abonnement/<?= (int) $sub['id'] ?>/passages" class="kn-ab-popbox kn-ab-popbox-wide">
                            <?= $data['csrf'] ?>
                            <p class="kn-ab-pophead">Planifier des passages</p>
                            <p class="kn-muted">Il reste <b><?= (int) $s['to_plan'] ?></b> nettoyage<?= $s['to_plan'] > 1 ? 's' : '' ?> sans date.</p>
                            <div class="kn-ab-grid2">
                                <label class="kn-field"><span>Premier passage</span><input type="date" name="premiere" value="<?= $e($nextFirst) ?>" required></label>
                                <label class="kn-field"><span>Nombre de passages</span><input type="number" name="nombre" min="1" max="60" value="<?= max(1, (int) ceil((int) $s['to_plan'] / max(1, (int) $sub['cars_per_passage']))) ?>"></label>
                                <label class="kn-field"><span>Voitures par passage</span><input type="number" name="voitures" min="1" max="50" value="<?= (int) $sub['cars_per_passage'] ?>"></label>
                                <label class="kn-field"><span>Fréquence</span>
                                    <select name="rythme">
                                        <?php foreach (SubscriptionService::rhythmOptions((string) $sub['rhythm']) as $k => $l): ?>
                                            <option value="<?= $e($k) ?>"<?= $k === $sub['rhythm'] ? ' selected' : '' ?>><?= $e($l) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label class="kn-field"><span>Technicien</span>
                                    <select name="technicien">
                                        <option value="0">Le premier libre</option>
                                        <?php foreach ($data['technicians'] as $t): ?>
                                            <option value="<?= $t['id'] ?>"<?= (int) $sub['technician_id'] === $t['id'] ? ' selected' : '' ?>><?= $e($t['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>
                            <p class="kn-muted kn-mt-sm">Arrivée <?= $e($window) ?>. Si le technicien n'est pas libre, un autre est choisi, ou le jour suivant.</p>
                            <?php if (!empty($data['asks_utilities'])): ?>
                                <label class="kn-check"><input type="checkbox" name="utilities" value="yes" required> <span>Le client fournit l'eau et l'électricité sur place</span></label>
                            <?php endif; ?>
                            <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Ajouter au planning</button>
                        </form>
                    </details>
                </div>
            <?php endif; ?>
        </header>

        <div class="kn-cf-grid">
            <div class="kn-cf-side">
                <section class="kn-ab-balance" aria-label="Solde">
                    <div class="kn-ab-balance-top">
                        <p><b><?= $balance ?></b> nettoyage<?= $balance > 1 ? 's' : '' ?> restant<?= $balance > 1 ? 's' : '' ?></p>
                        <p class="kn-ab-balance-detail">
                            <?= (int) $s['purchased'] ?> <?= $sub['kind'] === 'reprise' ? 'repris' : 'achetés' ?><?= $s['bonus'] > 0 ? ' + ' . (int) $s['bonus'] . ' offert' . ($s['bonus'] > 1 ? 's' : '') : '' ?>
                            · <?= (int) $s['used'] ?> utilisé<?= $s['used'] > 1 ? 's' : '' ?>
                            · <?= (int) min($s['planned_cars'], $balance) ?> déjà planifié<?= $s['planned_cars'] > 1 ? 's' : '' ?>
                            <?php if ((int) $s['to_plan'] > 0): ?> · <b><?= (int) $s['to_plan'] ?> à planifier</b><?php elseif ($balance > 0): ?> (tout le reste est planifié)<?php endif; ?>
                        </p>
                    </div>
                    <div class="kn-ab-meter" aria-hidden="true">
                        <i class="is-used" style="width: <?= $usedPct ?>%"></i><i class="is-planned" style="width: <?= $plannedPct ?>%"></i>
                    </div>
                    <p class="kn-ab-legend"><span class="is-used">Utilisés</span><span class="is-planned">Planifiés</span><span>Libres</span></p>
                    <?php if ((int) $s['over_planned'] > 0): ?>
                        <p class="kn-ab-warn"><?= $e($cars((int) $s['over_planned'])) ?> prévue<?= $s['over_planned'] > 1 ? 's' : '' ?> au-delà du solde : elle<?= $s['over_planned'] > 1 ? 's' : '' ?> ser<?= $s['over_planned'] > 1 ? 'ont' : 'a' ?> facturée<?= $s['over_planned'] > 1 ? 's' : '' ?> au prix normal.</p>
                    <?php endif; ?>
                </section>

                <section class="kn-cf-card" id="passages">
                    <div class="kn-cf-card-head">
                        <div>
                            <h2>Passages</h2>
                            <p class="kn-ab-rhythm"><?= $e($rhythm) ?> · arrivée <?= $e($window) ?> · <?= $e($cars((int) $sub['cars_per_passage'])) ?><?= $techName !== '' ? ' · ' . $e($techName) : '' ?></p>
                        </div>
                        <?php if ($canEdit && $active && !empty($data['can_change'])): ?>
                            <a class="kn-btn kn-btn-ghost kn-btn-sm kn-ab-change" href="/admin/abonnement/<?= (int) $sub['id'] ?>/modifier"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16zM13.5 6.5l4 4"/></svg>Modifier les passages</a>
                        <?php endif; ?>
                    </div>
                    <?php if ($s['passages'] === []): ?>
                        <p class="kn-muted">Aucun passage pour l'instant.</p>
                    <?php else: ?>
                        <div class="kn-ab-pass" role="table" aria-label="Passages">
                            <div class="kn-ab-pass-row kn-jl-th" role="row">
                                <span role="columnheader">Date</span>
                                <span role="columnheader">Technicien</span>
                                <span role="columnheader">Voitures</span>
                                <span role="columnheader">Statut</span>
                            </div>
                            <?php foreach (array_reverse($s['passages']) as $p): ?>
                                <?php
                                $done = $p['status'] === 'completed';
                                $cancel = $p['status'] === 'cancelled';
                                [$pl, $pc] = match (true) {
                                    $done => ['Réalisé', 'kn-st-done'],
                                    $cancel => [$p['debited'] > 0 ? 'Annulé (décompté)' : 'Annulé à temps', 'kn-st-off'],
                                    $p['start'] === null => ['Date à choisir', 'kn-st-wait'],
                                    in_array($p['status'], ['en_route', 'in_progress'], true) => ['En cours', 'kn-st-live'],
                                    default => ['Planifié', 'kn-st-plan'],
                                };
                                ?>
                                <div class="kn-ab-pass-row<?= $cancel ? ' is-cancelled' : '' ?>" role="row">
                                    <span role="cell"><a href="/admin/job/<?= (int) $p['job_id'] ?>"><b><?= $e($p['start'] !== null ? ucfirst($p['short_date']) : 'Sans date') ?></b></a><?php if ($p['window'] !== '' && $p['start'] !== null): ?> <small><?= $e($p['window']) ?></small><?php endif; ?></span>
                                    <span role="cell"><?= $e($p['technician'] !== '' ? $p['technician'] : '—') ?></span>
                                    <span role="cell">
                                        <?php if ($done): ?>
                                            <?= $e($p['debited'] . ' faite' . ($p['debited'] > 1 ? 's' : '')) ?><?php if ($p['extra_cents'] > 0): ?> <small>+ hors abonnement <?= $e($eur($p['extra_cents'])) ?></small><?php endif; ?>
                                        <?php elseif ($cancel): ?>
                                            <?= $p['debited'] > 0 ? (int) $p['debited'] : '0' ?>
                                        <?php elseif ($canEdit): ?>
                                            <form method="post" action="/admin/abonnement/<?= (int) $sub['id'] ?>/passage/<?= (int) $p['booking_id'] ?>/voitures" class="kn-ab-cars">
                                                <?= $data['csrf'] ?>
                                                <input type="number" name="voitures" min="1" max="50" value="<?= (int) $p['cars'] ?>" aria-label="Voitures prévues">
                                                <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">OK</button>
                                            </form>
                                        <?php else: ?>
                                            <?= $e($p['cars'] . ' prévue' . ($p['cars'] > 1 ? 's' : '')) ?>
                                        <?php endif; ?>
                                    </span>
                                    <span role="cell"><span class="kn-st <?= $pc ?>"><?= $e($pl) ?></span></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="kn-muted kn-mt-sm">Pour changer une date ou un technicien, ouvrez le passage (ou glissez-le dans le Planning). Un passage annulé à temps n'est pas décompté.</p>
                    <?php endif; ?>
                </section>
            </div>

            <aside class="kn-cf-side">
                <section class="kn-cf-card">
                    <h2>Historique du solde</h2>
                    <?php
                    // Solde après chaque mouvement (le registre est du plus récent au plus ancien).
                    $after = [];
                    $run = 0;
                    foreach (array_reverse($s['ledger']) as $l) {
                        $run += (int) $l['delta'];
                        $after[(int) $l['id']] = $run;
                    }
                    ?>
                    <ul class="kn-ab-ledger">
                        <?php foreach ($s['ledger'] as $l): ?>
                            <?php $d = (int) $l['delta']; ?>
                            <li>
                                <span>
                                    <b><?= $e($l['kind'] === 'passage' ? 'Passage du ' . $fmtUtc((string) $l['created_at']) : ((string) ($l['note'] ?? '') !== '' && $l['kind'] !== 'adjustment' ? (string) $l['note'] : ($ledgerKinds[$l['kind']] ?? $l['kind']))) ?></b>
                                    <small><?= $e(implode(' · ', array_filter([
                                        $l['kind'] === 'adjustment' ? '« ' . $l['note'] . ' »' : ($l['kind'] === 'passage' ? (string) ($l['note'] ?? '') : ''),
                                        (string) ($l['user_name'] ?? ''),
                                        Clock::toDisplay(new \DateTimeImmutable($l['created_at'] . ' UTC'))->format('d/m/Y'),
                                    ]))) ?></small>
                                </span>
                                <span class="kn-ab-delta<?= $d < 0 ? ' is-neg' : '' ?>"><?= $d > 0 ? '+' . $d : '−' . abs($d) ?> → <?= (int) $after[(int) $l['id']] ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>

                <section class="kn-cf-card">
                    <h2>Paiement</h2>
                    <?php if ($s['invoice'] !== null): ?>
                        <?php $inv = $s['invoice']; ?>
                        <p><b><?= $e($inv['number'] !== null ? (string) $inv['number'] : 'Brouillon de facture') ?></b> · <?= $e($eur((int) $inv['total_cents'])) ?></p>
                        <p><a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/factures/<?= (int) $inv['id'] ?><?= $inv['status'] === 'draft' ? '/brouillon' : '' ?>"><?= $inv['status'] === 'draft' ? 'Relire et émettre' : 'Voir la facture' ?></a></p>
                    <?php elseif ($sub['kind'] === 'reprise'): ?>
                        <p class="kn-muted">Payé hors plateforme (abonnement repris).</p>
                    <?php else: ?>
                        <p class="kn-muted">Pas de facture liée.</p>
                    <?php endif; ?>
                    <p class="kn-muted kn-mt-sm">Les passages sont à 0 € ; les voitures au-delà du solde sont facturées au prix normal.</p>
                </section>

                <section class="kn-cf-card" id="messages">
                    <h2>Messages au client</h2>
                    <?php if ($canEdit && $active && !empty($data['can_mute'])) {
                        $nsAction = '/admin/abonnement/' . (int) $sub['id'] . '/notifications';
                        $nsMuted = !empty($data['muted']);
                        $nsOn = 'Rappels, changements de date, décompte.';
                        $nsOff = 'Coupées pour tout l\'abonnement : ni rappel, ni changement de date.';
                        $csrf = $data['csrf'];
                        include __DIR__ . '/_notify_switch.php';
                    } ?>
                    <?php if ($data['messages'] === []): ?>
                        <p class="kn-muted">Aucun message pour l'instant.</p>
                    <?php else: ?>
                        <ul class="kn-ab-ledger">
                            <?php foreach ($data['messages'] as $m): ?>
                                <?php $when = $m['sent_at'] ?? $m['scheduled_at'] ?? $m['created_at']; ?>
                                <li>
                                    <span><b><?= $e($events[$m['event_key']] ?? $m['event_key']) ?></b> <small><?= $m['channel'] === 'sms' ? 'SMS' : 'E-mail' ?><?= $m['status'] === 'queued' ? ' · prévu' : ($m['status'] === 'failed' ? ' · échec' : ($m['status'] === 'skipped' ? ' · pas envoyé' : '')) ?></small></span>
                                    <span class="kn-muted"><?= $e($fmtUtc((string) $when)) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <p class="kn-muted kn-mt-sm">« Bientôt la fin » part une fois, quand il reste <?= (int) $s['threshold'] ?> nettoyages.</p>
                    <?php if ($sub['manage_token'] !== null && $active): ?>
                        <p class="kn-mt-sm"><a href="/abonnement/<?= $e((string) $sub['manage_token']) ?>" target="_blank" rel="noopener">Voir l'espace du client ›</a></p>
                    <?php endif; ?>
                </section>

                <?php if ($canEdit && $active): ?>
                    <form method="post" action="/admin/abonnement/<?= (int) $sub['id'] ?>/arreter" class="kn-cf-card"
                          onsubmit="return confirm('Arrêter cet abonnement ? Les passages à venir seront annulés.');">
                        <?= $data['csrf'] ?>
                        <h2>Arrêter l'abonnement</h2>
                        <p class="kn-muted">Annule les passages à venir. Le solde et l'historique restent visibles.</p>
                        <button type="submit" class="kn-btn kn-btn-danger kn-btn-sm">Arrêter l'abonnement</button>
                    </form>
                <?php endif; ?>
            </aside>
        </div>
    </main>
</body>
</html>
