<?php
/**
 * Vue : page de diagnostic (réservée admin).
 * @var array<string,mixed> $data
 * @var callable $e
 */
$badge = static function (string $state): string {
    return match ($state) {
        'ok' => 'kn-badge kn-badge-on',
        default => 'kn-badge kn-badge-off',
    };
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Diagnostic — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap">
        <h1>Diagnostic</h1>
        <p class="kn-muted">
            État réel du serveur et de l'application. Aucun secret n'est affiché.
            Utile pour vérifier, après un envoi de fichiers, que les routes et la
            réécriture d'URL répondent comme attendu.
        </p>

        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error"><?= $e($data['error']) ?></p><?php endif; ?>

        <section class="kn-card">
            <h2>Notifications</h2>
            <p class="kn-muted">
                Pourquoi un e-mail part — ou ne part pas. Trois conditions doivent être
                réunies : un serveur SMTP déclaré dans le fichier <code>.env</code>, un cron
                qui tourne pour les rappels différés, et un modèle actif pour l'événement.
            </p>
            <div class="kn-table-wrap">
                <table class="kn-table">
                    <thead><tr><th>Point de contrôle</th><th>État</th><th>Détail</th></tr></thead>
                    <tbody>
                        <?php foreach ($data['notifications'] as $libelle => $n): ?>
                            <tr>
                                <td><strong><?= $e($libelle) ?></strong></td>
                                <td><span class="kn-badge <?= $n['ok'] ? 'kn-badge-on' : 'kn-badge-late' ?>"><?= $e($n['etat']) ?></span></td>
                                <td class="kn-muted"><?= $e($n['detail']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="kn-card kn-mt-sm" id="paniers">
            <h2>Relance de panier : derniers paniers</h2>
            <p class="kn-muted">
                Les paniers dont le client a rempli ses coordonnées sans terminer. La relance part
                <?= $data['cart_delay'] !== null ? $e((string) $data['cart_delay']) . ' minute(s)' : '— (modèle désactivé)' ?>
                après la dernière saisie, une seule fois, jamais au-delà de trois jours.
                « Relancer maintenant » envoie la relance tout de suite, pour un essai.
            </p>
            <?php if ($data['carts'] === []): ?>
                <p class="kn-muted">Aucun panier avec coordonnées pour l'instant. Si vous venez d'en remplir un, vérifiez que
                    <code>public/widget.js</code> est bien la dernière version (rechargez la page de réservation avec Ctrl+Maj+R).</p>
            <?php else: ?>
            <div class="kn-table-wrap">
                <table class="kn-table">
                    <thead><tr><th>Coordonnées saisies</th><th>Client</th><th>Panier</th><th>Relance</th><th></th></tr></thead>
                    <tbody>
                    <?php
                    $nowUtc = \Keepnew\Support\Clock::nowUtc();
                    foreach ($data['carts'] as $cart):
                        [$st, $sentAt, $err] = array_pad(explode('|', (string) ($cart['outcome'] ?? ''), 3), 3, '');
                        $captured = new \DateTimeImmutable((string) $cart['contact_captured_at'], new \DateTimeZone('UTC'));
                        if ($cart['status'] !== 'active') {
                            $state = $cart['status'] === 'converted' ? 'Réservation terminée : pas de relance' : 'Panier ' . $cart['status'];
                        } elseif ($st === 'sent') {
                            $state = 'Envoyée le ' . \Keepnew\Support\DateFmt::utc($sentAt !== '' ? $sentAt : $cart['reminded_at']);
                        } elseif ($st === 'skipped' || $st === 'failed') {
                            $state = ($st === 'failed' ? 'Échec' : 'Non envoyée') . ($err !== '' ? ' : ' . $err : '');
                        } elseif ((int) $cart['items'] === 0) {
                            $state = 'Panier vide : rien à relancer';
                        } elseif ($data['cart_delay'] === null) {
                            $state = 'Relance désactivée (Notifications)';
                        } elseif ($captured < $nowUtc->modify('-3 days')) {
                            $state = 'Trop ancien (plus de 3 jours)';
                        } else {
                            $due = $captured->modify('+' . (int) $data['cart_delay'] . ' minutes');
                            $state = $due > $nowUtc
                                ? 'Prévue vers ' . \Keepnew\Support\DateFmt::utc($due->format('Y-m-d H:i:s'))
                                : 'Au prochain passage du cron';
                        }
                    ?>
                        <tr>
                            <td><?= $e(\Keepnew\Support\DateFmt::utc($cart['contact_captured_at'])) ?></td>
                            <td><?= $e(trim(($cart['first_name'] ?? '') . ' ' . $cart['email'])) ?></td>
                            <td><?= (int) $cart['items'] ?> prestation<?= (int) $cart['items'] > 1 ? 's' : '' ?></td>
                            <td><?= $e($state) ?></td>
                            <td>
                                <?php if ($cart['status'] === 'active' && (int) $cart['items'] > 0): ?>
                                <form method="post" action="/admin/diagnostic/panier/<?= (int) $cart['id'] ?>/relancer"
                                      onsubmit="return confirm('Envoyer la relance à <?= $e((string) $cart['email']) ?> maintenant ?');">
                                    <?= $data['csrf'] ?>
                                    <button class="kn-btn kn-btn-ghost">Relancer maintenant</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>

        <section class="kn-card kn-mt-sm">
            <h2>Jeu de rendez-vous de démonstration</h2>
            <p class="kn-muted">
                Remplit le planning du <strong><?= $e(\Keepnew\Support\DateFmt::eu($data['demo_from'])) ?></strong> au
                <strong><?= $e(\Keepnew\Support\DateFmt::eu($data['demo_to'])) ?></strong> avec des rendez-vous fictifs répartis
                sur vos techniciens actifs, aux heures ouvrées, avec des statuts cohérents
                (terminés dans le passé, en cours aujourd'hui, planifiés ensuite).
            </p>
            <p class="kn-muted">
                Ces données sont écrites dans la vraie base, mais elles sont
                <strong>reconnaissables</strong> — référence <code><?= $e(\Keepnew\Admin\DemoDataService::REFERENCE_PREFIX) ?>…</code>,
                clients en <code><?= $e(\Keepnew\Admin\DemoDataService::EMAIL_DOMAIN) ?></code>, un domaine qu'aucun
                serveur de messagerie ne peut livrer — et <strong>entièrement supprimables</strong>.
                Un créneau déjà occupé par une vraie intervention est sauté.
            </p>
            <div class="kn-alert kn-alert-warning">
                <div>
                    Tant qu'elles sont en base, ces commandes <strong>comptent dans les rapports</strong>
                    (chiffre d'affaires, conversion, annulations) et dans la liste des clients.
                    Retirez-les avant de lire vos chiffres.
                    <div class="kn-muted" style="margin-top:4px;font-size:var(--kn-fs-small);">
                        Les états « en route » et « en cours » n'apparaissent que si vous générez
                        pendant les heures ouvrées : marquer « en cours » une intervention à 22 h
                        serait faux.
                    </div>
                </div>
            </div>

            <?php if ($data['demo_blockers'] !== []): ?>
                <div class="kn-alert kn-alert-warning">
                    <div>
                        <?php foreach ($data['demo_blockers'] as $b): ?>
                            <div><?= $e($b) ?></div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <p>
                <?php if ($data['demo_count'] > 0): ?>
                    <span class="kn-badge kn-badge-info"><?= (int) $data['demo_count'] ?> commande<?= $data['demo_count'] > 1 ? 's' : '' ?> de démonstration en base</span>
                <?php else: ?>
                    <span class="kn-badge kn-badge-off">Aucune donnée de démonstration</span>
                <?php endif; ?>
            </p>

            <div class="kn-row">
                <form method="post" action="/admin/diagnostic/demo"
                      onsubmit="return confirm('Créer des rendez-vous fictifs du <?= $e(\Keepnew\Support\DateFmt::eu($data['demo_from'])) ?> au <?= $e(\Keepnew\Support\DateFmt::eu($data['demo_to'])) ?> dans la base ? Ils seront marqués et retirables d\'un clic.');">
                    <?= $data['csrf'] ?>
                    <button type="submit" class="kn-btn kn-btn-primary"<?= $data['demo_blockers'] !== [] ? ' disabled' : '' ?>>
                        Créer le jeu de démonstration
                    </button>
                </form>

                <?php if ($data['demo_count'] > 0): ?>
                    <form method="post" action="/admin/diagnostic/demo/supprimer"
                          onsubmit="return confirm('Retirer les <?= (int) $data['demo_count'] ?> commandes de démonstration ? Les vraies données ne sont pas touchées.');">
                        <?= $data['csrf'] ?>
                        <button type="submit" class="kn-btn kn-btn-danger">Retirer le jeu de démonstration</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>

        <!-- OUTIL DE DÉVELOPPEMENT — à retirer avant la mise en service. -->
        <section class="kn-card kn-mt-sm">
            <h2>Zone de développement</h2>
            <p class="kn-muted">Pour repartir d'une base propre pendant les essais : supprime <strong>toute</strong> l'activité (rendez-vous, demandes de devis, tapis, abonnements, pointages, factures, messages), pas seulement les données de démonstration. Sera retiré avant la mise en service.</p>
            <a class="kn-btn kn-btn-danger" href="/admin/reinitialiser">Remettre la base à zéro…</a>
        </section>

        <section class="kn-card kn-mt-sm">
            <h2>Routes reconnues par l'application</h2>
            <div class="kn-table-wrap">
                <table class="kn-table">
                    <thead><tr><th>Route</th><th>État</th><th>Traitée par</th></tr></thead>
                    <tbody>
                        <?php foreach ($data['routes'] as $r): ?>
                            <tr>
                                <td><code><?= $e($r['route']) ?></code></td>
                                <td><span class="<?= $badge($r['state']) ?>"><?= $r['state'] === 'ok' ? 'reconnue' : 'INCONNUE' ?></span></td>
                                <td class="kn-muted"><?= $e($r['detail']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="kn-muted">
                Si <code>GET /tech</code> est « reconnue » ici mais renvoie tout de même une page
                « not found » dans le navigateur, l'erreur vient du <strong>serveur web</strong>
                (réécriture d'URL), pas de l'application — voir la section suivante.
            </p>
        </section>

        <section class="kn-card">
            <h2>Réécriture d'URL (serveur web)</h2>
            <p>
                <strong>public/.htaccess :</strong> <?= $e($data['rewrite']['htaccess']) ?>
                <span class="kn-muted">(fichier du <?= $e($data['rewrite']['htaccess_date']) ?>)</span>
            </p>

            <?php $shadows = array_filter($data['rewrite']['entries'], static fn (array $x): bool => $x['shadow']); ?>
            <?php if ($shadows !== []): ?>
                <p class="kn-alert kn-alert-error"><span>
                    <strong>Entrées susceptibles d'intercepter une route :</strong>
                    <?= $e(implode(', ', array_map(static fn (array $x): string => $x['type'] . ' « ' . $x['name'] . ' »', $shadows))) ?>.
                    Apache peut les servir au lieu de passer la main au routeur, et l'URL correspondante
                    renvoie alors « Not Found ». Un <strong>dossier</strong> portant exactement le nom d'une
                    route est à supprimer par FTP ; un <strong>fichier</strong> du type <code>tech.webmanifest</code>
                    est légitime et doit rester — c'est <code>Options -MultiViews</code> dans le
                    <code>.htaccess</code> ci-dessus qui neutralise son effet.
                </span></p>
            <?php else: ?>
                <p class="kn-muted">Aucune entrée de <code>public/</code> ne porte le nom d'une route.</p>
            <?php endif; ?>

            <p class="kn-muted" style="margin-bottom:4px;">Contenu réel de <code>public/</code> sur le serveur :</p>
            <div class="kn-table-wrap">
                <table class="kn-table">
                    <thead><tr><th>Nom</th><th>Type</th></tr></thead>
                    <tbody>
                        <?php foreach ($data['rewrite']['entries'] as $x): ?>
                            <tr<?= $x['shadow'] ? ' style="font-weight:600;"' : '' ?>>
                                <td><code><?= $e($x['name']) ?></code></td>
                                <td class="kn-muted"><?= $e($x['type']) ?><?= $x['shadow'] ? ' — intercepte une route' : '' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="kn-card">
            <h2>Comptes techniciens</h2>
            <div class="kn-table-wrap">
                <table class="kn-table">
                    <thead><tr><th>Compte</th><th>Actif</th><th>Fiche liée</th><th>Compétences</th><th>Dispos</th><th>RDV</th></tr></thead>
                    <tbody>
                        <?php foreach ($data['technicians'] as $t): ?>
                            <tr>
                                <td><?= $e($t['email']) ?></td>
                                <td><?= (int) $t['is_active'] === 1 ? 'oui' : 'non' ?></td>
                                <td>
                                    <?php if (empty($t['technician_id'])): ?>
                                        <span class="kn-badge kn-badge-off">aucune</span>
                                    <?php else: ?>
                                        <a href="/admin/techniciens/<?= (int) $t['technician_id'] ?>">fiche #<?= (int) $t['technician_id'] ?></a>
                                        <?= (int) $t['tech_active'] === 1 ? '' : ' (inactive)' ?>
                                    <?php endif; ?>
                                </td>
                                <td><?= (int) $t['skills'] ?></td>
                                <td><?= (int) $t['availability'] ?></td>
                                <td><?= (int) $t['jobs'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($data['technicians'] === []): ?>
                            <tr><td colspan="6" class="kn-muted">Aucun compte de rôle technicien.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="kn-card">
            <h2>Serveur</h2>
            <div class="kn-table-wrap">
                <table class="kn-table">
                    <tbody>
                        <?php foreach ($data['server'] as $label => $value): ?>
                            <tr><th style="text-align:left;"><?= $e($label) ?></th><td class="kn-muted"><code><?= $e($value) ?></code></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</body>
</html>
