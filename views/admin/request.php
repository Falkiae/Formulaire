<?php
/**
 * Vue : fiche d'une demande — ce que le client demande, devis (préparation,
 * envoi, suivi), planification, client, note interne, suivi et messages.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Request\QuotePdf;
use Keepnew\Request\QuoteService as QS;
use Keepnew\Request\RequestService as RS;
use Keepnew\Support\Clock;
use Keepnew\Support\Money;

$r = $data['r'];
$id = (int) $r['id'];
$status = (string) $r['status'];
$name = RS::customerName($r);
$first = trim((string) ($r['first_name'] ?? '')) ?: $name;
$phone = trim((string) ($r['phone'] ?? ''));
$tel = preg_replace('/[^0-9+]/', '', $phone);
$canEdit = !empty($data['can_edit']);
$draft = $data['draft'];
$latest = $data['latest'];
$isMsg = $r['kind'] === 'message';
$closed = in_array($status, ['refused', 'no_answer', 'closed', 'handled', 'archived'], true);
$csrf = $data['csrf'];
$dt = static fn (?string $utc, string $f = 'j/m/Y à G:i'): string => $utc === null ? '' : Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC'))->format($f);
$day = static fn (?string $ymd): string => $ymd === null ? '' : (new \DateTimeImmutable($ymd))->format('j/m/Y');
$euro = static fn (int $c): string => number_format($c / 100, 2, ',', ' ');
[$stLabel, $stClass] = match ($status) {
    'new' => [$isMsg ? 'À traiter' : 'Nouvelle', 'kn-st-todo'],
    'handled' => ['Traité', 'kn-st-done'],
    'quote_sent' => ['Devis envoyé', 'kn-st-wait'],
    'accepted' => ['Devis accepté', 'kn-st-live'],
    'to_schedule' => ['Date à fixer', 'kn-st-live'],
    'scheduled' => ['Prestation créée', 'kn-st-done'],
    default => [RS::STATUSES[$status] ?? $status, 'kn-st-off'],
};
$eventLabels = [
    'received' => 'Reçue', 'quote_draft' => 'Devis', 'quote_sent' => 'Devis envoyé', 'quote_viewed' => 'Ouvert',
    'quote_reminder' => 'Relance', 'quote_accepted' => 'Accepté', 'quote_refused' => 'Refusé', 'question' => 'Question',
    'preference' => 'Préférence', 'call' => 'Appel', 'closed' => 'Classée', 'reopened' => 'Rouverte',
    'scheduled' => 'Planifiée', 'no_answer' => 'Sans réponse',
    'reply' => 'Réponse', 'status' => 'Statut', 'converted' => 'Transformé',
];
$msgLabels = [
    'request_received' => $isMsg ? 'Message bien reçu' : 'Demande bien reçue', 'request_reply' => 'Réponse de l\'équipe', 'quote_sent' => 'Devis envoyé (PDF joint)',
    'quote_reminder' => 'Relance à 3 jours', 'quote_reminder_last' => 'Relance à 10 jours', 'quote_accepted' => 'Devis accepté',
];
$canSchedule = $canEdit && !$isMsg && $r['booking_id'] === null && !$closed
    && ($status !== 'quote_sent') && ($r['kind'] !== 'quote' || $status === 'accepted' || $status === 'to_schedule');
$lines = $draft['lines'] ?? [];
if ($draft !== null && $lines === []) {
    $lines = [['label' => '', 'quantity' => '1', 'unit_price_cents' => 0]];
}
$old = $data['old'] ?? [];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e((string) $r['title']) ?> — Demandes — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap kn-ab kn-rq">
        <p class="kn-cf-back"><a href="/admin/demandes">← Demandes</a></p>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error"><?= $e($data['error']) ?></p><?php endif; ?>

        <header class="kn-ab-head">
            <div>
                <span class="kn-st <?= $stClass ?>"><?= $e($stLabel) ?></span>
                <h1><?= $e((string) $r['title']) ?></h1>
                <p class="kn-cl-sub"><?= $e($name) ?> · <?= $e(RS::KINDS[$r['kind']] ?? '') ?> · reçue <?= $e(RS::ago($r['created_at'])) ?> <?= $r['source'] === 'phone' ? 'par téléphone' : 'depuis le site' ?></p>
            </div>
            <div class="kn-ab-actions">
                <?php if ($phone !== ''): ?>
                    <a class="kn-btn kn-btn-ghost" href="tel:<?= $e($tel) ?>">Appeler <?= $e($phone) ?></a>
                <?php endif; ?>
                <?php if ($canEdit): ?>
                    <details class="kn-ab-pop">
                        <summary class="kn-btn kn-btn-ghost">Noter un appel</summary>
                        <form method="post" action="/admin/demande/<?= $id ?>/appel" class="kn-ab-popbox">
                            <?= $csrf ?>
                            <p class="kn-ab-pophead">Noter un appel</p>
                            <label class="kn-field"><span>Ce qui a été dit</span>
                                <input type="text" name="note" maxlength="400" placeholder="Pas de réponse, rappeler jeudi…" list="kn-rq-calls">
                            </label>
                            <datalist id="kn-rq-calls">
                                <option value="Pas de réponse, message laissé">
                                <option value="Date convenue au téléphone">
                                <option value="Rappeler plus tard">
                            </datalist>
                            <?php if ($r['booking_id'] === null && !$closed && $status !== 'to_schedule'): ?>
                                <label class="kn-check"><input type="checkbox" name="status" value="to_schedule"> D'accord pour planifier : passer en « Date à fixer »</label>
                            <?php endif; ?>
                            <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Enregistrer</button>
                        </form>
                    </details>
                    <?php if ($isMsg): ?>
                        <form method="post" action="/admin/demande/<?= $id ?>/statut" class="kn-ab-inline">
                            <?= $csrf ?>
                            <label class="kn-visually-hidden" for="kn-msg-status">Statut du message</label>
                            <select id="kn-msg-status" name="status" onchange="this.form.submit()">
                                <?php foreach (RS::MESSAGE_STATUSES as $k => $label): ?>
                                    <option value="<?= $e($k) ?>"<?= ($status === $k || ($k === 'new' && !isset(RS::MESSAGE_STATUSES[$status]))) ? ' selected' : '' ?>><?= $e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <noscript><button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Changer</button></noscript>
                        </form>
                    <?php elseif ($closed): ?>
                        <form method="post" action="/admin/demande/<?= $id ?>/rouvrir"><?= $csrf ?><button type="submit" class="kn-btn kn-btn-ghost">Rouvrir</button></form>
                    <?php elseif ($status !== 'scheduled'): ?>
                        <details class="kn-ab-pop">
                            <summary class="kn-btn kn-btn-ghost">Classer sans suite</summary>
                            <form method="post" action="/admin/demande/<?= $id ?>/classer" class="kn-ab-popbox">
                                <?= $csrf ?>
                                <p class="kn-ab-pophead">Classer sans suite</p>
                                <label class="kn-field"><span>Motif (facultatif)</span>
                                    <input type="text" name="reason" maxlength="255" placeholder="Hors zone, trop cher, doublon…">
                                </label>
                                <p class="kn-muted">Un devis envoyé ne pourra plus être accepté.</p>
                                <button type="submit" class="kn-btn kn-btn-danger kn-btn-sm">Classer</button>
                            </form>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </header>

        <div class="kn-cf-grid">
            <div class="kn-cf-side">
                <section class="kn-cf-card">
                    <h2><?= $isMsg ? 'Message du client' : 'Ce que le client demande' ?></h2>
                    <dl class="kn-rq-dl">
                        <?php if (!empty($r['service_name'])): ?><dt>Service</dt><dd><?= $e((string) $r['service_name']) ?></dd><?php endif; ?>
                        <?php foreach ($data['details'] as [$label, $value]): ?>
                            <dt><?= $e($label) ?></dt><dd><?= $e($value) ?></dd>
                        <?php endforeach; ?>
                        <?php if ($r['estimate_cents'] !== null): ?>
                            <dt><?= $r['kind'] === 'terrace' ? 'Prix du simulateur' : 'Estimation' ?></dt><dd><b><?= $e(Money::format((int) $r['estimate_cents'])) ?></b> TVAC</dd>
                        <?php endif; ?>
                        <?php if (RS::place($r) !== ''): ?><dt>Lieu</dt><dd><?= $e(RS::place($r)) ?></dd><?php endif; ?>
                        <?php if (!empty($r['preferred_days'])): ?><dt>Préférence</dt><dd><?= $e((string) $r['preferred_days']) ?></dd><?php endif; ?>
                        <?php if (!empty($r['source_page'])): ?><dt>Page du site</dt><dd class="kn-muted"><?= $e((string) $r['source_page']) ?></dd><?php endif; ?>
                    </dl>
                    <?php if (!empty($r['message'])): ?>
                        <blockquote class="kn-rq-msg"><?= nl2br($e((string) $r['message'])) ?></blockquote>
                    <?php endif; ?>
                    <?php if ($data['photos'] !== []): ?>
                        <div class="kn-rq-photos">
                            <?php foreach ($data['photos'] as $p): ?>
                                <a href="/admin/demande/photo/<?= (int) $p['id'] ?>" target="_blank" rel="noopener"><img src="/admin/demande/photo/<?= (int) $p['id'] ?>" alt="Photo envoyée par le client" loading="lazy"></a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <?php if ($isMsg && $canEdit): ?>
                    <section class="kn-cf-card" id="repondre">
                        <div class="kn-cf-card-head">
                            <h2>Répondre par e-mail</h2>
                            <?php if (!empty($r['email'])): ?><span class="kn-muted">à <?= $e((string) $r['email']) ?></span><?php endif; ?>
                        </div>
                        <?php if (trim((string) $r['email']) === ''): ?>
                            <p class="kn-muted">Pas d'e-mail pour ce client : appelez-le, ou <a href="/admin/client/<?= (int) $r['customer_id'] ?>">ajoutez son e-mail sur sa fiche</a>.</p>
                        <?php else: ?>
                            <form method="post" action="/admin/demande/<?= $id ?>/repondre" class="kn-rq-reply">
                                <?= $csrf ?>
                                <label class="kn-field"><span class="kn-visually-hidden">Votre réponse</span>
                                    <textarea name="reply" rows="8" maxlength="10000" required placeholder="Oui, le velours se nettoie très bien…"><?= $e((string) ($old['reply'] ?? '')) ?></textarea>
                                </label>
                                <p class="kn-muted kn-rq-reply-hint">« Bonjour <?= $e($first) ?>, » et la signature « L'équipe Keepnew » sont ajoutés automatiquement. Le client peut répondre directement à l'e-mail.</p>
                                <div class="kn-ab-actions kn-rq-reply-foot">
                                    <label class="kn-check"><input type="checkbox" name="mark_handled" value="1"<?= $status === 'new' ? ' checked' : '' ?>> Passer en « Traité » après l'envoi</label>
                                    <button type="submit" class="kn-btn kn-btn-primary" onclick="return confirm('Envoyer la réponse à <?= $e(addslashes($first)) ?> ?')">Envoyer la réponse</button>
                                </div>
                            </form>
                            <?php if (!empty($r['last_reply'])): ?>
                                <details class="kn-rq-last">
                                    <summary>Dernière réponse envoyée</summary>
                                    <blockquote class="kn-rq-msg"><?= nl2br($e((string) $r['last_reply'])) ?></blockquote>
                                </details>
                            <?php endif; ?>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <?php if (!$isMsg && ($r['kind'] !== 'terrace' || $data['quotes'] !== [])): ?>
                <section class="kn-cf-card" id="devis">
                    <div class="kn-cf-card-head">
                        <h2>Devis</h2>
                        <?php if ($latest !== null): ?><span class="kn-muted"><?= $e((string) $latest['number']) ?></span><?php endif; ?>
                    </div>

                    <?php if ($latest !== null && $draft === null): ?>
                        <?php
                        [$qLabel, $qClass] = match ($latest['status']) {
                            'sent' => [QS::isOpen($latest) ? 'En attente de réponse' : 'Plus valable', QS::isOpen($latest) ? 'kn-st-wait' : 'kn-st-off'],
                            'accepted' => ['Accepté le ' . $dt($latest['accepted_at'], 'j/m/Y'), 'kn-st-done'],
                            'refused' => ['Refusé le ' . $dt($latest['refused_at'], 'j/m/Y'), 'kn-st-off'],
                            default => ['Expiré', 'kn-st-off'],
                        };
                        ?>
                        <p><span class="kn-st <?= $qClass ?>"><?= $e($qLabel) ?></span></p>
                        <table class="kn-rq-lines">
                            <thead><tr><th>Prestation</th><th>Qté</th><th>Prix TVAC</th><th>Total</th></tr></thead>
                            <tbody>
                            <?php foreach ($latest['lines'] as $l): ?>
                                <tr><td><?= $e((string) $l['label']) ?></td><td><?= $e(QS::qty($l['quantity'])) ?></td><td><?= $e(Money::format((int) $l['unit_price_cents'])) ?></td><td><?= $e(Money::format((int) $l['total_cents'])) ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                            <tfoot><tr><td colspan="3">Total TVAC</td><td><b><?= $e(Money::format((int) $latest['total_cents'])) ?></b></td></tr></tfoot>
                        </table>
                        <ul class="kn-rq-facts">
                            <li>Envoyé le <?= $e($dt($latest['sent_at'])) ?> · valable jusqu'au <?= $e($day($latest['valid_until'])) ?></li>
                            <li><?= $latest['viewed_at'] !== null ? 'Ouvert le ' . $e($dt($latest['viewed_at'])) . ((int) $latest['views'] > 1 ? ' (' . (int) $latest['views'] . ' fois)' : '') : 'Pas encore ouvert par le client' ?></li>
                            <?php if ($latest['reminded1_at'] !== null): ?><li>Relancé le <?= $e($dt($latest['reminded1_at'], 'j/m')) ?><?= $latest['reminded2_at'] !== null ? ' et le ' . $e($dt($latest['reminded2_at'], 'j/m')) : '' ?></li><?php endif; ?>
                            <?php if ((int) $latest['duration_min'] > 0): ?><li>Durée prévue : <?= $e(QuotePdf::duration((int) $latest['duration_min'])) ?></li><?php endif; ?>
                            <?php if (!empty($latest['refuse_reason'])): ?><li>Motif du refus : « <?= $e((string) $latest['refuse_reason']) ?> »</li><?php endif; ?>
                        </ul>
                        <?php if (!empty($latest['question'])): ?>
                            <div class="kn-rq-question">
                                <b>Question du client (<?= $e($dt($latest['question_at'])) ?>)</b>
                                <p><?= nl2br($e((string) $latest['question'])) ?></p>
                                <?php if ($latest['status'] === 'sent'): ?><small>Les relances sont suspendues : répondez au client par téléphone ou e-mail, puis révisez le devis si besoin.</small><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <div class="kn-ab-actions">
                            <a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/demande/<?= $id ?>/devis/<?= (int) $latest['id'] ?>/pdf" target="_blank" rel="noopener">Voir le PDF</a>
                            <?php if ($canEdit && in_array($latest['status'], ['sent', 'expired', 'refused'], true) && $r['booking_id'] === null): ?>
                                <form method="post" action="/admin/demande/<?= $id ?>/devis/<?= (int) $latest['id'] ?>/reviser"><?= $csrf ?><button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Réviser le devis</button></form>
                            <?php endif; ?>
                        </div>
                    <?php elseif ($draft === null): ?>
                        <p class="kn-muted">Aucun devis pour l'instant.</p>
                        <?php if ($canEdit && !$closed): ?>
                            <form method="post" action="/admin/demande/<?= $id ?>/devis"><?= $csrf ?><button type="submit" class="kn-btn kn-btn-primary">Faire le devis</button></form>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($draft !== null && $canEdit): ?>
                        <form method="post" action="/admin/demande/<?= $id ?>/devis/<?= (int) $draft['id'] ?>" class="kn-rq-editor" data-kn-quote>
                            <?= $csrf ?>
                            <p class="kn-muted">Brouillon<?= $latest !== null ? ' (révision du devis ' . $e((string) $latest['number']) . ')' : '' ?> : les prix s'entendent TVA 21 % comprise. Le numéro est donné à l'envoi.</p>
                            <div class="kn-rq-edit-head" aria-hidden="true"><span>Prestation</span><span>Qté</span><span>Prix TVAC</span><span>Total</span><span></span></div>
                            <div data-kn-lines>
                                <?php foreach ($lines as $l): ?>
                                    <div class="kn-rq-edit-row" data-kn-line>
                                        <input type="text" name="label[]" value="<?= $e((string) $l['label']) ?>" placeholder="Libellé de la prestation" aria-label="Libellé" maxlength="255">
                                        <input type="text" name="qty[]" value="<?= $e(QS::qty($l['quantity'])) ?>" inputmode="decimal" aria-label="Quantité">
                                        <input type="text" name="price[]" value="<?= (int) $l['unit_price_cents'] > 0 ? $e($euro((int) $l['unit_price_cents'])) : '' ?>" inputmode="decimal" placeholder="0,00" aria-label="Prix unitaire TVAC">
                                        <output data-kn-total>—</output>
                                        <button type="button" class="kn-rq-del" data-kn-del aria-label="Retirer la ligne">×</button>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-add>+ Ajouter une ligne</button>
                            <dl class="kn-rq-totals">
                                <dt>Total HTVA</dt><dd data-kn-ht>—</dd>
                                <dt>TVA 21 %</dt><dd data-kn-vat>—</dd>
                                <dt>Total TVAC</dt><dd data-kn-ttc><b>—</b></dd>
                            </dl>
                            <div class="kn-ab-grid2">
                                <label class="kn-field"><span>Valable jusqu'au</span>
                                    <input type="date" name="valid_until" value="<?= $e((string) ($draft['valid_until'] ?? '')) ?>">
                                    <small class="kn-muted">Vide : <?= (int) $data['valid_days'] ?> jours à partir de l'envoi.</small>
                                </label>
                                <label class="kn-field"><span>Durée prévue</span>
                                    <input type="text" name="duration" value="<?= (int) $draft['duration_min'] > 0 ? $e(QuotePdf::duration((int) $draft['duration_min'])) : '' ?>" placeholder="ex. 2 h 30">
                                </label>
                            </div>
                            <label class="kn-field"><span>Mot pour le client (sur le devis)</span>
                                <textarea name="note" rows="3" maxlength="2000" placeholder="Bonjour, voici notre proposition…"><?= $e((string) ($draft['note'] ?? '')) ?></textarea>
                            </label>
                            <div class="kn-ab-actions">
                                <button type="submit" name="action" value="save" class="kn-btn kn-btn-ghost">Enregistrer</button>
                                <button type="submit" name="action" value="preview" formtarget="_blank" class="kn-btn kn-btn-ghost">Aperçu du PDF</button>
                                <?php if (trim((string) $r['email']) !== ''): ?>
                                    <button type="submit" name="action" value="send" class="kn-btn kn-btn-primary" onclick="return confirm('Envoyer le devis à <?= $e(addslashes($first)) ?> (<?= $e(addslashes((string) $r['email'])) ?>) ?')">Envoyer le devis à <?= $e($first) ?></button>
                                <?php else: ?>
                                    <span class="kn-muted">Pas d'e-mail : <a href="/admin/client/<?= (int) $r['customer_id'] ?>">ajoutez-le sur la fiche client</a> pour envoyer le devis.</span>
                                <?php endif; ?>
                            </div>
                        </form>
                    <?php endif; ?>
                </section>
                <?php endif; ?>

                <?php if ($data['booking'] !== null): ?>
                    <?php $b = $data['booking']; ?>
                    <section class="kn-cf-card">
                        <h2>Prestation</h2>
                        <p><b><?= $e((string) $b['reference']) ?></b> ·
                            <?= $b['scheduled_start'] !== null ? 'le ' . $e($dt($b['scheduled_start'])) : 'date à fixer' ?></p>
                        <?php if ($b['job_id'] !== null): ?><a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/job/<?= (int) $b['job_id'] ?>">Ouvrir la prestation</a><?php endif; ?>
                    </section>
                <?php elseif ($canSchedule): ?>
                    <section class="kn-cf-card">
                        <h2>Planifier</h2>
                        <p class="kn-muted">Crée la prestation <?= $latest !== null && $latest['status'] === 'accepted' ? 'avec les lignes du devis accepté' : ($r['estimate_cents'] !== null ? 'au prix du simulateur' : 'au prix du catalogue') ?>. Vous fixez ensuite la date convenue au téléphone sur la fiche prestation.</p>
                        <form method="post" action="/admin/demande/<?= $id ?>/planifier" class="kn-ab-inline">
                            <?= $csrf ?>
                            <label class="kn-field"><span>Service</span>
                                <select name="service_id" required>
                                    <option value="">Choisir…</option>
                                    <?php
                                    $preset = (int) ($r['service_id'] ?? 0);
                                    if ($preset === 0 && $r['kind'] === 'terrace') {
                                        foreach ($data['services'] as $s) {
                                            if (mb_stripos((string) $s['name'], 'terrasse') !== false) { $preset = (int) $s['id']; break; }
                                        }
                                    }
                                    ?>
                                    <?php foreach ($data['services'] as $s): ?>
                                        <option value="<?= (int) $s['id'] ?>"<?= (int) $s['id'] === $preset ? ' selected' : '' ?>><?= $e((string) $s['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <?php if ($r['address_id'] === null): ?>
                                <?php $cityParts = preg_match('/^\s*(\d{4})\s+(.+)$/u', (string) ($r['city'] ?? ''), $cm) ? [$cm[1], $cm[2]] : ['', (string) ($r['city'] ?? '')]; ?>
                                <p class="kn-muted kn-rq-addr-hint">Lieu de prestation (à domicile) : la demande n'a pas d'adresse complète. Laissez la rue vide si le client vient à l'atelier.</p>
                                <div class="kn-rq-addr">
                                    <label class="kn-field kn-rq-addr-street"><span>Rue</span><input type="text" name="street" autocomplete="off"></label>
                                    <label class="kn-field kn-rq-addr-num"><span>N°</span><input type="text" name="number" autocomplete="off"></label>
                                    <label class="kn-field kn-rq-addr-num"><span>Code postal</span><input type="text" name="postal_code" value="<?= $e($cityParts[0]) ?>" inputmode="numeric"></label>
                                    <label class="kn-field"><span>Localité</span><input type="text" name="city" value="<?= $e($cityParts[1]) ?>"></label>
                                </div>
                            <?php endif; ?>
                            <button type="submit" class="kn-btn kn-btn-primary">Créer la prestation</button>
                        </form>
                    </section>
                <?php endif; ?>
            </div>

            <aside class="kn-cf-side">
                <section class="kn-cf-card">
                    <div class="kn-cf-card-head">
                        <h2>Client</h2>
                        <a href="/admin/client/<?= (int) $r['customer_id'] ?>" class="kn-muted">Fiche</a>
                    </div>
                    <p><b><?= $e($name) ?></b><?php if (!empty($r['company_name']) && trim((string) $r['first_name'] . $r['last_name']) !== ''): ?><br><small class="kn-muted"><?= $e(trim($r['first_name'] . ' ' . $r['last_name'])) ?></small><?php endif; ?></p>
                    <ul class="kn-rq-facts">
                        <?php if ($phone !== ''): ?><li><a href="tel:<?= $e($tel) ?>"><?= $e($phone) ?></a></li><?php endif; ?>
                        <?php if (!empty($r['email'])): ?><li><a href="mailto:<?= $e((string) $r['email']) ?>"><?= $e((string) $r['email']) ?></a></li><?php endif; ?>
                        <?php if (!empty($r['vat_number'])): ?><li>TVA <?= $e((string) $r['vat_number']) ?></li><?php endif; ?>
                    </ul>
                    <?php $h = $data['history']; ?>
                    <?php if ($h !== null && ($h['bookings'] > 0 || $h['requests'] > 0)): ?>
                        <p class="kn-rq-known"><b>Client connu</b> ·
                            <?= $h['bookings'] > 0 ? (int) $h['bookings'] . ' prestation' . ($h['bookings'] > 1 ? 's' : '') : '' ?>
                            <?= $h['bookings'] > 0 && $h['requests'] > 0 ? ' · ' : '' ?>
                            <?= $h['requests'] > 0 ? (int) $h['requests'] . ' autre' . ($h['requests'] > 1 ? 's' : '') . ' demande' . ($h['requests'] > 1 ? 's' : '') : '' ?>
                            <?php if (!empty($h['last']['last_at'])): ?><br><small class="kn-muted">Dernier passage le <?= $e($dt($h['last']['last_at'], 'j/m/Y')) ?></small><?php endif; ?>
                        </p>
                    <?php endif; ?>
                </section>

                <?php if ($isMsg && $canEdit): ?>
                    <section class="kn-cf-card kn-rq-convert">
                        <h2>Transformer</h2>
                        <form method="post" action="/admin/demande/<?= $id ?>/transformer"><?= $csrf ?><button type="submit" class="kn-btn kn-btn-ghost">Faire un devis</button></form>
                        <a class="kn-btn kn-btn-ghost" href="/admin/prestations/nouvelle?client=<?= (int) $r['customer_id'] ?>">Créer une prestation</a>
                        <p class="kn-muted">Le devis reprend le client et le message sur cette même fiche. La prestation s'ouvre avec le client déjà choisi.</p>
                    </section>
                <?php endif; ?>

                <section class="kn-cf-card">
                    <h2>Note interne</h2>
                    <form method="post" action="/admin/demande/<?= $id ?>/note">
                        <?= $csrf ?>
                        <textarea name="internal_note" rows="3" maxlength="2000" aria-label="Note interne" placeholder="Visible par l'équipe uniquement"<?= $canEdit ? '' : ' readonly' ?>><?= $e((string) ($r['internal_note'] ?? '')) ?></textarea>
                        <?php if ($canEdit): ?><button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm kn-mt-sm">Enregistrer la note</button><?php endif; ?>
                    </form>
                </section>

                <section class="kn-cf-card">
                    <h2>Suivi</h2>
                    <ol class="kn-rq-timeline">
                        <?php foreach (array_reverse($data['events']) as $ev): ?>
                            <li>
                                <span class="kn-rq-tl-kind"><?= $e($eventLabels[$ev['kind']] ?? ucfirst((string) $ev['kind'])) ?></span>
                                <span><?= $e((string) ($ev['note'] ?? '')) ?></span>
                                <small class="kn-muted"><?= $e($dt($ev['created_at'])) ?><?= !empty($ev['user_name']) ? ' · ' . $e((string) $ev['user_name']) : '' ?></small>
                            </li>
                        <?php endforeach; ?>
                    </ol>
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
    </main>
    <script src="/assets/admin-quote.js" defer></script>
</body>
</html>
