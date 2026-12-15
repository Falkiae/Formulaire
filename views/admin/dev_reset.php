<?php
/**
 * Vue : OUTIL DE DÉVELOPPEMENT — suppression de tous les rendez-vous.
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
        <h1>Supprimer tous les rendez-vous</h1>
        <p class="kn-muted" style="max-width:720px;">
            Pour repartir d'une base propre pendant les essais. Cet outil sera retiré avant la mise en service :
            une fois de vrais clients en base, il ne doit plus exister.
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
                <li><strong><?= (int) $c['bookings'] ?></strong> commande<?= $c['bookings'] > 1 ? 's' : '' ?> (avec leurs rendez-vous)</li>
                <li><strong><?= (int) $c['queued'] ?></strong> notification<?= $c['queued'] > 1 ? 's' : '' ?> programmée<?= $c['queued'] > 1 ? 's' : '' ?> (rappels pas encore envoyés)</li>
                <li><strong><?= (int) $c['invoices'] ?></strong> facture<?= $c['invoices'] > 1 ? 's' : '' ?> liée<?= $c['invoices'] > 1 ? 's' : '' ?> à une commande</li>
                <li><strong><?= (int) $c['customers'] ?></strong> client<?= $c['customers'] > 1 ? 's' : '' ?></li>
            </ul>
        </section>

        <form method="post" action="/admin/reinitialiser" class="kn-card kn-mt-sm"
              onsubmit="return confirm('Supprimer définitivement tous les rendez-vous ? Ce n\'est pas annulable.');">
            <?= $data['csrf'] ?>
            <h2>Ce qui sera supprimé</h2>
            <p>Toutes les commandes et leurs rendez-vous, les réponses au formulaire, l'historique, les photos,
                les factures et paiements liés, et les notifications programmées — pour qu'aucun rappel ne parte
                pour un rendez-vous disparu. Les compteurs de références et de factures repartent de 1.</p>
            <p class="kn-muted">Restent intacts : le catalogue, les prix, le formulaire, l'équipe, les zones et les réglages.</p>

            <label class="kn-check">
                <input type="checkbox" name="with_customers" value="1">
                Supprimer aussi les clients et leurs adresses
            </label>

            <div class="kn-field kn-mt-sm" style="max-width:360px;">
                <label for="confirmation">Tapez <strong><?= $e($data['confirmation']) ?></strong> pour confirmer</label>
                <input type="text" id="confirmation" name="confirmation" autocomplete="off" required>
            </div>

            <div class="kn-row kn-mt-sm">
                <button type="submit" class="kn-btn kn-btn-danger">Supprimer tous les rendez-vous</button>
                <a class="kn-btn kn-btn-ghost" href="/admin/diagnostic">Retour au diagnostic</a>
            </div>
        </form>
    </main>
</body>
</html>
