<?php
/**
 * Vue : Messages aux clients. Ce que reçoit le client, et quand, classé par
 * moment du parcours. Chaque message s'ouvre pour modifier texte, délai et
 * canaux.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Admin\NotificationController;

$channelLabels = ['email' => 'E-mail', 'sms' => 'SMS'];
$groups = [
    'Avant le rendez-vous' => ['booking_created', 'booking_confirmed', 'appointment_reminder', 'booking_rescheduled', 'booking_cancelled', 'booking_link', 'booking_link_reminder'],
    'Le jour même et après' => ['technician_en_route', 'job_completed', 'invoice_issued', 'credit_note_issued', 'review_request'],
    'Relance de panier' => ['cart_abandoned'],
    'Faire revenir les clients' => ['maintenance_reminder', 'winback'],
];
$byKey = [];
foreach ($data['events'] as $ev) {
    $byKey[$ev['event_key']] = $ev;
}
$placed = array_merge(...array_values($groups));
$others = array_values(array_filter($data['events'], static fn (array $ev): bool => !in_array($ev['event_key'], $placed, true)));
if ($others !== []) {
    $groups['Autres messages'] = array_column($others, 'event_key');
}

// « 2 jours », « 3 h », « 10 min » : délai lisible d'un modèle.
$delay = static function (int $offset): string {
    [$v, $u] = NotificationController::offsetForForm($offset);

    return match ($u) {
        'days' => $v . ' ' . ($v > 1 ? 'jours' : 'jour'),
        'hours' => $v . ' h',
        default => $v . ' min',
    };
};
// Quand part le message, en une phrase.
$when = static function (array $ev) use ($delay): string {
    $tpls = $ev['templates'];
    $first = $tpls[0]['offset_minutes'] ?? 0;
    switch ($ev['event_key']) {
        case 'appointment_reminder':
            $parts = [];
            foreach ($tpls as $t) {
                $parts[] = ($t['channel'] === 'sms' ? 'SMS ' : 'E-mail ') . $delay((int) $t['offset_minutes']) . ' avant';
            }

            return $parts !== [] ? implode(' · ', $parts) . '. Délais indépendants.' : 'Avant le rendez-vous';
        case 'booking_created': return 'Tout de suite après une demande sans date (devis, rappel)';
        case 'booking_confirmed': return 'Tout de suite après la réservation';
        case 'booking_rescheduled': return 'Tout de suite si le client change sa date' . ((int) $first > 0 ? ' ; ' . $delay((int) $first) . ' après un déplacement dans le planning' : '');
        case 'booking_cancelled': return 'Dès l\'annulation';
        case 'booking_link': return 'Quand vous l\'envoyez depuis une prestation';
        case 'booking_link_reminder': return $delay((int) $first) . ' après le lien, si aucune date n\'est choisie';
        case 'technician_en_route': return 'Quand le technicien touche « Je pars »';
        case 'job_completed': return 'À la fin de l\'intervention' . ((int) $first > 0 ? ', ' . $delay((int) $first) . ' après' : '');
        case 'review_request': return $delay((int) $first) . ' après la fin de la prestation, une seule fois';
        case 'maintenance_reminder': return 'Selon la catégorie : 12 mois après un canapé, 4 mois après une voiture…';
        case 'winback': return $delay((int) $first) . ' après la dernière prestation, une seule fois';
        case 'cart_abandoned': return $delay((int) $first) . ' après la saisie des coordonnées. Une seule relance, données effacées ensuite.';
        default: return '';
    }
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Messages aux clients — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>

    <main class="kn-wrap kn-set">
        <h1>Messages aux clients</h1>
        <p class="kn-muted" style="margin-top:-8px;">Ce que reçoit le client, et quand. Cliquez sur un message pour modifier son texte, son délai ou ses canaux.</p>
        <?php $cron = $data['cron'] ?? null; ?>
        <?php if ($cron !== null && ($cron['last'] === null || $cron['minutes'] > 15 || $cron['late'] > 0)): ?>
            <div class="kn-alert kn-alert-error" role="alert">
                <strong>La tâche planifiée ne tourne pas<?= $cron['last'] !== null ? ' depuis le ' . $e($cron['last']) : '' ?>.</strong>
                Les messages différés (rappels, rendez-vous déplacé depuis le planning, demande d'avis, relances) ne partent pas<?= $cron['late'] > 0 ? ' : ' . (int) $cron['late'] . ' message' . ($cron['late'] > 1 ? 's' : '') . ' en retard' : '' ?>.
                Vérifiez le cron chez OVH (toutes les minutes) ou le service qui appelle l'adresse /cron/….
            </div>
        <?php elseif ($cron !== null): ?>
            <p class="kn-muted" style="margin:0 0 12px;">Tâche planifiée : dernier passage le <?= $e($cron['last']) ?>.</p>
        <?php endif; ?>
        <?php if (!empty($data['flash']) && (int) $data['open'] === 0): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>

        <?php foreach ($groups as $title => $keys): ?>
            <?php $evs = array_values(array_filter(array_map(static fn (string $k): ?array => $byKey[$k] ?? null, $keys))); ?>
            <?php if ($evs === []) { continue; } ?>
            <section class="kn-set-card kn-msgs" aria-label="<?= $e($title) ?>">
                <h2><?= $e($title) ?></h2>
                <?php foreach ($evs as $event): ?>
                    <?php
                    $evId = (int) $event['id'];
                    $active = (int) $event['is_active'] === 1;
                    $channels = [];
                    foreach ($event['templates'] as $t) {
                        $channels[$t['channel']] = $active && (int) $t['is_active'] === 1;
                    }
                    ?>
                    <details class="kn-msg" id="ev-<?= $evId ?>"<?= (int) $data['open'] === $evId ? ' open' : '' ?>>
                        <summary>
                            <span class="kn-msg-txt">
                                <b><?= $e($event['label']) ?></b>
                                <span><?= $e($when($event)) ?></span>
                            </span>
                            <span class="kn-msg-ch">
                                <?php if (!$active): ?>
                                    <span class="kn-chan is-off">Désactivé</span>
                                <?php else: ?>
                                    <?php foreach (['email', 'sms'] as $ch): ?>
                                        <?php if (array_key_exists($ch, $channels)): ?>
                                            <span class="kn-chan<?= $channels[$ch] ? ' is-on' : ' is-off' ?>"><?= $channels[$ch] ? '✓ ' : '' ?><?= $channelLabels[$ch] ?></span>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <span class="kn-msg-chev" aria-hidden="true">›</span>
                            </span>
                        </summary>

                        <form method="post" action="/admin/notifications/<?= $evId ?>" class="kn-msg-form">
                            <?= $data['csrf'] ?>
                            <?php if (!empty($data['flash']) && (int) $data['open'] === $evId): ?><p class="kn-alert kn-alert-ok" role="status" style="margin:0;"><?= $e($data['flash']) ?></p><?php endif; ?>
                            <?php if ($event['help'] !== ''): ?><p class="kn-muted" style="margin:0;font-size:14px;"><?= $e($event['help']) ?></p><?php endif; ?>
                            <label class="kn-check">
                                <input type="checkbox" name="event_active" value="1" <?= $active ? 'checked' : '' ?>>
                                Envoyer ce message
                            </label>

                            <?php if ($event['templates'] === []): ?>
                                <p class="kn-muted">Aucun canal configuré pour ce message.</p>
                            <?php endif; ?>

                            <?php foreach ($event['templates'] as $tpl): ?>
                                <?php $prefix = 'tpl_' . (int) $tpl['id'] . '_'; ?>
                                <fieldset class="kn-msg-chan">
                                    <legend><?= $e($channelLabels[$tpl['channel']] ?? $tpl['channel']) ?></legend>
                                    <label class="kn-check">
                                        <input type="checkbox" name="<?= $prefix ?>active" value="1" <?= (int) $tpl['is_active'] === 1 ? 'checked' : '' ?>>
                                        Envoyer par <?= $tpl['channel'] === 'sms' ? 'SMS' : 'e-mail' ?>
                                    </label>
                                    <?php if ($event['timing'] === 'category'): ?>
                                        <p class="kn-muted" style="margin:0;font-size:14px;">Délai réglé par catégorie de service dans <a href="/admin/brevo">Brevo → Catégories</a> (« relance après N jours »).</p>
                                    <?php elseif ($event['timing'] !== 'immediate'): ?>
                                        <?php [$delayValue, $delayUnit] = NotificationController::offsetForForm((int) $tpl['offset_minutes']); ?>
                                        <div class="kn-msg-delay">
                                            <label for="<?= $prefix ?>delay">Envoyer</label>
                                            <input type="number" min="0" id="<?= $prefix ?>delay" name="<?= $prefix ?>delay" value="<?= (int) $delayValue ?>">
                                            <select name="<?= $prefix ?>unit" aria-label="Unité du délai">
                                                <?php foreach (['minutes' => 'minutes', 'hours' => 'heures', 'days' => 'jours'] as $u => $uLabel): ?>
                                                    <option value="<?= $u ?>" <?= $u === $delayUnit ? 'selected' : '' ?>><?= $uLabel ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <span><?= $e($event['timing'] === 'before' ? 'avant le rendez-vous' : match ($event['event_key']) {
                                                'cart_abandoned' => 'après la saisie des coordonnées',
                                                'booking_link_reminder' => 'après l\'envoi du lien',
                                                'review_request' => 'après la fin de la prestation',
                                                'winback' => 'après la dernière prestation',
                                                default => 'après l\'événement',
                                            }) ?></span>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($tpl['channel'] === 'email'): ?>
                                        <div class="kn-field">
                                            <label for="<?= $prefix ?>subject">Objet</label>
                                            <input type="text" id="<?= $prefix ?>subject" name="<?= $prefix ?>subject" value="<?= $e($tpl['subject'] ?? '') ?>">
                                        </div>
                                        <?php if ($data['has_headline']): ?>
                                            <div class="kn-field">
                                                <label for="<?= $prefix ?>preheader">Aperçu dans la boîte de réception</label>
                                                <input type="text" id="<?= $prefix ?>preheader" name="<?= $prefix ?>preheader" value="<?= $e($tpl['preheader'] ?? '') ?>">
                                                <p class="kn-muted" style="font-size:13px;margin:4px 0 0;">Le texte gris affiché après l'objet, avant d'ouvrir l'e-mail.</p>
                                            </div>
                                            <div class="kn-field">
                                                <label for="<?= $prefix ?>headline">Titre</label>
                                                <input type="text" id="<?= $prefix ?>headline" name="<?= $prefix ?>headline" value="<?= $e($tpl['headline'] ?? '') ?>">
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <div class="kn-field">
                                        <label for="<?= $prefix ?>body">Texte<?= $tpl['channel'] === 'sms' ? ' du SMS' : ' de l\'e-mail' ?></label>
                                        <textarea id="<?= $prefix ?>body" name="<?= $prefix ?>body" rows="<?= $tpl['channel'] === 'sms' ? 3 : 6 ?>"<?= $tpl['channel'] === 'sms' ? ' data-sms-count' : '' ?>><?= $e($tpl['body']) ?></textarea>
                                        <?php if ($tpl['channel'] === 'sms'): ?>
                                            <p class="kn-sms-count" aria-live="polite"></p>
                                        <?php else: ?>
                                            <p class="kn-muted" style="font-size:13px;margin:4px 0 0;">Sans HTML : une ligne vide commence un nouveau paragraphe, « - » en début de ligne fait une puce, **mot** le met en gras. Le récapitulatif (date, adresse, prestation, total), le bouton et la signature « L'équipe Keepnew » sont ajoutés automatiquement.</p>
                                        <?php endif; ?>
                                    </div>
                                    <p style="margin:0;font-size:14px;"><a href="/admin/notifications/apercu/<?= (int) $tpl['id'] ?>" target="_blank" rel="noopener">Voir l'aperçu<?= $tpl['channel'] === 'sms' ? ' du SMS' : ' de l\'e-mail' ?> ↗</a> <span class="kn-muted">(enregistrez d'abord vos changements)</span></p>
                                    <?php if ($tpl['channel'] === 'email' && in_array($event['event_key'], ['invoice_issued', 'credit_note_issued'], true)): ?>
                                        <p class="kn-muted" style="font-size:13px;margin:0;">Le PDF <?= $event['event_key'] === 'invoice_issued' ? 'de la facture' : 'de la note de crédit' ?> est joint automatiquement.</p>
                                    <?php elseif ($tpl['channel'] === 'email'): ?>
                                        <details class="kn-msg-adv">
                                            <summary>Modèle Brevo (facultatif)</summary>
                                            <div class="kn-field">
                                                <label for="<?= $prefix ?>brevo">Numéro du modèle Brevo</label>
                                                <input type="number" min="1" id="<?= $prefix ?>brevo" name="<?= $prefix ?>brevo" value="<?= $e((string) ($tpl['brevo_template_id'] ?? '')) ?>" style="width:8em;">
                                                <p class="kn-muted" style="font-size:13px;margin:4px 0 0;">Si l'envoi passe par Brevo, l'e-mail prend la mise en forme de ce modèle, avec les mêmes variables (<code>{{ params.customer.first_name }}</code>…). Le texte ci-dessus sert alors de secours.</p>
                                            </div>
                                        </details>
                                    <?php endif; ?>
                                </fieldset>
                            <?php endforeach; ?>

                            <?php if ($event['event_key'] === 'winback'): ?>
                                <fieldset class="kn-msg-chan">
                                    <legend>Offre proposée</legend>
                                    <div class="kn-field">
                                        <label for="offer_text">Offre (en gros dans l'e-mail)</label>
                                        <input type="text" id="offer_text" name="offer_text" value="<?= $e($data['offer']['text']) ?>" placeholder="-15 % sur votre prochaine prestation">
                                    </div>
                                    <div class="kn-field">
                                        <label for="offer_code">Code promo appliqué dans le lien</label>
                                        <input type="text" id="offer_code" name="offer_code" value="<?= $e($data['offer']['code']) ?>" list="kn-coupons" style="max-width:16em;">
                                        <datalist id="kn-coupons"><?php foreach ($data['coupons'] as $c): ?><option value="<?= $e($c['code']) ?>"><?= $e((string) ($c['label'] ?? '')) ?></option><?php endforeach; ?></datalist>
                                        <p class="kn-muted" style="font-size:13px;margin:4px 0 0;">Un code créé dans Services → Codes promo. Vide : pas de code.</p>
                                    </div>
                                    <div class="kn-msg-delay">
                                        <label for="offer_days">Valable</label>
                                        <input type="number" min="1" id="offer_days" name="offer_days" value="<?= $e($data['offer']['days']) ?>">
                                        <span>jours après l'envoi (date affichée dans l'e-mail)</span>
                                    </div>
                                </fieldset>
                            <?php endif; ?>

                            <div><button type="submit" class="kn-btn kn-btn-primary">Enregistrer ce message</button></div>
                        </form>
                    </details>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>

        <details class="kn-set-card kn-msg-vars">
            <summary><b>Variables à insérer dans les textes</b></summary>
            <p class="kn-muted" style="margin-bottom:4px;">Rendez-vous et réservation :</p>
            <p><?php foreach ($data['variables'] as $v): ?><code>{{<?= $e($v) ?>}}</code> <?php endforeach; ?></p>
            <p class="kn-muted" style="margin-bottom:4px;">Relance de panier :</p>
            <p><?php foreach ($data['cart_variables'] as $v): ?><code>{{<?= $e($v) ?>}}</code> <?php endforeach; ?></p>
            <p class="kn-muted" style="margin-bottom:4px;">Relances entretien et longue durée :</p>
            <p><?php foreach ($data['followup_variables'] as $v): ?><code>{{<?= $e($v) ?>}}</code> <?php endforeach; ?></p>
            <p class="kn-muted">
                <code>{{job.when_label}}</code> donne « mardi 12 janvier, entre 9 h et 11 h ».
                Pour les SMS, plus courts : <code>{{job.day_short}}</code> « mardi 12/01 », <code>{{job.sms_slot}}</code>
                « arrivée entre 9h et 11h », <code>{{job.sms_when}}</code> « aujourd'hui, arrivée entre 9h et 11h »,
                <code>{{booking.short_link}}</code> le lien court (gérer ou choisir la date).
                <code>{{technician.who}}</code> donne le prénom du technicien, ou « notre technicien ».
            </p>
        </details>
    </main>
    <script>
        // Compteur des SMS : un SMS = 160 caractères, ou 70 seulement dès
        // qu'un caractère hors alphabet SMS (ê, ç, î, ô, guillemets courbes…)
        // s'y glisse. Les variables comptent pour une longueur typique.
        (function () {
            var GSM = "@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
            var EXT = "^{}\\[~]|€";
            var TYPICAL = { "booking.short_link": 22, "followup.short_link": 22, "customer.stop_link": 22, "job.day_short": 11,
                "job.sms_slot": 23, "job.sms_when": 36, "technician.who": 6, "technician.first_name": 6, "customer.first_name": 7,
                "job.day": 32, "job.slot_label": 30, "review.url": 28, "followup.elapsed": 4, "booking.reference": 12 };
            function check(area) {
                var out = area.parentNode.querySelector(".kn-sms-count");
                var raw = area.value;
                var text = raw.replace(/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/g, function (m, k) { return new Array((TYPICAL[k] || 14) + 1).join("x"); });
                var bad = [], n = 0;
                for (var i = 0; i < text.length; i++) {
                    var c = text.charAt(i);
                    if (GSM.indexOf(c) >= 0) n += 1;
                    else if (EXT.indexOf(c) >= 0) n += 2;
                    else { n += 1; if (bad.indexOf(c) < 0) bad.push(c); }
                }
                var unicode = bad.length > 0;
                var per = unicode ? (n > 70 ? 67 : 70) : (n > 160 ? 153 : 160);
                var count = Math.max(1, Math.ceil(n / per));
                out.textContent = "≈ " + n + " caractères · " + count + " SMS" + (count > 1 ? " (coût x" + count + ")" : "")
                    + (unicode ? " · Attention : « " + bad.join(" ") + " » fait passer la limite de 160 à 70 caractères." : "");
                out.className = "kn-sms-count" + (unicode || count > 1 ? " is-warn" : "");
            }
            document.querySelectorAll("textarea[data-sms-count]").forEach(function (a) {
                a.addEventListener("input", function () { check(a); });
                check(a);
            });
        })();
        // Ouvre le message ciblé par l'ancre (#ev-12) et le montre.
        (function () {
            var m = /^#ev-(\d+)$/.exec(location.hash);
            var d = m && document.getElementById("ev-" + m[1]);
            if (d) { d.open = true; d.scrollIntoView({ block: "start" }); }
        })();
    </script>
</body>
</html>
