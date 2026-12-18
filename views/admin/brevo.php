<?php
/**
 * Vue : Brevo — connexion, synchronisation, envoi des messages, relances.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$acc = $data['account'];
$st = $data['stats'];
$smsCredits = null;
$planName = null;
foreach (($acc['plan'] ?? []) as $p) {
    if (($p['type'] ?? '') === 'sms') {
        $smsCredits = (float) ($p['credits'] ?? 0);
    } elseif ($planName === null) {
        $planName = (string) ($p['type'] ?? '');
    }
}
$ready = $data['configured'] && $acc !== null;
$setupDone = $data['list_id'] !== '';
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Brevo — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap">
        <p class="kn-eyebrow">Réglages</p>
        <h1>Brevo</h1>
        <p class="kn-muted" style="max-width:760px;">
            Brevo reçoit la fiche de chaque client (dernières prestations par catégorie, prochain rendez-vous,
            montant dépensé, origine…) et un événement à chaque étape de sa réservation. Vous y construisez vos
            segments et vos scénarios de relance. Brevo peut aussi expédier les e-mails et SMS de l'application.
        </p>

        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>
        <?php if (!empty($data['report'])): ?>
            <div class="kn-card kn-mt-sm"><h2>Compte rendu</h2><pre style="white-space:pre-wrap;margin:0;"><?= $e($data['report']) ?></pre></div>
        <?php endif; ?>

        <!-- 1. Connexion -->
        <section class="kn-card kn-mt-sm">
            <h2>1. Connexion</h2>
            <?php if (!$data['configured']): ?>
                <p><span class="kn-badge kn-badge-late">Non connecté</span></p>
                <p>Ajoutez la clé API de votre compte Brevo dans le fichier <code>.env</code> du serveur :</p>
                <pre>BREVO_API_KEY=xkeysib-…</pre>
                <p class="kn-muted">Dans Brevo : menu du compte → <em>SMTP &amp; API</em> → <em>Clés API</em> → <em>Générer une nouvelle clé</em>.</p>
            <?php elseif ($acc === null): ?>
                <p><span class="kn-badge kn-badge-late">Clé refusée</span></p>
                <p><?= $e((string) $data['account_error']) ?></p>
            <?php else: ?>
                <p><span class="kn-badge kn-badge-on">Connecté</span>
                    <strong><?= $e((string) ($acc['companyName'] ?? '')) ?></strong>
                    <span class="kn-muted">· <?= $e((string) ($acc['email'] ?? '')) ?><?= $planName ? ' · offre ' . $e($planName) : '' ?></span>
                </p>
                <p class="kn-muted">
                    Crédits SMS : <strong><?= $smsCredits !== null ? $e(number_format($smsCredits, 0, ',', ' ')) : 'aucun' ?></strong>
                    <?php if ($smsCredits !== null && $smsCredits < 50): ?> — <strong>à recharger</strong> avant d'activer les rappels SMS.<?php endif; ?>
                </p>
            <?php endif; ?>
        </section>

        <!-- 2. Préparation -->
        <section class="kn-card kn-mt-sm">
            <h2>2. Préparer le compte</h2>
            <p>Crée dans Brevo, s'ils n'existent pas : les <?= count($data['attributes']) ?> champs de fiche client et un champ
                « dernière prestation » par catégorie, le dossier « Keepnew » avec la liste <em>Clients Keepnew</em>,
                et les retours de livraison. Rejouable sans risque.</p>
            <p class="kn-muted">Les personnes qui abandonnent une réservation sans être clientes n'entrent jamais dans Brevo :
                leur relance part comme un e-mail ponctuel, et leurs coordonnées sont effacées dès son envoi (7 jours après la saisie si aucune relance ne part).</p>
            <?php if ($setupDone): ?>
                <p class="kn-muted">Fait : liste clients n° <?= $e($data['list_id']) ?>,
                    champs de nom <?= $e($data['names']['first']) ?> / <?= $e($data['names']['last']) ?>.</p>
            <?php endif; ?>
            <form method="post" action="/admin/brevo">
                <?= $data['csrf'] ?>
                <input type="hidden" name="do" value="setup">
                <button class="kn-btn" <?= $ready ? '' : 'disabled' ?>><?= $setupDone ? 'Relancer la préparation' : 'Préparer le compte Brevo' ?></button>
            </form>
            <?php if ($data['app_key_ok']): ?>
                <p class="kn-muted kn-mt-sm">Adresse des retours (posée automatiquement) :<br><code style="word-break:break-all;"><?= $e($data['webhook_url']) ?></code></p>
            <?php else: ?>
                <p class="kn-alert kn-alert-error kn-mt-sm">APP_KEY est vide ou trop courte dans .env : renseignez au moins 24 caractères aléatoires avant de préparer le compte. Elle protège l'adresse des retours de Brevo.</p>
            <?php endif; ?>
        </section>

        <!-- 3. Activation -->
        <form method="post" action="/admin/brevo" class="kn-card kn-mt-sm">
            <?= $data['csrf'] ?>
            <input type="hidden" name="do" value="toggles">
            <h2>3. Activer</h2>
            <label class="kn-check">
                <input type="checkbox" name="sync_enabled" value="1" <?= $data['sync_enabled'] ? 'checked' : '' ?>>
                <span style="font-weight:400;"><strong>Synchroniser les clients et les événements</strong><br>
                <span class="kn-muted">Fiches mises à jour et événements envoyés à chaque passage du cron (toutes les minutes).</span></span>
            </label>
            <label class="kn-check">
                <input type="checkbox" name="send_email" value="1" <?= $data['send_email'] ? 'checked' : '' ?>>
                <span style="font-weight:400;"><strong>Envoyer les e-mails de l'application par Brevo</strong><br>
                <span class="kn-muted">Confirmations, rappels, avis… partent de Brevo depuis <?= $e($data['from']) ?>.
                Si Brevo échoue, le SMTP du fichier .env prend le relais. Le domaine doit être authentifié dans Brevo.</span></span>
            </label>
            <p class="kn-muted">
                SMS : <?= $data['sms_provider'] === 'brevo'
                    ? '<strong>envoyés par Brevo</strong> (SMS_PROVIDER=brevo).'
                    : 'pour les envoyer par Brevo, mettez <code>SMS_PROVIDER=brevo</code> et <code>BREVO_SENDER=Keepnew</code> dans .env (actuellement : ' . $e($data['sms_provider']) . ').' ?>
            </p>
            <button class="kn-btn">Enregistrer</button>
        </form>

        <!-- 4. File d'envoi -->
        <section class="kn-card kn-mt-sm">
            <h2>4. Synchronisation</h2>
            <div class="kn-kpis">
                <div class="kn-kpi"><div class="v"><?= (int) $st['queued'] ?></div><div class="l">en attente</div></div>
                <div class="kn-kpi"><div class="v"><?= (int) $st['done_24h'] ?></div><div class="l">envoyés (24 h)</div></div>
                <div class="kn-kpi"><div class="v"><?= (int) $st['failed'] ?></div><div class="l">en échec</div></div>
                <div class="kn-kpi"><div class="v"><?= (int) $data['customers'] ?></div><div class="l">clients à synchroniser</div></div>
            </div>
            <div class="kn-actions kn-mt-sm" style="display:flex;gap:8px;flex-wrap:wrap;">
                <form method="post" action="/admin/brevo"><?= $data['csrf'] ?><input type="hidden" name="do" value="backfill">
                    <button class="kn-btn kn-btn-ghost" <?= $setupDone ? '' : 'disabled' ?>>Envoyer tous les clients existants</button></form>
                <form method="post" action="/admin/brevo"><?= $data['csrf'] ?><input type="hidden" name="do" value="process">
                    <button class="kn-btn kn-btn-ghost" <?= $data['sync_enabled'] ? '' : 'disabled' ?>>Envoyer maintenant</button></form>
                <?php if ((int) $st['failed'] > 0): ?>
                    <form method="post" action="/admin/brevo"><?= $data['csrf'] ?><input type="hidden" name="do" value="retry">
                        <button class="kn-btn kn-btn-ghost">Réessayer les échecs</button></form>
                <?php endif; ?>
            </div>
            <?php if ($st['errors'] !== []): ?>
                <h3 class="kn-mt-sm">Dernières erreurs</h3>
                <div class="kn-table-wrap"><table class="kn-table">
                    <thead><tr><th>Type</th><th>Contact</th><th>Essais</th><th>Erreur</th></tr></thead>
                    <tbody>
                    <?php foreach ($st['errors'] as $err): ?>
                        <tr>
                            <td><?= $e($err['kind'] === 'event' ? 'événement ' . $err['event_name'] : 'fiche') ?></td>
                            <td><?= $e((string) $err['email']) ?></td>
                            <td><?= (int) $err['attempts'] ?><?= $err['status'] === 'failed' ? ' (abandonné)' : '' ?></td>
                            <td class="kn-muted"><?= $e((string) $err['last_error']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        </section>

        <!-- 5. Relances -->
        <form method="post" action="/admin/brevo" class="kn-card kn-mt-sm">
            <?= $data['csrf'] ?>
            <input type="hidden" name="do" value="rebook">
            <h2>5. Relances par catégorie</h2>
            <p class="kn-muted" style="max-width:760px;">
                Quand ce délai est écoulé depuis la dernière prestation terminée d'une catégorie, Brevo reçoit l'événement
                <code>relance_prestation</code> (une seule fois, et jamais si un rendez-vous de la même catégorie est déjà prévu).
                Le champ <code>PROCHAINE_RELANCE</code> de la fiche porte la même date, pour vos segments. Vide = pas de relance.
            </p>
            <div class="kn-table-wrap"><table class="kn-table">
                <thead><tr><th>Catégorie</th><th>Code Brevo</th><th>Relancer après (jours)</th></tr></thead>
                <tbody>
                <?php foreach ($data['categories'] as $cat): ?>
                    <?php $code = $cat['crm_code'] ?: \Keepnew\Brevo\ContactProfile::codeFromSlug((string) $cat['slug']); ?>
                    <tr<?= (int) $cat['is_visible'] === 1 ? '' : ' class="kn-muted"' ?>>
                        <td><label for="rb-<?= (int) $cat['id'] ?>"><?= $e($cat['name']) ?></label><?= (int) $cat['is_visible'] === 1 ? '' : ' <span class="kn-badge kn-badge-off">masquée</span>' ?></td>
                        <td><input type="text" name="code[<?= (int) $cat['id'] ?>]" value="<?= $e($code) ?>" aria-label="Code Brevo de <?= $e($cat['name']) ?>" style="width:12em;"
                                   pattern="[A-Za-z0-9_]+"> <span class="kn-muted">→ DERNIER_<?= $e($code) ?></span></td>
                        <td><input type="number" id="rb-<?= (int) $cat['id'] ?>" name="rebook[<?= (int) $cat['id'] ?>]" min="0" max="3650"
                                   value="<?= $e((string) ($cat['rebook_after_days'] ?? '')) ?>" style="width:7em;"></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <button class="kn-btn kn-mt-sm">Enregistrer les délais</button>
        </form>

        <!-- 6. Test -->
        <form method="post" action="/admin/brevo" class="kn-card kn-mt-sm">
            <?= $data['csrf'] ?>
            <input type="hidden" name="do" value="test">
            <h2>6. E-mail de test</h2>
            <div class="kn-field">
                <label for="test_email">Envoyer à</label>
                <input type="email" id="test_email" name="test_email" required value="<?= $e($data['from']) ?>" style="max-width:360px;">
            </div>
            <button class="kn-btn kn-btn-ghost" <?= $ready ? '' : 'disabled' ?>>Envoyer un e-mail de test par Brevo</button>
        </form>

        <?php if ($data['bad_emails'] !== []): ?>
        <section class="kn-card kn-mt-sm">
            <h2>Adresses e-mail à corriger</h2>
            <p class="kn-muted">Brevo signale ces adresses comme inutilisables : ces clients ne reçoivent ni confirmation ni rappel par e-mail.</p>
            <div class="kn-table-wrap"><table class="kn-table">
                <thead><tr><th>Client</th><th>E-mail</th><th>Motif</th></tr></thead>
                <tbody>
                <?php foreach ($data['bad_emails'] as $c): ?>
                    <tr>
                        <td><a href="/admin/client/<?= (int) $c['id'] ?>"><?= $e(trim($c['first_name'] . ' ' . $c['last_name'])) ?></a></td>
                        <td><?= $e($c['email']) ?></td>
                        <td><?= $e(['hard_bounce' => 'rebond définitif', 'invalid' => 'adresse invalide', 'blocked' => 'bloquée', 'spam' => 'signalé comme spam'][$c['email_status']] ?? $c['email_status']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
        <?php endif; ?>

        <!-- Référence -->
        <details class="kn-card kn-mt-sm">
            <summary><strong>Référence : champs et événements envoyés à Brevo</strong></summary>
            <h3 class="kn-mt-sm">Événements (déclencheurs de scénarios)</h3>
            <div class="kn-table-wrap"><table class="kn-table">
                <thead><tr><th>Dans l'application</th><th>Événement Brevo</th></tr></thead>
                <tbody>
                <?php
                $labels = [
                    'booking_created' => 'Demande reçue (sur devis ou sans date)', 'booking_confirmed' => 'Réservation confirmée',
                    'booking_rescheduled' => 'Rendez-vous déplacé', 'booking_cancelled' => 'Réservation annulée',
                    'job_completed' => 'Prestation terminée', 'review_request' => 'Demande d\'avis',
                    'cart_abandoned' => 'Panier abandonné (avec lien de reprise)', '(relance)' => 'Délai de relance atteint',
                ];
                foreach ($data['events'] as $key => $ev): ?>
                    <tr><td><?= $e($labels[$key] ?? $key) ?></td><td><code><?= $e($ev) ?></code></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <p class="kn-muted">Propriétés de chaque événement : <code>reference</code>, <code>montant</code>, <code>categories</code>,
                <code>prestations</code>, <code>mode</code>, <code>date_rdv</code> (panier : <code>lien_reprise</code> ; relance : <code>categorie</code>,
                <code>derniere_prestation</code>). Dans un e-mail de scénario : <code>{{ event.prestations }}</code>.</p>
            <h3 class="kn-mt-sm">Champs de la fiche client</h3>
            <p><?php foreach (array_keys($data['attributes']) as $a): ?><code><?= $e($a) ?></code> <?php endforeach; ?>
                <?php foreach ($data['categories'] as $cat): ?><code>DERNIER_<?= $e($cat['crm_code'] ?: \Keepnew\Brevo\ContactProfile::codeFromSlug((string) $cat['slug'])) ?></code> <?php endforeach; ?>
                <code><?= $e($data['names']['first']) ?></code> <code><?= $e($data['names']['last']) ?></code> <code>SMS</code></p>
            <h3 class="kn-mt-sm">Modèles Brevo pour les e-mails de l'application</h3>
            <p class="kn-muted">Dans Admin → Notifications, chaque e-mail peut utiliser un modèle conçu dans Brevo (champ « Modèle Brevo n° »).
                Variables disponibles dans le modèle : <code>{{ params.customer.first_name }}</code>, <code>{{ params.job.day }}</code>,
                <code>{{ params.job.services }}</code>, <code>{{ params.booking.manage_url }}</code>… — les mêmes que dans l'application.
                <?= (int) $data['brevo_templates'] ?> e-mail(s) utilise(nt) un modèle Brevo.</p>
        </details>
    </main>
</body>
</html>
