<?php
/**
 * Vue : Prestations — toutes les interventions, groupées par jour, avec
 * filtres par statut, technicien et lieu, et recherche libre.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;

$eur = static function (int $c): string {
    return $c % 100 === 0 ? number_format($c / 100, 0, ',', ' ') . ' €' : number_format($c / 100, 2, ',', ' ') . ' €';
};
$dur = static function (int $min): string {
    if ($min <= 0) {
        return '';
    }
    $h = intdiv($min, 60);
    $m = $min % 60;

    return $h > 0 ? ($m > 0 ? $h . ' h ' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : $h . ' h') : $m . ' min';
};
$url = static function (array $over) use ($data): string {
    $p = array_merge([
        'vue' => $data['tab'],
        'q' => $data['q'],
        'tech' => $data['filters']['technician_id'] ?: null,
        'lieu' => $data['filters']['mode'] ?: null,
        'page' => null,
    ], $over);
    if (($p['page'] ?? 1) <= 1) {
        $p['page'] = null;
    }

    return '/admin/prestations?' . http_build_query(array_filter($p, static fn ($v): bool => $v !== null && $v !== ''));
};

$nowUtc = Clock::nowUtc()->format('Y-m-d H:i:s');
$today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
$techById = [];
foreach ($data['technicians'] as $t) {
    $techById[(int) $t['id']] = $t;
}
$undated = in_array($data['tab'], ['a-planifier', 'attente'], true);

$dayTitle = static function (string $date) use ($today): string {
    $d = new \DateTimeImmutable($date);
    $diff = (int) (new \DateTimeImmutable($today))->diff($d)->format('%r%a');
    // « Jeudi 17 décembre », l'année seulement si ce n'est pas la courante.
    $parts = explode(' ', DateFmt::long($d, (int) $d->format('Y') !== (int) substr($today, 0, 4)));
    $parts[2] = mb_strtolower($parts[2]);
    $long = implode(' ', $parts);
    $prefix = match ($diff) {
        0 => 'Aujourd\'hui, ',
        1 => 'Demain, ',
        -1 => 'Hier, ',
        default => '',
    };

    return $prefix === '' ? $long : $prefix . mb_strtolower($long);
};
// Jours de calendrier (heure belge) écoulés depuis la demande.
$ago = static function (string $utc) use ($today): string {
    $local = Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC'))->format('Y-m-d');
    $days = (int) (new \DateTimeImmutable($local))->diff(new \DateTimeImmutable($today))->format('%r%a');

    return match (true) {
        $days <= 0 => 'aujourd\'hui',
        $days === 1 => 'hier',
        default => 'il y a ' . $days . ' j',
    };
};
$status = static function (array $r) use ($nowUtc): array {
    if ($r['status'] === 'scheduled' && $r['scheduled_start'] !== null && $r['scheduled_start'] < $nowUtc) {
        return ['À clôturer', 'late'];
    }
    if ($r['status'] === 'unscheduled') {
        return !empty($r['link_sent_at']) && $r['booking_status'] === 'pending'
            ? ['En attente du client', 'wait']
            : ['À planifier', 'todo'];
    }

    return match ($r['status']) {
        'scheduled' => ['Planifiée', 'plan'],
        'en_route' => ['En route', 'route'],
        'in_progress' => ['En cours', 'live'],
        'completed' => ['Terminée', 'done'],
        'no_show' => ['Client absent', 'off'],
        default => ['Annulée', 'off'],
    };
};

// Lignes de la page, rangées par jour (heure belge) quand elles ont une date.
$groups = [];
foreach ($data['rows'] as $r) {
    $key = $r['scheduled_start'] !== null
        ? Clock::toDisplay(new \DateTimeImmutable($r['scheduled_start'] . ' UTC'))->format('Y-m-d')
        : '';
    $groups[$undated ? 'all' : $key][] = $r;
}
$activeFilters = ($data['filters']['technician_id'] > 0 ? 1 : 0) + ($data['filters']['mode'] !== '' ? 1 : 0);
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Prestations — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl">
        <header class="kn-jl-head">
            <h1>Prestations</h1>
            <a class="kn-btn kn-btn-primary" href="/admin/prestations/nouvelle">+ Nouvelle prestation</a>
        </header>

        <form method="get" action="/admin/prestations" class="kn-jl-tools" role="search">
            <?php if ($data['tab'] !== 'a-venir' && $data['tab'] !== 'toutes'): ?>
                <input type="hidden" name="vue" value="<?= $e($data['tab']) ?>">
            <?php endif; ?>
            <label class="kn-jl-search">
                <span class="kn-visually-hidden">Rechercher une prestation</span>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <input type="search" name="q" value="<?= $e($data['q']) ?>" placeholder="Nom, téléphone, adresse, prestation, référence…" autocomplete="off">
            </label>
            <label class="kn-jl-select">
                <span>Technicien</span>
                <select name="tech" data-kn-autosubmit>
                    <option value="">Tous</option>
                    <?php foreach ($data['technicians'] as $t): ?>
                        <option value="<?= (int) $t['id'] ?>"<?= $data['filters']['technician_id'] === (int) $t['id'] ? ' selected' : '' ?>><?= $e(TechColor::shortName($t['first_name'], $t['last_name'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="kn-jl-select">
                <span>Lieu</span>
                <select name="lieu" data-kn-autosubmit>
                    <option value="">Tous</option>
                    <option value="onsite"<?= $data['filters']['mode'] === 'onsite' ? ' selected' : '' ?>>À domicile</option>
                    <option value="workshop"<?= $data['filters']['mode'] === 'workshop' ? ' selected' : '' ?>>À l'atelier</option>
                </select>
            </label>
            <button type="submit" class="kn-btn kn-btn-ghost">Rechercher</button>
            <?php if ($data['q'] !== '' || $activeFilters > 0): ?>
                <a class="kn-jl-clear" href="/admin/prestations?vue=<?= $e($data['tab']) ?>">Effacer</a>
            <?php endif; ?>
        </form>

        <nav aria-label="Statut des prestations">
            <ul class="kn-jl-tabs">
                <?php foreach ($data['tabs'] as $key => $label): ?>
                    <?php
                    $n = (int) ($data['counts'][$key] ?? 0);
                    if ($key === 'toutes' && $data['q'] === '' && $data['tab'] !== 'toutes') {
                        continue; // « Toutes » sert surtout à la recherche.
                    }
                    $hot = in_array($key, ['a-planifier', 'a-cloturer'], true) && $n > 0;
                    ?>
                    <li><a href="<?= $e($url(['vue' => $key])) ?>"<?= $key === $data['tab'] ? ' aria-current="page"' : '' ?><?= $hot ? ' class="is-hot"' : '' ?>>
                        <?= $e($label) ?><?php if (!in_array($key, ['terminees', 'annulees'], true) || $data['q'] !== ''): ?> <span class="kn-jl-n"><?= $n ?></span><?php endif; ?>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <?php if ($data['q'] !== ''): ?>
            <p class="kn-jl-found"><?= (int) $data['total'] ?> prestation<?= $data['total'] > 1 ? 's' : '' ?> pour « <?= $e($data['q']) ?> »</p>
        <?php endif; ?>

        <?php if ($data['rows'] === []): ?>
            <div class="kn-jl-empty">
                <?php if ($data['q'] !== ''): ?>
                    <p>Aucune prestation « <?= $e(mb_strtolower($data['tabs'][$data['tab']])) ?> » ne correspond à « <?= $e($data['q']) ?> ».</p>
                    <?php if ($data['tab'] !== 'toutes' && ($data['counts']['toutes'] ?? 0) > 0): ?>
                        <p><a href="<?= $e($url(['vue' => 'toutes'])) ?>">Voir les <?= (int) $data['counts']['toutes'] ?> dans tous les statuts ›</a></p>
                    <?php endif; ?>
                <?php else: ?>
                    <p><?= $e(match ($data['tab']) {
                        'a-planifier' => 'Rien à planifier : toutes les demandes ont une date.',
                        'attente' => 'Aucun client n\'a de lien en attente.',
                        'a-cloturer' => 'Tout est à jour : aucune prestation passée à clôturer.',
                        default => 'Rien ici pour l\'instant.',
                    }) ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php foreach ($groups as $day => $rows): ?>
            <section class="kn-jl-group" aria-label="<?= $e($undated ? $data['tabs'][$data['tab']] : ($day === '' ? 'Sans date' : $dayTitle($day))) ?>">
                <?php if (!$undated): ?>
                    <header class="kn-jl-day<?= $day === $today ? ' is-today' : '' ?>">
                        <h2><?= $e($day === '' ? 'Sans date' : $dayTitle($day)) ?></h2>
                        <?php if (isset($data['days'][$day])): $sum = $data['days'][$day]; ?>
                            <span><?= $sum['count'] ?> prestation<?= $sum['count'] > 1 ? 's' : '' ?><?= $sum['total_cents'] > 0 ? ' · ' . $e($eur($sum['total_cents'])) : '' ?></span>
                        <?php endif; ?>
                        <?php if ($day !== '' && $day >= date('Y-m-d', strtotime($today . ' -7 days'))): ?>
                            <a href="/admin/dispatch?date=<?= $e($day) ?>">Planning du jour ›</a>
                        <?php endif; ?>
                    </header>
                <?php endif; ?>
                <div class="kn-jl-table" role="table" aria-label="Prestations">
                    <div class="kn-jl-row kn-jl-th" role="row">
                        <span role="columnheader"><?= $undated ? 'Demandée' : 'Heure' ?></span>
                        <span role="columnheader">Client</span>
                        <span role="columnheader">Prestation</span>
                        <span role="columnheader">Lieu</span>
                        <span role="columnheader">Technicien</span>
                        <span role="columnheader">Statut</span>
                        <span role="columnheader" class="kn-jl-num">Montant</span>
                    </div>
                    <?php foreach ($rows as $r): ?>
                        <?php
                        $name = $r['customer_type'] === 'b2b' && $r['company_name'] ? $r['company_name'] : trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
                        $start = $r['scheduled_start'] !== null ? Clock::toDisplay(new \DateTimeImmutable($r['scheduled_start'] . ' UTC')) : null;
                        [$stLabel, $stKind] = $status($r);
                        $services = array_values(array_filter(array_map('trim', explode(' · ', (string) ($r['services_label'] ?? '')))));
                        // « Nettoyage de canapé — Canapé 4 à 5 places » : la taille
                        // d'abord (c'est elle qui distingue), le service dessous.
                        $parts = explode(' — ', $services[0] ?? '—', 2);
                        $first = $parts[1] ?? $parts[0];
                        $sub = match (true) {
                            count($services) > 1 => count($services) . ' prestations',
                            (int) $r['is_quote'] === 1 => 'Sur devis',
                            isset($parts[1]) => $parts[0],
                            default => '',
                        };
                        $tech = $r['technician_id'] !== null ? ($techById[(int) $r['technician_id']] ?? null) : null;
                        $tint = TechColor::of($r['technician_id'] !== null ? (int) $r['technician_id'] : null);
                        $place = $r['mode'] === 'workshop'
                            ? (stripos((string) $r['location_name'], 'atelier') === 0 ? (string) $r['location_name'] : 'Atelier de ' . ($r['location_name'] ?? ''))
                            : (string) ($r['city'] ?? '');
                        $planHref = '/admin/job/' . (int) $r['id'] . ($undated && $stKind === 'todo' ? '?planifier=1' : '');
                        ?>
                        <a class="kn-jl-row<?= in_array($r['status'], ['cancelled', 'no_show'], true) ? ' is-off' : '' ?>" role="row" href="<?= $e($planHref) ?>">
                            <span class="kn-jl-when" role="cell">
                                <?php if ($undated): ?>
                                    <b><?= $e(Clock::toDisplay(new \DateTimeImmutable($r['created_at'] . ' UTC'))->format('d/m')) ?></b>
                                    <small><?= $e($ago((string) $r['created_at'])) ?></small>
                                <?php elseif ($start !== null): ?>
                                    <b><?= $e($start->format('G:i')) ?></b>
                                    <small><?= $e($dur((int) $r['active_duration_min'])) ?></small>
                                <?php else: ?>
                                    <b>—</b>
                                <?php endif; ?>
                            </span>
                            <span class="kn-jl-who" role="cell">
                                <b><?= $e($name ?: (string) $r['email']) ?><?php if ($r['series_id'] !== null): ?> <span class="kn-rec-ic" title="Rendez-vous récurrent" aria-label="Rendez-vous récurrent">↻</span><?php endif; ?></b>
                                <small><?= $e((string) ($r['phone'] ?: $r['email'])) ?></small>
                            </span>
                            <span class="kn-jl-what" role="cell">
                                <b><?= $e($first) ?></b>
                                <small><?= $e($sub !== '' ? $sub : (string) $r['reference']) ?></small>
                            </span>
                            <span class="kn-jl-where" role="cell">
                                <b><?= $e($place !== '' ? $place : '—') ?></b>
                                <small><?= $r['mode'] === 'workshop' ? 'Le client dépose' : 'À domicile' ?></small>
                            </span>
                            <span class="kn-jl-tech" role="cell">
                                <?php if ($tech !== null): ?>
                                    <span class="kn-plan-avatar is-sm" style="background: <?= $e($tint['bg']) ?>; color: <?= $e($tint['fg']) ?>" aria-hidden="true"><?= $e(TechColor::initials($tech['first_name'], $tech['last_name'])) ?></span>
                                    <?= $e(TechColor::shortName($tech['first_name'], $tech['last_name'])) ?>
                                <?php elseif ($r['tech_first_name'] !== null): ?>
                                    <?= $e(TechColor::shortName((string) $r['tech_first_name'], (string) $r['tech_last_name'])) ?>
                                <?php else: ?>
                                    <span class="kn-jl-none">—</span>
                                <?php endif; ?>
                            </span>
                            <span role="cell"><span class="kn-st kn-st-<?= $e($stKind) ?>"><?= $e($stLabel) ?></span></span>
                            <span class="kn-jl-num" role="cell">
                                <?= (int) $r['total_cents'] > 0 ? $e($eur((int) $r['total_cents'])) : ((int) $r['is_quote'] === 1 ? 'Devis' : '—') ?>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>

        <?php if ($data['pages'] > 1): ?>
            <nav class="kn-jl-pages" aria-label="Pages">
                <?php if ($data['page'] > 1): ?>
                    <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] - 1])) ?>" rel="prev">‹ Précédentes</a>
                <?php endif; ?>
                <span>Page <?= (int) $data['page'] ?> sur <?= (int) $data['pages'] ?></span>
                <?php if ($data['page'] < $data['pages']): ?>
                    <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] + 1])) ?>" rel="next">Suivantes ›</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    </main>
    <script>
        document.querySelectorAll("[data-kn-autosubmit]").forEach(function (s) {
            s.addEventListener("change", function () { s.form.submit(); });
        });
    </script>
</body>
</html>
