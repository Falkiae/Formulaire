<?php
/**
 * Vue : rendez-vous récurrents (hors abonnement).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Booking\SeriesService;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;

$short = static function (string $utc): string {
    $d = Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC'));

    return ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'][(int) $d->format('w')] . ' ' . (int) $d->format('j') . ' '
        . ['', 'janv.', 'févr.', 'mars', 'avril', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'][(int) $d->format('n')]
        . ($d->format('Y') !== Clock::format(Clock::nowUtc(), 'Y') ? ' ' . $d->format('Y') : '') . ', ' . str_replace(' ', "\u{00A0}", SeriesService::hour($d->format('H:i')));
};
$stClass = ['active' => 'kn-st-done', 'soon' => 'kn-st-live', 'done' => 'kn-st-off', 'stopped' => 'kn-st-off'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rendez-vous récurrents — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap">
        <header class="kn-jl-head">
            <h1>Rendez-vous récurrents</h1>
            <?php if ($data['can_edit'] && $data['enabled']): ?><a class="kn-btn kn-btn-primary" href="/admin/prestations/nouvelle?repeter=1">+ Nouvelle série</a><?php endif; ?>
        </header>

        <?php if (!$data['enabled']): ?>
            <p class="kn-alert kn-alert-warning">Importez d'abord le fichier <b>031_rdv_recurrents.sql</b> dans la base de la plateforme (phpMyAdmin), puis rechargez cette page.</p>
        <?php elseif ($data['rows'] === []): ?>
            <div class="kn-jl-empty">
                <p>Aucune série pour l'instant.</p>
                <p class="kn-muted">Créez une prestation et choisissez « Le rendez-vous se répète » : les dates se calculent toutes seules.</p>
            </div>
        <?php else: ?>
            <div class="kn-sl" role="table" aria-label="Séries de rendez-vous">
                <div class="kn-sl-row kn-sl-th" role="row">
                    <span role="columnheader">Client</span><span role="columnheader">Prestation</span><span role="columnheader">Rythme</span>
                    <span role="columnheader">Prochain</span><span role="columnheader">Restants</span><span role="columnheader">État</span><span></span>
                </div>
                <?php foreach ($data['rows'] as $r): $sum = $r['sum']; ?>
                    <a class="kn-sl-row<?= in_array($sum['state'], ['done', 'stopped'], true) ? ' is-off' : '' ?>" role="row" href="/admin/serie/<?= (int) $r['id'] ?>">
                        <b role="cell"><?= $e(SubscriptionService::customerName($r)) ?></b>
                        <span role="cell"><?= $e((string) $r['label']) ?></span>
                        <span role="cell"><?= $e(SeriesService::ucfirst(SeriesService::every($r))) ?></span>
                        <span role="cell"><?= $sum['next'] !== null && $sum['next']['scheduled_start'] !== null ? $e($short((string) $sum['next']['scheduled_start'])) : '—' ?></span>
                        <span role="cell"><?= $r['end_mode'] === 'endless' && $r['status'] === 'active' ? 'Sans fin' : ($sum['total'] > 0 ? $sum['left'] . ' sur ' . $sum['total'] : '—') ?></span>
                        <span role="cell"><span class="kn-st <?= $stClass[$sum['state']] ?>"><?= $e($sum['state_label']) ?></span></span>
                        <span aria-hidden="true">›</span>
                    </a>
                <?php endforeach; ?>
            </div>
            <p class="kn-muted">Dans le planning et sur la fiche prestation, ces rendez-vous portent le repère <span class="kn-rec">↻ Récurrent</span></p>
        <?php endif; ?>
    </main>
</body>
</html>
