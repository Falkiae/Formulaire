<?php
/**
 * Vue : modifier le rythme d'une série, ou lui ajouter des dates, avec
 * l'aperçu des dates à droite.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Booking\SeriesService;
use Keepnew\Subscription\SubscriptionService;

$s = $data['s'];
$sid = (int) $s['id'];
$add = $data['kind'] === 'add';
$sr = $data['rule'];
$srErrors = $data['errors'];
$srTechs = $data['technicians'];
$before = (int) $data['before'];
$srFirstLabel = $before > 0 ? 'À partir du' : 'Prochain rendez-vous';
$name = SubscriptionService::customerName($s);
$heading = $add ? 'Ajouter des dates' : 'Modifier la série';
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($heading) ?> — <?= $e($name) ?> — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap">
        <a class="kn-cf-back" href="/admin/serie/<?= $sid ?>">‹ <?= $e($name) ?></a>
        <h1 style="margin-top:4px;"><?= $e($heading) ?></h1>
        <p class="kn-muted"><?= $e((string) $s['label']) ?> · <?= $add ? '' : 'aujourd\'hui : ' ?><?= $e($data['rhythm']) ?></p>

        <form method="post" action="/admin/serie/<?= $sid ?>/<?= $add ? 'ajouter' : 'modifier' ?>" class="kn-two-col kn-two-even">
            <?= $data['csrf'] ?>
            <div>
                <section class="kn-card">
                    <?php if ($add): ?>
                        <h2 class="kn-sp-h">Combien de dates ?</h2>
                        <p class="kn-rh-endrow"><label><input type="number" name="count" min="1" max="<?= SeriesService::MAX_DATES ?>" value="<?= (int) $sr['count'] ?>" aria-label="Nombre de dates à ajouter"> rendez-vous en plus</label></p>
                        <?php if (isset($srErrors['series.count'])): ?><p class="kn-field-error"><?= $e($srErrors['series.count']) ?></p><?php endif; ?>
                        <p class="kn-muted">Elles suivent la dernière date de la série, au même rythme, à la même heure et au même prix.</p>
                    <?php else: ?>
                        <?php include __DIR__ . '/_rhythm.php'; ?>
                    <?php endif; ?>
                    <?php if (!empty($data['asks_utilities'])): ?>
                        <?php $uaName = 'utilities'; include dirname(__DIR__) . '/_utilities_ask.php'; ?>
                        <p class="kn-muted kn-mt-sm">Une seule réponse pour toute la série.</p>
                        <?php if (isset($srErrors['utilities'])): ?><p class="kn-field-error"><?= $e($srErrors['utilities']) ?></p><?php endif; ?>
                    <?php endif; ?>
                </section>
                <?php if (!$add): ?>
                    <?php include __DIR__ . '/_warn.php'; ?>
                    <p class="kn-muted kn-rh-note"><?= $before > 0 ? 'Les dates à partir de celle-ci sont recalculées. ' . ($before > 1 ? 'Les ' . $before . ' rendez-vous d\'avant ne bougent pas.' : 'Le rendez-vous d\'avant ne bouge pas.') : 'Toutes les dates à venir sont recalculées.' . ($data['done'] > 0 ? ' Les rendez-vous déjà faits ne changent pas.' : '') ?> Pour changer une seule date, ouvrez-la depuis la série.</p>
                <?php endif; ?>
            </div>
            <aside class="kn-two-side">
                <?php
                $spKind = $add ? 'add' : 'edit';
                $spSeries = $sid;
                $spRows = (string) ($sr['rows_json'] ?? '');
                $spEmail = 'Envoyer au client <b>un seul e-mail</b> avec ses dates à jour';
                $spMuted = !empty($data['muted']);
                $spTechs = $data['technicians'];
                include __DIR__ . '/_preview.php';
                ?>
            </aside>
        </form>
    </main>
    <script src="/assets/admin-series.js"></script>
</body>
</html>
