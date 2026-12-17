<?php
/**
 * Vue : l'équipe — la semaine de chacun (travail, repos, congé) puis une
 * carte par technicien (statut du jour, compétences, zones, remplissage).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Admin\TeamService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;

$ov = $data['overview'];
$days = $ov['days'];
$monday = $data['monday'];
$today = $data['today'];
$isThisWeek = in_array($today, $days, true) || TeamService::mondayOf($today) === $monday;
$prev = (new DateTimeImmutable($monday))->modify('-7 days')->format('Y-m-d');
$next = (new DateTimeImmutable($monday))->modify('+7 days')->format('Y-m-d');
$last = end($days);
$range = DateFmt::long($days[0], false) . ' – ' . DateFmt::long($last, false);
// « 08:00–12:00, 13:00–18:00 » → « 8h–18h » (le détail reste au survol).
$compact = static function (string $hours): string {
    $parts = explode(', ', $hours);
    $first = substr($parts[0], 0, 5);
    $last = substr((string) end($parts), -5);
    $fmt = static fn (string $t): string => ltrim(substr($t, 0, 2), '0') . 'h' . (substr($t, 3, 2) !== '00' ? substr($t, 3, 2) : '');

    return $fmt($first) . '–' . $fmt($last);
};
$offLabel = static function (array $o): string {
    $utc = new DateTimeZone('UTC');
    $a = Clock::toDisplay(new DateTimeImmutable((string) $o['starts_at'], $utc));
    // Fin exclusive à minuit : le dernier jour d'absence est la veille.
    $b = Clock::toDisplay(new DateTimeImmutable((string) $o['ends_at'], $utc));
    if ($b->format('H:i') === '00:00') {
        $b = $b->modify('-1 day');
    }
    $from = DateFmt::long($a->format('Y-m-d'), false);
    $to = DateFmt::long($b->format('Y-m-d'), false);

    return $from === $to ? $from : $from . ' – ' . $to;
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Équipe — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-team">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Équipe</h1>
                <p class="kn-cl-sub">Qui travaille, où, et quand. <?= (int) $data['counts']['techs'] ?> technicien<?= $data['counts']['techs'] > 1 ? 's' : '' ?> actif<?= $data['counts']['techs'] > 1 ? 's' : '' ?>.</p>
            </div>
            <a class="kn-btn kn-btn-primary" href="/admin/techniciens/nouveau">+ Nouveau technicien</a>
        </header>

        <?php if ($ov['techs'] === []): ?>
            <section class="kn-set-card kn-team-empty">
                <h2>Aucun technicien pour l'instant</h2>
                <p class="kn-muted">Ajoutez votre premier technicien : ses horaires et ses compétences décident des créneaux proposés aux clients.</p>
                <a class="kn-btn kn-btn-primary" href="/admin/techniciens/nouveau">+ Nouveau technicien</a>
            </section>
        <?php else: ?>
            <section class="kn-set-card kn-team-week" aria-labelledby="t-week">
                <div class="kn-team-week-head">
                    <div>
                        <h2 id="t-week"><?= $isThisWeek ? 'Cette semaine' : 'Semaine' ?></h2>
                        <p class="kn-cl-sub"><?= $e(ucfirst($range)) ?></p>
                    </div>
                    <div class="kn-team-week-nav">
                        <a class="kn-btn kn-btn-ghost kn-btn-sm" href="?semaine=<?= $prev ?>" aria-label="Semaine précédente">‹</a>
                        <?php if (!$isThisWeek): ?><a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/techniciens">Cette semaine</a><?php endif; ?>
                        <a class="kn-btn kn-btn-ghost kn-btn-sm" href="?semaine=<?= $next ?>" aria-label="Semaine suivante">›</a>
                    </div>
                </div>

                <div class="kn-team-grid-wrap">
                    <table class="kn-team-grid">
                        <thead>
                            <tr>
                                <th scope="col"><span class="kn-visually-hidden">Technicien</span></th>
                                <?php foreach ($days as $d): $w = (int) (new DateTimeImmutable($d))->format('w'); ?>
                                    <th scope="col"<?= $d === $today ? ' class="is-today"' : '' ?>>
                                        <?= TeamService::DAY_SHORT[$w] ?> <small><?= (int) substr($d, 8, 2) ?></small>
                                    </th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ov['techs'] as $t): $c = TechColor::of((int) $t['id']); ?>
                                <tr>
                                    <th scope="row">
                                        <a href="/admin/techniciens/<?= (int) $t['id'] ?>" class="kn-team-who">
                                            <span class="kn-team-dot" style="background:<?= $c['fg'] ?>"></span>
                                            <?= $e(TechColor::shortName((string) $t['first_name'], (string) $t['last_name'])) ?>
                                        </a>
                                    </th>
                                    <?php foreach ($days as $d): $cell = $t['week'][$d]; ?>
                                        <?php if ($cell['state'] === 'work'): ?>
                                            <td class="kn-team-cell is-work<?= $d === $today ? ' is-today' : '' ?>" style="--tint:<?= $c['bg'] ?>;--ink:<?= $c['fg'] ?>" title="<?= $e($cell['hours']) ?><?= $cell['where'] !== '' ? ' · ' . $e($cell['where']) : '' ?>">
                                                <span><?= $e($compact($cell['hours'])) ?></span>
                                                <?php $sub = array_filter([$cell['where'], $cell['jobs'] > 0 ? (int) $cell['jobs'] . ' RDV' : '']); ?>
                                                <?php if ($sub !== []): ?><small><?= $e(implode(' · ', $sub)) ?></small><?php endif; ?>
                                            </td>
                                        <?php elseif ($cell['state'] === 'off'): ?>
                                            <td class="kn-team-cell is-off<?= $d === $today ? ' is-today' : '' ?>"><span><?= $e(mb_strimwidth((string) $cell['reason'], 0, 14, '…')) ?></span></td>
                                        <?php else: ?>
                                            <td class="kn-team-cell is-rest<?= $d === $today ? ' is-today' : '' ?>"><span class="kn-visually-hidden">Repos</span></td>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="kn-team-legend">
                    <span><i class="is-work"></i> travaille</span>
                    <span><i class="is-rest"></i> repos</span>
                    <span><i class="is-off"></i> congé ou absence</span>
                </p>
            </section>

            <ul class="kn-team-cards">
                <?php foreach ($ov['techs'] as $t): $c = TechColor::of((int) $t['id']); $id = (int) $t['id']; ?>
                    <li>
                        <a class="kn-team-card" href="/admin/techniciens/<?= $id ?>">
                            <span class="kn-team-card-top">
                                <span class="kn-team-av" style="background:<?= $c['bg'] ?>;color:<?= $c['fg'] ?>"><?= $e(TechColor::initials((string) $t['first_name'], (string) $t['last_name'])) ?></span>
                                <span class="kn-team-id">
                                    <b><?= $e(trim($t['first_name'] . ' ' . $t['last_name'])) ?></b>
                                    <small><?= $e(implode(' · ', array_filter([
                                        (string) ($t['phone'] ?? ''),
                                        (string) ($t['home_postal'] ?? '') !== '' ? 'départ ' . $t['home_postal'] : '',
                                    ]))) ?: 'Coordonnées à compléter' ?></small>
                                </span>
                                <?php if ($t['status'] !== null): ?>
                                    <span class="kn-team-status is-<?= $e($t['status']['tone']) ?>"><?= $e($t['status']['label']) ?></span>
                                <?php endif; ?>
                            </span>
                            <?php if ($t['skills'] !== []): ?>
                                <span class="kn-team-tags"><?php foreach ($t['skills'] as $sk): ?><span><?= $e($sk) ?></span><?php endforeach; ?></span>
                            <?php else: ?>
                                <span class="kn-team-warn">Aucune compétence : il ne recevra aucun service qui en demande une.</span>
                            <?php endif; ?>
                            <span class="kn-team-line">Zones : <?= $t['zones'] !== [] ? $e(implode(', ', $t['zones'])) : '<span class="kn-cf-warn">aucune</span>' ?></span>
                            <span class="kn-team-line">
                                <?php
                                $bits = [];
                                if ($t['today_jobs'] !== null) {
                                    $bits[] = 'Aujourd\'hui : ' . ($t['today_jobs'] === 0 ? 'aucun RDV' : $t['today_jobs'] . ' RDV');
                                }
                                if ($t['fill'] !== null) {
                                    $bits[] = 'semaine remplie à ' . $t['fill'] . ' %';
                                }
                                if ($t['upcoming_off'] !== null) {
                                    $bits[] = 'congé ' . $offLabel($t['upcoming_off']);
                                }
                                ?>
                                <?= $e(ucfirst(implode(' · ', $bits)) ?: 'Pas d\'horaires cette semaine') ?>
                            </span>
                            <?php if ($t['fill'] !== null): ?>
                                <span class="kn-team-bar" aria-hidden="true"><i style="width:<?= (int) $t['fill'] ?>%"></i></span>
                            <?php endif; ?>
                            <?php if ($t['user_id'] === null): ?>
                                <span class="kn-team-warn">Pas d'accès à l'application terrain</span>
                            <?php endif; ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($ov['inactive'] !== []): ?>
            <details class="kn-team-old">
                <summary>Techniciens désactivés (<?= count($ov['inactive']) ?>)</summary>
                <ul>
                    <?php foreach ($ov['inactive'] as $t): ?>
                        <li><a href="/admin/techniciens/<?= (int) $t['id'] ?>"><?= $e(trim($t['first_name'] . ' ' . $t['last_name'])) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </main>
</body>
</html>
