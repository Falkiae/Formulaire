<?php
/**
 * Vue : ateliers — adresse, heures d'ouverture, postes de travail et
 * fermetures exceptionnelles.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;

$dayNames = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 0 => 'Dimanche'];
$h = static fn (string $t): string => str_replace(':00', 'h', $t);
$hoursOf = static function (?string $json) use ($dayNames, $h): array {
    $map = json_decode((string) $json, true);
    $rows = [];
    foreach ($dayNames as $w => $name) {
        $ranges = is_array($map) ? ($map[(string) $w] ?? $map[$w] ?? []) : [];
        $txt = $ranges === [] ? 'Fermé' : implode(', ', array_map(static fn (array $r): string => $h((string) $r[0]) . '–' . $h((string) $r[1]), $ranges));
        // Regroupe les jours qui se suivent avec les mêmes heures (« Lundi – Vendredi »).
        $last = count($rows) - 1;
        if ($last >= 0 && $rows[$last]['txt'] === $txt) {
            $rows[$last]['to'] = $name;
        } else {
            $rows[] = ['from' => $name, 'to' => null, 'txt' => $txt];
        }
    }

    return $rows;
};
$nowUtc = \Keepnew\Support\Clock::nowUtc()->format('Y-m-d H:i:s');
$closureLabel = static function (array $cl): string {
    $utc = new DateTimeZone('UTC');
    $a = \Keepnew\Support\Clock::toDisplay(new DateTimeImmutable((string) $cl['starts_at'], $utc));
    $b = \Keepnew\Support\Clock::toDisplay(new DateTimeImmutable((string) $cl['ends_at'], $utc));
    if ($b->format('H:i') === '00:00') {
        $b = $b->modify('-1 day');
    }
    $from = DateFmt::long($a->format('Y-m-d'), false);
    $to = DateFmt::long($b->format('Y-m-d'), false);

    return ucfirst($from === $to ? $from : $from . ' – ' . $to);
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ateliers — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>
    <main class="kn-wrap kn-jl">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Ateliers</h1>
                <p class="kn-cl-sub">Où les clients déposent leurs objets, et combien de postes de travail sont disponibles en même temps.</p>
            </div>
        </header>

        <?php foreach ($data['locations'] as $loc): $lid = (int) $loc['id']; ?>
            <section class="kn-at">
                <header class="kn-at-head">
                    <div>
                        <h2><?= $e($loc['name']) ?></h2>
                        <p class="kn-cl-sub"><?= $e(trim(($loc['address_line'] ?? '') . ', ' . ($loc['postal_code'] ?? '') . ' ' . ($loc['city'] ?? ''), ', ')) ?><?= ($loc['phone'] ?? '') !== '' ? ' · ' . $e($loc['phone']) : '' ?></p>
                    </div>
                    <span class="kn-team-status is-<?= (int) $loc['is_active'] === 1 ? 'ok' : 'muted' ?>"><?= (int) $loc['is_active'] === 1 ? 'Ouvert aux réservations' : 'Inactif' ?></span>
                </header>

                <div class="kn-at-grid">
                    <div class="kn-cf-card">
                        <h3>Heures d'ouverture</h3>
                        <dl class="kn-at-hours">
                            <?php foreach ($hoursOf($loc['opening_hours'] ?? null) as $r): ?>
                                <dt><?= $e($r['from']) ?><?= $r['to'] !== null ? ' – ' . $e(mb_strtolower($r['to'])) : '' ?></dt>
                                <dd<?= $r['txt'] === 'Fermé' ? ' class="is-closed"' : '' ?>><?= $e($r['txt']) ?></dd>
                            <?php endforeach; ?>
                        </dl>
                        <p class="kn-cf-hint">Les dépôts et reprises ne sont proposés que pendant ces heures.</p>
                    </div>

                    <div class="kn-cf-card">
                        <h3>Postes de travail</h3>
                        <?php $activeBays = array_filter($loc['bays'], static fn (array $b): bool => (int) $b['is_active'] === 1); ?>
                        <p class="kn-at-big"><?= count($activeBays) ?> <small>poste<?= count($activeBays) > 1 ? 's' : '' ?> : autant d'objets traités en même temps</small></p>
                        <div class="kn-team-tags">
                            <?php foreach ($loc['bays'] as $b): ?><span<?= (int) $b['is_active'] !== 1 ? ' class="is-more"' : '' ?>><?= $e($b['name']) ?><?= (int) $b['is_active'] !== 1 ? ' (inactif)' : '' ?></span><?php endforeach; ?>
                        </div>
                        <form method="post" action="/admin/ateliers/<?= $lid ?>/poste" class="kn-at-form">
                            <?= $data['csrf'] ?>
                            <input type="text" name="name" placeholder="Ex. Poste 3" aria-label="Nom du nouveau poste" required>
                            <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">+ Ajouter un poste</button>
                        </form>
                    </div>

                    <div class="kn-cf-card">
                        <h3>Fermetures exceptionnelles</h3>
                        <?php $upcoming = array_filter($loc['closures'], static fn (array $c): bool => (string) $c['ends_at'] > $nowUtc); ?>
                        <?php if ($upcoming === []): ?>
                            <p class="kn-muted">Aucune fermeture prévue.</p>
                        <?php else: ?>
                            <ul class="kn-tf-off-list">
                                <?php foreach ($upcoming as $cl): ?>
                                    <li><span><b><?= $e($closureLabel($cl)) ?></b><?= ($cl['reason'] ?? '') !== '' ? ' · ' . $e($cl['reason']) : '' ?></span>
                                        <form method="post" action="/admin/ateliers/<?= $lid ?>/fermeture/<?= (int) $cl['id'] ?>/supprimer" onsubmit="return confirm('Retirer cette fermeture ?');"><?= $data['csrf'] ?><button type="submit" class="kn-sv-mini is-danger">Retirer</button></form></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                        <form method="post" action="/admin/ateliers/<?= $lid ?>/fermeture" class="kn-at-close">
                            <?= $data['csrf'] ?>
                            <div class="kn-field"><label for="from-<?= $lid ?>">Du</label><input type="date" id="from-<?= $lid ?>" name="from" required></div>
                            <div class="kn-field"><label for="to-<?= $lid ?>">Au</label><input type="date" id="to-<?= $lid ?>" name="to" required></div>
                            <div class="kn-field kn-tf-off-reason"><label for="reason-<?= $lid ?>">Motif</label><input type="text" id="reason-<?= $lid ?>" name="reason" placeholder="Congés, inventaire…"></div>
                            <button type="submit" class="kn-btn kn-btn-ghost">Ajouter la fermeture</button>
                        </form>
                    </div>
                </div>
            </section>
        <?php endforeach; ?>
        <?php if ($data['locations'] === []): ?>
            <section class="kn-set-card kn-team-empty"><h2>Aucun atelier</h2><p class="kn-muted">Sans atelier, les services se font uniquement à domicile.</p></section>
        <?php endif; ?>
    </main>
</body>
</html>
