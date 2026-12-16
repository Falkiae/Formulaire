<?php
/**
 * Vue : Clients — carnet filtrable (à venir, fidèles, sans prestation depuis
 * un an), recherche nom / téléphone / e-mail / commune, doublons signalés.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Customer\CustomerDirectory;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

$eur = static function (int $c): string {
    return $c % 100 === 0 ? number_format($c / 100, 0, ',', ' ') . ' €' : number_format($c / 100, 2, ',', ' ') . ' €';
};
$url = static function (array $over) use ($data): string {
    $p = array_merge(['q' => $data['q'], 'filtre' => $data['filter'], 'tri' => $data['sort'], 'page' => null], $over);
    if ($p['filtre'] === 'tous') {
        $p['filtre'] = null;
    }
    if ($p['tri'] === 'derniere') {
        $p['tri'] = null;
    }
    if (($p['page'] ?? 1) <= 1) {
        $p['page'] = null;
    }
    $qs = http_build_query(array_filter($p, static fn ($v): bool => $v !== null && $v !== ''));

    return '/admin/clients' . ($qs !== '' ? '?' . $qs : '');
};
$today = Clock::toDisplay(Clock::nowUtc());
// « 12 mars » cette année, « 12 mars 2025 » sinon.
$short = static function (?string $utc) use ($today): string {
    if ($utc === null) {
        return '';
    }
    $d = Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC'));
    $parts = explode(' ', DateFmt::long($d, $d->format('Y') !== $today->format('Y')));
    array_shift($parts); // sans le jour de la semaine

    return implode(' ', $parts);
};
$total = (int) $data['total'];
$counts = $data['counts'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Clients — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Clients</h1>
                <p class="kn-cl-sub"><?= (int) $counts['tous'] ?> client<?= $counts['tous'] > 1 ? 's' : '' ?><?php if ($counts['new_month'] > 0): ?> · <?= (int) $counts['new_month'] ?> nouveau<?= $counts['new_month'] > 1 ? 'x' : '' ?> ce mois-ci<?php endif; ?></p>
            </div>
            <?php if (!empty($data['can_edit'])): ?>
                <a class="kn-btn kn-btn-primary" href="/admin/clients/nouveau">+ Nouveau client</a>
            <?php endif; ?>
        </header>

        <?php if ((int) $data['duplicates'] > 0): ?>
            <a class="kn-cl-dup" href="/admin/clients/doublons">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/></svg>
                <span><b><?= (int) $data['duplicates'] ?> doublon<?= $data['duplicates'] > 1 ? 's' : '' ?> possible<?= $data['duplicates'] > 1 ? 's' : '' ?></b> : même téléphone ou même e-mail sur plusieurs fiches.</span>
                <span class="kn-cl-dup-go">Vérifier et fusionner ›</span>
            </a>
        <?php endif; ?>

        <form method="get" action="/admin/clients" class="kn-jl-tools" role="search">
            <?php if ($data['filter'] !== 'tous'): ?><input type="hidden" name="filtre" value="<?= $e($data['filter']) ?>"><?php endif; ?>
            <label class="kn-jl-search">
                <span class="kn-visually-hidden">Rechercher un client</span>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <input type="search" name="q" value="<?= $e($data['q']) ?>" placeholder="Nom, téléphone, e-mail, commune…" autocomplete="off">
            </label>
            <label class="kn-jl-select">
                <span>Trier par</span>
                <select name="tri" data-kn-autosubmit>
                    <?php foreach (CustomerDirectory::SORTS as $key => $label): ?>
                        <option value="<?= $e($key) ?>"<?= $data['sort'] === $key ? ' selected' : '' ?>><?= $e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit" class="kn-btn kn-btn-ghost">Rechercher</button>
            <?php if ($data['q'] !== ''): ?>
                <a class="kn-jl-clear" href="<?= $e($url(['q' => null])) ?>">Effacer</a>
            <?php endif; ?>
        </form>

        <nav aria-label="Filtrer les clients">
            <ul class="kn-jl-tabs">
                <?php foreach (CustomerDirectory::FILTERS as $key => $label): ?>
                    <li><a href="<?= $e($url(['filtre' => $key])) ?>"<?= $key === $data['filter'] ? ' aria-current="page"' : '' ?>>
                        <?= $e($label) ?> <span class="kn-jl-n"><?= (int) ($counts[$key] ?? 0) ?></span>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <?php if ($data['q'] !== ''): ?>
            <p class="kn-jl-found"><?= $total ?> client<?= $total > 1 ? 's' : '' ?> pour « <?= $e($data['q']) ?> »</p>
        <?php endif; ?>

        <?php if ($data['customers'] === []): ?>
            <div class="kn-jl-empty">
                <p><?= $e($data['q'] !== ''
                    ? 'Aucun client ne correspond à « ' . $data['q'] . ' ».'
                    : match ($data['filter']) {
                        'a-venir' => 'Aucun client n\'a de rendez-vous à venir.',
                        'fideles' => 'Aucun client n\'a encore eu 3 prestations.',
                        'dormants' => 'Aucun client sans prestation depuis plus d\'un an.',
                        default => 'Aucun client pour l\'instant.',
                    }) ?></p>
            </div>
        <?php else: ?>
            <div class="kn-jl-table" role="table" aria-label="Clients">
                <div class="kn-cl-row kn-jl-th" role="row">
                    <span role="columnheader">Client</span>
                    <span role="columnheader">Commune</span>
                    <span role="columnheader">Dernière prestation</span>
                    <span role="columnheader">Prochain RDV</span>
                    <span role="columnheader" class="kn-jl-num">Prestations</span>
                    <span role="columnheader" class="kn-jl-num">Total dépensé</span>
                </div>
                <?php foreach ($data['customers'] as $c): ?>
                    <?php
                    $name = $c['type'] === 'b2b' && $c['company_name'] ? $c['company_name'] : trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));
                    $contact = implode(' · ', array_filter([(string) $c['phone'], (string) $c['email']]));
                    $done = (int) $c['done_count'];
                    $last = (string) ($c['last_services'] ?? '');
                    $lastFirst = explode(' + ', $last)[0];
                    $lastFirst = explode(' — ', $lastFirst)[1] ?? explode(' — ', $lastFirst)[0];
                    $more = $last !== '' ? substr_count($last, ' + ') : 0;
                    ?>
                    <a class="kn-cl-row" role="row" href="/admin/client/<?= (int) $c['id'] ?>">
                        <span role="cell">
                            <b><?= $e($name !== '' ? $name : (string) $c['email']) ?><?php if ($done >= 3): ?> <i class="kn-cl-tag">Fidèle</i><?php endif; ?></b>
                            <small><?= $e($contact) ?></small>
                        </span>
                        <span role="cell" class="kn-cl-city"><b><?= $e((string) ($c['city'] ?? '') ?: '—') ?></b></span>
                        <span role="cell" class="kn-cl-last">
                            <?php if ($c['last_done'] !== null): ?>
                                <b><?= $e($short($c['last_done'])) ?></b>
                                <small><?= $e($lastFirst . ($more > 0 ? ' + ' . $more : '')) ?></small>
                            <?php else: ?>
                                <span class="kn-jl-none">Aucune</span>
                            <?php endif; ?>
                        </span>
                        <span role="cell" class="kn-cl-next">
                            <?php if ($c['next_start'] !== null): ?>
                                <b class="kn-cl-next-on"><?= $e($short($c['next_start'])) ?></b>
                                <small><?= $e(Clock::toDisplay(new \DateTimeImmutable($c['next_start'] . ' UTC'))->format('G:i')) ?></small>
                            <?php else: ?>
                                <span class="kn-jl-none">—</span>
                            <?php endif; ?>
                        </span>
                        <span role="cell" class="kn-jl-num kn-cl-done"><?= $done > 0 ? $done : '—' ?></span>
                        <span role="cell" class="kn-jl-num kn-cl-spent"><?= (int) $c['spent_cents'] > 0 ? $e($eur((int) $c['spent_cents'])) : '—' ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($data['pages'] > 1): ?>
            <nav class="kn-jl-pages" aria-label="Pages" style="margin-top: var(--kn-space-4);">
                <?php if ($data['page'] > 1): ?>
                    <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] - 1])) ?>" rel="prev">‹ Précédents</a>
                <?php endif; ?>
                <span>Page <?= (int) $data['page'] ?> sur <?= (int) $data['pages'] ?></span>
                <?php if ($data['page'] < $data['pages']): ?>
                    <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] + 1])) ?>" rel="next">Suivants ›</a>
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
