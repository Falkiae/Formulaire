<?php
/**
 * Vue : Prestations — toutes les interventions, recherche et onglets.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\StatusLabel;

$eur = static fn (int $c): string => number_format($c / 100, 2, ',', ' ');
$url = static function (array $over) use ($data): string {
    $p = array_merge(['vue' => $data['tab'], 'q' => $data['q'], 'page' => null], $over);
    if (($p['page'] ?? 1) <= 1) {
        $p['page'] = null;
    }

    return '/admin/prestations?' . http_build_query(array_filter($p, static fn ($v): bool => $v !== null && $v !== ''));
};
$badge = static fn (string $s): string => match ($s) {
    'scheduled' => 'kn-badge kn-badge-scheduled',
    'en_route', 'in_progress' => 'kn-badge kn-badge-info',
    'completed' => 'kn-badge kn-badge-complete',
    'cancelled', 'no_show' => 'kn-badge kn-badge-off',
    default => 'kn-badge kn-badge-late',
};
$daysShort = [1 => 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.', 'dim.'];
$nowUtc = Clock::nowUtc()->format('Y-m-d H:i:s');
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Prestations — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <style>
        .kn-jobs-tabs { display: flex; flex-wrap: wrap; gap: var(--kn-space-2); margin: 0 0 var(--kn-space-4); padding: 0; list-style: none; }
        .kn-jobs-tabs a { display: inline-flex; align-items: center; gap: 6px; min-height: 40px; padding: 0 14px; border: 1px solid var(--kn-line); border-radius: var(--kn-radius-pill); background: var(--kn-surface); color: var(--kn-ink); text-decoration: none; font-weight: 500; }
        .kn-jobs-tabs a:hover { border-color: var(--kn-line-strong); }
        .kn-jobs-tabs a[aria-current="page"] { background: var(--kn-navy); border-color: var(--kn-navy); color: #fff; }
        .kn-jobs-tabs .kn-count { font-size: .8rem; font-variant-numeric: tabular-nums; opacity: .85; }
        .kn-jobs-table td { vertical-align: top; }
        .kn-jobs-table .kn-when { white-space: nowrap; }
        .kn-jobs-table .kn-when strong { display: block; }
        .kn-jobs-table .kn-sub { display: block; color: var(--kn-muted); font-size: var(--kn-fs-small); }
        .kn-jobs-search input[type=search] { min-width: 0; }
    </style>
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap" style="max-width:1280px;">
        <div class="kn-row" style="justify-content:space-between;align-items:center;gap:12px;margin-bottom:var(--kn-space-4);">
            <h1 style="margin:0;">Prestations</h1>
            <a class="kn-btn kn-btn-primary" href="/admin/prestations/nouvelle">+ Nouvelle prestation</a>
        </div>

        <form method="get" action="/admin/prestations" class="kn-row kn-jobs-search" style="max-width:720px;margin-bottom:var(--kn-space-4);" role="search">
            <?php if (!in_array($data['tab'], ['toutes', 'a-venir'], true) || $data['q'] !== ''): ?>
                <input type="hidden" name="vue" value="<?= $e($data['tab']) ?>">
            <?php endif; ?>
            <div class="kn-field" style="flex:1 1 260px;margin:0;">
                <label for="q">Rechercher</label>
                <input type="search" id="q" name="q" value="<?= $e($data['q']) ?>"
                       placeholder="Nom, e-mail, téléphone, adresse, prestation ou référence" autocomplete="off">
            </div>
            <button type="submit" class="kn-btn kn-btn-primary">Rechercher</button>
            <?php if ($data['q'] !== ''): ?>
                <a class="kn-btn kn-btn-ghost" href="/admin/prestations?vue=<?= $e($data['tab']) ?>">Effacer</a>
            <?php endif; ?>
        </form>

        <nav aria-label="Filtrer les prestations">
            <ul class="kn-jobs-tabs">
                <?php foreach ($data['tabs'] as $key => $label): ?>
                    <li><a href="<?= $e($url(['vue' => $key, 'page' => null])) ?>"<?= $key === $data['tab'] ? ' aria-current="page"' : '' ?>>
                        <?= $e($label) ?> <span class="kn-count"><?= (int) ($data['counts'][$key] ?? 0) ?></span>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <p class="kn-muted">
            <?= (int) $data['total'] ?> prestation<?= $data['total'] > 1 ? 's' : '' ?>
            <?= $data['q'] !== '' ? 'pour « ' . $e($data['q']) . ' »' : '' ?>
            <?php if ($data['pages'] > 1): ?> · page <?= (int) $data['page'] ?> sur <?= (int) $data['pages'] ?><?php endif; ?>
        </p>

        <section class="kn-card">
            <div class="kn-table-wrap">
                <table class="kn-table kn-table-sticky kn-jobs-table">
                    <caption class="kn-visually-hidden">Prestations — <?= $e($data['tabs'][$data['tab']]) ?></caption>
                    <thead>
                        <tr><th>Quand</th><th>Client</th><th>Prestation</th><th>Lieu</th><th>Technicien</th><th>Statut</th><th class="kn-num">Montant</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($data['rows'] as $r): ?>
                            <?php
                            $name = $r['customer_type'] === 'b2b' && $r['company_name'] ? $r['company_name'] : trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
                            $start = $r['scheduled_start'] !== null ? Clock::toDisplay(new \DateTimeImmutable($r['scheduled_start'] . ' UTC')) : null;
                            $late = $r['status'] === 'scheduled' && $r['scheduled_start'] !== null && $r['scheduled_start'] < $nowUtc;
                            ?>
                            <tr>
                                <td class="kn-when">
                                    <?php if ($start !== null): ?>
                                        <a href="/admin/job/<?= (int) $r['id'] ?>"><strong><?= $e($daysShort[(int) $start->format('N')] . ' ' . $start->format('d/m/Y')) ?></strong></a>
                                        <span class="kn-sub"><?= $e($start->format('H:i')) ?></span>
                                    <?php else: ?>
                                        <a href="/admin/job/<?= (int) $r['id'] ?>"><strong>Date à fixer</strong></a>
                                        <span class="kn-sub">demandée le <?= $e(DateFmt::eu($r['created_at'])) ?></span>
                                    <?php endif; ?>
                                    <span class="kn-sub"><?= $e($r['reference']) ?></span>
                                </td>
                                <td>
                                    <a href="/admin/client/<?= (int) $r['customer_id'] ?>"><?= $e($name ?: $r['email']) ?></a>
                                    <span class="kn-sub"><?= $e($r['email']) ?></span>
                                    <?php if (!empty($r['phone'])): ?><span class="kn-sub"><a href="tel:<?= $e(preg_replace('/[^\d+]/', '', (string) $r['phone'])) ?>"><?= $e($r['phone']) ?></a></span><?php endif; ?>
                                </td>
                                <td>
                                    <?= $e($r['services_label'] ?: '—') ?>
                                    <?php if ((int) $r['is_quote'] === 1): ?><span class="kn-sub">Sur devis</span><?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($r['mode'] === 'workshop'): ?>
                                        <span class="kn-badge kn-badge-workshop">Atelier</span>
                                        <span class="kn-sub"><?= $e($r['location_name'] ?? '') ?></span>
                                    <?php else: ?>
                                        <span class="kn-badge kn-badge-onsite">À domicile</span>
                                        <span class="kn-sub"><?= $e(trim(($r['street'] ?? '') . ' ' . ($r['number'] ?? '') . ($r['box'] ? ' bte ' . $r['box'] : ''))) ?></span>
                                        <span class="kn-sub"><?= $e(trim(($r['postal_code'] ?? '') . ' ' . ($r['city'] ?? ''))) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= $r['tech_first_name'] !== null ? $e(trim($r['tech_first_name'] . ' ' . $r['tech_last_name'])) : '<span class="kn-muted">—</span>' ?></td>
                                <td>
                                    <?php if ($late): ?>
                                        <span class="kn-badge kn-badge-late">À clôturer</span>
                                    <?php elseif ($r['status'] === 'unscheduled' && !empty($r['link_sent_at']) && $r['booking_status'] === 'pending'): ?>
                                        <span class="kn-badge kn-badge-info">En attente du client</span>
                                        <span class="kn-sub">lien envoyé le <?= $e(DateFmt::utc((string) $r['link_sent_at'], false)) ?></span>
                                    <?php else: ?>
                                        <span class="<?= $badge((string) $r['status']) ?>"><?= $e(StatusLabel::job($r['status'])) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="kn-num"><?= (int) $r['total_cents'] > 0 ? $e($eur((int) $r['total_cents'])) . ' €' : '<span class="kn-muted">—</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($data['rows'] === []): ?>
                            <tr><td colspan="7" class="kn-muted">
                                <?php if ($data['q'] !== ''): ?>
                                    Aucune prestation « <?= $e(mb_strtolower($data['tabs'][$data['tab']])) ?> » ne correspond à « <?= $e($data['q']) ?> ».
                                    <?php if ($data['tab'] !== 'toutes' && ($data['counts']['toutes'] ?? 0) > 0): ?>
                                        <a href="<?= $e($url(['vue' => 'toutes'])) ?>">Voir les <?= (int) $data['counts']['toutes'] ?> dans tous les statuts</a>.
                                    <?php endif; ?>
                                <?php else: ?>
                                    Rien ici pour l'instant.
                                <?php endif; ?>
                            </td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php if ($data['pages'] > 1): ?>
            <nav class="kn-row kn-mt" aria-label="Pagination des prestations">
                <?php if ($data['page'] > 1): ?>
                    <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] - 1])) ?>" rel="prev">← Précédentes</a>
                <?php endif; ?>
                <span class="kn-muted">Page <?= (int) $data['page'] ?> sur <?= (int) $data['pages'] ?></span>
                <?php if ($data['page'] < $data['pages']): ?>
                    <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] + 1])) ?>" rel="next">Suivantes →</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    </main>
</body>
</html>
