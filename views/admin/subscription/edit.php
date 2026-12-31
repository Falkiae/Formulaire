<?php
/**
 * Vue : modifier tous les passages à venir d'un abonnement d'un coup
 * (fréquence, jour, heure, technicien, voitures), avec les dates à droite.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Subscription\SubscriptionService;

$s = $data['s'];
$sub = $s['sub'];
$sid = (int) $sub['id'];
$old = $data['old'];
$errors = $data['errors'];
$sr = ['first_date' => $old['first_date'], 'technician_id' => (int) $old['technician_id']] + SubscriptionService::ruleOf((string) $old['rhythm'], (string) $old['first_date']);
$srErrors = $errors;
$srTechs = $data['technicians'];
$srFirstLabel = 'À partir du';
$srSub = [
    'arrival_from' => $old['arrival_from'], 'arrival_to' => $old['arrival_to'], 'cars' => (int) $old['cars_per_passage'],
    'addresses' => $data['addresses'], 'address_id' => (int) $old['address_id'], 'passages' => null,
];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Modifier les passages — <?= $e($s['customer_name']) ?> — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap">
        <a class="kn-cf-back" href="/admin/abonnement/<?= $sid ?>">‹ <?= $e($s['customer_name']) ?></a>
        <h1 style="margin-top:4px;">Modifier les passages</h1>
        <p class="kn-muted">Aujourd'hui : <?= $e(mb_strtolower(mb_substr($data['now'], 0, 1)) . mb_substr($data['now'], 1)) ?></p>
        <?php if ($errors !== []): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e((string) reset($errors)) ?></p><?php endif; ?>

        <form method="post" action="/admin/abonnement/<?= $sid ?>/modifier" class="kn-two-col kn-two-even">
            <?= $data['csrf'] ?>
            <div>
                <section class="kn-card">
                    <?php include dirname(__DIR__) . '/series/_rhythm.php'; ?>
                    <?php if (!empty($data['asks_utilities'])): ?>
                        <label class="kn-check kn-mt-sm"><input type="checkbox" name="utilities" value="yes" required> <span>Le client fournit l'eau et l'électricité sur place</span></label>
                    <?php endif; ?>
                </section>
                <?php include dirname(__DIR__) . '/series/_warn.php'; ?>
                <p class="kn-muted kn-rh-note">Les passages déjà faits ne bougent pas. <span data-rh-info></span></p>
            </div>
            <aside class="kn-two-side">
                <?php
                $spKind = 'sub-edit';
                $spSeries = 0;
                $spRows = (string) ($old['rows_json'] ?? '');
                $spEmail = 'Envoyer au client <b>un seul e-mail</b> avec ses nouvelles dates';
                $spUrl = '/admin/abonnement/' . $sid . '/apercu';
                $spMuted = !empty($data['muted']);
                $spTechs = $data['technicians'];
                include dirname(__DIR__) . '/series/_preview.php';
                ?>
            </aside>
        </form>
    </main>
    <script src="/assets/admin-series.js"></script>
</body>
</html>
