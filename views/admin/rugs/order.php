<?php
/**
 * Vue : fiche d'une commande tapis — tapis (mesures, photos, étapes),
 * planification (tournée ou atelier), prix, rendu et paiement, historique.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService as RS;
use Keepnew\Rug\RugTourService as RT;
use Keepnew\Support\Clock;
use Keepnew\Support\Money;

$o = $data['o'];
$id = (int) $o['id'];
$csrf = $data['csrf'];
$canEdit = !empty($data['can_edit']);
$name = RS::customerName($o);
$phone = trim((string) ($o['phone'] ?? ''));
$tel = preg_replace('/[^0-9+]/', '', $phone);
$home = $o['mode'] === 'home';
$open = $o['status'] === 'open';
$rugs = $data['rugs'];
$active = array_values(array_filter($rugs, static fn (array $r): bool => $r['status'] !== 'cancelled'));
$toCollect = array_values(array_filter($active, static fn (array $r): bool => $r['status'] === 'to_collect'));
// Tapis déjà entre nos mains : la commande ne s'annule plus (il faut les rendre).
$held = array_values(array_filter($active, static fn (array $r): bool => in_array($r['status'], ['taken', 'atelier', 'partner', 'control', 'ready'], true)));
$allReady = $active !== [] && array_filter($active, static fn (array $r): bool => $r['status'] !== 'ready') === [];
$detail = $data['detail'];
$dt = static fn (?string $utc, string $f = 'j/m/Y à G:i'): string => $utc === null ? '' : Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC'))->format($f);
$steps = ['to_collect' => 'À collecter'] + ($o['mode'] === 'home' ? ['taken' => 'Emporté'] : []) + ['atelier' => 'Atelier', 'partner' => 'Partenaire', 'control' => 'Contrôle', 'ready' => 'Prêt', 'returned' => 'Rendu'];
$stepKeys = array_keys($steps);
$stClass = static fn (string $s): string => match ($s) {
    'to_collect' => 'kn-st-todo', 'atelier', 'control' => 'kn-st-wait', 'partner', 'taken' => 'kn-st-route',
    'ready' => 'kn-st-live', 'returned' => 'kn-st-done', default => 'kn-st-off',
};
[$ordLabel, $ordClass] = match ($o['status']) {
    'returned' => ['Rendue', 'kn-st-done'],
    'cancelled' => ['Annulée', 'kn-st-off'],
    default => [$toCollect !== [] ? 'À collecter' : ($allReady ? 'Prête à rendre' : 'En cours'), $toCollect !== [] ? 'kn-st-todo' : ($allReady ? 'kn-st-live' : 'kn-st-wait')],
};
$eventLabels = [
    'received' => 'Demande reçue', 'pickup_planned' => 'Enlèvement planifié', 'collected' => 'Tapis collecté',
    'price_changed' => 'Prix ajusté', 'partner' => 'Remis au partenaire', 'back' => 'Revenu du partenaire',
    'ready' => 'Contrôle OK', 'ready_notified' => 'Client prévenu', 'return_planned' => 'Retour planifié',
    'returned' => 'Rendu', 'absent' => 'Client absent', 'absent_decision' => 'Absence', 'edited' => 'Modifié',
    'status' => 'Étape corrigée', 'payment_fixed' => 'Paiement corrigé', 'stop_removed' => 'Retiré de la tournée', 'pickup_early' => 'Pris avant la tournée', 'return_early' => 'Rendu avant la tournée', 'cancelled' => 'Annulée',
];
$msgLabels = [
    'rug_received' => 'Demande reçue', 'rug_pickup_time' => 'Heure de passage (enlèvement)', 'rug_collected' => 'Tapis réceptionnés',
    'rug_ready' => 'Tapis prêts : choisir le retour', 'rug_return_reminder' => 'Relance : choisir le retour', 'rug_return_time' => 'Heure de passage (retour)',
];
$stopLine = static function (?array $s): string {
    if ($s === null) {
        return '';
    }
    $line = RT::whenLabel((string) $s['tour_date'], substr((string) $s['window_from'], 0, 5), substr((string) $s['window_to'], 0, 5));
    if ($s['notified_slot'] !== null) {
        $line .= ' · SMS : ' . RT::halfHourLabel((string) $s['notified_slot']);
    } elseif ($s['eta'] !== null) {
        $line .= ' · vers ' . str_replace(':', 'h', substr((string) $s['eta'], 0, 5));
    }

    return $line;
};
$_rugTitle = 'Tapis · ' . $name;
$_rugMain = 'kn-ab kn-rq';
include __DIR__ . '/_top.php';
?>
        <p class="kn-cf-back"><a href="/admin/tapis">← Tapis</a></p>

        <header class="kn-ab-head">
            <div>
                <span class="kn-st <?= $ordClass ?>"><?= $e($ordLabel) ?></span>
                <h1><?= $e($name) ?> · <?= count($active) ?> tapis</h1>
                <p class="kn-cl-sub"><?= $home ? 'Enlèvement et retour à domicile' : 'Dépôt et retrait à l\'atelier (−' . $e(Money::format((int) $detail['discount'])) . ')' ?> · reçue <?= $e($dt($o['created_at'], 'j/m/Y')) ?> <?= $o['source'] === 'phone' ? 'par téléphone' : 'depuis le site' ?></p>
            </div>
            <div class="kn-ab-actions">
                <?php if ($phone !== ''): ?><a class="kn-btn kn-btn-ghost" href="tel:<?= $e($tel) ?>">Appeler <?= $e($phone) ?></a><?php endif; ?>
                <a class="kn-btn kn-btn-ghost" href="/tapis/<?= $e($o['manage_token']) ?>" target="_blank" rel="noopener">Page du client</a>
                <?php $_rugAdmin = ($_SESSION['user_role'] ?? '') === 'admin'; $_rugCancel = $canEdit && $open && $held === []; ?>
                <?php if ($_rugCancel || $_rugAdmin): ?>
                    <details class="kn-jf-more kn-more">
                        <summary class="kn-btn kn-btn-ghost" aria-label="Plus d'actions" title="Plus d'actions">⋯</summary>
                        <div class="kn-jf-menu">
                            <?php if ($_rugCancel): ?><button type="button" class="kn-jf-menu-item is-danger" onclick="this.closest('details').open = false; document.getElementById('kn-rug-cancel').showModal();"><?= \Keepnew\Tech\Ui::icon('calendar-x', 18) ?>Annuler la commande</button><?php endif; ?>
                            <?php if ($_rugAdmin): ?><a class="kn-jf-menu-item is-danger" href="/admin/supprimer/tapis/<?= $id ?>" data-ask><?= \Keepnew\Tech\Ui::icon('trash', 18) ?>Supprimer la commande</a><?php endif; ?>
                        </div>
                    </details>
                <?php endif; ?>
            </div>
        </header>
        <?php if ($_rugCancel): ?>
            <dialog class="kn-ask" id="kn-rug-cancel" aria-labelledby="kn-rug-cancel-t">
                <form method="post" action="/admin/tapis/commande/<?= $id ?>/annuler" class="kn-ask-in">
                    <?= $csrf ?>
                    <header>
                        <h2 id="kn-rug-cancel-t">Annuler la commande <?= $e(\Keepnew\Admin\EraseService::of($name)) ?> ?</h2>
                        <p>Elle reste dans la liste, marquée « Annulée ».</p>
                    </header>
                    <div class="kn-ask-body">
                        <label class="kn-field"><span>Motif (facultatif)</span><input type="text" name="reason" maxlength="255"></label>
                        <p>Le client est retiré des tournées. Aucun message ne lui est envoyé.</p>
                    </div>
                    <footer>
                        <button type="button" class="kn-btn kn-btn-ghost" data-ask-close>Garder</button>
                        <button type="submit" class="kn-btn kn-ask-go">Annuler la commande</button>
                    </footer>
                </form>
            </dialog>
        <?php endif; ?>

        <?php if ($o['absent_status'] === 'pending'): ?>
            <div class="kn-rug-alert is-warn">
                <p><b>Client absent</b> le <?= $e($dt($o['absent_at'])) ?>. Facturer les frais de déplacement (<?= $e(Money::format((int) $data['absent_fee'])) ?>) au retour ?</p>
                <?php if ($canEdit): ?>
                <form method="post" action="/admin/tapis/commande/<?= $id ?>/absence" class="kn-rug-alert-actions">
                    <?= $csrf ?>
                    <button class="kn-btn kn-btn-sm kn-btn-primary" name="decision" value="bill">Facturer <?= $e(Money::format((int) $data['absent_fee'])) ?></button>
                    <button class="kn-btn kn-btn-sm kn-btn-ghost" name="decision" value="waive">Ne pas facturer</button>
                </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="kn-cf-grid">
            <div class="kn-cf-side">
                <?php if ($toCollect !== [] && $canEdit && $open): ?>
                    <section class="kn-cf-card kn-rug-collect">
                        <h2>Réception des tapis</h2>
                        <p class="kn-muted">Mesurez chaque tapis : le numéro est donné à l'enregistrement, écrivez-le sur l'étiquette. Si le prix change, le client reçoit le nouveau montant par e-mail.</p>
                        <form method="post" action="/admin/tapis/commande/<?= $id ?>/collecter" enctype="multipart/form-data">
                            <?= $csrf ?>
                            <?php foreach ($toCollect as $i => $r): $rid = (int) $r['id']; ?>
                                <fieldset class="kn-rug-measure">
                                    <legend>Tapis <?= $i + 1 ?> · annoncé <?= (int) $r['announced_length_cm'] ?> × <?= (int) $r['announced_width_cm'] ?> cm</legend>
                                    <?php if (!empty($r['client_note'])): ?><p class="kn-muted">« <?= $e($r['client_note']) ?> »</p><?php endif; ?>
                                    <div class="kn-rug-row">
                                        <label class="kn-field"><span>Longueur (cm)</span><input type="number" name="rug[<?= $rid ?>][length]" min="20" max="2000" value="<?= (int) $r['announced_length_cm'] ?>" inputmode="numeric"></label>
                                        <label class="kn-field"><span>Largeur (cm)</span><input type="number" name="rug[<?= $rid ?>][width]" min="20" max="2000" value="<?= (int) $r['announced_width_cm'] ?>" inputmode="numeric"></label>
                                        <label class="kn-field"><span>Matière</span><input type="text" name="rug[<?= $rid ?>][material]" maxlength="60" list="kn-rug-materials" value="<?= $e($r['material'] ?? '') ?>"></label>
                                    </div>
                                    <label class="kn-field"><span>Défauts constatés (taches, franges, trous…)</span><input type="text" name="rug[<?= $rid ?>][defects]" maxlength="500" value="<?= $e($r['defects'] ?? '') ?>"></label>
                                    <div class="kn-rug-row">
                                        <label class="kn-field"><span>Photo</span><input type="file" name="photo_<?= $rid ?>" accept="image/*" capture="environment"></label>
                                        <label class="kn-check"><input type="checkbox" name="rug[<?= $rid ?>][absent]" value="1"> Pas remis (le client le garde)</label>
                                    </div>
                                </fieldset>
                            <?php endforeach; ?>
                            <datalist id="kn-rug-materials"><option value="Laine"><option value="Synthétique"><option value="Coton"><option value="Soie"><option value="Viscose"><option value="Jute"></datalist>
                            <button type="submit" class="kn-btn kn-btn-primary">Enregistrer la réception</button>
                        </form>
                    </section>
                <?php endif; ?>

                <section class="kn-cf-card">
                    <h2>Tapis</h2>
                    <ul class="kn-rug-list">
                        <?php foreach ($rugs as $i => $r): $rid = (int) $r['id']; $st = (string) $r['status']; $pos = array_search($st, $stepKeys, true); ?>
                            <li class="kn-rug-item<?= $st === 'cancelled' ? ' is-off' : '' ?>">
                                <div class="kn-rug-item-head">
                                    <b class="kn-rug-num"><?= $e($r['number'] ?: 'Tapis ' . ($i + 1)) ?></b>
                                    <span><?= $e(RS::size($r)) ?></span>
                                    <span class="kn-st <?= $stClass($st) ?>"><?= $e($data['statuses'][$st] ?? $st) ?></span>
                                    <b class="kn-rug-price"><?= $e(Money::format((int) $r['price_cents'])) ?></b>
                                </div>
                                <?php if ($r['length_cm'] !== null && ((int) $r['length_cm'] !== (int) $r['announced_length_cm'] || (int) $r['width_cm'] !== (int) $r['announced_width_cm'])): ?>
                                    <p class="kn-muted">Annoncé <?= (int) $r['announced_length_cm'] ?> × <?= (int) $r['announced_width_cm'] ?> cm à <?= $e(Money::format((int) $r['announced_cents'])) ?></p>
                                <?php endif; ?>
                                <?php if ($pos !== false): ?>
                                    <ol class="kn-rug-steps" aria-label="Étapes">
                                        <?php foreach ($steps as $k => $label): $kp = array_search($k, $stepKeys, true); ?>
                                            <li class="<?= $kp < $pos ? 'is-done' : ($kp === $pos ? 'is-now' : '') ?>"><?= $e($label) ?></li>
                                        <?php endforeach; ?>
                                    </ol>
                                <?php endif; ?>
                                <?php if (trim((string) $r['material'] . (string) $r['defects']) !== ''): ?>
                                    <p class="kn-rug-facts"><?= $e(trim(($r['material'] ?? '') . (($r['material'] ?? '') !== '' && ($r['defects'] ?? '') !== '' ? ' · ' : '') . ($r['defects'] ?? ''))) ?></p>
                                <?php endif; ?>
                                <?php if (trim((string) $r['anomaly']) !== ''): ?>
                                    <p class="kn-alert kn-alert-warning">Anomalie : <?= $e($r['anomaly']) ?> — le retour est bloqué tant qu'elle n'est pas réglée.</p>
                                <?php endif; ?>
                                <?php if (($data['photos'][$rid] ?? []) !== []): ?>
                                    <div class="kn-rug-photos">
                                        <?php foreach ($data['photos'][$rid] as $p): ?>
                                            <a href="/admin/tapis/photo/<?= (int) $p['id'] ?>" target="_blank" rel="noopener"><img src="/admin/tapis/photo/<?= (int) $p['id'] ?>" alt="Photo <?= $e(['pickup' => 'à l\'enlèvement', 'control' => 'au contrôle', 'return' => 'au retour'][$p['stage']] ?? '') ?>" loading="lazy" width="72" height="72"></a>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($canEdit && $st !== 'cancelled' && $st !== 'to_collect'): ?>
                                    <div class="kn-rug-actions">
                                        <?php if ($st === 'taken'): ?>
                                            <form method="post" action="/admin/tapis/tapis/<?= $rid ?>/deposer" class="kn-rug-inline">
                                                <?= $csrf ?>
                                                <button type="submit" class="kn-btn kn-btn-sm kn-btn-primary">Déposé à l'atelier</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (in_array($st, ['control', 'partner', 'atelier'], true) && trim((string) $r['anomaly']) === ''): ?>
                                            <form method="post" action="/admin/tapis/tapis/<?= $rid ?>/controle" enctype="multipart/form-data" class="kn-rug-inline">
                                                <?= $csrf ?>
                                                <label class="kn-rug-file" title="Photo après nettoyage (facultatif)"><input type="file" name="photo" accept="image/*"> Photo</label>
                                                <button type="submit" class="kn-btn kn-btn-sm kn-btn-primary">Contrôle OK</button>
                                            </form>
                                        <?php endif; ?>
                                        <details class="kn-ab-pop">
                                            <summary class="kn-btn kn-btn-sm kn-btn-ghost">Modifier</summary>
                                            <form method="post" action="/admin/tapis/tapis/<?= $rid ?>/modifier" enctype="multipart/form-data" class="kn-ab-popbox">
                                                <?= $csrf ?>
                                                <p class="kn-ab-pophead"><?= $e($r['number'] ?: 'Tapis') ?></p>
                                                <div class="kn-rug-row">
                                                    <label class="kn-field"><span>Longueur (cm)</span><input type="number" name="length" min="20" max="2000" value="<?= (int) ($r['length_cm'] ?? $r['announced_length_cm']) ?>"></label>
                                                    <label class="kn-field"><span>Largeur (cm)</span><input type="number" name="width" min="20" max="2000" value="<?= (int) ($r['width_cm'] ?? $r['announced_width_cm']) ?>"></label>
                                                </div>
                                                <label class="kn-field"><span>Matière</span><input type="text" name="material" maxlength="60" value="<?= $e($r['material'] ?? '') ?>"></label>
                                                <label class="kn-field"><span>Défauts</span><input type="text" name="defects" maxlength="500" value="<?= $e($r['defects'] ?? '') ?>"></label>
                                                <label class="kn-field"><span>Ajouter une photo</span><input type="file" name="photo" accept="image/*"></label>
                                                <p class="kn-muted">Si les mesures changent, le prix est recalculé et le client reçoit un e-mail.</p>
                                                <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Enregistrer</button>
                                            </form>
                                        </details>
                                        <details class="kn-ab-pop">
                                            <summary class="kn-btn kn-btn-sm kn-btn-ghost"><?= trim((string) $r['anomaly']) !== '' ? 'Régler l\'anomalie' : 'Anomalie' ?></summary>
                                            <form method="post" action="/admin/tapis/tapis/<?= $rid ?>/anomalie" class="kn-ab-popbox">
                                                <?= $csrf ?>
                                                <p class="kn-ab-pophead">Anomalie</p>
                                                <label class="kn-field"><span>Ce qui ne va pas (videz le champ quand c'est réglé)</span><input type="text" name="anomaly" maxlength="500" value="<?= $e($r['anomaly'] ?? '') ?>" placeholder="Tache persistante, frange abîmée…"></label>
                                                <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Enregistrer</button>
                                            </form>
                                        </details>
                                        <details class="kn-ab-pop">
                                            <summary class="kn-btn kn-btn-sm kn-btn-ghost">Corriger l'étape</summary>
                                            <form method="post" action="/admin/tapis/tapis/<?= $rid ?>/etape" class="kn-ab-popbox">
                                                <?= $csrf ?>
                                                <p class="kn-ab-pophead">Corriger l'étape</p>
                                                <label class="kn-field"><span>Étape</span>
                                                    <select name="status">
                                                        <?php foreach ($data['statuses'] as $k => $label): if ($k === 'cancelled' || $k === 'to_collect' || ($k === 'taken' && $k !== $st)) { continue; } ?>
                                                            <option value="<?= $e($k) ?>"<?= $k === $st ? ' selected' : '' ?>><?= $e($label) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </label>
                                                <p class="kn-muted">Pour rattraper une erreur. Aucun message n'est envoyé.</p>
                                                <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Corriger</button>
                                            </form>
                                        </details>
                                    </div>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>

                <section class="kn-cf-card">
                    <h2>Historique</h2>
                    <ul class="kn-rq-facts">
                        <?php foreach ($data['events'] as $ev): ?>
                            <li>
                                <b><?= $e($eventLabels[$ev['kind']] ?? $ev['kind']) ?></b><?= $ev['rug_number'] ? ' · ' . $e($ev['rug_number']) : '' ?><?= $ev['note'] ? ' — ' . $e($ev['note']) : '' ?>
                                <br><small class="kn-muted"><?= $e($dt($ev['created_at'])) ?><?= $ev['user_name'] ? ' · ' . $e($ev['user_name']) : ($ev['tech_name'] ? ' · ' . $e($ev['tech_name']) : '') ?></small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            </div>

            <aside class="kn-cf-side">
                <section class="kn-cf-card">
                    <h2>Client</h2>
                    <dl class="kn-rq-dl">
                        <dt>Nom</dt><dd><a href="/admin/client/<?= (int) $o['customer_id'] ?>"><?= $e($name) ?></a></dd>
                        <?php if ($phone !== ''): ?><dt>Téléphone</dt><dd><a href="tel:<?= $e($tel) ?>"><?= $e($phone) ?></a></dd><?php endif; ?>
                        <?php if (!empty($o['email'])): ?><dt>E-mail</dt><dd><?= $e($o['email']) ?></dd><?php endif; ?>
                        <?php if ($home && RS::place($o) !== ''): ?><dt>Adresse</dt><dd><?= $e(RS::place($o)) ?></dd><?php endif; ?>
                    </dl>
                </section>

                <section class="kn-cf-card">
                    <h2>Prix</h2>
                    <table class="kn-rug-price-table">
                        <?php foreach ($active as $i => $r): ?>
                            <tr><td><?= $e($r['number'] ?: 'Tapis ' . ($i + 1)) ?> <small class="kn-muted"><?= $e(RS::size($r)) ?></small></td><td><?= $e(Money::format((int) ($detail['lines'][$i] ?? $r['price_cents']))) ?></td></tr>
                        <?php endforeach; ?>
                        <?php if ($detail['minimum'] > 0): ?><tr><td>Complément minimum de commande</td><td><?= $e(Money::format((int) $detail['minimum'])) ?></td></tr><?php endif; ?>
                        <?php if ($detail['discount'] > 0): ?><tr><td>Remise dépôt et retrait à l'atelier</td><td>−<?= $e(Money::format((int) $detail['discount'])) ?></td></tr><?php endif; ?>
                        <?php if ($detail['fee'] > 0): ?><tr><td>Frais de déplacement (absence)</td><td><?= $e(Money::format((int) $detail['fee'])) ?></td></tr><?php endif; ?>
                        <tr class="is-total"><td>Total TVAC</td><td><?= $e(Money::format((int) $detail['due'])) ?></td></tr>
                    </table>
                    <?php if ((int) $o['announced_cents'] !== (int) $o['total_cents']): ?>
                        <p class="kn-muted">Prix annoncé à la demande : <s><?= $e(Money::format((int) $o['announced_cents'])) ?></s></p>
                    <?php endif; ?>
                </section>

                <section class="kn-cf-card">
                    <h2><?= $home ? 'Tournées' : 'Atelier' ?></h2>
                    <dl class="kn-rq-dl">
                        <?php if ($home): ?>
                            <?php $takenAt = array_filter(array_column($rugs, 'collected_at')); $takenOn = $takenAt !== [] ? \Keepnew\Support\Clock::format(new DateTimeImmutable(min($takenAt), new DateTimeZone('UTC')), 'd/m/Y') : null; ?>
                            <dt>Enlèvement</dt><dd><?= $data['pickup'] !== null ? $e($stopLine($data['pickup'])) . ($data['pickup']['tour_status'] !== 'validated' && $data['pickup']['status'] === 'planned' ? '<br><small class="kn-muted">Heure envoyée à la validation de la tournée</small>' : '') : ($toCollect !== [] ? '<em>À planifier</em>' : ($takenOn !== null ? 'Pris le ' . $e($takenOn) : '—')) ?></dd>
                            <dt>Retour</dt><dd><?= $data['return'] !== null ? $e($stopLine($data['return'])) : ($o['returned_at'] !== null ? 'Rendu le ' . $e(\Keepnew\Support\Clock::format(new DateTimeImmutable((string) $o['returned_at'], new DateTimeZone('UTC')), 'd/m/Y')) : ($o['ready_notified_at'] !== null ? '<em>Le client choisit sur sa page</em>' : '<em>Après le nettoyage</em>')) ?></dd>
                        <?php else: ?>
                            <dt>Dépôt</dt><dd><?= $o['dropoff_on'] !== null ? $e(RT::whenLabel((string) $o['dropoff_on'], substr((string) $o['dropoff_from'], 0, 5), substr((string) $o['dropoff_to'], 0, 5))) : '<em>À fixer</em>' ?></dd>
                            <dt>Retrait</dt><dd><?= $o['return_on'] !== null ? $e(RT::whenLabel((string) $o['return_on'], substr((string) $o['return_from'], 0, 5), substr((string) $o['return_to'], 0, 5))) : ($o['ready_notified_at'] !== null ? '<em>Le client choisit sur sa page</em>' : '<em>Après le nettoyage</em>') ?></dd>
                        <?php endif; ?>
                    </dl>
                    <?php
                    $current = $data['next_kind'] === 'return' ? $data['return'] : $data['pickup'];
                    $canPlan = $canEdit && $open && ($data['next_kind'] === 'pickup' ? $toCollect !== [] : true);
                    ?>
                    <?php if ($canEdit && $current !== null && $current['status'] === 'planned'): ?>
                        <form method="post" action="/admin/tapis/commande/<?= $id ?>/retirer-arret" class="kn-rug-inline">
                            <?= $csrf ?><input type="hidden" name="stop_id" value="<?= (int) $current['id'] ?>">
                            <a class="kn-btn kn-btn-sm kn-btn-ghost" href="/admin/tapis/tournee/<?= (int) $current['tour_id'] ?>">Voir la tournée</a>
                            <button type="submit" class="kn-btn kn-btn-sm kn-btn-ghost">Retirer de la tournée</button>
                        </form>
                    <?php elseif ($canPlan): ?>
                        <form method="post" action="/admin/tapis/commande/<?= $id ?>/planifier" class="kn-rug-plan">
                            <?= $csrf ?>
                            <input type="hidden" name="kind" value="<?= $e($data['next_kind']) ?>">
                            <?php if ($home): ?>
                                <label class="kn-field"><span><?= $data['next_kind'] === 'return' ? 'Tournée de retour' : 'Tournée d\'enlèvement' ?></span>
                                    <select name="tour_id" required>
                                        <option value="">Choisir…</option>
                                        <?php foreach ($data['tour_choices'] as $t): $fit = $data['fits'][(int) $t['id']] ?? false; ?>
                                            <option value="<?= (int) $t['id'] ?>"><?= $e(RT::whenLabel((string) $t['tour_date'], substr((string) $t['window_from'], 0, 5), substr((string) $t['window_to'], 0, 5))) ?><?= $fit ? '' : ' — complète' ?><?= $t['status'] === 'validated' ? ' (validée)' : ($t['status'] === 'closed' ? ' (fermée)' : '') ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label class="kn-check"><input type="checkbox" name="force" value="1"> Ajouter même si la tournée est complète</label>
                            <?php else: ?>
                                <label class="kn-field"><span><?= $data['next_kind'] === 'return' ? 'Créneau de retrait' : 'Créneau de dépôt' ?></span>
                                    <select name="slot" required>
                                        <option value="">Choisir…</option>
                                        <?php foreach ($data['atelier_slots'] as $s): ?>
                                            <option value="<?= $e($s['date'] . '|' . $s['from'] . '|' . $s['to']) ?>"><?= $e($s['label']) ?><?= $s['covered'] ? '' : ' — personne à l\'atelier' ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            <?php endif; ?>
                            <button type="submit" class="kn-btn kn-btn-sm kn-btn-primary">Planifier</button>
                        </form>
                    <?php endif; ?>
                </section>

                <?php if ($canEdit && $open && $allReady): ?>
                    <section class="kn-cf-card">
                        <h2>Rendre et encaisser</h2>
                        <form method="post" action="/admin/tapis/commande/<?= $id ?>/rendu">
                            <?= $csrf ?>
                            <p>À encaisser : <b><?= $e(Money::format((int) $detail['due'])) ?></b> TVAC</p>
                            <label class="kn-field"><span>Moyen de paiement</span>
                                <select name="method" required>
                                    <?php foreach ($data['methods'] as $k => $label): ?><option value="<?= $e($k) ?>"><?= $e($label) ?></option><?php endforeach; ?>
                                </select>
                            </label>
                            <?php $_cash = ['choices' => $data['cash_holders'] ?? [], 'selected' => null]; include dirname(__DIR__) . '/_cash_holder.php'; ?>
                            <p class="kn-muted">Particulier sous le seuil : le ticket TVA part tout de suite par e-mail. Sinon, un brouillon de facture vous attend dans Finances → Factures.</p>
                            <button type="submit" class="kn-btn kn-btn-primary">Tapis rendus</button>
                        </form>
                    </section>
                <?php endif; ?>

                <?php if ($data['booking'] !== null): ?>
                    <section class="kn-cf-card">
                        <h2>Facturation</h2>
                        <p><a href="/admin/job/<?= (int) $data['booking']['job_id'] ?>">Prestation <?= $e($data['booking']['reference']) ?></a></p>
                        <?php if ($data['invoice'] !== null): ?>
                            <p><a href="/admin/factures/<?= (int) $data['invoice']['id'] ?><?= $data['invoice']['number'] === null ? '/brouillon' : '' ?>"><?= $data['invoice']['number'] !== null ? 'Facture ' . $e($data['invoice']['number']) : 'Brouillon de facture à valider' ?></a></p>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <section class="kn-cf-card">
                    <h2>Note interne</h2>
                    <?php if ($canEdit): ?>
                        <form method="post" action="/admin/tapis/commande/<?= $id ?>/note">
                            <?= $csrf ?>
                            <label class="kn-field"><span class="kn-visually-hidden">Note interne</span><textarea name="notes" rows="3" maxlength="2000"><?= $e($o['notes'] ?? '') ?></textarea></label>
                            <button type="submit" class="kn-btn kn-btn-sm kn-btn-ghost">Enregistrer</button>
                        </form>
                    <?php else: ?>
                        <p><?= nl2br($e($o['notes'] ?? '—')) ?></p>
                    <?php endif; ?>
                </section>

                <?php if ($data['log'] !== []): ?>
                    <section class="kn-cf-card">
                        <h2>Messages au client</h2>
                        <ul class="kn-rq-facts">
                            <?php foreach ($data['log'] as $m): ?>
                                <li>
                                    <?= $e($msgLabels[$m['event_key']] ?? (string) $m['event_key']) ?> · <?= $m['channel'] === 'sms' ? 'SMS' : 'e-mail' ?>
                                    <br><small class="kn-muted"><?= match ($m['status']) {
                                        'sent' => 'Envoyé le ' . $e($dt($m['sent_at'])),
                                        'pending' => 'Prévu le ' . $e($dt($m['scheduled_at'])),
                                        'failed' => 'Échec' . ($m['error'] ? ' : ' . $e((string) $m['error']) : ''),
                                        default => 'Non envoyé' . ($m['error'] ? ' (' . $e((string) $m['error']) . ')' : ''),
                                    } ?></small>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endif; ?>
            </aside>
        </div>
<?php include __DIR__ . '/_bottom.php'; ?>
