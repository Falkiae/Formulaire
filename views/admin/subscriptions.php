<?php
/**
 * Vue : Abonnements — liste avec solde, passages prévus et prochain passage.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

$counts = $data['counts'];
$tabs = [
    'active' => ['En cours', (int) ($counts['active'] ?? 0)],
    'finished' => ['Terminés', (int) ($counts['finished'] ?? 0)],
    'cancelled' => ['Arrêtés', (int) ($counts['cancelled'] ?? 0)],
    'all' => ['Tous', array_sum(array_map('intval', $counts))],
];
$url = static function (array $over) use ($data): string {
    $p = array_merge(['filtre' => $data['filter'], 'q' => $data['q']], $over);
    if ($p['filtre'] === 'active') {
        $p['filtre'] = null;
    }
    $qs = http_build_query(array_filter($p, static fn ($v): bool => $v !== null && $v !== ''));

    return '/admin/abonnements' . ($qs !== '' ? '?' . $qs : '');
};
$threshold = (int) $data['threshold'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Abonnements — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl">
        <?php if (!empty($data['missing'])): ?>
            <h1>Abonnements</h1>
            <p class="kn-alert kn-alert-warning">Importez d'abord la migration <b>021_abonnements.sql</b> dans phpMyAdmin pour activer les abonnements.</p>
        <?php else: ?>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Abonnements</h1>
                <p class="kn-cl-sub">Nettoyages prépayés : chaque voiture nettoyée est décomptée du solde.</p>
            </div>
            <?php if (!empty($data['can_edit'])): ?>
                <a class="kn-btn kn-btn-primary" href="/admin/abonnements/nouveau">+ Nouvel abonnement</a>
            <?php endif; ?>
        </header>

        <form method="get" action="/admin/abonnements" class="kn-jl-tools" role="search">
            <?php if ($data['filter'] !== 'active'): ?><input type="hidden" name="filtre" value="<?= $e($data['filter']) ?>"><?php endif; ?>
            <label class="kn-jl-search">
                <span class="kn-visually-hidden">Rechercher un abonnement</span>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <input type="search" name="q" value="<?= $e($data['q']) ?>" placeholder="Client, entreprise, e-mail…" autocomplete="off">
            </label>
            <button type="submit" class="kn-btn kn-btn-ghost">Rechercher</button>
            <?php if ($data['q'] !== ''): ?><a class="kn-jl-clear" href="<?= $e($url(['q' => null])) ?>">Effacer</a><?php endif; ?>
        </form>

        <nav aria-label="Filtrer les abonnements">
            <ul class="kn-jl-tabs">
                <?php foreach ($tabs as $key => [$label, $n]): ?>
                    <li><a href="<?= $e($url(['filtre' => $key])) ?>"<?= $key === $data['filter'] ? ' aria-current="page"' : '' ?>><?= $e($label) ?> <span class="kn-jl-n"><?= $n ?></span></a></li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <?php if ($data['rows'] === []): ?>
            <div class="kn-jl-empty">
                <p><?= $e($data['q'] !== '' ? 'Aucun abonnement ne correspond à « ' . $data['q'] . ' ».' : 'Aucun abonnement ici pour l\'instant.') ?></p>
                <?php if (!empty($data['can_edit']) && $data['q'] === ''): ?>
                    <p><a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/abonnements/nouveau">Encoder un abonnement</a></p>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="kn-jl-table" role="table" aria-label="Abonnements">
                <div class="kn-ab-row kn-jl-th" role="row">
                    <span role="columnheader">Client</span>
                    <span role="columnheader">Solde</span>
                    <span role="columnheader">Rythme</span>
                    <span role="columnheader">Prochain passage</span>
                    <span role="columnheader">État</span>
                </div>
                <?php foreach ($data['rows'] as $r): ?>
                    <?php
                    $name = SubscriptionService::customerName($r);
                    $balance = (int) $r['balance'];
                    $total = max(1, (int) $r['total_cleanings']);
                    $planned = (int) $r['planned_cars'];
                    $toPlan = max(0, $balance - $planned);
                    $pct = max(0, min(100, (int) round(100 * $balance / $total)));
                    $low = $r['status'] === 'active' && $balance <= $threshold;
                    $next = $r['next_start'] !== null ? Clock::toDisplay(new \DateTimeImmutable($r['next_start'] . ' UTC')) : null;
                    [$stLabel, $stClass] = match (true) {
                        $r['status'] === 'cancelled' => ['Arrêté', 'kn-st-off'],
                        $r['status'] === 'finished' => ['Terminé', 'kn-st-done'],
                        $r['renewal_requested_at'] !== null && $r['renewed_to_id'] === null => ['Veut renouveler', 'kn-st-late'],
                        $low => ['Bientôt épuisé', 'kn-st-wait'],
                        default => ['En cours', 'kn-st-plan'],
                    };
                    ?>
                    <a class="kn-ab-row" role="row" href="/admin/abonnement/<?= (int) $r['id'] ?>">
                        <span role="cell">
                            <b><?= $e($name) ?><?php if ($r['kind'] === 'reprise'): ?> <i class="kn-cl-tag">Repris</i><?php endif; ?></b>
                            <small><?= $e((string) $r['label']) ?></small>
                        </span>
                        <span role="cell" class="kn-ab-bal">
                            <b><?= $balance ?> <small>/ <?= (int) $r['total_cleanings'] ?></small></b>
                            <span class="kn-ab-bar<?= $low ? ' is-low' : '' ?>" aria-hidden="true"><i style="width: <?= $pct ?>%"></i></span>
                            <small><?= $toPlan > 0 ? $e($toPlan . ' à planifier') : ($planned > 0 ? 'tout est planifié' : '') ?></small>
                        </span>
                        <span role="cell"><small><?= $e(SubscriptionService::rhythmLabel((string) $r['rhythm'])) ?> · <?= (int) $r['cars_per_passage'] ?> voiture<?= (int) $r['cars_per_passage'] > 1 ? 's' : '' ?></small></span>
                        <span role="cell">
                            <?php if ($next !== null): ?>
                                <b><?= $e(DateFmt::long($next, $next->format('Y') !== date('Y'))) ?></b>
                                <small><?= $e($next->format('G:i')) ?></small>
                            <?php else: ?>
                                <span class="kn-jl-none">—</span>
                            <?php endif; ?>
                        </span>
                        <span role="cell"><span class="kn-st <?= $stClass ?>"><?= $e($stLabel) ?></span></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>
</body>
</html>
