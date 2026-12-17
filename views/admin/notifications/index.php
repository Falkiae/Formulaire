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
        case 'booking_rescheduled': return 'Dès le changement d\'horaire' . ((int) $first > 0 ? ' (regroupé sur ' . $delay((int) $first) . ')' : '');
        case 'booking_cancelled': return 'Dès l\'annulation';
        case 'booking_link': return 'Quand vous l\'envoyez depuis une prestation';
        case 'booking_link_reminder': return $delay((int) $first) . ' après le lien, si aucune date n\'est choisie';
        case 'technician_en_route': return 'Quand le technicien touche « Je pars »';
        case 'job_completed': return 'À la fin de l\'intervention' . ((int) $first > 0 ? ', ' . $delay((int) $first) . ' après' : '');
        case 'review_request': return 'Quand vous la demandez sur une prestation terminée';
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
                                    <?php if ($event['timing'] !== 'immediate'): ?>
                                        <?php [$delayValue, $delayUnit] = NotificationController::offsetForForm((int) $tpl['offset_minutes']); ?>
                                        <div class="kn-msg-delay">
                                            <label for="<?= $prefix ?>delay">Envoyer</label>
                                            <input type="number" min="0" id="<?= $prefix ?>delay" name="<?= $prefix ?>delay" value="<?= (int) $delayValue ?>">
                                            <select name="<?= $prefix ?>unit" aria-label="Unité du délai">
                                                <?php foreach (['minutes' => 'minutes', 'hours' => 'heures', 'days' => 'jours'] as $u => $uLabel): ?>
                                                    <option value="<?= $u ?>" <?= $u === $delayUnit ? 'selected' : '' ?>><?= $uLabel ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <span><?= $event['timing'] === 'before' ? 'avant le rendez-vous' : ($event['event_key'] === 'cart_abandoned' ? 'après la saisie des coordonnées' : ($event['event_key'] === 'booking_link_reminder' ? 'après l\'envoi du lien' : 'après l\'événement')) ?></span>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($tpl['channel'] === 'email'): ?>
                                        <div class="kn-field">
                                            <label for="<?= $prefix ?>subject">Objet</label>
                                            <input type="text" id="<?= $prefix ?>subject" name="<?= $prefix ?>subject" value="<?= $e($tpl['subject'] ?? '') ?>">
                                        </div>
                                    <?php endif; ?>
                                    <div class="kn-field">
                                        <label for="<?= $prefix ?>body">Texte<?= $tpl['channel'] === 'sms' ? ' du SMS' : ' de l\'e-mail (HTML accepté)' ?></label>
                                        <textarea id="<?= $prefix ?>body" name="<?= $prefix ?>body" rows="<?= $tpl['channel'] === 'sms' ? 3 : 6 ?>"><?= $e($tpl['body']) ?></textarea>
                                    </div>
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
            <p class="kn-muted">
                <code>{{job.day}}</code> donne « le mardi 15 décembre à 09:00 ».
                <code>{{job.where_sentence}}</code> donne « Le technicien arrivera entre 09:00 et 11:00, à l'adresse Rue … »
                ou « Rendez-vous à l'atelier : … ». <code>{{job.slot_label}}</code>, plus court pour les SMS, donne
                « arrivée entre 09:00 et 11:00 » ou « dépôt à l'atelier de Visé ».
                La signature des e-mails se règle dans <a href="/admin/reglages">Réglages → Entreprise</a>.
            </p>
        </details>
    </main>
    <script>
        // Ouvre le message ciblé par l'ancre (#ev-12) et le montre.
        (function () {
            var m = /^#ev-(\d+)$/.exec(location.hash);
            var d = m && document.getElementById("ev-" + m[1]);
            if (d) { d.open = true; d.scrollIntoView({ block: "start" }); }
        })();
    </script>
</body>
</html>
