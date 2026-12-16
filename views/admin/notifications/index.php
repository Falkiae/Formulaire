<?php
/**
 * Vue : personnalisation des notifications email/SMS par événement.
 * @var array<string,mixed> $data
 * @var callable $e
 */
$channelLabels = ['email' => 'E-mail', 'sms' => 'SMS'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Notifications — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>

    <main class="kn-wrap">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <h1>Notifications</h1>
        <p class="kn-muted">
            Texte, délai et activation par canal pour chaque message envoyé au client. Le corps des e-mails
            accepte le HTML (liens, boutons…). Une signature commune peut être ajoutée en fin de chaque e-mail
            depuis <a href="/admin/reglages">Réglages</a>.
        </p>
        <details class="kn-card" style="margin-top:8px;">
            <summary><strong>Variables disponibles</strong></summary>
            <p class="kn-muted" style="margin-bottom:4px;">Rendez-vous et réservation :</p>
            <p><?php foreach ($data['variables'] as $v): ?><code style="margin-right:6px;display:inline-block;">{{<?= $e($v) ?>}}</code><?php endforeach; ?></p>
            <p class="kn-muted" style="margin-bottom:4px;">Relance de panier :</p>
            <p><?php foreach ($data['cart_variables'] as $v): ?><code style="margin-right:6px;display:inline-block;">{{<?= $e($v) ?>}}</code><?php endforeach; ?></p>
            <p class="kn-muted">
                <code>{{job.day}}</code> donne « le mardi 15 décembre à 09:00 ».
                <code>{{job.where_sentence}}</code> donne « Le technicien arrivera entre 09:00 et 11:00, à l'adresse Rue … »
                ou « Rendez-vous à l'atelier : … ». <code>{{job.slot_label}}</code>, plus court pour les SMS, donne
                « arrivée entre 09:00 et 11:00 » ou « dépôt à l'atelier de Visé ».
            </p>
        </details>

        <?php foreach ($data['events'] as $event): ?>
            <section class="kn-card" style="margin-top:16px;">
                <form method="post" action="/admin/notifications/<?= (int) $event['id'] ?>">
                    <?= $data['csrf'] ?>
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <h2 style="margin:0;"><?= $e($event['label']) ?></h2>
                        <label class="kn-check">
                            <input type="checkbox" name="event_active" value="1" <?= (int) $event['is_active'] === 1 ? 'checked' : '' ?>>
                            Événement actif
                        </label>
                    </div>
                    <?php if ($event['help'] !== ''): ?><p class="kn-muted" style="font-size:.9rem;margin:6px 0 0;"><?= $e($event['help']) ?></p><?php endif; ?>

                    <?php if ($event['templates'] === []): ?>
                        <p class="kn-muted">Aucun canal configuré pour cet événement.</p>
                    <?php endif; ?>

                    <?php foreach ($event['templates'] as $tpl): ?>
                        <?php $prefix = 'tpl_' . (int) $tpl['id'] . '_'; ?>
                        <fieldset style="border:1px solid var(--kn-line);border-radius:var(--kn-radius-control);padding:12px;margin-top:12px;">
                            <legend><?= $e($channelLabels[$tpl['channel']] ?? $tpl['channel']) ?></legend>
                            <label class="kn-check">
                                <input type="checkbox" name="<?= $prefix ?>active" value="1" <?= (int) $tpl['is_active'] === 1 ? 'checked' : '' ?>>
                                Canal actif
                            </label>
                            <?php if ($tpl['channel'] === 'email'): ?>
                                <div class="kn-field">
                                    <label>Sujet</label>
                                    <input type="text" name="<?= $prefix ?>subject" aria-label="Objet du message" value="<?= $e($tpl['subject'] ?? '') ?>">
                                </div>
                                <div class="kn-field">
                                    <label for="<?= $prefix ?>brevo">Modèle Brevo n° <span class="kn-muted">(facultatif)</span></label>
                                    <input type="number" min="1" id="<?= $prefix ?>brevo" name="<?= $prefix ?>brevo" value="<?= $e((string) ($tpl['brevo_template_id'] ?? '')) ?>" style="width:8em;">
                                    <p class="kn-muted" style="font-size:.85rem;margin:4px 0 0;">Si l'envoi par Brevo est actif, cet e-mail utilise la mise en forme du modèle Brevo, avec les mêmes variables (<code>{{ params.customer.first_name }}</code>…). Le texte ci-dessous sert alors de secours.</p>
                                </div>
                            <?php endif; ?>
                            <div class="kn-field">
                                <label>Corps du message</label>
                                <textarea name="<?= $prefix ?>body" aria-label="Corps du message" rows="4" style="width:100%;padding:8px;border:1px solid var(--kn-line);border-radius:4px;font:inherit;"><?= $e($tpl['body']) ?></textarea>
                            </div>
                            <?php if ($event['timing'] === 'immediate'): ?>
                                <p class="kn-muted" style="font-size:.9rem;margin:0;">Envoi immédiat.</p>
                            <?php else: ?>
                                <?php [$delayValue, $delayUnit] = \Keepnew\Admin\NotificationController::offsetForForm((int) $tpl['offset_minutes']); ?>
                                <div class="kn-field">
                                    <label for="<?= $prefix ?>delay">Envoyer</label>
                                    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                                        <input type="number" min="0" id="<?= $prefix ?>delay" name="<?= $prefix ?>delay" value="<?= (int) $delayValue ?>" style="width:90px;flex:none;">
                                        <select name="<?= $prefix ?>unit" aria-label="Unité du délai" style="width:auto;min-width:120px;">
                                            <?php foreach (['minutes' => 'minutes', 'hours' => 'heures', 'days' => 'jours'] as $u => $uLabel): ?>
                                                <option value="<?= $u ?>" <?= $u === $delayUnit ? 'selected' : '' ?>><?= $uLabel ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <span><?= $event['timing'] === 'before' ? 'avant le rendez-vous' : ($event['event_key'] === 'cart_abandoned' ? 'après la saisie des coordonnées' : ($event['event_key'] === 'booking_link_reminder' ? 'après l\'envoi du lien' : 'après l\'événement')) ?></span>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </fieldset>
                    <?php endforeach; ?>

                    <button type="submit" class="kn-btn kn-btn-primary" style="margin-top:12px;">Enregistrer</button>
                </form>
            </section>
        <?php endforeach; ?>
    </main>
</body>
</html>
