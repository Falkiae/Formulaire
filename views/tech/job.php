<?php
/**
 * Vue : app technicien, écran 2 « Sur place ».
 * Ce qu'il y a à faire, la note du client, les photos, le contact. Une seule
 * action en bas, selon l'étape : Je pars → Je suis arrivé → J'ai terminé.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Clock;

$j = $data['job'];
$id = (int) $j['id'];
$s = (string) $j['status'];
$onsite = $j['mode'] !== 'workshop';
$labels = ['scheduled' => 'Planifié', 'en_route' => 'En route', 'in_progress' => 'En cours', 'completed' => 'Terminé', 'no_show' => 'Client absent', 'cancelled' => 'Annulé', 'unscheduled' => 'À planifier'];
$eur = static fn (int $c): string => str_replace(',00', '', number_format($c / 100, 2, ',', ' ')) . ' €';
$local = static fn (?string $utc): ?string => $utc ? Clock::format(new DateTimeImmutable($utc, new DateTimeZone('UTC')), 'H:i') : null;
$start = $local($j['scheduled_start'] ?? null);
$end = $local($j['scheduled_end'] ?? null);
$where = $onsite ? (string) ($j['city'] ?? '') : 'Atelier';
$address = trim(($j['street'] ?? '') . ' ' . ($j['number'] ?? '') . ', ' . ($j['postal_code'] ?? '') . ' ' . ($j['city'] ?? ''), ' ,');
$maps = 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode(($j['lat'] && $j['lng']) ? ($j['lat'] . ',' . $j['lng']) : $address);
$waze = ($j['lat'] && $j['lng']) ? ('https://waze.com/ul?ll=' . $j['lat'] . ',' . $j['lng'] . '&navigate=yes') : null;
$tel = 'tel:' . preg_replace('/[^\d+]/', '', (string) ($j['phone'] ?? ''));

$chip = $labels[$s] ?? $s;
if ($s === 'in_progress' && $data['started_at'] instanceof DateTimeImmutable) {
    $min = max(0, intdiv(Clock::nowUtc()->getTimestamp() - $data['started_at']->getTimestamp(), 60));
    $chip .= ' · ' . ($min >= 60 ? intdiv($min, 60) . ' h ' . str_pad((string) ($min % 60), 2, '0', STR_PAD_LEFT) : $min . ' min');
}

$answerLabels = ['water_access' => "Accès à l'eau", 'power_access' => 'Prise électrique', 'parking' => 'Stationnement',
    'floor' => 'Étage', 'pets' => 'Animaux', 'dirt_level' => 'Saleté', 'material' => 'Matière', 'stains' => 'Taches',
    'elevator' => 'Ascenseur', 'notes' => 'Remarque', 'comment' => 'Remarque'];
$answerValues = ['yes' => 'oui', 'no' => 'non', 'light' => 'légère', 'medium' => 'moyenne', 'heavy' => 'importante', 'true' => 'oui', 'false' => 'non', '1' => 'oui', '0' => 'non'];
$answers = array_values(array_filter($data['answers'], static fn (array $a): bool => trim((string) $a['value_text']) !== ''));
$hasNote = trim((string) ($j['booking_notes'] ?? '')) !== '' || trim((string) ($j['access_notes'] ?? '')) !== '' || $answers !== [];
$rank = (int) $data['visit_rank'];
$photoLabel = ['before' => 'AVANT', 'after' => 'APRÈS'];
$hasFoot = in_array($s, ['scheduled', 'en_route', 'in_progress'], true);
$payMethods = ['qr' => 'QR code', 'transfer' => 'virement', 'cash' => 'cash', 'invoice' => 'sur facture', 'bancontact' => 'Bancontact', 'card' => 'carte', 'online' => 'en ligne'];

$title = trim($j['first_name'] . ' ' . $j['last_name']);
include __DIR__ . '/_head.php';
?>
<body>
    <header class="tk-bar">
        <a class="tk-back" href="/tech<?= !empty($j['scheduled_start']) ? '?date=' . $e(Clock::format(new DateTimeImmutable((string) $j['scheduled_start'], new DateTimeZone('UTC')), 'Y-m-d')) : '' ?>" aria-label="Retour à ma journée">‹</a>
        <span class="tk-bar-title">
            <b><?= $e($title) ?></b>
            <span><?= $e(trim(($start ? $start . ($end ? ' – ' . $end : '') : 'Sans horaire') . ' · ' . $where, ' ·')) ?></span>
        </span>
        <span class="tk-st <?= $e($s) ?>"><?= $e($chip) ?></span>
    </header>

    <main class="tk-main<?= $hasFoot ? ' has-foot' : '' ?>">
        <?php if (!empty($data['flash'])): ?>
            <p class="tk-flash" role="status"><?= $e($data['flash']) ?></p>
        <?php endif; ?>

        <?php if ($s === 'completed'): ?>
            <?php $p = $data['payment']; ?>
            <section class="tk-card" style="border-color:var(--kn-success-border);background:var(--kn-success-bg);">
                <h2 style="color:var(--kn-success);">Prestation terminée</h2>
                <?php if ($p !== null): ?>
                    <span><?= $e($eur((int) $p['amount_cents'])) ?> · <?= $e($payMethods[$p['method']] ?? $p['method']) ?> · <?= $p['status'] === 'paid' ? 'payé' : 'paiement en attente' ?></span>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="tk-card" aria-labelledby="h-items">
            <h2 id="h-items">À faire</h2>
            <?php if ($data['items'] === []): ?>
                <p class="tk-muted" style="margin:0;"><?= $e($j['services'] ?: 'Aucune prestation détaillée.') ?></p>
            <?php else: ?>
                <ul class="tk-items">
                    <?php foreach ($data['items'] as $it): ?>
                        <li><span class="q">×<?= (int) $it['quantity'] ?></span><span><?= $e($it['label_snapshot'] ?: 'Prestation') ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!in_array($s, ['completed', 'cancelled', 'no_show'], true)): ?>
                <a class="tk-link" href="/tech/job/<?= $id ?>/modifier" style="text-decoration:none;">Modifier la prestation (autre taille, ajout…)</a>
            <?php endif; ?>
        </section>

        <?php $rv = $data['rug_visit'] ?? null; ?>
        <?php if ($rv !== null && $rv['rugs'] !== []): ?>
            <?php
            $rvTodo = array_values(array_filter($rv['rugs'], static fn (array $r): bool => $r['status'] === 'to_collect'));
            $rvTaken = array_values(array_filter($rv['rugs'], static fn (array $r): bool => $r['status'] !== 'to_collect'));
            $rvOpen = !in_array($s, ['cancelled', 'no_show'], true);
            ?>
            <section class="tk-card tk-rugvisit" aria-labelledby="h-rugs">
                <h2 id="h-rugs"><?= count($rv['rugs']) ?> tapis à emporter <small class="tk-muted">+<?= (int) $rv['extra_min'] ?> min prévues</small></h2>
                <?php if ($rvTaken !== []): ?>
                    <?php foreach ($rvTaken as $r): ?>
                        <div class="tk-line"><span><b><?= $e((string) $r['number']) ?></b> · <?= $e(\Keepnew\Rug\RugService::size($r)) ?></span><span class="tk-line-price">✓ emporté</span></div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if ($rvTodo !== []): ?>
                    <?php foreach ($rvTodo as $r): ?>
                        <div class="tk-line"><span>Tapis <?= (int) $r['position'] ?> · annoncé <?= (int) $r['announced_length_cm'] ?> × <?= (int) $r['announced_width_cm'] ?> cm</span><span class="tk-line-price">± <?= $e($eur((int) $r['price_cents'])) ?></span></div>
                    <?php endforeach; ?>
                    <?php if (!empty($rv['order']['not_taken_reason'])): ?>
                        <span class="tk-note">Noté « pas emporté » : <?= $e((string) $rv['order']['not_taken_reason']) ?>. Le bureau les placera dans une tournée.</span>
                    <?php endif; ?>
                    <?php if ($rvOpen): ?>
                        <div class="tk-btns">
                            <a class="tk-btn tk-btn-primary" href="/tech/tapis/rdv/<?= $id ?>">Mesurer et emporter</a>
                        </div>
                        <?php if (empty($rv['order']['not_taken_reason'])): ?>
                        <details class="tk-rug-nottaken">
                            <summary>Pas emporté…</summary>
                            <form method="post" action="/tech/tapis/rdv/<?= $id ?>/pas-emporte">
                                <?= $data['csrf'] ?>
                                <fieldset class="tk-pay">
                                    <legend>Pourquoi ?</legend>
                                    <div class="tk-pay-grid">
                                        <?php foreach (\Keepnew\Rug\RugService::NOT_TAKEN_REASONS as $i => $reason): ?>
                                            <label class="tk-choice"><input type="radio" name="reason" value="<?= $e($reason) ?>" required<?= $i === 0 ? '' : '' ?>> <?= $e($reason) ?></label>
                                        <?php endforeach; ?>
                                    </div>
                                </fieldset>
                                <label class="tk-field">Précision (facultatif)<input name="detail" maxlength="80"></label>
                                <button class="tk-btn" type="submit">Enregistrer</button>
                                <p class="tk-muted" style="margin:0;">Les tapis restent « À collecter » : le bureau les placera dans une tournée.</p>
                            </form>
                        </details>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
                <span class="tk-muted">Payés au retour, au prix mesuré.</span>
            </section>
        <?php endif; ?>

        <?php if ($hasNote): ?>
            <section class="tk-card tk-clientnote" aria-labelledby="h-note">
                <h2 id="h-note">Note du client</h2>
                <?php if (trim((string) ($j['booking_notes'] ?? '')) !== ''): ?><span style="font-size:15px;"><?= nl2br($e($j['booking_notes'])) ?></span><?php endif; ?>
                <?php if (trim((string) ($j['access_notes'] ?? '')) !== ''): ?><span style="font-size:15px;"><b>Accès :</b> <?= $e($j['access_notes']) ?></span><?php endif; ?>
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

        <section class="tk-card" aria-labelledby="h-photos">
            <h2 id="h-photos">Photos</h2>
            <div class="tk-photos">
                <?php foreach ($data['photos'] as $ph): ?>
                    <a class="tk-photo" href="/tech/photo/<?= (int) $ph['id'] ?>" target="_blank" rel="noopener">
                        <img src="/tech/photo/<?= (int) $ph['id'] ?>" alt="Photo <?= $e(strtolower($photoLabel[$ph['kind']] ?? '')) ?>" loading="lazy">
                        <span><?= $e($photoLabel[$ph['kind']] ?? '') ?></span>
                    </a>
                <?php endforeach; ?>
                <?php if ($s !== 'cancelled'): ?>
                    <?php foreach (['before' => '+ Avant', 'after' => '+ Après'] as $kind => $label): ?>
                        <form class="tk-inline" method="post" action="/tech/job/<?= $id ?>/photo" enctype="multipart/form-data">
                            <?= $data['csrf'] ?>
                            <input type="hidden" name="kind" value="<?= $kind ?>">
                            <label class="tk-addphoto"><?= $e($label) ?>
                                <input type="file" name="photo" accept="image/*" capture="environment" onchange="this.form.submit()">
                            </label>
                        </form>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <section class="tk-card" aria-labelledby="h-client">
            <h2 id="h-client">Client</h2>
            <span style="font-size:15px;"><?= $e($onsite ? $address : 'Dépôt à l\'atelier') ?></span>
            <div class="tk-btns">
                <?php if (!empty($j['phone'])): ?><a class="tk-btn" href="<?= $e($tel) ?>">Appeler</a><?php endif; ?>
                <?php if ($onsite && $address !== ''): ?><a class="tk-btn" href="<?= $e($maps) ?>" target="_blank" rel="noopener">Itinéraire</a><?php endif; ?>
                <?php if ($onsite && $waze): ?><a class="tk-btn" href="<?= $e($waze) ?>" target="_blank" rel="noopener">Waze</a><?php endif; ?>
            </div>
            <span class="tk-muted"><?= $rank <= 1 ? 'Premier rendez-vous chez ce client' : $rank . 'ᵉ intervention chez ce client' ?> · <?= $e($j['reference']) ?></span>
        </section>

        <?php if (in_array($s, ['scheduled', 'en_route', 'in_progress'], true)): ?>
            <form class="tk-inline" method="post" action="/tech/job/<?= $id ?>/statut" onsubmit="return confirm('Confirmer que le client est absent ? Le bureau sera prévenu.');">
                <?= $data['csrf'] ?>
                <input type="hidden" name="status" value="no_show">
                <button class="tk-link tk-danger-link" type="submit">Le client est absent</button>
            </form>
        <?php endif; ?>
    </main>

    <?php if ($hasFoot): ?>
        <div class="tk-foot">
            <?php if ($s === 'in_progress'): ?>
                <a class="tk-cta" href="/tech/job/<?= $id ?>/fin">J'ai terminé</a>
                <span class="tk-foot-hint"><?= ($rv ?? null) !== null && $rv['rugs'] !== [] ? 'Ensuite : signature et paiement. Les tapis se paient au retour.' : 'Ensuite : paiement et signature' ?></span>
            <?php else: ?>
                <form class="tk-inline" method="post" action="/tech/job/<?= $id ?>/statut">
                    <?= $data['csrf'] ?>
                    <?php if ($s === 'en_route' || !$onsite): ?>
                        <input type="hidden" name="status" value="in_progress">
                        <button class="tk-cta" type="submit"><?= $onsite ? 'Je suis arrivé' : 'Commencer' ?></button>
                    <?php else: ?>
                        <input type="hidden" name="status" value="en_route">
                        <button class="tk-cta" type="submit">Je pars</button>
                    <?php endif; ?>
                </form>
                <span class="tk-foot-hint"><?= $s === 'scheduled' && $onsite ? 'Le client reçoit un SMS quand vous partez' : ($onsite ? 'Le chrono démarre à votre arrivée' : 'Le chrono démarre quand vous commencez') ?></span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</body>
</html>
