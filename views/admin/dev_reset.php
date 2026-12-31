<?php
/**
 * Vue : OUTIL DE DÉVELOPPEMENT — remise à zéro de toute l'activité.
 * À retirer avant la mise en service réelle (voir DevResetService).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$c = $data['counts'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Réinitialiser — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap">
        <p class="kn-eyebrow">Réglages · Diagnostic · Outil de développement</p>
        <h1>Remettre la base à zéro</h1>
        <p class="kn-muted" style="max-width:720px;">
            Pour repartir d'une base propre pendant les essais. Cet outil se bloque dès que la plateforme est en service.
        </p>

        <?php if (!empty($data['flash'])): ?>
            <p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p>
        <?php endif; ?>
        <?php if (!empty($data['error'])): ?>
            <p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p>
        <?php endif; ?>

        <section class="kn-card kn-mt-sm">
            <h2>En base actuellement</h2>
            <ul>
                <?php foreach ([
                    'bookings' => 'commande(s) avec leurs rendez-vous',
                    'requests' => 'demande(s) de devis (site, téléphone)',
                    'quotes' => 'devis',
                    'rug_orders' => 'demande(s) tapis',
                    'subscriptions' => 'abonnement(s)',
                    'time_entries' => 'pointage(s)',
                    'invoices' => 'facture(s), tickets et notes de crédit',
                    'queued' => 'message(s) programmé(s), pas encore envoyé(s)',
                    'customers' => 'client(s)',
                ] as $k => $label): ?>
                    <li><strong><?= (int) $c[$k] ?></strong> <?= $e($label) ?></li>
                <?php endforeach; ?>
            </ul>
        </section>

        <?php if (!empty($data['locked'])): ?>
            <p class="kn-alert kn-alert-warning">La plateforme est en service : la remise à zéro est bloquée. <a href="/admin/diagnostic">Retour au diagnostic</a></p>
        <?php else: ?>
        <form method="post" action="/admin/reinitialiser" class="kn-card kn-mt-sm"
              onsubmit="return confirm('Remettre la base à zéro ? Ce n\'est pas annulable.');">
            <?= $data['csrf'] ?>
            <h2>Ce qui sera supprimé</h2>
            <p>Toute l'activité : les commandes et leurs rendez-vous, les demandes de devis et les devis,
                les demandes tapis (tapis, photos, lots, tournées), les abonnements et leur décompte, les pointages,
                toutes les factures, tickets, notes de crédit et paiements, la caisse et ses mouvements, les rendez-vous récurrents, et tous les messages (programmés et historique),
                pour qu'aucun rappel ne parte pour quelque chose qui n'existe plus. Les photos envoyées sont effacées du serveur.
                Les numéros (références, factures, devis) repartent de 1.</p>
            <p class="kn-muted">Restent intacts : le catalogue, les prix, le formulaire, l'équipe et ses horaires, les zones,
                les créneaux tapis, les modèles de messages et les réglages. Les tournées tapis sont recréées à partir des créneaux.</p>

            <label class="kn-check">
                <input type="checkbox" name="with_customers" value="1">
                Supprimer aussi les clients et leurs adresses
            </label>

            <div class="kn-field kn-mt-sm" style="max-width:360px;">
                <label for="confirmation">Tapez <strong><?= $e($data['confirmation']) ?></strong> pour confirmer</label>
                <input type="text" id="confirmation" name="confirmation" autocomplete="off" required>
            </div>

            <div class="kn-row kn-mt-sm">
                <button type="submit" class="kn-btn kn-btn-danger">Tout supprimer</button>
                <a class="kn-btn kn-btn-ghost" href="/admin/diagnostic">Retour au diagnostic</a>
            </div>
        </form>
        <?php endif; ?>
    </main>
</body>
</html>
