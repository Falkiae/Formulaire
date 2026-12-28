<?php
/**
 * Vue : éditeur d'un message (Réglages → Messages aux clients → un message).
 * Onglets E-mail, SMS, Envoi, Historique dans un seul formulaire ; les
 * champs de texte sont éditables directement, les variables sont des
 * étiquettes insécables ; l'aperçu à droite est composé par le serveur.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Notification\SmsLength;
use Keepnew\Support\Clock;

$event = $data['event'];
$eventId = (int) $event['id'];
$email = $data['email'];
$sms = $data['sms'];
$timing = $data['timing'];
$tab = $data['tab'];
$active = (int) $event['is_active'] === 1;
$smsParts = $sms !== null ? SmsLength::measure((string) $sms['body'])['parts'] : 0;
$history = $data['history'];
$latest = [];
foreach ($history as $v) {
    // La plus récente par canal ; sans modification, le texte d'origine est la version actuelle.
    if (!isset($latest[$v['channel']])) {
        $latest[$v['channel']] = (int) $v['id'];
    }
}
$fmt = static fn (string $utc): string => Clock::format(new DateTimeImmutable($utc, new DateTimeZone('UTC')), 'd/m/Y à H:i');
$origin = static fn (?array $t): ?array => $t === null || $t['origin'] === null ? null : [
    'subject' => (string) ($t['origin']['subject'] ?? ''), 'preheader' => (string) ($t['origin']['preheader'] ?? ''),
    'headline' => (string) ($t['origin']['headline'] ?? ''), 'body' => (string) $t['origin']['body'],
];
$config = [
    'id' => $eventId,
    'csrf' => $data['csrf_token'],
    'labels' => $data['labels'],
    'smsWorst' => $data['sms_worst'],
    'email' => $email !== null ? ['id' => (int) $email['id'], 'origin' => $origin($email)] : null,
    'sms' => $sms !== null ? ['id' => (int) $sms['id'], 'origin' => $origin($sms)] : null,
    'tab' => $tab,
];
$tabs = array_filter([
    'email' => $email !== null ? 'E-mail' : null,
    'sms' => $sms !== null ? 'SMS' : null,
    'envoi' => 'Envoi',
    'historique' => 'Historique',
]);
$varPalette = static function (array $groups, bool $smsOnly) use ($e): string {
    $html = '';
    foreach ($groups as $rubrique => $vars) {
        $list = $smsOnly ? array_filter($vars, static fn (array $v): bool => $v['sms']) : $vars;
        if ($list === []) {
            continue;
        }
        $html .= '<div class="kn-me-vgrp"><span>' . $e($rubrique) . '</span>';
        foreach ($list as $v) {
            $html .= '<button type="button" class="kn-me-var" data-insert="' . $e($v['key']) . '">' . $e($v['label']) . '</button>';
        }
        $html .= '</div>';
    }

    return $html;
};
$delayFields = static function (array $t) use ($e, $timing): string {
    $id = (int) $t['id'];
    $d = $t['delay'];
    $n = 'tpl[' . $id . ']';
    $units = ['minutes' => 'minutes', 'hours' => 'heures', 'days' => 'jours'];
    $unitSel = '<select name="' . $n . '[unit]" aria-label="Unité">';
    foreach ($units as $k => $l) {
        $unitSel .= '<option value="' . $k . '"' . ($d['unit'] === $k ? ' selected' : '') . '>' . $l . '</option>';
    }
    $unitSel .= '</select>';
    $num = '<input type="number" min="0" max="999" name="' . $n . '[delay]" value="' . (int) $d['value'] . '" aria-label="Délai">';
    if ($timing === 'after') {
        return '<div class="kn-me-delay"><input type="hidden" name="' . $n . '[mode]" value="delay">' . $num . $unitSel . '<span>' . $e(\Keepnew\Notification\MessageCatalog::afterWhat($t['__key'])) . '</span></div>';
    }
    $modes = ['delay' => 'Avant le rendez-vous', 'same' => 'Le jour même à', 'eve' => 'La veille à', 'twodays' => 'Deux jours avant à'];
    $sel = '<select name="' . $n . '[mode]" data-delay-mode aria-label="Quand">';
    foreach ($modes as $k => $l) {
        $sel .= '<option value="' . $k . '"' . ($d['mode'] === $k ? ' selected' : '') . '>' . $l . '</option>';
    }
    $sel .= '</select>';

    return '<div class="kn-me-delay" data-delay>' . $sel
        . '<span data-when="delay"' . ($d['mode'] === 'delay' ? '' : ' hidden') . '>' . $num . $unitSel . '<span>avant</span></span>'
        . '<span data-when="time"' . ($d['mode'] === 'delay' ? ' hidden' : '') . '><input type="time" name="' . $n . '[time]" value="' . $e($d['time']) . '" aria-label="Heure"></span></div>';
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($event['label']) ?> — Messages — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body class="kn-me-body">
    <?php $_knNoSub = true; include __DIR__ . '/../_nav.php'; ?>

    <form id="kn-me" class="kn-me" method="post" action="/admin/notifications/<?= $eventId ?>" novalidate>
        <?= $data['csrf'] ?>
        <input type="hidden" name="onglet" value="<?= $e($tab) ?>" data-tab-input>

        <header class="kn-me-top">
            <a class="kn-me-back" href="/admin/notifications">‹ Messages</a>
            <div class="kn-me-title">
                <h1><?= $e($event['label']) ?></h1>
                <p><?= $e($data['group']) ?> · <span class="kn-me-state <?= $active ? 'is-on' : 'is-off' ?>">● <?= $active ? 'Actif' : 'Désactivé' ?></span>
                    <span class="kn-me-dirty" data-dirty hidden>· Modifications non enregistrées</span></p>
            </div>
            <div class="kn-me-actions">
                <button type="button" class="kn-btn kn-btn-ghost" data-origin>Revenir au texte d'origine</button>
                <button type="button" class="kn-btn kn-btn-ghost" data-test
                        title="E-mail à <?= $e($data['test_email'] !== '' ? $data['test_email'] : '—') ?> · SMS au <?= $e($data['test_phone'] !== '' ? $data['test_phone'] : '—') ?>">M'envoyer un test</button>
                <button type="submit" class="kn-btn kn-btn-primary">Enregistrer</button>
            </div>
        </header>

        <div class="kn-me-msgs">
            <?php if ($data['errors'] !== []): ?>
                <div class="kn-alert kn-alert-error" role="alert"><strong>Rien n'a été enregistré.</strong>
                    <?php foreach ($data['errors'] as $err): ?><br><?= $e($err) ?><?php endforeach; ?></div>
            <?php endif; ?>
            <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
            <p class="kn-alert" role="status" data-status hidden></p>
        </div>

        <nav class="kn-me-tabs" role="tablist" aria-label="Parties du message">
            <?php foreach ($tabs as $k => $label): ?>
                <button type="button" role="tab" data-tab="<?= $k ?>" aria-selected="<?= $tab === $k ? 'true' : 'false' ?>">
                    <?= $e($label) ?>
                    <?php if ($k === 'sms'): ?><span class="kn-me-badge" data-sms-badge><?= $smsParts ?> SMS</span><?php endif; ?>
                    <?php if ($k === 'historique'): ?><span class="kn-me-badge"><?= count($history) ?></span><?php endif; ?>
                </button>
            <?php endforeach; ?>
        </nav>

        <?php if ($email !== null): $tid = (int) $email['id']; ?>
        <section class="kn-me-panel" role="tabpanel" data-panel="email" <?= $tab === 'email' ? '' : 'hidden' ?>>
            <div class="kn-me-grid">
                <div class="kn-me-edit">
                    <div class="kn-me-guard" data-guard hidden></div>

                    <div class="kn-me-f">
                        <div class="kn-me-lab"><label data-for="subject">Objet</label><span class="kn-me-count" data-subject-count></span></div>
                        <div class="kn-me-field is-line" contenteditable="true" role="textbox" aria-label="Objet" data-field="subject" data-channel="email"></div>
                        <input type="hidden" name="tpl[<?= $tid ?>][subject]" value="<?= $e($email['subject']) ?>" data-source="email.subject">
                    </div>
                    <div class="kn-me-f">
                        <div class="kn-me-lab"><label>Aperçu dans la boîte de réception</label><span class="kn-muted">Le petit texte gris après l'objet</span></div>
                        <div class="kn-me-field is-line" contenteditable="true" role="textbox" aria-label="Aperçu dans la boîte de réception" data-field="preheader" data-channel="email"></div>
                        <input type="hidden" name="tpl[<?= $tid ?>][preheader]" value="<?= $e($email['preheader']) ?>" data-source="email.preheader">
                    </div>
                    <div class="kn-me-f">
                        <div class="kn-me-lab"><label>Titre</label><span class="kn-muted">En grand, en haut de l'e-mail</span></div>
                        <div class="kn-me-field is-line is-title" contenteditable="true" role="textbox" aria-label="Titre" data-field="headline" data-channel="email"></div>
                        <input type="hidden" name="tpl[<?= $tid ?>][headline]" value="<?= $e($email['headline']) ?>" data-source="email.headline">
                    </div>
                    <div class="kn-me-f">
                        <div class="kn-me-lab"><label>Texte</label></div>
                        <div class="kn-me-rich">
                            <div class="kn-me-tools" role="toolbar" aria-label="Mise en forme">
                                <button type="button" data-cmd="bold" title="Gras"><b>G</b></button>
                                <button type="button" data-cmd="italic" title="Italique"><i>I</i></button>
                                <button type="button" data-cmd="link" title="Lien">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/></svg> Lien</button>
                                <button type="button" data-cmd="list" title="Liste à puces">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01"/></svg> Liste</button>
                                <span class="kn-me-tools-sep"></span>
                                <button type="button" data-cmd="var" title="Insérer une variable">+ Variable</button>
                            </div>
                            <div class="kn-me-field is-body" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Texte de l'e-mail" data-field="body" data-channel="email"></div>
                        </div>
                        <input type="hidden" name="tpl[<?= $tid ?>][body]" value="<?= $e($email['body']) ?>" data-source="email.body">
                    </div>

                    <div class="kn-me-box" data-palette>
                        <h2>Variables <span class="kn-muted">cliquez pour insérer à l'endroit du curseur</span></h2>
                        <?= $varPalette($data['variables'], false) ?>
                    </div>

                    <div class="kn-me-box">
                        <h2>Ajouté automatiquement <span class="kn-muted">selon la réservation, rien à écrire</span></h2>
                        <ul class="kn-me-blocks">
                            <?php foreach ($data['blocks'] as $b): ?>
                                <li><b><?= $e($b['title']) ?></b><span><?= $e($b['text']) ?><?= isset($b['button']) ? ' · « ' . $e($b['button']) . ' »' : '' ?></span><em>🔒 Automatique</em></li>
                            <?php endforeach; ?>
                            <li><b>Signature et pied de page</b><span>Communs à tous les e-mails</span><a href="/admin/notifications/apparence">Modifier dans Apparence ›</a></li>
                        </ul>
                    </div>
                </div>

                <aside class="kn-me-prev" aria-label="Aperçu">
                    <div class="kn-me-prevbar">
                        <select data-sample aria-label="Exemple utilisé"><option>Chargement…</option></select>
                        <div class="kn-me-seg" role="group" aria-label="Taille d'écran">
                            <button type="button" data-width="600" aria-pressed="true">Ordinateur</button>
                            <button type="button" data-width="370" aria-pressed="false">Mobile</button>
                        </div>
                    </div>
                    <div class="kn-me-inbox">
                        <span class="kn-me-from"><?= $e($data['sender']['name']) ?></span>
                        <span><b data-inbox-subject></b> <span class="kn-muted" data-inbox-pre></span></span>
                    </div>
                    <div class="kn-me-frame"><iframe title="Aperçu de l'e-mail" data-frame sandbox="allow-same-origin" style="width:600px"></iframe></div>
                    <p class="kn-muted kn-me-note">Aperçu composé avec une vraie réservation. Rien n'est envoyé.</p>
                </aside>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($sms !== null): $sid = (int) $sms['id']; ?>
        <section class="kn-me-panel" role="tabpanel" data-panel="sms" <?= $tab === 'sms' ? '' : 'hidden' ?>>
            <div class="kn-me-grid">
                <div class="kn-me-edit">
                    <div class="kn-me-guard" data-guard hidden></div>
                    <div class="kn-me-f">
                        <div class="kn-me-lab"><label>Texte du SMS</label><span class="kn-muted">Texte simple, sans mise en forme</span></div>
                        <div class="kn-me-field is-sms" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Texte du SMS" data-field="body" data-channel="sms"></div>
                        <input type="hidden" name="tpl[<?= $sid ?>][body]" value="<?= $e($sms['body']) ?>" data-source="sms.body">
                    </div>
                    <div class="kn-me-meter" data-meter>
                        <div class="kn-me-meter-top"><b data-meter-count></b><span data-meter-parts></span></div>
                        <div class="kn-me-bar"><i data-meter-bar></i></div>
                        <p class="kn-muted" data-meter-hint></p>
                    </div>
                    <div class="kn-me-warn" data-unicode hidden>
                        <p data-unicode-text></p>
                        <button type="button" class="kn-btn kn-btn-ghost" data-unicode-fix>Remplacer et revenir au tarif normal</button>
                    </div>
                    <div class="kn-me-box" data-palette>
                        <h2>Variables courtes <span class="kn-muted">pensées pour tenir dans un SMS</span></h2>
                        <?= $varPalette($data['variables'], true) ?>
                    </div>
                    <p class="kn-muted">Un SMS compte 160 caractères (70 si un caractère spécial comme ’ ou € s'y glisse). Chaque SMS en plus est facturé. Les variables sont comptées à leur longueur maximale.</p>
                </div>
                <aside class="kn-me-prev" aria-label="Aperçu du SMS">
                    <div class="kn-me-phone">
                        <div class="kn-me-phone-top"><b>Keepnew</b><span>Expéditeur affiché</span></div>
                        <div class="kn-me-bubble" data-sms-preview>…</div>
                    </div>
                    <p class="kn-muted kn-me-note">Aperçu avec une vraie réservation. Rien n'est envoyé.</p>
                </aside>
            </div>
        </section>
        <?php endif; ?>

        <section class="kn-me-panel" role="tabpanel" data-panel="envoi" <?= $tab === 'envoi' ? '' : 'hidden' ?>>
            <div class="kn-set">
                <div class="kn-set-card">
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Envoyer ce message</b><span class="kn-muted"><?= $e($data['when']) ?></span></div>
                        <div class="kn-set-ctl">
                            <input type="hidden" name="event_active_sent" value="1">
                            <label class="kn-me-sw"><input type="checkbox" name="event_active" value="1" <?= $active ? 'checked' : '' ?>><i></i><span><?= $active ? 'Activé' : 'Désactivé' ?></span></label>
                        </div>
                    </div>
                    <?php foreach ([$email, $sms] as $t): if ($t === null) { continue; } $t['__key'] = $data['key']; $n = 'tpl[' . (int) $t['id'] . ']'; ?>
                        <div class="kn-set-row">
                            <div class="kn-set-lab"><b><?= $t['channel'] === 'sms' ? 'SMS' : 'E-mail' ?></b>
                                <span class="kn-muted"><?= $t['channel'] === 'sms' ? 'Envoyé seulement si le client a donné un numéro de GSM' : 'Envoyé à l\'adresse du client' ?></span></div>
                            <div class="kn-set-ctl kn-me-chan">
                                <input type="hidden" name="<?= $n ?>[active_sent]" value="1">
                                <label class="kn-me-sw"><input type="checkbox" name="<?= $n ?>[active]" value="1" <?= (int) $t['is_active'] === 1 ? 'checked' : '' ?>><i></i><span><?= (int) $t['is_active'] === 1 ? 'Activé' : 'Désactivé' ?></span></label>
                                <?php if (($timing === 'before' || $timing === 'after') && ($data['review_rule'] ?? null) === null): ?>
                                    <?= $delayFields($t) ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php if (($data['review_rule'] ?? null) !== null): ?>
                        <p class="kn-muted kn-me-pad"><?= $e($data['review_rule']) ?>. Correct, un souci ou pas de réponse : rien ne part. Les heures se règlent dans <a href="/admin/reglages/entreprise">Réglages → Entreprise</a>.</p>
                    <?php endif; ?>
                    <?php if ($timing === 'immediate' || $timing === 'category'): ?>
                        <p class="kn-muted kn-me-pad"><?= $timing === 'category'
                            ? 'Le délai dépend de la prestation : il se règle dans Catalogue → Services, rubrique « Rappel d\'entretien ».'
                            : 'Ce message part au moment indiqué : il n\'y a pas de délai à régler.' ?></p>
                    <?php endif; ?>
                </div>

                <?php if ($data['offer'] !== null): $o = $data['offer']; ?>
                    <div class="kn-set-card">
                        <h2>Offre de la relance</h2>
                        <div class="kn-set-row"><div class="kn-set-lab"><b>Phrase de l'offre</b><span class="kn-muted">Variable « Offre de la relance »</span></div>
                            <div class="kn-set-ctl"><input type="text" name="offer_text" value="<?= $e($o['text']) ?>" maxlength="190" placeholder="-10 % sur votre prochain nettoyage"></div></div>
                        <div class="kn-set-row"><div class="kn-set-lab"><b>Code promo</b></div>
                            <div class="kn-set-ctl"><select name="offer_code"><option value="">Aucun</option>
                                <?php foreach ($o['coupons'] as $c): ?><option value="<?= $e($c['code']) ?>" <?= $c['code'] === $o['code'] ? 'selected' : '' ?>><?= $e($c['code'] . ' · ' . $c['label']) ?></option><?php endforeach; ?>
                            </select></div></div>
                        <div class="kn-set-row"><div class="kn-set-lab"><b>Valable</b></div>
                            <div class="kn-set-ctl kn-me-inline"><input type="number" name="offer_days" min="1" max="365" value="<?= $e($o['days']) ?>"> jours</div></div>
                    </div>
                <?php endif; ?>

                <?php if ($email !== null && !in_array($data['key'], ['invoice_issued', 'credit_note_issued'], true)): ?>
                    <details class="kn-set-card kn-me-adv">
                        <summary>Réglage avancé : modèle Brevo</summary>
                        <div class="kn-set-row"><div class="kn-set-lab"><b>N° de modèle Brevo</b><span class="kn-muted">Laisser vide pour utiliser le texte ci-dessus (recommandé)</span></div>
                            <div class="kn-set-ctl"><input type="number" min="0" name="tpl[<?= (int) $email['id'] ?>][brevo]" value="<?= $email['brevo_template_id'] !== null ? (int) $email['brevo_template_id'] : '' ?>"></div></div>
                    </details>
                <?php endif; ?>

                <p class="kn-muted">Envoyé depuis <b><?= $e($data['sender']['from']) ?></b> au nom de « <?= $e($data['sender']['name']) ?> » · réponses vers <b><?= $e($data['sender']['reply_to'] !== '' ? $data['sender']['reply_to'] : $data['sender']['from']) ?></b>. <a href="/admin/notifications/apparence">Modifier</a></p>
            </div>
        </section>

        <section class="kn-me-panel" role="tabpanel" data-panel="historique" <?= $tab === 'historique' ? '' : 'hidden' ?>>
            <div class="kn-set">
                <div class="kn-set-card kn-me-hist">
                    <?php if ($history === []): ?><p class="kn-muted kn-me-pad">Aucune modification pour l'instant.</p><?php endif; ?>
                    <?php foreach ($history as $v): $isOrig = (int) $v['is_original'] === 1; $isCur = ($latest[$v['channel']] ?? 0) === (int) $v['id']; ?>
                        <div class="kn-me-hrow">
                            <span class="kn-chan is-on"><?= $v['channel'] === 'sms' ? 'SMS' : 'E-mail' ?></span>
                            <div>
                                <b><?= $isOrig ? 'Texte d\'origine Keepnew' : $e($fmt((string) $v['created_at'])) ?><?= !$isOrig && trim((string) $v['author']) !== '' ? ' · ' . $e($v['author']) : '' ?></b>
                                <?php if (!$isOrig && (string) ($v['note'] ?? '') !== ''): ?><span class="kn-muted"><?= $e((string) $v['note']) ?></span><?php elseif ($isOrig): ?><span class="kn-muted">Le texte livré avec la plateforme</span><?php endif; ?>
                            </div>
                            <?php if ($isCur): ?><em class="kn-me-cur">Version actuelle</em><?php endif; ?>
                            <a class="kn-btn kn-btn-ghost" href="/admin/notifications/version/<?= (int) $v['id'] ?>" target="_blank" rel="noopener">Voir</a>
                            <?php if (!$isCur): ?><button type="submit" class="kn-btn kn-btn-ghost" form="kn-restore-<?= (int) $v['id'] ?>">Restaurer</button><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="kn-muted">Les 20 dernières versions de ce message sont gardées, plus le texte d'origine. Restaurer crée une nouvelle version : rien n'est perdu.</p>
            </div>
        </section>
    </form>

    <?php foreach ($history as $v): ?>
        <form id="kn-restore-<?= (int) $v['id'] ?>" method="post" action="/admin/notifications/version/<?= (int) $v['id'] ?>/restaurer" hidden>
            <?= $data['csrf'] ?>
        </form>
    <?php endforeach; ?>

    <script type="application/json" id="kn-me-config"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    <script src="/assets/admin-messages.js?v=1"></script>
</body>
</html>
