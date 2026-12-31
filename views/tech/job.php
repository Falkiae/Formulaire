<?php
/**
 * Vue : app technicien, fiche d'un rendez-vous. Trajet, sur place, fin : une
 * seule action en bas, selon l'étape.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Money;
use Keepnew\Tech\AgendaService;
use Keepnew\Tech\Ui;

$j = $data['job'];
$id = (int) $j['id'];
$s = (string) $j['status'];
$onsite = $j['mode'] !== 'workshop';
$open = in_array($s, ['scheduled', 'en_route', 'in_progress'], true);
$working = $s === 'in_progress';
$ahead = AgendaService::isAhead($j); // un jour à venir : pas encore de « Je pars »
$local = static fn (?string $utc, string $f = 'H:i'): ?string => $utc ? Clock::format(new DateTimeImmutable($utc, new DateTimeZone('UTC')), $f) : null;
$start = $local($j['scheduled_start'] ?? null);
$end = $local($j['scheduled_end'] ?? null);
$address = trim(($j['street'] ?? '') . ' ' . ($j['number'] ?? '') . ', ' . ($j['postal_code'] ?? '') . ' ' . ($j['city'] ?? ''), ' ,');
$maps = 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode(($j['lat'] && $j['lng']) ? ($j['lat'] . ',' . $j['lng']) : $address);
$waze = ($j['lat'] && $j['lng']) ? ('https://waze.com/ul?ll=' . $j['lat'] . ',' . $j['lng'] . '&navigate=yes') : null;
$phone = trim((string) ($j['phone'] ?? ''));
$tel = 'tel:' . preg_replace('/[^\d+]/', '', $phone);
$bp = (int) $data['vat_bp'];
$person = trim($j['first_name'] . ' ' . $j['last_name']);
$companyName = trim((string) ($j['company_name'] ?? ''));

$answerLabels = ['water_access' => "Accès à l'eau", 'power_access' => 'Prise électrique', 'parking' => 'Stationnement',
    'floor' => 'Étage', 'pets' => 'Animaux', 'dirt_level' => 'Saleté', 'material' => 'Matière', 'stains' => 'Taches',
    'elevator' => 'Ascenseur', 'notes' => 'Remarque', 'comment' => 'Remarque'];
$answerValues = ['yes' => 'oui', 'no' => 'non', 'light' => 'légère', 'medium' => 'moyenne', 'heavy' => 'importante', 'true' => 'oui', 'false' => 'non', '1' => 'oui', '0' => 'non'];
$answers = array_values(array_filter($data['answers'], static fn (array $a): bool => trim((string) $a['value_text']) !== ''));
$hasNote = trim((string) ($j['booking_notes'] ?? '')) !== '' || trim((string) ($j['access_notes'] ?? '')) !== '' || $answers !== [];
$rank = (int) $data['visit_rank'];
$photoLabel = ['before' => 'AVANT', 'after' => 'APRÈS'];
$rv = $data['rug_visit'] ?? null;
$rvTodo = $rv !== null ? array_values(array_filter($rv['rugs'], static fn (array $r): bool => $r['status'] === 'to_collect')) : [];
$rvTaken = $rv !== null ? array_values(array_filter($rv['rugs'], static fn (array $r): bool => $r['status'] !== 'to_collect')) : [];
$rvLeft = $rv !== null && $rv['order']['status'] === 'open' && empty($rv['order']['not_taken_reason']) ? count($rvTodo) : 0;

// Notifications au client coupées par le bureau : le technicien le sait.
$muted = (int) ($j['notify_client'] ?? 1) === 0;
$chip = match ($s) {
    'in_progress' => '<span class="tk-chip is-timer" ' . ($data['started_at'] instanceof DateTimeImmutable ? 'data-since="' . $data['started_at']->getTimestamp() . '" data-now="' . Clock::nowUtc()->getTimestamp() . '"' : '') . '>' . Ui::icon('timer', 14) . ' <span>En cours</span></span>',
    'en_route' => '<span class="tk-chip">En route</span>',
    'completed' => '<span class="tk-chip is-ok">Terminé</span>',
    'no_show' => '<span class="tk-chip is-ko">Client absent</span>',
    'cancelled' => '<span class="tk-chip is-ko">Annulé</span>',
    default => $data['is_abo'] ? Ui::type('abo') : Ui::type($onsite ? 'dom' : 'atl'),
};
$labels = $onsite ? ['Trajet', 'Sur place', 'Fin'] : ['Sur place', 'Fin'];
$step = $s === 'completed' ? count($labels) : ($working ? ($onsite ? 1 : 0) : 0);

$contact = static function (bool $withAddress) use ($e, $onsite, $address, $maps, $waze, $phone, $tel, $j): void { ?>
    <?php if ($withAddress): ?><span class="tk-address"><?= $e($onsite ? $address : 'À l\'atelier') ?></span><?php endif; ?>
    <div class="tk-btns">
        <?php if ($onsite && $address !== ''): ?><a class="tk-btn" href="<?= $e($maps) ?>" target="_blank" rel="noopener"><?= Ui::icon('nav') ?> Itinéraire</a><?php endif; ?>
        <?php if ($onsite && $waze): ?><a class="tk-btn" href="<?= $e($waze) ?>" target="_blank" rel="noopener">Waze</a><?php endif; ?>
        <?php if ($phone !== ''): ?><a class="tk-btn" href="<?= $e($tel) ?>"><?= Ui::icon('phone') ?> <?= $onsite ? 'Appeler' : 'Appeler le client' ?></a><?php endif; ?>
    </div>
<?php };

$day = !empty($j['scheduled_start']) ? (string) $local((string) $j['scheduled_start'], 'Y-m-d') : '';
$toAgenda = $day !== '' && ($data['from_agenda'] || $day !== $local('now', 'Y-m-d'));
$title = $person;
include __DIR__ . '/_head.php';
$bar = [
    'title' => $companyName !== '' ? $companyName : $person,
    'sub' => trim(($start ? $start . ($end ? ' – ' . $end : '') : 'Sans horaire') . ' · ' . ($onsite ? (string) ($j['city'] ?? '') : 'Atelier'), ' ·'),
    'back' => $toAgenda ? '/tech/agenda?date=' . $day : '/tech',
    'back_label' => $toAgenda ? 'Retour à l\'agenda' : 'Retour à ma journée', 'chip' => $chip,
];
?>
<body data-refresh>
    <?php include __DIR__ . '/_bar.php'; ?>
    <?php if ($open || $s === 'completed') { echo Ui::steps($labels, $step); } ?>

    <main class="tk-main<?= $open ? ' has-foot' : '' ?>">
        <?php include __DIR__ . '/_flash.php'; ?>

        <?php if ($s === 'completed'): ?>
            <?php $doneTitle = 'Prestation terminée'; $doc = $data['document']; $payment = $data['payment']; $fix = $data['payment_fix']; include __DIR__ . '/_done.php'; ?>
            <?php $sat = $data['satisfaction'] ?? null; include __DIR__ . '/_satisfaction.php'; ?>
        <?php elseif ($open && !$working): ?>
            <?php $day = (string) $local($j['scheduled_start'] ?? null, 'Y-m-d'); ?>
            <?php if ($day !== ''): ?>
                <section class="tk-card tk-when" aria-label="Date et heure">
                    <span><b><?= $e(ucfirst(DateFmt::long($day, false))) ?></b><span><?= $e($start . ($end ? ' – ' . $end : '')) ?></span></span>
                    <?php if ($data['can_move']): ?>
                        <div class="tk-btns">
                            <a class="tk-btn" href="/tech/job/<?= $id ?>/deplacer"><?= Ui::icon('calendar') ?> Déplacer</a>
                            <?php if ($data['access']['manager']): ?><a class="tk-btn" href="/tech/agenda/rdv/<?= $id ?>/confier" data-sheet><?= Ui::icon('swap') ?> Confier</a><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <?php if ($onsite): ?>
            <section class="tk-card" aria-labelledby="h-addr">
                <h2 id="h-addr">Adresse</h2>
                <?php $contact(true); ?>
                <?php if ($data['en_route_sms'] !== null && $s === 'en_route'): ?><span class="tk-sent"><?= Ui::icon('check', 16, 2.6) ?> SMS « en route » envoyé au client à <?= $e($data['en_route_sms']) ?></span><?php endif; ?>
            </section>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($open && $muted): ?>
            <section class="tk-card tk-muted-client"><b>Client non prévenu</b><span>Ni rappel, ni SMS « en route ». Appelez-le si l'heure change.</span></section>
        <?php endif; ?>

        <?php if ($open && ($data['utilities'] ?? null) !== null): ?>
            <?php $utOk = $data['utilities']['status'] === 'yes'; ?>
            <section class="tk-card tk-util<?= $utOk ? '' : ' is-ask' ?>">
                <span class="tk-util-icos"><?= Ui::icon('drop', 20) ?><?= Ui::icon('plug', 20) ?></span>
                <span><?= $utOk ? 'Eau et électricité sur place' : 'Eau et électricité : demandez au client avant de partir' ?></span>
                <?php if ($utOk): ?><span class="tk-util-ok"><?= Ui::icon('check', 18, 2.6) ?></span><?php endif; ?>
            </section>
        <?php endif; ?>

        <?php $history = $data['history'] ?? []; include __DIR__ . '/_history.php'; ?>

        <section class="tk-card" aria-labelledby="h-items">
            <h2 id="h-items">À faire</h2>
            <?php if ($data['items'] === []): ?><p class="tk-muted"><?= $e($j['services'] ?: 'Aucune prestation détaillée.') ?></p><?php endif; ?>
            <?php foreach ($data['items'] as $it): ?>
                <div class="tk-line"><span><?= (int) $it['quantity'] > 1 ? '<b>' . (int) $it['quantity'] . ' ×</b> ' : '' ?><?= $e($it['label_snapshot'] ?: 'Prestation') ?></span><?php if (!$data['is_abo']): ?><b><?= $e(Ui::eur((int) $it['line_total_cents'] + Money::vat((int) $it['line_total_cents'], $bp))) ?></b><?php endif; ?></div>
            <?php endforeach; ?>
            <?php if ($data['is_abo']): ?><small class="tk-muted">Abonnement déjà payé : le nombre de voitures se confirme à la fin.</small><?php endif; ?>
            <?php if ($open): ?>
                <a class="tk-btn is-soft" href="/tech/job/<?= $id ?>/modifier"><?= Ui::icon('edit') ?> Modifier la prestation</a>
                <small class="tk-muted">Autre taille, prestation ajoutée ou retirée : le prix se met à jour.</small>
            <?php endif; ?>
        </section>

        <?php if ($rv !== null && $rv['rugs'] !== []): ?>
            <?php $rvAll = count($rv['rugs']); ?>
            <section class="tk-card tk-rugvisit" aria-labelledby="h-rugs">
                <div class="tk-sighead"><h2 id="h-rugs"><?= $rvAll ?> tapis à emporter</h2><span class="tk-muted"><?= count($rvTaken) ?> / <?= $rvAll ?></span></div>
                <div class="tk-progress"><i style="width:<?= (int) round(100 * count($rvTaken) / $rvAll) ?>%"></i></div>
                <?php foreach ($rvTaken as $r): ?>
                    <div class="tk-line"><span><b><?= $e((string) $r['number']) ?></b> · <?= $e(\Keepnew\Rug\RugService::size($r)) ?></span><b class="is-in">✓ emporté</b></div>
                <?php endforeach; ?>
                <?php foreach ($rvTodo as $r): ?>
                    <div class="tk-line"><span>Tapis <?= (int) $r['position'] ?> · annoncé <?= (int) $r['announced_length_cm'] ?> × <?= (int) $r['announced_width_cm'] ?> cm</span><span class="tk-muted">à mesurer</span></div>
                <?php endforeach; ?>
                <?php if ($rvTodo !== [] && !empty($rv['order']['not_taken_reason'])): ?><span class="tk-note">Noté « pas emporté » : <?= $e((string) $rv['order']['not_taken_reason']) ?>. Le bureau les placera dans une tournée.</span><?php endif; ?>
                <?php if ($rvTodo !== [] && !in_array($s, ['cancelled', 'no_show'], true)): ?>
                    <a class="tk-btn is-primary" href="/tech/tapis/rdv/<?= $id ?>"><?= Ui::icon('rug') ?> Mesurer et emporter</a>
                    <?php if (empty($rv['order']['not_taken_reason'])): ?>
                        <details class="tk-more">
                            <summary>Un tapis n'est pas emporté…</summary>
                            <form method="post" action="/tech/tapis/rdv/<?= $id ?>/pas-emporte">
                                <?= $data['csrf'] ?>
                                <div class="tk-radios" role="radiogroup" aria-label="Pourquoi ?">
                                        <?php foreach (\Keepnew\Rug\RugService::NOT_TAKEN_REASONS as $reason): ?>
                                            <label><input type="radio" name="reason" value="<?= $e($reason) ?>" required><span><?= $e($reason) ?></span></label>
                                        <?php endforeach; ?>
                                </div>
                                <label class="tk-field"><span>Précision (facultatif)</span><input name="detail" maxlength="80"></label>
                                <button class="tk-btn" type="submit">Enregistrer</button>
                                <p class="tk-muted">Les tapis restent « À collecter » : le bureau les placera dans une tournée.</p>
                            </form>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>
                <small class="tk-muted">Payés à la remise, au prix mesuré : rien à encaisser aujourd'hui pour les tapis.</small>
            </section>
        <?php endif; ?>

        <?php if ($hasNote): ?>
            <section class="tk-card tk-clientnote" aria-labelledby="h-note">
                <h2 id="h-note">Note du client</h2>
                <?php if (trim((string) ($j['booking_notes'] ?? '')) !== ''): ?><span><?= nl2br($e($j['booking_notes'])) ?></span><?php endif; ?>
                <?php if (trim((string) ($j['access_notes'] ?? '')) !== ''): ?><span><b>Accès :</b> <?= $e($j['access_notes']) ?></span><?php endif; ?>
                <?php if ($answers !== []): ?>
                    <dl class="tk-answers">
                        <?php foreach ($answers as $a): ?>
                            <?php $k = (string) $a['field_key']; $v = (string) $a['value_text']; ?>
                            <dt><?= $e($answerLabels[$k] ?? ucfirst(str_replace('_', ' ', $k))) ?></dt>
                            <dd><?= $e($k === 'floor' ? ($v === '0' ? 'rez-de-chaussée' : $v) : ($answerValues[strtolower($v)] ?? $v)) ?></dd>
                        <?php endforeach; ?>
                    </dl>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($working || $data['photos'] !== [] || !$onsite || $s === 'completed'): ?>
        <section class="tk-card" aria-labelledby="h-photos">
            <h2 id="h-photos">Photos <small class="tk-muted"><?= $onsite ? 'facultatif' : 'conseillé : les 4 côtés' ?></small></h2>
            <div class="tk-photos">
                <?php foreach ($data['photos'] as $ph): ?>
                    <a class="tk-photo" href="/tech/photo/<?= (int) $ph['id'] ?>" target="_blank" rel="noopener">
                        <img src="/tech/photo/<?= (int) $ph['id'] ?>" alt="Photo <?= $e(strtolower($photoLabel[$ph['kind']] ?? '')) ?>" loading="lazy">
                        <span><?= $e($photoLabel[$ph['kind']] ?? '') ?></span>
                    </a>
                <?php endforeach; ?>
                <?php if ($s !== 'cancelled'): ?>
                    <?php foreach (['before' => 'Avant', 'after' => 'Après'] as $kind => $label): ?>
                        <form class="tk-inline" method="post" action="/tech/job/<?= $id ?>/photo" enctype="multipart/form-data">
                            <?= $data['csrf'] ?>
                            <input type="hidden" name="kind" value="<?= $kind ?>">
                            <label class="tk-addphoto"><?= Ui::icon('camera', 20) ?><span><?= $e($label) ?></span>
                                <input type="file" name="photo" accept="image/*" capture="environment" data-autosubmit>
                            </label>
                        </form>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <section class="tk-card" aria-labelledby="h-client">
            <h2 id="h-client">Client</h2>
            <?php if ($companyName !== ''): ?><span><?= $e($person) ?></span><?php endif; ?>
            <?php if ($working || !$onsite || !$open) { $contact($onsite); } ?>
            <span class="tk-muted"><?= $rank <= 1 ? 'Premier rendez-vous chez ce client' : $rank . 'ᵉ rendez-vous chez ce client' ?> · <?= $e($j['reference']) ?></span>
        </section>
    </main>

    <?php if ($open): ?>
        <div class="tk-foot">
            <?php if ($ahead): ?>
                <?php $dayName = DateFmt::long($day, false); ?>
                <p class="tk-foot-text">« <?= $onsite ? 'Je pars' : 'Commencer' ?> » s'affichera ici <b>le <?= $e($dayName) ?></b>.</p>
                <?php if ($data['can_move']): ?><button type="button" class="tk-link is-center" data-open="tk-today">Je le fais aujourd'hui</button><?php endif; ?>
            <?php else: ?>
            <button type="button" class="tk-link is-center" data-open="tk-absent">Client absent ou problème ?</button>
            <?php if ($working && $rvLeft > 0): ?>
                <button class="tk-cta" type="button" disabled>J'ai terminé</button>
                <span class="tk-foot-hint">Mesurez <?= $rvLeft > 1 ? 'les ' . $rvLeft . ' tapis' : 'le tapis' ?> ou indiquez « pas emporté » d'abord</span>
            <?php elseif ($working): ?>
                <a class="tk-cta" href="/tech/job/<?= $id ?>/fin">J'ai terminé</a>
                <span class="tk-foot-hint"><?= $data['is_abo'] ? 'Ensuite : nombre de voitures nettoyées' : 'Ensuite : paiement, puis ticket ou facture' ?></span>
            <?php else: ?>
                <?php $go = $s === 'en_route' || !$onsite; ?>
                <form class="tk-inline" method="post" action="/tech/job/<?= $id ?>/statut">
                    <?= $data['csrf'] ?>
                    <input type="hidden" name="status" value="<?= $go ? 'in_progress' : 'en_route' ?>">
                    <button class="tk-cta" type="submit"><?= $go ? ($onsite ? 'Je suis arrivé' : 'Commencer') : Ui::icon('nav') . ' Je pars' ?></button>
                </form>
                <span class="tk-foot-hint"><?= $go ? ($onsite ? 'Le chrono démarre à votre arrivée' : 'Pas de trajet : le chrono démarre maintenant') : ($muted ? 'Notifications coupées : pas de SMS « en route »' : '« Je pars » envoie le SMS « en route » au client') ?></span>
            <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ($ahead && $data['can_move']): ?>
            <dialog class="tk-sheet" id="tk-today" aria-labelledby="h-today">
                <form method="post" action="/tech/job/<?= $id ?>/aujourdhui">
                    <?= $data['csrf'] ?>
                    <div class="tk-sighead"><h2 id="h-today">Faire ce rendez-vous aujourd'hui ?</h2><button type="button" class="tk-x" data-close aria-label="Fermer"><?= Ui::icon('x', 20, 2.2) ?></button></div>
                    <p>Il passe du <b><?= $e($dayName) ?></b> à <b>maintenant</b>. Le client ne reçoit aucun message de changement : mettez-vous d'accord avec lui avant.</p>
                    <?php if ($phone !== ''): ?><a class="tk-btn" href="<?= $e($tel) ?>"><?= Ui::icon('phone') ?> Appeler le client</a><?php endif; ?>
                    <button class="tk-cta" type="submit">Oui, je le fais aujourd'hui</button>
                    <?php if ($onsite && !$muted): ?><span class="tk-foot-hint">Ensuite, « Je pars » envoie le SMS « en route ».</span><?php endif; ?>
                </form>
            </dialog>
        <?php endif; ?>
        <?php
        if (!$ahead) {
            $absentAction = '/tech/job/' . $id . '/statut';
            $absentPhone = $phone;
            $absentHint = 'Le rendez-vous passe « Client absent » ; le bureau recontacte le client.';
            $absentUtilities = ($data['utilities'] ?? null) !== null;
            include __DIR__ . '/_absent.php';
        }
        ?>
        <dialog class="tk-sheet" id="tk-agsheet" aria-label="Rendez-vous"></dialog>
    <?php endif; ?>
</body>
</html>
