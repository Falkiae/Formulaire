<?php
/**
 * Contenu de la fiche prestation (partagé) : rendu en page complète par
 * views/admin/job.php (`$data['as_page']`), ou en fragment (fetch) par le
 * panneau coulissant du planning (public/assets/admin-job-panel.js).
 *
 * En-tête : qui, quand, où ; UNE action principale (l'étape suivante),
 * « Déplacer », et le reste (annuler, revenir en arrière…) dans « ⋯ ».
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Admin\FinanceService;
use Keepnew\Customer\BillingProfile;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;
use Keepnew\Tech\Ui;

$j = $data['job'];
$eur = static fn (int $c): string => number_format($c / 100, 2, ',', ' ');
$isException = in_array($j['status'], ['cancelled', 'no_show'], true);
$jobId = (int) $j['id'];
$customerName = trim($j['first_name'] . ' ' . $j['last_name']);
$techName = $j['tech_first'] ? TechColor::shortName((string) $j['tech_first'], (string) $j['tech_last']) : null;
$tint = TechColor::of($j['technician_id'] !== null ? (int) $j['technician_id'] : null);

$startLocal = $j['scheduled_start'] !== null ? Clock::toDisplay(new \DateTimeImmutable((string) $j['scheduled_start'] . ' UTC')) : null;
$endLocal = $j['scheduled_end'] !== null ? Clock::toDisplay(new \DateTimeImmutable((string) $j['scheduled_end'] . ' UTC')) : null;
$place = $j['mode'] === 'workshop' ? 'à l\'atelier' : trim((string) ($j['city'] ?? '')) . ', à domicile';
$whenLine = $startLocal !== null
    ? ucfirst(DateFmt::long($startLocal, $startLocal->format('Y') !== Clock::toDisplay(Clock::nowUtc())->format('Y'))) . ', ' . $startLocal->format('G:i') . ($endLocal !== null ? ' – ' . $endLocal->format('G:i') : '')
    : 'Date à fixer';
$late = $j['status'] === 'scheduled' && $j['scheduled_start'] !== null && $j['scheduled_start'] < Clock::nowUtc()->format('Y-m-d H:i:s');

// L'étape suivante, seule action mise en avant.
$next = match ($j['status']) {
    'scheduled' => $late ? ['completed', 'Marquer terminée'] : ['en_route', 'Marquer en route'],
    'en_route' => ['in_progress', 'Marquer commencée'],
    'in_progress' => ['completed', 'Marquer terminée'],
    default => null,
};
$reviewSentAt = $data['review_sent_at'] ?? null;
$multiJob = (int) ($data['booking_job_count'] ?? 1) > 1;
$modeLabel = $j['mode'] === 'onsite' ? 'à domicile' : 'en atelier';

// Étapes : Réservée → Planifiée → En route → En cours → Terminée.
$steps = ['booked' => 'Réservée', 'scheduled' => 'Planifiée', 'en_route' => 'En route', 'in_progress' => 'En cours', 'completed' => 'Terminée'];
$reached = match ($j['status']) {
    'unscheduled' => 0,
    'scheduled' => 1,
    'en_route' => 2,
    'in_progress' => 3,
    'completed' => 4,
    default => -1,
};
$statusForm = static function (string $status, string $label, string $class = 'kn-jf-menu-item', string $confirm = '') use ($data, $jobId, $e): string {
    return '<form method="post" action="/admin/job/' . $jobId . '/statut"' . ($confirm !== '' ? ' onsubmit="return confirm(\'' . $e($confirm) . '\');"' : '') . '>'
        . $data['csrf'] . '<input type="hidden" name="status" value="' . $e($status) . '">'
        . '<button type="submit" class="' . $class . '">' . $e($label) . '</button></form>';
};
$stats = $data['customer_stats'] ?? ['since' => null, 'done' => 0];
$bill = $data['bill'];
$billSummary = BillingProfile::summary($bill);
// Bloc « Facturer à » repliable sans JavaScript (le panneau est chargé en
// fetch : ses scripts en ligne ne s'exécuteraient pas). Il s'ouvre aussi tout
// seul quand « Sur facture » est choisi.
$billAlways = $data['always_invoice'] ?? null;
$billBlock = static function (string $id) use ($bill, $billSummary, $billAlways, $e): string {
    ob_start();
    $fieldClass = 'kn-bill-f';
    $billId = $id;
    ?>
    <div class="kn-jf-bill">
        <div class="kn-jf-bill-head">
            <span><span class="kn-muted">Facturer à :</span> <?= $e($billSummary) ?></span>
            <label class="kn-jf-bill-toggle"><input type="checkbox" class="kn-visually-hidden"> Modifier</label>
        </div>
        <div class="kn-jf-bill-body">
            <?php include dirname(__DIR__, 2) . '/_billing_fields.php'; ?>
        </div>
    </div>
    <?php
    return (string) ob_get_clean();
};
$pay = $data['payment'] ?? null;
$passage = $data['passage'] ?? null;
$series = $data['series'] ?? null;
$followers = (int) ($series['following'] ?? 0);
$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';
$isPaid = $pay !== null && $pay['status'] === 'paid';
$hasEmail = trim((string) ($j['email'] ?? '')) !== '';
$totalDue = (int) ($j['booking_total_cents'] ?? 0);
$amountValue = number_format(((int) ($pay['amount_cents'] ?? $totalDue)) / 100, 2, ',', '');
// Choix du mode de paiement (clôture et « Noter le paiement »).
$methodRadios = static function (string $name, ?string $checked, bool $withNone) use ($e): string {
    $html = '';
    foreach (FinanceService::RECORD_METHODS as $m => $label) {
        $html .= '<label class="kn-jf-pm"><input type="radio" name="' . $name . '" value="' . $e($m) . '"' . ($m === $checked ? ' checked' : '') . '> ' . $e($label) . '</label>';
    }
    if ($withNone) {
        $html .= '<label class="kn-jf-pm"><input type="radio" name="' . $name . '" value="none"' . ($checked === null ? ' checked' : '') . '> Pas encore</label>';
    }

    return $html;
};
$phoneHref = preg_replace('/[^\d+]/', '', (string) ($j['phone'] ?? ''));
?>
<div class="kn-job-panel<?= !empty($data['as_page']) ? ' is-page' : '' ?>" data-job-id="<?= $jobId ?>">
    <header class="kn-jf-head">
        <div class="kn-jf-id">
            <p class="kn-jf-ref"><?= $e($j['reference']) ?> · créée le <?= $e(DateFmt::utc((string) $j['booking_created_at'], false)) ?></p>
            <?php if ($passage !== null): ?><p class="kn-jf-ref"><a class="kn-cl-tag" href="/admin/abonnement/<?= (int) $passage['id'] ?>">Abonnement · solde <?= (int) $passage['balance'] ?></a></p><?php endif; ?>
            <?php if ($series !== null): ?><p class="kn-jf-ref"><a class="kn-rec" href="/admin/serie/<?= (int) $series['id'] ?>" title="<?= $e(ucfirst($series['rhythm'])) ?>">↻ Récurrent<?= $series['position'] > 0 ? ' · ' . (int) $series['position'] . ($series['endless'] ? 'ᵉ rendez-vous' : ' sur ' . (int) $series['total']) : '' ?></a></p><?php endif; ?>
            <h2 class="kn-jf-name"><?= $e($customerName) ?></h2>
            <?php if (!empty($data['muted'])): ?><p class="kn-jf-ref"><a class="kn-ntf-chip" href="#kn-messages">Client non prévenu</a></p><?php endif; ?>
            <p class="kn-jf-when">
                <strong><?= $e($whenLine) ?></strong>
                <span>· <?= $e(ucfirst($place)) ?></span>
                <?php if ($techName !== null): ?><span>· <?= $e($techName) ?></span><?php endif; ?>
            </p>
        </div>
        <div class="kn-jf-actions">
            <?php if ($j['status'] === 'unscheduled'): ?>
                <button type="button" class="kn-btn kn-btn-primary" id="kn-open-resched">Planifier</button>
            <?php else: ?>
                <?php if (in_array($j['status'], ['scheduled', 'en_route'], true)): ?>
                    <button type="button" class="kn-btn kn-btn-ghost" id="kn-open-resched">Déplacer</button>
                <?php endif; ?>
                <?php if ($next !== null && $next[0] === 'completed'): ?>
                    <details class="kn-jf-finish">
                        <summary class="kn-btn kn-btn-primary">Marquer terminée</summary>
                        <form method="post" action="/admin/job/<?= $jobId ?>/terminer" class="kn-jf-finish-pop" data-kn-nav>
                            <?= $data['csrf'] ?>
                            <?php if ($passage !== null): ?>
                                <label class="kn-jf-amount">
                                    <span>Voitures nettoyées</span>
                                    <span><input type="number" name="cars" min="0" max="50" value="<?= (int) $passage['planned'] ?>" style="width:5em;"></span>
                                </label>
                                <p class="kn-muted" style="margin:0;">Solde de l'abonnement : <b><?= (int) $passage['balance'] ?></b>. Les voitures au-delà sont facturées au prix normal (<?= $e($eur((int) round($passage['unit_ht'] * 1.21))) ?> € TVAC).</p>
                                <fieldset>
                                    <legend>Voitures en plus du solde : payées par</legend>
                                    <div class="kn-jf-pms"><?= $methodRadios('method', null, true) ?></div>
                                </fieldset>
                                <?php $_cash = ['choices' => $data['cash_holders'] ?? [], 'selected' => isset($j['technician_id']) ? (int) $j['technician_id'] : null]; include dirname(__DIR__) . '/_cash_holder.php'; ?>
                                <p class="kn-jf-note"><?= !empty($data['muted']) ? 'Le client n\'est pas prévenu.' : 'Le client reçoit son décompte par e-mail.' ?> Pas de facture si tout est inclus.</p>
                                <button type="submit" class="kn-btn kn-btn-primary kn-btn-full">Terminer le passage</button>
                            <?php else: ?>
                            <?php if ($isPaid): ?>
                                <p class="kn-muted" style="margin:0;">Déjà payée : <?= $e($eur((int) $pay['amount_cents'])) ?> €.</p>
                            <?php else: ?>
                                <fieldset>
                                    <legend>Le client a payé par</legend>
                                    <div class="kn-jf-pms"><?= $methodRadios('method', $pay['method'] ?? null, true) ?></div>
                                </fieldset>
                                <?php $_cash = ['choices' => $data['cash_holders'] ?? [], 'selected' => isset($j['technician_id']) ? (int) $j['technician_id'] : null]; include dirname(__DIR__) . '/_cash_holder.php'; ?>
                                <label class="kn-jf-amount">
                                    <span>Montant</span>
                                    <span><input type="text" name="amount" inputmode="decimal" value="<?= $e($amountValue) ?>"> €</span>
                                </label>
                            <?php endif; ?>
                            <?= $billBlock('kn-finish-bill') ?>
                            <p class="kn-jf-note"><?php if ($billAlways !== null): ?><?= $e($billAlways) ?> : toujours une facture complète, même pour un petit montant. Un brouillon à relire avant l'envoi.<?php else: ?>Particulier sous <?= $e(\Keepnew\Support\Money::format((int) ($data['ticket_max'] ?? 25000))) ?> : le ticket TVA part tout de suite par e-mail. Entreprise, facture demandée, « Sur facture » ou montant plus élevé : un brouillon de facture à relire avant l'envoi.<?php endif; ?></p>
                            <button type="submit" class="kn-btn kn-btn-primary kn-btn-full">Terminer la prestation</button>
                            <?php endif; ?>
                        </form>
                    </details>
                <?php elseif ($next !== null): ?>
                    <?= $statusForm($next[0], $next[1], 'kn-btn kn-btn-primary') ?>
                <?php elseif ($j['status'] === 'completed' && $reviewSentAt === null && ($data['satisfaction'] ?? null) === null): ?>
                    <form method="post" action="/admin/job/<?= $jobId ?>/demande-avis" onsubmit="return confirm('Envoyer la demande d\'avis à <?= $e($customerName) ?> ?');">
                        <?= $data['csrf'] ?>
                        <button type="submit" class="kn-btn kn-btn-primary">Demander un avis</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
            <details class="kn-jf-more">
                <summary class="kn-btn kn-btn-ghost" aria-label="Plus d'actions" title="Plus d'actions">⋯</summary>
                <div class="kn-jf-menu" role="menu">
                    <?php if ($j['status'] !== 'unscheduled'): ?>
                        <p class="kn-jf-menu-label">Changer le statut</p>
                        <?php foreach (['scheduled' => 'Planifiée', 'en_route' => 'En route', 'in_progress' => 'En cours', 'completed' => 'Terminée', 'no_show' => 'Client absent'] as $k => $label): ?>
                            <?php if ($k !== $j['status'] && ($next === null || $k !== $next[0])): ?>
                                <?= $statusForm($k, $label) ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php if ($j['status'] === 'completed' && $reviewSentAt !== null && ($data['satisfaction'] ?? null) === null): ?>
                        <p class="kn-jf-menu-note">Demande d'avis envoyée le <?= $e(DateFmt::utc((string) $reviewSentAt, false)) ?>.</p>
                    <?php endif; ?>
                    <?php if (!$isException && $j['status'] !== 'completed'): ?>
                        <hr>
                        <?php if ($multiJob): ?>
                            <?= $statusForm('cancelled', 'Annuler ce rendez-vous (' . $modeLabel . ')', 'kn-jf-menu-item is-danger', 'Annuler le rendez-vous ' . $modeLabel . ' ? L\'autre rendez-vous de cette commande n\'est pas affecté. Le client n\'est pas prévenu.') ?>
                        <?php endif; ?>
                        <a class="kn-jf-menu-item is-danger" href="/admin/annuler/prestation/<?= $jobId ?>" data-ask><?= Ui::icon('calendar-x', 18) ?>Annuler la prestation</a>
                    <?php elseif ($isAdmin): ?>
                        <hr>
                    <?php endif; ?>
                    <?php if ($isAdmin): ?>
                        <a class="kn-jf-menu-item is-danger" href="/admin/supprimer/prestation/<?= $jobId ?>" data-ask><?= Ui::icon('trash', 18) ?>Supprimer définitivement</a>
                    <?php endif; ?>
                </div>
            </details>
            <button type="button" class="kn-job-panel-close" aria-label="Fermer">✕</button>
        </div>
    </header>

    <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
    <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>
    <?php if (!empty($series['changed'])): ?>
        <div class="kn-alert kn-alert-warning kn-scope-apply">
            <p><b>Ce rendez-vous diffère du reste de la série</b> (prestations, prix ou adresse). Les autres dates ne bougent pas.</p>
            <form method="post" action="/admin/job/<?= $jobId ?>/serie-appliquer">
                <?= $data['csrf'] ?>
                <?php if ($hasEmail && empty($data['muted'])): ?><label class="kn-check" style="margin:0;"><input type="checkbox" name="send_email" value="1" checked> Prévenir le client</label><?php endif; ?>
                <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Appliquer aussi <?= $followers > 1 ? 'aux ' . $followers . ' suivants' : 'au suivant' ?></button>
            </form>
        </div>
    <?php endif; ?>
    <?php if ($isException && !($j['status'] === 'no_show' && ($data['utilities']['status'] ?? '') === 'missing')): ?>
        <p class="kn-alert"><?= $j['status'] === 'cancelled' ? 'Prestation annulée.' : 'Le client était absent.' ?></p>
    <?php elseif ($late): ?>
        <p class="kn-alert">L'heure est passée : marquez la prestation terminée (ou client absent dans « ⋯ »).</p>
    <?php endif; ?>

    <?php if (!$isException): ?>
        <ol class="kn-jf-steps" aria-label="Avancement">
            <?php $i = 0; foreach ($steps as $label): ?>
                <li class="<?= $i < $reached || ($i === $reached && $i === 4) ? 'is-done' : ($i === $reached ? 'is-now' : '') ?>"<?= $i === $reached ? ' aria-current="step"' : '' ?>>
                    <span aria-hidden="true"><?= $i < $reached || ($i === $reached && $i === 4) ? '✓' : $i + 1 ?></span><?= $e($label) ?>
                </li>
            <?php $i++; endforeach; ?>
        </ol>
    <?php endif; ?>
    <?php include __DIR__ . '/_utilities.php'; ?>

    <div class="kn-jf-cols">
    <aside class="kn-jf-side">
        <?php if (($data['satisfaction'] ?? null) !== null) { $sat = $data['satisfaction']; include __DIR__ . '/_satisfaction.php'; } ?>
        <section class="kn-card kn-jf-card">
            <div class="kn-jf-card-head"><h3>Client</h3><a href="/admin/client/<?= (int) $j['customer_id'] ?>">Fiche client ›</a></div>
            <p class="kn-jf-big"><?= $e($customerName) ?></p>
            <?php if (!empty($j['phone'])): ?><p class="kn-jf-line"><?= $e($j['phone']) ?></p><?php endif; ?>
            <?php if (!empty($j['email'])): ?><p class="kn-jf-line kn-jf-wrap"><?= $e($j['email']) ?></p><?php endif; ?>
            <?php if ($stats['since'] !== null): ?>
                <p class="kn-jf-muted">Client depuis <?= $e(substr((string) $stats['since'], 0, 4)) ?> · <?= (int) $stats['done'] ?> prestation<?= (int) $stats['done'] > 1 ? 's' : '' ?> faite<?= (int) $stats['done'] > 1 ? 's' : '' ?></p>
            <?php endif; ?>
            <div class="kn-jf-contact">
                <?php if ($phoneHref !== ''): ?>
                    <a class="kn-btn kn-btn-ghost kn-btn-sm" href="tel:<?= $e($phoneHref) ?>">Appeler</a>
                    <a class="kn-btn kn-btn-ghost kn-btn-sm" href="sms:<?= $e($phoneHref) ?>">SMS</a>
                <?php endif; ?>
                <?php if (!empty($j['email'])): ?><a class="kn-btn kn-btn-ghost kn-btn-sm" href="mailto:<?= $e($j['email']) ?>">E-mail</a><?php endif; ?>
            </div>
            <?php if (!empty($j['email_status'])): ?>
                <p class="kn-alert kn-alert-error" role="status" style="margin:10px 0 0;">
                    Cette adresse e-mail ne reçoit plus nos messages
                    (<?= $e(['hard_bounce' => 'rebond définitif', 'invalid' => 'adresse invalide', 'blocked' => 'bloquée', 'spam' => 'signalé comme spam'][$j['email_status']] ?? $j['email_status']) ?>) :
                    ni confirmation ni rappel par e-mail. Vérifiez-la avec le client.
                </p>
            <?php endif; ?>
        </section>

        <section class="kn-card kn-jf-card">
            <div class="kn-jf-card-head"><h3><?= $j['mode'] === 'onsite' ? 'Adresse' : 'Lieu' ?></h3></div>
            <?php if ($j['mode'] === 'onsite'): ?>
                <p class="kn-jf-line"><?= $e(trim(($j['street'] ?? '') . ' ' . ($j['number'] ?? ''))) ?></p>
                <p class="kn-jf-line"><?= $e(trim(($j['postal_code'] ?? '') . ' ' . ($j['city'] ?? ''))) ?></p>
                <?php if (!empty($j['access_notes'])): ?><p class="kn-jf-muted"><?= $e($j['access_notes']) ?></p><?php endif; ?>
                <?php if ($j['lat'] !== null && $j['lng'] !== null): ?>
                    <div class="kn-job-map" id="kn-job-map" data-lat="<?= $e((string) $j['lat']) ?>" data-lng="<?= $e((string) $j['lng']) ?>"></div>
                <?php endif; ?>
                <p style="margin:8px 0 0;"><a href="https://www.google.com/maps/dir/?api=1&amp;destination=<?= $e(rawurlencode(trim(($j['street'] ?? '') . ' ' . ($j['number'] ?? '') . ', ' . ($j['postal_code'] ?? '') . ' ' . ($j['city'] ?? '') . ', Belgique'))) ?>" target="_blank" rel="noopener">Itinéraire ›</a></p>
            <?php else: ?>
                <p class="kn-jf-line">Le client dépose et reprend son véhicule à l'atelier.</p>
            <?php endif; ?>
        </section>

        <?php if ($j['status'] !== 'unscheduled' && !$isException): ?>
            <section class="kn-card kn-jf-card">
                <div class="kn-jf-card-head"><h3>Technicien</h3></div>
                <?php if ($techName !== null): ?>
                    <p class="kn-jf-tech">
                        <span class="kn-plan-avatar" style="background: <?= $e($tint['bg']) ?>; color: <?= $e($tint['fg']) ?>" aria-hidden="true"><?= $e(TechColor::initials((string) $j['tech_first'], (string) $j['tech_last'])) ?></span>
                        <span><strong><?= $e($techName) ?></strong>
                        <small><?= (int) ($data['tech_day_count'] ?? 0) === 0 ? 'Pas d\'autre prestation ce jour' : (int) $data['tech_day_count'] . ' autre' . ((int) $data['tech_day_count'] > 1 ? 's' : '') . ' prestation' . ((int) $data['tech_day_count'] > 1 ? 's' : '') . ' ce jour' ?></small></span>
                    </p>
                <?php else: ?>
                    <p class="kn-jf-muted">Pas encore de technicien.</p>
                <?php endif; ?>
                <?php if (in_array($j['status'], ['scheduled', 'en_route'], true)): ?>
                    <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-open-resched><?= $techName !== null ? 'Changer de technicien' : 'Choisir un technicien' ?></button>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </aside>

    <div class="kn-jf-main">
    <section class="kn-card kn-jf-card" id="kn-resched-panel"<?= !empty($data['muted']) ? ' data-muted' : '' ?> hidden>
        <div class="kn-jf-card-head"><h3><?= $j['status'] === 'unscheduled' ? 'Choisir une date' : 'Déplacer le rendez-vous' ?></h3></div>
            <p class="kn-muted">Seuls les créneaux réellement libres (horaires, congés et rendez-vous déjà posés pris en compte) sont proposés.</p>

            <div class="kn-mode-toggle" role="radiogroup" aria-label="Mode recherché">
                <label class="kn-check">
                    <input type="radio" name="kn-resched-target-mode" value="onsite" <?= $j['mode'] === 'onsite' ? 'checked' : '' ?>>
                    Domicile
                </label>
                <label class="kn-check">
                    <input type="radio" name="kn-resched-target-mode" value="workshop" <?= $j['mode'] === 'workshop' ? 'checked' : '' ?>>
                    Atelier
                </label>
                <?php if (count($data['customer_addresses']) > 1): ?>
                    <select id="kn-resched-address-select" class="kn-field" aria-label="Adresse d'intervention" style="display:<?= $j['mode'] === 'onsite' ? '' : 'none' ?>;">
                        <?php foreach ($data['customer_addresses'] as $a): ?>
                            <option value="<?= (int) $a['id'] ?>" <?= (int) ($j['address_id'] ?? 0) === (int) $a['id'] ? 'selected' : '' ?>>
                                <?= $e(trim((($a['label'] ?? '') !== '' ? $a['label'] . ' · ' : '') . ($a['street'] ?? '') . ' ' . ($a['number'] ?? '') . ', ' . ($a['postal_code'] ?? '') . ' ' . ($a['city'] ?? ''))) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>

            <?php
            // À domicile, un véhicule : pas de créneau avant « Oui ».
            $ut = $data['utilities'] ?? ['needed' => false];
            $utAsk = !empty($ut['needed']) && $ut['status'] !== 'yes';
            $utHere = $j['mode'] === 'onsite';
            $utOffer = $ut['offer'] ?? null;
            ?>
            <?php if ($utAsk): ?>
                <div data-util-date hidden
                     data-home="<?= $utHere ? '1' : '0' ?>"
                     data-possible="<?= $utHere && !empty($utOffer['possible']) ? '1' : '0' ?>"
                     data-text="<?= $e($utHere ? (!empty($utOffer['possible'])
                         ? ((int) $utOffer['then_cents'] !== (int) $utOffer['now_cents']
                             ? 'À l\'atelier de Visé, ce nettoyage coûte ' . \Keepnew\Support\Money::format((int) $utOffer['then_cents']) . ' au lieu de ' . \Keepnew\Support\Money::format((int) $utOffer['now_cents']) . '.'
                             : 'À l\'atelier de Visé, le prix reste le même.')
                         : (string) ($utOffer['reason'] ?? '')) : '') ?>"
                     data-cancel="/admin/annuler/prestation/<?= (int) $j['id'] ?>">
                    <?php $uaName = ''; $uaTitle = 'À domicile, le client peut-il fournir l\'eau et l\'électricité ?'; $uaValue = null; include dirname(__DIR__) . '/_utilities_ask.php'; ?>
                    <p class="kn-util-wait" data-util-wait>Les créneaux à domicile s'affichent après « Oui ».</p>
                </div>
            <?php endif; ?>
            <p class="kn-util-note" data-util-note hidden></p>

            <div class="kn-resched-picker" id="kn-resched-picker" data-month="<?= $j['scheduled_start'] !== null ? $e(\Keepnew\Support\Clock::format(new \DateTimeImmutable((string) $j['scheduled_start'], new \DateTimeZone('UTC')), 'Y-m')) : '' ?>" data-job-id="<?= (int) $j['id'] ?>" data-current-tech="<?= (int) ($j['technician_id'] ?? 0) ?>" data-current-mode="<?= $e($j['mode']) ?>" data-default-address-id="<?= (int) ($data['customer_addresses'][0]['id'] ?? 0) ?>"<?= !empty($data['autoopen_schedule']) ? ' data-autoopen="1"' : '' ?>>
                <div class="kn-resched-cal">
                    <div class="kn-resched-cal-head">
                        <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" id="kn-resched-prev">←</button>
                        <span id="kn-resched-month"></span>
                        <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" id="kn-resched-next">→</button>
                    </div>
                    <div class="kn-resched-cal-grid" id="kn-resched-cal-grid"></div>
                </div>
                <div class="kn-resched-slots">
                    <label class="kn-check">
                        <input type="checkbox" id="kn-resched-only-current">
                        Ne montrer que les disponibilités de <?= $j['tech_first'] ? $e($j['tech_first']) : 'ce technicien' ?>
                    </label>
                    <div id="kn-resched-slot-list"></div>
                    <?php if ($followers > 0): ?>
                        <fieldset class="kn-scope">
                            <legend>Appliquer à</legend>
                            <label><input type="radio" name="scope" value="one" form="kn-resched-form" checked><span><b>Ce rendez-vous seulement</b><small>Les autres dates ne bougent pas.</small></span></label>
                            <label><input type="radio" name="scope" value="following" form="kn-resched-form"><span><b>Celui-ci et les suivants</b><small><?= $followers > 1 ? 'Les ' . $followers . ' suivants prennent' : 'Le suivant prend' ?> le même jour, la même heure et le même technicien.</small></span></label>
                        </fieldset>
                    <?php endif; ?>
                    <button type="button" class="kn-btn kn-btn-primary kn-btn-full" id="kn-resched-confirm" style="margin-top:10px;" disabled>Confirmer la replanification</button>
                </div>
            </div>

            <form method="post" action="/admin/job/<?= (int) $j['id'] ?>/planifier" id="kn-resched-form">
                <?= $data['csrf'] ?>
                <input type="hidden" name="ajax" value="1">
                <input type="hidden" name="scheduled_start" id="kn-resched-start">
                <input type="hidden" name="technician_id" id="kn-resched-tech">
                <input type="hidden" name="mode" id="kn-resched-mode-input" value="<?= $e($j['mode']) ?>">
                <input type="hidden" name="bay_id" id="kn-resched-bay-input" value="<?= (int) ($j['bay_id'] ?? 0) ?>">
                <input type="hidden" name="utilities" id="kn-resched-utilities" value="">
                <input type="hidden" name="workshop_price" id="kn-resched-workshop-price" value="">
                <input type="hidden" name="address_id" id="kn-resched-address-input" value="<?= (int) ($j['address_id'] ?? 0) ?>">
            </form>
    </section>

    <?php if (!empty($data['link'])): $lk = $data['link']; ?>
    <section class="kn-card kn-jf-card kn-link-card">
        <div class="kn-jf-card-head"><h3>Lien pour que le client choisisse sa date</h3></div>
        <?php if ($lk['sent_at'] === null): ?>
            <p class="kn-muted" style="margin:0 0 10px;">Pas encore envoyé. Le client ouvre le formulaire directement sur le choix du jour et de l'heure, avec ses prestations déjà prêtes.</p>
        <?php else: ?>
            <p style="margin:0 0 4px;"><span class="kn-badge kn-badge-late">En attente du client</span> lien envoyé le <?= $e(\Keepnew\Support\DateFmt::utc((string) $lk['sent_at'])) ?></p>
            <p class="kn-muted" style="margin:0 0 10px;">
                <?php if ($lk['reminded_at'] !== null): ?>
                    Relance envoyée le <?= $e(\Keepnew\Support\DateFmt::utc((string) $lk['reminded_at'])) ?>.
                <?php elseif ($lk['reminder_due'] !== null): ?>
                    Relance automatique par e-mail le <?= $e(\Keepnew\Support\DateFmt::utc((string) $lk['reminder_due'])) ?> si aucune date n'est choisie.
                <?php else: ?>
                    Relance automatique désactivée (Notifications).
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <form method="post" action="/admin/job/<?= (int) $j['id'] ?>/lien" class="kn-row" style="align-items:center;gap:12px;flex-wrap:wrap;">
            <?= $data['csrf'] ?>
            <label class="kn-check" style="margin:0;"><input type="checkbox" name="channels[]" value="email" <?= ($j['email'] ?? '') !== '' ? 'checked' : 'disabled' ?>> Par e-mail<?= ($j['email'] ?? '') === '' ? ' (pas d\'e-mail)' : '' ?></label>
            <label class="kn-check" style="margin:0;"><input type="checkbox" name="channels[]" value="sms" <?= ($j['phone'] ?? '') === '' ? 'disabled' : '' ?>> Par SMS<?= ($j['phone'] ?? '') === '' ? ' (pas de numéro)' : '' ?></label>
            <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm"><?= $lk['sent_at'] === null ? 'Envoyer le lien' : 'Renvoyer le lien' ?></button>
        </form>
        <?php if (!empty($data['muted'])): ?><p class="kn-muted" style="font-size:.85rem;margin:6px 0 0;">Envoyer le lien réactive les notifications de ce rendez-vous.</p><?php endif; ?>
        <div class="kn-row" style="margin-top:10px;gap:8px;align-items:center;">
            <input type="text" readonly value="<?= $e($lk['url']) ?>" aria-label="Lien de prise de rendez-vous" style="flex:1 1 240px;min-width:0;font-size:.85rem;">
            <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-copy="<?= $e($lk['url']) ?>">Copier le lien</button>
        </div>
        <p class="kn-muted" style="font-size:.85rem;margin:6px 0 0;">À coller dans WhatsApp, Messenger ou un e-mail personnel. Vous pouvez aussi fixer la date vous-même avec « Planifier », en haut.</p>
    </section>
    <?php endif; ?>

    <?php
    $bk = $data['booking'] ?? null;
    $block = $data['edit_block'] ?? null;   // null = commande retouchable
    $jobId = (int) $j['id'];
    // Saisie en euros : les montants restent en centimes en base, la conversion
    // se fait côté serveur (JobController::cents).
    $euroInput = static fn (int $cents): string => number_format($cents / 100, 2, '.', '');

    // TOUT s'affiche et se saisit en TVAC : c'est le prix client, celui auquel
    // l'admin réfléchit. Le stockage reste en HT (facturation UBL), la
    // conversion se fait des deux côtés — ici pour l'affichage,
    // JobController::tvacToHtCents() à l'enregistrement.
    $vatBp = (int) ($bk['vat_rate_bp'] ?? 2100);
    $tvac = static fn (int $htCents): int => \Keepnew\Support\Money::addVat($htCents, $vatBp);
    ?>
    <section class="kn-card kn-jf-card<?= $block === null ? ' kn-jf-editable' : '' ?>">
        <div class="kn-jf-card-head">
            <h3>Prestations</h3>
            <?php if ($block === null): ?>
                <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-edit-toggle aria-expanded="false"><span class="kn-jf-ro">Modifier</span><span class="kn-jf-ed">Terminer</span></button>
            <?php endif; ?>
        </div>

        <?php if ($block !== null): ?>
            <p class="kn-alert"><?= $e($block) ?></p>
        <?php endif; ?>

        <div class="kn-table-wrap">
            <table class="kn-table">
                <thead>
                    <tr><th>Prestation</th><th style="width:78px;">Qté</th><th style="width:120px;">P.U. TVAC</th><th class="kn-num">Total</th><?php if ($block === null): ?><th class="kn-jf-ed"></th><?php endif; ?></tr>
                </thead>
                <tbody>
                <?php foreach ($data['items'] as $it): ?>
                    <tr>
                        <?php if ($block !== null): ?>
                            <td><?= $e($it['label_snapshot']) ?></td>
                            <td><?= (int) $it['quantity'] ?></td>
                            <td><?= $e($eur($tvac((int) $it['unit_price_cents']))) ?></td>
                        <?php else: ?>
                            <td>
                                <?= $e($it['label_snapshot']) ?>
                                <?php if ($it['service_id'] === null): ?>
                                    <span class="kn-badge">sur mesure</span>
                                <?php endif; ?>
                                <?php if (count($it['sizes']) > 1 || ($it['sizes'] !== [] && $it['variant_id'] === null)): ?>
                                    <form method="post" action="/admin/job/<?= $jobId ?>/ligne/<?= (int) $it['id'] ?>/taille" class="kn-jf-ed kn-jf-size">
                                        <?= $data['csrf'] ?>
                                        <select name="variant_id" aria-label="Taille de « <?= $e($it['label_snapshot']) ?> »">
                                            <?php if ($it['variant_id'] === null): ?><option value="" selected disabled>Choisir la taille…</option><?php endif; ?>
                                            <?php foreach ($it['sizes'] as $sz): ?>
                                                <option value="<?= (int) $sz['id'] ?>"<?= (int) $sz['id'] === (int) $it['variant_id'] ? ' selected' : '' ?>><?= $e($sz['label']) ?> — <?= $e($eur($tvac((int) $sz['price']))) ?> €</option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Changer la taille</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="kn-jf-ro"><?= (int) $it['quantity'] ?></span>
                                <input class="kn-jf-ed" form="kn-line-<?= (int) $it['id'] ?>" type="number" name="quantity" min="1" aria-label="Quantité"
                                       value="<?= (int) $it['quantity'] ?>" style="width:64px;">
                            </td>
                            <td>
                                <span class="kn-jf-ro"><?= $e($eur($tvac((int) $it['unit_price_cents']))) ?> €</span>
                                <input class="kn-jf-ed" form="kn-line-<?= (int) $it['id'] ?>" type="text" name="price" inputmode="decimal"
                                       value="<?= $e($euroInput($tvac((int) $it['unit_price_cents']))) ?>" style="width:104px;" aria-label="Prix en euros TVAC">
                            </td>
                        <?php endif; ?>
                        <td class="kn-num"><?= $e($eur($tvac((int) $it['line_total_cents']))) ?> €</td>
                        <?php if ($block === null): ?>
                        <td class="kn-jf-ed">
                                <form method="post" id="kn-line-<?= (int) $it['id'] ?>"
                                      action="/admin/job/<?= $jobId ?>/ligne/<?= (int) $it['id'] ?>" style="display:inline;">
                                    <?= $data['csrf'] ?>
                                    <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Enregistrer</button>
                                </form>
                                <form method="post" action="/admin/job/<?= $jobId ?>/ligne/<?= (int) $it['id'] ?>/supprimer"
                                      style="display:inline;" onsubmit="return confirm('Retirer cette prestation de la commande ?');">
                                    <?= $data['csrf'] ?>
                                    <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Retirer</button>
                                </form>
                        </td>
                        <?php endif; ?>
                    </tr>

                    <?php if ($it['extras'] !== [] || ($block === null && $it['attachable_extras'] !== [])): ?>
                        <tr<?= $it['extras'] === [] ? ' class="kn-jf-ed"' : '' ?>>
                            <td colspan="5" style="padding-top:0;">
                                <?php foreach ($it['extras'] as $ex): ?>
                                    <span class="kn-badge" style="margin-right:6px;">
                                        + <?= $e($ex['label_snapshot']) ?> · <?= $e($eur($tvac((int) $ex['unit_price_cents']))) ?> €
                                        <?php if ((int) $ex['unit_duration_min'] > 0): ?>· <?= (int) $ex['unit_duration_min'] ?> min<?php endif; ?>
                                        <?php if ($block === null): ?>
                                            <form method="post" class="kn-jf-ed" style="display:inline;"
                                                  action="/admin/job/<?= $jobId ?>/ligne/<?= (int) $it['id'] ?>/extra/<?= (int) $ex['id'] ?>/supprimer">
                                                <?= $data['csrf'] ?>
                                                <button type="submit" class="kn-btn-inline-x" aria-label="Retirer l'extra <?= $e($ex['label_snapshot']) ?>">✕</button>
                                            </form>
                                        <?php endif; ?>
                                    </span>
                                <?php endforeach; ?>
                                <?php if ($it['extras'] === []): ?><span class="kn-muted kn-jf-ed" style="font-size:.8rem;">Aucun extra.</span><?php endif; ?>

                                <?php if ($block === null && $it['attachable_extras'] !== []): ?>
                                    <form method="post" action="/admin/job/<?= $jobId ?>/ligne/<?= (int) $it['id'] ?>/extra" class="kn-jf-ed"
                                          style="display:inline-flex;gap:6px;align-items:center;margin-top:6px;">
                                        <?= $data['csrf'] ?>
                                        <select name="extra_id" aria-label="Extra à ajouter">
                                            <?php foreach ($it['attachable_extras'] as $ax): ?>
                                                <option value="<?= (int) $ax['extra_id'] ?>">
                                                    <?= $e($ax['label']) ?> — <?= $e($eur($tvac((int) $ax['eff_price_cents']))) ?> €
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">+ Extra</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($data['items'] === []): ?>
                    <tr><td colspan="5" class="kn-muted">Aucune prestation.</td></tr>
                <?php endif; ?>
                </tbody>
                <?php if ($bk !== null): ?>
                    <?php
                    // Pied de tableau entièrement en TVAC. La remise affichée est
                    // DÉDUITE du total (sous-total + déplacement − total) plutôt
                    // que convertie séparément : la colonne s'additionne alors
                    // exactement, sans le centime d'écart qu'introduirait un
                    // arrondi de TVA sur chaque poste.
                    // Somme des lignes telles qu'affichées (TVAC ligne par ligne).
                    $subtotalTvac = array_sum(array_map(static fn (array $it): int => $tvac((int) $it['line_total_cents']), $data['items']));
                    $travelTvac = $tvac((int) $bk['travel_surcharge_cents']);
                    $totalTvac = (int) $bk['total_cents'];
                    $discountTvac = max(0, $subtotalTvac + $travelTvac - $totalTvac);
                    ?>
                    <tfoot>
                        <tr><td colspan="3">Sous-total TVAC</td><td class="kn-num"><?= $e($eur($subtotalTvac)) ?> €</td><?= $block === null ? '<td class="kn-jf-ed"></td>' : '' ?></tr>
                        <?php if ($discountTvac > 0): ?>
                            <tr><td colspan="3">Remise</td><td class="kn-num">− <?= $e($eur($discountTvac)) ?> €</td><?= $block === null ? '<td class="kn-jf-ed"></td>' : '' ?></tr>
                        <?php endif; ?>
                        <?php if ($travelTvac > 0): ?>
                            <tr><td colspan="3">Déplacement</td><td class="kn-num"><?= $e($eur($travelTvac)) ?> €</td><?= $block === null ? '<td class="kn-jf-ed"></td>' : '' ?></tr>
                        <?php endif; ?>
                        <tr><td colspan="3"><strong>Total à payer</strong></td><td class="kn-num"><strong><?= $e($eur($totalTvac)) ?> €</strong></td><?= $block === null ? '<td class="kn-jf-ed"></td>' : '' ?></tr>
                        <tr><td colspan="3" class="kn-muted">dont TVA <?= $e(number_format(((int) $bk['vat_rate_bp']) / 100, 0)) ?> %</td><td class="kn-num kn-muted"><?= $e($eur((int) $bk['vat_cents'])) ?> €</td><?= $block === null ? '<td class="kn-jf-ed"></td>' : '' ?></tr>
                    </tfoot>
                <?php endif; ?>
            </table>
        </div>
        <?php if (!$isException): ?>
            <?php
            $payLabels = ['qr' => 'par QR code', 'cash' => 'en cash', 'transfer' => 'par virement', 'invoice' => 'sur facture', 'bancontact' => 'par Bancontact', 'card' => 'par carte', 'online' => 'en ligne'];
            $inv = $data['invoice'] ?? null;
            ?>
            <div class="kn-jf-money" id="paiement">
                <div class="kn-jf-money-row">
                    <strong>Paiement</strong>
                    <?php if ($pay !== null): ?>
                        <?php
                        $payState = match ($pay['status']) {
                            'paid' => ['payé', 'kn-st-done'],
                            'pending' => [match ($pay['method']) { 'invoice' => 'sur facture, en attente', 'transfer' => 'virement attendu', default => 'pas encore payé' }, 'kn-st-todo'],
                            'refunded' => ['remboursé', 'kn-st-off'],
                            default => [(string) $pay['status'], 'kn-st-off'],
                        };
                        // Cash : qui a l'argent (suivi du cash).
                        $heldBy = $pay['method'] === 'cash' && $pay['status'] === 'paid' && ($data['cash_holders'] ?? []) !== []
                            ? ((int) ($pay['cash_technician_id'] ?? 0) === 0 ? ', à la caisse du bureau' : (isset($data['cash_holders'][(int) $pay['cash_technician_id']]) ? ', chez ' . $data['cash_holders'][(int) $pay['cash_technician_id']] : ''))
                            : '';
                        ?>
                        <span><?= $e($eur((int) $pay['amount_cents'])) ?> € <?= $e(($payLabels[$pay['method']] ?? (string) $pay['method']) . $heldBy) ?></span>
                        <span class="kn-st <?= $payState[1] ?>"><?= $e($payState[0]) ?></span>
                        <?php if (!empty($data['can_fix_payment']) && in_array($pay['status'], ['paid', 'pending'], true)): ?>
                            <button type="button" class="kn-linkbtn" data-payfix-open="/admin/job/<?= $jobId ?>/paiement/corriger">Corriger le paiement</button>
                        <?php endif; ?>
                        <?php if (($data['payment_trace'] ?? '') !== ''): ?><span class="kn-pf-trace"><?= $e($data['payment_trace']) ?></span><?php endif; ?>
                    <?php else: ?>
                        <span class="kn-muted">Pas encore noté</span>
                    <?php endif; ?>
                </div>
                <?php if ($pay !== null && $pay['status'] === 'pending'): ?>
                    <form method="post" action="/admin/job/<?= $jobId ?>/paiement" class="kn-jf-money-form">
                        <?= $data['csrf'] ?>
                        <input type="hidden" name="received" value="1">
                        <input type="hidden" name="amount" value="<?= $e($amountValue) ?>">
                        <label>Reçu par
                            <select name="method">
                                <?php foreach (FinanceService::MARK_METHODS as $m => $label): ?>
                                    <option value="<?= $e($m) ?>"<?= $m === 'transfer' ? ' selected' : '' ?>><?= $e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <?php $_cash = ['choices' => $data['cash_holders'] ?? [], 'selected' => null]; include dirname(__DIR__) . '/_cash_holder.php'; ?>
                        <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Marquer payé</button>
                    </form>
                <?php elseif ($pay === null): ?>
                    <details class="kn-jf-money-more">
                        <summary>Noter le paiement</summary>
                        <form method="post" action="/admin/job/<?= $jobId ?>/paiement" class="kn-jf-money-form is-stack">
                            <?= $data['csrf'] ?>
                            <div class="kn-jf-pms"><?= $methodRadios('method', null, false) ?></div>
                            <?php $_cash = ['choices' => $data['cash_holders'] ?? [], 'selected' => isset($j['technician_id']) ? (int) $j['technician_id'] : null]; include dirname(__DIR__) . '/_cash_holder.php'; ?>
                            <label class="kn-jf-amount"><span>Montant</span><span><input type="text" name="amount" inputmode="decimal" value="<?= $e($amountValue) ?>"> €</span></label>
                            <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Enregistrer le paiement</button>
                        </form>
                    </details>
                <?php endif; ?>

                <?php if ($inv !== null && !empty($inv['bill_name'])): ?>
                    <div class="kn-jf-money-row">
                        <strong>Facturé à</strong>
                        <span><?= $e((string) $inv['bill_name']) ?><?= !empty($inv['bill_vat']) ? ' · TVA ' . $e(BillingProfile::formatVat((string) $inv['bill_vat'])) : '' ?><?= !empty($inv['bill_address']) ? ' · ' . $e(str_replace("\n", ', ', (string) $inv['bill_address'])) : '' ?></span>
                    </div>
                <?php elseif ($inv === null || $inv['status'] === 'draft'): ?>
                    <form method="post" action="/admin/job/<?= $jobId ?>/facturation" class="kn-jf-money-bill">
                        <?= $data['csrf'] ?>
                        <?= $billBlock('kn-money-bill') ?>
                        <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm kn-jf-bill-save">Enregistrer</button>
                    </form>
                <?php endif; ?>
                <div class="kn-jf-money-row">
                    <strong>Facture</strong>
                    <?php if ($inv !== null && $inv['status'] === 'draft'): ?>
                        <span class="kn-jf-draft">Brouillon · <?= $e($eur((int) $inv['total_cents'])) ?> € · pas encore émis</span>
                        <a class="kn-btn kn-btn-primary kn-btn-sm" href="/admin/factures/<?= (int) $inv['id'] ?>/brouillon">Relire et émettre</a>
                    <?php elseif ($inv !== null): ?>
                        <a href="/admin/factures/<?= (int) $inv['id'] ?>" target="_blank" rel="noopener"><?= $e((string) $inv['number']) ?></a>
                        <?php
                        $viaAcc = (int) ($inv['client_via_accountable'] ?? 0) === 1;
                        $accLine = '';
                        if ((int) ($inv['to_accountable'] ?? 0) === 1) {
                            $accLine = $inv['accountable_sent_at'] !== null
                                ? 'transmise à Accountable le ' . DateFmt::eu((string) $inv['accountable_sent_at'])
                                : ($inv['accountable_error'] !== null ? 'envoi à Accountable en échec, nouvel essai automatique' : 'en route vers Accountable');
                        }
                        ?>
                        <span class="kn-muted"><?= $inv['invoice_type'] === 'simplified' ? 'ticket' : 'facture complète' ?> · <?= $viaAcc
                            ? $e($accLine) . ' · à envoyer au client depuis Accountable'
                            : ($inv['emailed_at'] !== null ? 'envoyée le ' . $e(DateFmt::eu((string) $inv['emailed_at'])) : 'pas encore envoyée') . ($accLine !== '' ? ' · ' . $e($accLine) : '') ?></span>
                        <?php if ($hasEmail && !$viaAcc): ?>
                            <form method="post" action="/admin/job/<?= $jobId ?>/facture" class="kn-jf-inline">
                                <?= $data['csrf'] ?>
                                <input type="hidden" name="resend" value="1">
                                <button type="submit" class="kn-linkbtn"><?= $inv['emailed_at'] !== null ? 'Renvoyer par e-mail' : 'Envoyer par e-mail' ?></button>
                            </form>
                        <?php endif; ?>
                    <?php elseif (($j['booking_status'] ?? '') === 'completed'): ?>
                        <span class="kn-muted">Pas encore préparée</span>
                        <form method="post" action="/admin/job/<?= $jobId ?>/facture" class="kn-jf-inline" data-kn-nav>
                            <?= $data['csrf'] ?>
                            <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Préparer la facture</button>
                        </form>
                    <?php else: ?>
                        <span class="kn-muted">Préparée quand la prestation est terminée</span>
                    <?php endif; ?>
                </div>
                <?php if ($inv !== null && $inv['status'] !== 'draft'): ?>
                    <details class="kn-jf-money-more kn-jf-credit">
                        <summary>Corriger la facture</summary>
                        <form method="post" action="/admin/job/<?= $jobId ?>/note-de-credit" class="kn-jf-money-form is-stack" data-kn-nav
                              onsubmit="return confirm('Annuler la facture <?= $e((string) $inv['number']) ?> par une note de crédit ? <?= (int) ($inv['client_via_accountable'] ?? 0) === 1 ? 'Elle partira vers Accountable.' : 'Elle sera envoyée au client.' ?>');">
                            <?= $data['csrf'] ?>
                            <p class="kn-jf-credit-help">Une facture émise ne se modifie pas : elle est annulée par une <b>note de crédit</b> (série NC, envoyée au client), puis la facture corrigée est préparée en brouillon, à relire avant de l'émettre.</p>
                            <label class="kn-jf-credit-reason">
                                <span>Motif <span class="kn-muted">(imprimé sur la note de crédit)</span></span>
                                <input type="text" name="reason" maxlength="250" placeholder="Ex. Erreur de n° de TVA">
                            </label>
                            <?= $billBlock('kn-credit-bill') ?>
                            <label class="kn-jf-check">
                                <input type="checkbox" name="reissue" value="1" checked>
                                <span>Préparer tout de suite la facture corrigée (brouillon à relire)</span>
                            </label>
                            <p class="kn-jf-credit-help kn-muted">Un prix ou une prestation à changer ? Décochez : les prestations redeviennent modifiables, puis « Préparer la facture ».</p>
                            <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Annuler par une note de crédit</button>
                        </form>
                    </details>
                <?php endif; ?>
                <?php foreach ($data['credit_notes'] ?? [] as $nc): ?>
                    <div class="kn-jf-money-row kn-jf-credit-row">
                        <strong>Note de crédit</strong>
                        <a href="/admin/factures/<?= (int) $nc['id'] ?>" target="_blank" rel="noopener"><?= $e((string) $nc['number']) ?></a>
                        <span class="kn-muted">annule <a href="/admin/factures/<?= (int) $nc['invoice_id'] ?>" target="_blank" rel="noopener"><?= $e((string) $nc['invoice_number']) ?></a> · <?= $e(DateFmt::eu((string) $nc['issued_at'])) ?><?= trim((string) $nc['note']) !== '' ? ' · ' . $e((string) $nc['note']) : '' ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($block === null): ?>
            <div class="kn-jf-ed">
            <details style="margin-top:12px;">
                <summary style="cursor:pointer;font-weight:600;">Ajouter une prestation</summary>

                <form method="post" action="/admin/job/<?= $jobId ?>/ligne" class="kn-row" style="margin-top:8px;">
                    <?= $data['csrf'] ?>
                    <input type="hidden" name="kind" value="catalog">
                    <div class="kn-field" style="flex:1 1 220px;">
                        <label for="kn-add-service">Depuis le catalogue</label>
                        <select id="kn-add-service" name="service_id" required>
                            <?php foreach ($data['catalog_services'] as $s): ?>
                                <option value="<?= (int) $s['id'] ?>"<?= in_array((int) $s['id'], $data['utilities_ask_ids'] ?? [], true) ? ' data-util' : '' ?>><?= $e($s['name']) ?> — <?= $e($eur($tvac((int) ($s['price_cents'] ?? 0)))) ?> €</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="kn-field" style="flex:0 0 80px;">
                        <label for="kn-add-qty">Qté</label>
                        <input id="kn-add-qty" type="number" name="quantity" min="1" aria-label="Quantité" value="1">
                    </div>
                    <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Ajouter</button>
                    <?php if (($data['utilities_ask_ids'] ?? []) !== []): ?><label class="kn-check kn-util-add"><input type="checkbox" name="utilities" value="yes"> <span>Le client fournit l'eau et l'électricité sur place</span></label><?php endif; ?>
                </form>

                <form method="post" action="/admin/job/<?= $jobId ?>/ligne" class="kn-row" style="margin-top:8px;">
                    <?= $data['csrf'] ?>
                    <input type="hidden" name="kind" value="custom">
                    <div class="kn-field" style="flex:1 1 200px;">
                        <label for="kn-custom-label">Sur mesure — libellé</label>
                        <input id="kn-custom-label" type="text" name="label" placeholder="Ex. Traitement anti-odeur" required>
                    </div>
                    <div class="kn-field" style="flex:0 0 110px;">
                        <label for="kn-custom-price">Prix TVAC (€)</label>
                        <input id="kn-custom-price" type="text" name="price" inputmode="decimal" value="0.00">
                    </div>
                    <div class="kn-field" style="flex:0 0 80px;">
                        <label for="kn-custom-qty">Qté</label>
                        <input id="kn-custom-qty" type="number" name="quantity" min="1" aria-label="Quantité" value="1">
                    </div>
                    <div class="kn-field" style="flex:0 0 110px;">
                        <label for="kn-custom-duration">Durée (min)</label>
                        <input id="kn-custom-duration" type="number" name="duration_min" min="0" value="0">
                    </div>
                    <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Ajouter</button>
                </form>
            </details>

            <form method="post" action="/admin/job/<?= $jobId ?>/remise" class="kn-row" style="margin-top:12px;">
                <?= $data['csrf'] ?>
                <div class="kn-field" style="flex:0 0 120px;">
                    <label for="kn-discount">Remise TVAC</label>
                    <input id="kn-discount" type="text" name="value" inputmode="decimal"
                           value="<?= $e($euroInput($tvac((int) ($bk['discount_cents'] ?? 0)))) ?>">
                </div>
                <div class="kn-field" style="flex:0 0 90px;">
                    <label for="kn-discount-unit">Unité</label>
                    <select id="kn-discount-unit" name="unit">
                        <option value="amount">€</option>
                        <option value="percent">%</option>
                    </select>
                </div>
                <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Appliquer la remise</button>
            </form>
            <p class="kn-muted" style="font-size:.8rem;margin-top:8px;">
                Tous les montants sont <strong>TVA comprise</strong>, comme dans le catalogue.
                La remise saisie remplace la précédente (elle ne s'y ajoute pas).
            </p>

            <div class="kn-cp-job">
                <?php if (!empty($bk['coupon_code'])): ?>
                    <p class="kn-cp-job-on">Code promo <strong class="kn-cp-mono"><?= $e($bk['coupon_code']) ?></strong> appliqué (compris dans la remise).</p>
                    <form method="post" action="/admin/job/<?= $jobId ?>/code-promo" onsubmit="return confirm('Retirer le code promo ? Le montant et le brouillon de facture seront recalculés.');">
                        <?= $data['csrf'] ?>
                        <input type="hidden" name="action" value="retirer">
                        <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Retirer le code</button>
                    </form>
                <?php endif; ?>
                <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-cp-open><?= empty($bk['coupon_code']) ? 'Appliquer un code promo' : 'Changer de code' ?></button>
            </div>

            <dialog class="kn-svc-dialog kn-cp-dialog" id="cp-dialog" aria-labelledby="cp-dialog-t">
                <form method="post" action="/admin/job/<?= $jobId ?>/code-promo" data-cp-form data-preview="/admin/job/<?= $jobId ?>/code-promo/apercu">
                    <?= $data['csrf'] ?>
                    <input type="hidden" name="force" value="0">
                    <h2 id="cp-dialog-t">Appliquer un code promo</h2>
                    <p class="kn-muted kn-cp-small">Prestation <?= $e((string) ($j['reference'] ?? '')) ?><?= !empty($j['last_name']) || !empty($j['first_name']) ? ' · ' . $e(trim((string) $j['first_name'] . ' ' . (string) $j['last_name'])) : '' ?></p>
                    <div class="kn-cp-check-row">
                        <div class="kn-field">
                            <label for="cp-code">Code</label>
                            <input type="text" id="cp-code" name="code" class="kn-cp-mono" autocomplete="off" required style="text-transform:uppercase">
                        </div>
                        <button type="button" class="kn-btn kn-btn-ghost" data-cp-check>Vérifier</button>
                    </div>
                    <div data-cp-result aria-live="polite"></div>
                    <div data-cp-after hidden>
                        <p class="kn-muted kn-cp-small">Le montant de la prestation et le brouillon de facture sont mis à jour. Le client n'est pas prévenu<?= empty($data['muted']) ? ' (cochez ci-dessous pour lui renvoyer la confirmation)' : '' ?>.</p>
                        <?php if (empty($data['muted'])): ?><label class="kn-check"><input type="checkbox" name="resend" value="1"> Renvoyer la confirmation au client avec le nouveau prix</label><?php endif; ?>
                    </div>
                    <div class="kn-svc-dialog-actions">
                        <button type="button" class="kn-btn kn-btn-ghost" data-cp-close>Annuler</button>
                        <button type="submit" class="kn-btn kn-btn-primary" data-cp-submit disabled>Appliquer le code</button>
                    </div>
                </form>
            </dialog>
            <script>
            (function () {
                var dlg = document.getElementById('cp-dialog');
                if (!dlg || dlg.dataset.ready) return;
                dlg.dataset.ready = '1';
                var form = dlg.querySelector('[data-cp-form]');
                var out = dlg.querySelector('[data-cp-result]');
                var after = dlg.querySelector('[data-cp-after]');
                var submit = dlg.querySelector('[data-cp-submit]');
                var force = form.querySelector('[name="force"]');
                var token = (form.querySelector('[name="_csrf"]') || {}).value || '';
                function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
                function reset() { out.textContent = ''; after.hidden = true; submit.disabled = true; force.value = '0'; submit.textContent = 'Appliquer le code'; }
                document.querySelectorAll('[data-cp-open]').forEach(function (b) { b.addEventListener('click', function () { reset(); dlg.showModal(); form.code.focus(); }); });
                dlg.querySelector('[data-cp-close]').addEventListener('click', function () { dlg.close(); });
                form.code.addEventListener('input', reset);
                form.code.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' && submit.disabled) { ev.preventDefault(); check(); } });
                dlg.querySelector('[data-cp-check]').addEventListener('click', check);
                function check() {
                    var code = form.code.value.trim();
                    if (!code) return;
                    reset();
                    out.appendChild(el('p', 'kn-muted', 'Vérification…'));
                    var body = new URLSearchParams(); body.set('code', code); body.set('_csrf', token);
                    fetch(form.dataset.preview, { method: 'POST', headers: { 'X-CSRF-Token': token, 'Accept': 'application/json' }, body: body, credentials: 'same-origin' })
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            out.textContent = '';
                            if (d.reason) out.appendChild(el('p', d.ok ? 'kn-cp-okline' : 'kn-cp-noline', (d.ok ? '' : '✕ ') + d.reason));
                            if (d.ok && d.info) out.appendChild(el('p', 'kn-cp-okline', '✓ ' + d.info));
                            if (d.lines && d.lines.length && (d.ok || d.forceable)) {
                                var t = el('table', 'kn-cp-lines'), tb = el('tbody');
                                d.lines.forEach(function (l) {
                                    var tr = el('tr', l.kind === 'coupon' ? 'is-coupon' : '');
                                    tr.appendChild(el('td', '', l.label)); tr.appendChild(el('td', 'kn-num', String(l.amount).replace(/^-/, '\u2212'))); tb.appendChild(tr);
                                });
                                var tr = el('tr', 'is-total'); tr.appendChild(el('td', '', 'Nouveau total')); tr.appendChild(el('td', 'kn-num', d.new_total)); tb.appendChild(tr);
                                t.appendChild(tb); out.appendChild(t);
                                after.hidden = false; submit.disabled = false;
                                if (!d.ok) { force.value = '1'; submit.textContent = 'Appliquer quand même'; }
                            }
                        })
                        .catch(function () { out.textContent = ''; out.appendChild(el('p', 'kn-cp-noline', 'La vérification n\u2019a pas abouti. Réessayez.')); });
                }
            })();
            </script>
            </div>
        <?php endif; ?>
    </section>

    <section class="kn-card kn-jf-card">
        <div class="kn-jf-card-head"><h3>Notes</h3></div>
        <?php if (!empty($j['booking_notes']) || $data['answers'] !== []): ?>
            <div class="kn-jf-note is-client">
                <p class="kn-jf-note-label">Laissé par le client</p>
                <?php if (!empty($j['booking_notes'])): ?><p><?= nl2br($e((string) $j['booking_notes'])) ?></p><?php endif; ?>
                <?php
                $answerLabels = ['water_access' => 'Accès à l\'eau', 'power_access' => 'Prise électrique', 'parking' => 'Stationnement possible',
                    'floor' => 'Étage', 'pets' => 'Animaux', 'dirt_level' => 'Niveau de saleté', 'material' => 'Matière', 'stains' => 'Taches',
                    'elevator' => 'Ascenseur', 'notes' => 'Remarque', 'comment' => 'Remarque'];
                $answerValues = ['yes' => 'oui', 'no' => 'non', 'light' => 'léger', 'medium' => 'moyen', 'heavy' => 'important', 'true' => 'oui', 'false' => 'non', '1' => 'oui', '0' => 'non'];
                ?>
                <?php foreach ($data['answers'] as $a): ?>
                    <?php $k = (string) $a['field_key']; $v = (string) $a['value_text']; ?>
                    <p><strong><?= $e($answerLabels[$k] ?? ucfirst(str_replace('_', ' ', $k))) ?> :</strong> <?= $e($k === 'floor' ? ($v === '0' ? 'rez-de-chaussée' : $v) : ($answerValues[strtolower($v)] ?? $v)) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php foreach ($data['notes'] as $n): ?>
            <div class="kn-jf-note">
                <p class="kn-jf-note-label"><?php if ($n['face'] !== null): ?>Prestation précédente, client «&nbsp;<?= $e(\Keepnew\Review\Face::LABELS[$n['face']]) ?>&nbsp;» · <?= $e($n['first_name'] ?? '?') ?>, <?= $e(DateFmt::utc($n['created_at'])) ?><?php else: ?>Note interne · <?= $e($n['first_name'] ?? '?') ?>, <?= $e(DateFmt::eu($n['created_at'], true)) ?><?php endif; ?></p>
                <p><?= nl2br($e($n['body'])) ?></p>
            </div>
        <?php endforeach; ?>
        <form method="post" action="/admin/job/<?= $jobId ?>/note" class="kn-jf-noteform">
            <?= $data['csrf'] ?>
            <input type="hidden" name="customer_id" value="<?= (int) $j['customer_id'] ?>">
            <label for="kn-note-<?= $jobId ?>" class="kn-jf-note-label">Ajouter une note interne (visible par l'équipe, pas par le client)</label>
            <textarea id="kn-note-<?= $jobId ?>" name="body" rows="2" required></textarea>
            <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Ajouter la note</button>
        </form>
    </section>

    <?php if ($data['photos'] !== []): ?>
    <section class="kn-card kn-jf-card">
        <div class="kn-jf-card-head"><h3>Photos avant / après</h3></div>
        <?php foreach ($data['photos'] as $p): ?><p><?= $e($p['kind'] === 'before' ? 'Avant' : ($p['kind'] === 'after' ? 'Après' : $p['kind'])) ?> : <?= $e($p['file_path']) ?></p><?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if (!empty($data['messages']) || !empty($data['can_mute'])): ?>
    <?php
    $_knEvents = [
        'booking_created' => 'Demande reçue', 'booking_confirmed' => 'Confirmation', 'appointment_reminder' => 'Rappel',
        'booking_rescheduled' => 'Rendez-vous déplacé', 'booking_cancelled' => 'Annulation', 'technician_en_route' => 'Technicien en route',
        'job_completed' => 'Prestation terminée', 'review_request' => 'Demande d\'avis',
        'series_confirmed' => 'Dates confirmées', 'series_updated' => 'Dates mises à jour', 'series_stopped' => 'Série arrêtée',
        'booking_link' => 'Lien pour choisir la date', 'booking_link_reminder' => 'Relance du lien',
    ];
    $_knState = ['queued' => 'programmé', 'sent' => 'envoyé', 'failed' => 'échec', 'skipped' => 'non envoyé'];
    ?>
    <section class="kn-card kn-jf-card" id="kn-messages">
        <div class="kn-jf-card-head"><h3>Messages au client</h3></div>
        <?php if (!empty($data['can_mute']) && $j['booking_status'] !== 'cancelled'): ?>
            <?php
            // Récurrent ou passage d'abonnement : « toute la série » ou ce rendez-vous.
            $ntMuted = !empty($data['muted']);
            $ntAll = $series !== null ? 'Toute la série' : ($passage !== null ? 'Tout l\'abonnement' : null);
            $ntOff = 'Ni rappel, ni changement de date. Vous prévenez le client vous-même.';
            $ntOn = $j['status'] === 'completed' ? 'Demande d\'avis et relances d\'entretien.' : 'Confirmation, rappels, changement de date, technicien en route.';
            ?>
            <form method="post" action="/admin/job/<?= $jobId ?>/notifications" data-ntf-form>
                <?= $data['csrf'] ?>
                <input type="hidden" name="notify" value="<?= $ntMuted ? '1' : '0' ?>">
                <div class="kn-ntf<?= $ntMuted ? ' is-off' : '' ?>">
                    <span><b>Notifications au client</b><small><?= $e($ntMuted ? $ntOff : $ntOn) ?></small></span>
                    <button type="<?= $ntAll !== null ? 'button' : 'submit' ?>" class="kn-switch" role="switch" aria-checked="<?= $ntMuted ? 'false' : 'true' ?>" aria-label="Notifications au client"<?= $ntAll !== null ? ' data-ntf-ask' : '' ?>><i></i></button>
                </div>
                <?php if ($ntAll !== null): ?>
                    <div class="kn-ntf-ask" hidden>
                        <p><?= $ntMuted ? 'Réactiver' : 'Couper' ?> les notifications pour :</p>
                        <div>
                            <button type="submit" name="scope" value="all" class="kn-btn kn-btn-primary kn-btn-sm"><?= $e($ntAll) ?></button>
                            <button type="submit" name="scope" value="one" class="kn-btn kn-btn-ghost kn-btn-sm">Ce rendez-vous</button>
                            <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-ntf-ask>Annuler</button>
                        </div>
                    </div>
                <?php endif; ?>
            </form>
        <?php endif; ?>
        <?php foreach ($data['messages'] ?? [] as $m): ?>
            <?php $bad = in_array($m['status'], ['failed', 'skipped'], true) || in_array($m['delivery_status'], ['rebond définitif', 'adresse invalide', 'bloqué', 'signalé comme spam', 'erreur', 'refusé'], true); ?>
            <p class="kn-muted" style="margin:4px 0;">
                <?= $e(\Keepnew\Support\DateFmt::eu((string) ($m['sent_at'] ?? $m['scheduled_at']), true)) ?> —
                <strong><?= $e($_knEvents[$m['event_key']] ?? $m['event_key']) ?></strong>
                par <?= $m['channel'] === 'sms' ? 'SMS' : 'e-mail' ?> ·
                <span<?= $bad ? ' style="color:var(--kn-alert);font-weight:600;"' : '' ?>><?= $e($m['delivery_status'] ?? ($_knState[$m['status']] ?? $m['status'])) ?></span>
                <?php if (in_array($m['status'], ['failed', 'skipped'], true) && !empty($m['error'])): ?> (<?= $e($m['error']) ?>)<?php endif; ?>
            </p>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <section class="kn-card kn-jf-card">
        <div class="kn-jf-card-head"><h3>Historique</h3></div>
        <?php foreach ($data['history'] as $h): ?>
            <p class="kn-muted"><?= $e(\Keepnew\Support\DateFmt::eu($h['created_at'], true)) ?> — <?php if (!empty($h['old_status'])): ?><?= $e(\Keepnew\Support\StatusLabel::booking($h['old_status'])) ?> → <?php endif; ?><strong><?= $e(\Keepnew\Support\StatusLabel::booking($h['new_status'])) ?></strong> · <?= $e($h['note'] ?? '') ?></p>
        <?php endforeach; ?>
    </section>
    </div>
    </div>
</div>
