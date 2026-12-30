<?php
/**
 * Vue : Aujourd'hui — chiffres du jour, liste « À traiter », techniciens.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;

$k = $data['kpis'];
$first = explode(' ', trim((string) ($data['user_name'] ?? '')))[0] ?? '';
$hours = static function (int $min): string {
    $h = intdiv($min, 60);
    $m = $min % 60;

    return $m === 0 ? $h . ' h' : $h . ' h ' . str_pad((string) $m, 2, '0', STR_PAD_LEFT);
};
$eur = static fn (int $c): string => number_format($c / 100, 0, ',', ' ') . ' €';
$working = count(array_filter($data['route'], static fn (array $t): bool => $t['jobs'] > 0));
$onRoad = count(array_filter($data['route'], static fn (array $t): bool => in_array($t['state'], ['En route', 'En cours'], true)));
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n > 1 ? $many : $one);
$tel = static fn (?string $p): string => 'tel:' . preg_replace('/[^\d+]/', '', (string) $p);
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Aujourd'hui — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <style>
        .kn-home-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: var(--kn-space-3); margin-bottom: var(--kn-space-5); }
        .kn-home-head h1 { margin: 2px 0 4px; font-size: clamp(1.6rem, 4vw, 2rem); }
        .kn-home-date { display: block; color: var(--kn-muted); font-size: var(--kn-fs-small); }
        .kn-home-sub { color: var(--kn-muted); }

        .kn-home-kpis { display: grid; gap: var(--kn-space-3); grid-template-columns: repeat(2, minmax(0, 1fr)); margin-bottom: var(--kn-space-5); }
        @media (min-width: 900px) { .kn-home-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
        .kn-home-kpi { display: flex; flex-direction: column; gap: 4px; padding: var(--kn-space-4); background: var(--kn-surface); border: 1px solid var(--kn-line); border-radius: 14px; color: var(--kn-ink); text-decoration: none; }
        a.kn-home-kpi:hover { border-color: var(--kn-line-strong); box-shadow: 0 2px 10px rgba(27, 42, 74, .06); }
        .kn-home-kpi .l { display: flex; align-items: center; gap: 8px; font-size: var(--kn-fs-small); color: var(--kn-muted); }
        .kn-home-kpi .v { font-family: var(--kn-font-display); font-size: clamp(1.6rem, 4vw, 2rem); font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
        .kn-home-kpi .h { font-size: var(--kn-fs-small); color: var(--kn-muted); }
        a.kn-home-kpi .h { color: var(--kn-accent-ink); }
        .kn-home-kpi.is-todo { border-color: var(--kn-warning-border); background: #FFF9F0; }
        .kn-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; }
        .kn-dot-todo { background: #D9822B; }
        .kn-dot-info { background: var(--kn-accent); }

        .kn-home-cols { display: grid; gap: var(--kn-space-5); }
        @media (min-width: 1100px) { .kn-home-cols { grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr); align-items: start; } }
        .kn-home-side { display: grid; gap: var(--kn-space-5); min-width: 0; }
        .kn-home-moved li { align-items: flex-start; }
        .kn-home-moved s, .kn-home-moved time { color: var(--kn-muted); }
        .kn-home-moved time { font-size: var(--kn-fs-small); white-space: nowrap; }
        .kn-home-moved a { color: var(--kn-ink); text-decoration: none; }
        .kn-home-moved a:hover { text-decoration: underline; }
        .kn-home-panel { background: var(--kn-surface); border: 1px solid var(--kn-line); border-radius: 14px; overflow: hidden; }
        .kn-home-panel-head { display: flex; align-items: baseline; justify-content: space-between; gap: var(--kn-space-3); padding: var(--kn-space-4) var(--kn-space-4) var(--kn-space-3); }
        .kn-home-panel-head h2 { margin: 0; font-size: 1.25rem; }
        .kn-home-panel-head span { color: var(--kn-muted); font-size: var(--kn-fs-small); }
        .kn-home-list { list-style: none; margin: 0; padding: 0; }
        .kn-home-list li { display: flex; align-items: center; gap: var(--kn-space-3); padding: var(--kn-space-3) var(--kn-space-4); border-top: 1px solid var(--kn-line); }
        .kn-home-main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
        .kn-home-title { font-weight: 600; overflow-wrap: anywhere; }
        .kn-home-detail { color: var(--kn-muted); font-size: var(--kn-fs-small); }
        .kn-home-list .kn-btn { flex-shrink: 0; }
        a.kn-home-title { color: inherit; text-decoration: none; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        a.kn-home-title:hover { text-decoration: underline; }
        .kn-home-acts { display: flex; gap: 8px; }
        .kn-home-acts form { margin: 0; }
        .kn-home-empty { padding: var(--kn-space-5) var(--kn-space-4); border-top: 1px solid var(--kn-line); color: var(--kn-muted); text-align: center; }
        .kn-home-more { display: flex; flex-wrap: wrap; gap: 6px 20px; }
        .kn-home-foot { padding: var(--kn-space-3) var(--kn-space-4); border-top: 1px solid var(--kn-line); font-size: var(--kn-fs-small); }

        /* Étiquette d'état : ce qui demande une action est orange. */
        .kn-tag { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: .75rem; font-weight: 600; white-space: nowrap; background: var(--kn-paper); color: var(--kn-ink); border: 1px solid var(--kn-line); }
        .kn-tag::before { content: ""; width: 7px; height: 7px; border-radius: 50%; background: var(--kn-muted); }
        .kn-tag-todo { background: #FCEBD9; border-color: #F0CFA9; color: #6B3A0C; }
        .kn-tag-todo::before { background: #D9822B; }
        .kn-tag-late { background: var(--kn-alert-bg); border-color: var(--kn-alert-border); color: var(--kn-alert); }
        .kn-tag-late::before { background: var(--kn-alert); }
        .kn-tag-info::before { background: var(--kn-accent); }
        .kn-tag-scheduled::before { background: var(--kn-accent); }
        .kn-tag-complete::before { background: var(--kn-success); }
        .kn-home-todo .kn-tag { min-width: 0; }
        @media (min-width: 640px) {
            .kn-home-todo li { display: grid; grid-template-columns: 150px minmax(0, 1fr) auto; }
            .kn-home-todo .kn-tag { justify-self: start; white-space: normal; }
        }
        @media (max-width: 639px) {
            .kn-home-todo li { flex-wrap: wrap; }
            .kn-home-todo .kn-home-main { flex-basis: 100%; order: 2; }
            .kn-home-todo .kn-tag { order: 1; }
            .kn-home-todo .kn-btn, .kn-home-todo .kn-home-acts { order: 3; margin-left: auto; }
            .kn-home-acts .kn-btn { margin-left: 0; }
        }

        .kn-avatar { width: 38px; height: 38px; flex-shrink: 0; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: .85rem; background: var(--kn-blush); color: var(--kn-ink); }
        .kn-home-route .kn-home-title { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .kn-home-route li.is-idle { opacity: .7; }
        .kn-home-util { margin-bottom: var(--kn-space-5); }
        .kn-home-util .kn-home-panel-head { align-items: center; padding-bottom: 0; }
        .kn-home-util .kn-home-panel-head .kn-tag { color: #6B3A0C; font-size: .75rem; }
        .kn-home-util-intro { margin: 2px 0 0; padding: 0 var(--kn-space-4) var(--kn-space-3); color: var(--kn-muted); font-size: var(--kn-fs-small); }
        @media (max-width: 639px) {
            .kn-home-util li { flex-wrap: wrap; }
            .kn-home-util .kn-home-main { flex-basis: 100%; }
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap">
        <header class="kn-home-head">
            <div>
                <span class="kn-home-date"><?= $e(ucfirst(mb_strtolower(DateFmt::long($data['today'])))) ?></span>
                <h1>Bonjour<?= $first !== '' ? ' ' . $e($first) : '' ?></h1>
                <span class="kn-home-sub">
                    <?php if ($k['jobs'] === 0): ?>
                        Aucun rendez-vous aujourd'hui.
                    <?php else: ?>
                        <?= $e($plural($k['jobs'], 'rendez-vous', 'rendez-vous')) ?> aujourd'hui<?= $onRoad > 0 ? ', ' . $e($plural($onRoad, 'technicien', 'techniciens')) . ' sur la route' : '' ?>.
                    <?php endif; ?>
                </span>
            </div>
            <a href="/admin/dispatch" class="kn-btn kn-btn-ghost">Ouvrir le planning du jour</a>
        </header>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['flash_error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['flash_error']) ?></p><?php endif; ?>

        <section class="kn-home-kpis" aria-label="Chiffres du jour">
            <div class="kn-home-kpi">
                <span class="l">Rendez-vous aujourd'hui</span>
                <span class="v"><?= (int) $k['jobs'] ?></span>
                <span class="h"><?= $k['jobs'] > 0 ? $e($hours($k['minutes']) . ' de travail, ' . $plural($k['technicians'], 'technicien', 'techniciens')) : 'Journée libre' ?></span>
            </div>
            <div class="kn-home-kpi">
                <span class="l">Chiffre du jour</span>
                <span class="v"><?= $e($eur($k['revenue_cents'])) ?></span>
                <span class="h">TVAC, prestations prévues</span>
            </div>
            <a class="kn-home-kpi<?= $k['to_schedule'] > 0 ? ' is-todo' : '' ?>" href="/admin/prestations?vue=a-planifier">
                <span class="l"><span class="kn-dot kn-dot-todo" aria-hidden="true"></span>À planifier</span>
                <span class="v"><?= (int) $k['to_schedule'] ?></span>
                <span class="h"><?= $k['to_schedule_old'] > 0 ? $e('Dont ' . $k['to_schedule_old'] . ' qui ' . ($k['to_schedule_old'] > 1 ? 'attendent' : 'attend') . ' depuis plus de 2 jours') : 'Voir la liste' ?> ›</span>
            </a>
            <a class="kn-home-kpi" href="/admin/prestations?vue=attente">
                <span class="l"><span class="kn-dot kn-dot-info" aria-hidden="true"></span>En attente du client</span>
                <span class="v"><?= (int) $k['awaiting'] ?></span>
                <span class="h">Lien envoyé, pas encore de date choisie ›</span>
            </a>
        </section>

        <?php if ($data['utilities'] !== []): ?>
            <section class="kn-home-panel kn-home-util" aria-labelledby="h-util">
                <div class="kn-home-panel-head">
                    <h2 id="h-util">Rendez-vous pris avant la nouvelle règle</h2>
                    <span class="kn-tag kn-tag-todo"><?= count($data['utilities']) ?> à vérifier</span>
                </div>
                <p class="kn-home-util-intro">Eau et électricité à vérifier une fois. Ce bloc disparaît quand la liste est vide.</p>
                <ul class="kn-home-list">
                    <?php foreach (array_slice($data['utilities'], 0, 8) as $u): ?>
                        <?php $at = Clock::toDisplay(new DateTimeImmutable($u['start'], new DateTimeZone('UTC'))); ?>
                        <li>
                            <span class="kn-home-main">
                                <a class="kn-home-title" href="/admin/job/<?= (int) $u['job_id'] ?>"><?= $e($u['name'] . ' · ' . $u['label']) ?></a>
                                <span class="kn-home-detail"><?= $e(ucfirst(mb_strtolower(DateFmt::long($at->format('Y-m-d'), false))) . ' à ' . $at->format('G:i') . ($u['city'] !== '' ? ', à ' . $u['city'] : '')) ?><?= $u['count'] > 1 ? $e(' · et ' . ($u['count'] - 1) . ' autre' . ($u['count'] > 2 ? 's' : '') . ' date' . ($u['count'] > 2 ? 's' : '')) : '' ?></span>
                            </span>
                            <span class="kn-home-acts">
                                <?php if ($u['phone'] !== ''): ?><a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($tel($u['phone'])) ?>">Appeler</a><?php endif; ?>
                                <a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/job/<?= (int) $u['job_id'] ?>?eau=non">Non</a>
                                <form method="post" action="/admin/job/<?= (int) $u['job_id'] ?>/eau"><?= $data['csrf'] ?? '' ?><input type="hidden" name="retour" value="accueil"><button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Oui, sur place</button></form>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (($uMore = count($data['utilities']) - 8) > 0): ?><div class="kn-home-foot">+ <?= $uMore ?> autre<?= $uMore > 1 ? 's' : '' ?>, affiché<?= $uMore > 1 ? 's' : '' ?> au fur et à mesure</div><?php endif; ?>
            </section>
        <?php endif; ?>

        <div class="kn-home-cols">
            <section class="kn-home-panel kn-home-todo" aria-labelledby="h-todo">
                <div class="kn-home-panel-head">
                    <h2 id="h-todo">À traiter</h2>
                    <span><?= $e($plural((int) $data['todo_total'], 'élément', 'éléments')) ?></span>
                </div>
                <?php if ($data['todo'] === []): ?>
                    <p class="kn-home-empty">Rien à traiter. Tout est planifié et à jour.</p>
                <?php else: ?>
                    <ul class="kn-home-list">
                        <?php foreach ($data['todo'] as $t): ?>
                            <li>
                                <span class="kn-tag kn-tag-<?= $e($t['variant']) ?>"><?= $e($t['label']) ?></span>
                                <span class="kn-home-main">
                                    <?php if ($t['kind'] === 'unhappy'): ?><a class="kn-home-title" href="/admin/job/<?= (int) $t['job_id'] ?>"><?= $e($t['title']) ?></a><?php else: ?><span class="kn-home-title"><?= $e($t['title']) ?></span><?php endif; ?>
                                    <span class="kn-home-detail"><?= $e($t['detail']) ?></span>
                                    <?php if (!empty($t['more'])): ?><span class="kn-home-detail"><?= $e($t['more']) ?></span><?php endif; ?>
                                </span>
                                <?php if ($t['kind'] === 'unhappy'): ?>
                                    <span class="kn-home-acts">
                                        <?php if ($t['phone'] !== ''): ?><a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($tel($t['phone'])) ?>">Appeler</a><?php endif; ?>
                                        <form method="post" action="/admin/satisfaction/<?= (int) $t['booking_id'] ?>"><?= $data['csrf'] ?? '' ?><input type="hidden" name="retour" value="accueil"><input type="hidden" name="do" value="regle"><button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">C'est réglé</button></form>
                                    </span>
                                <?php elseif (isset($t['href'])): ?>
                                    <a class="kn-btn kn-btn-primary kn-btn-sm" href="<?= $e($t['href']) ?>"><?= $e($t['action']) ?></a>
                                <?php elseif ($t['action'] === 'Appeler'): ?>
                                    <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($tel($t['phone'])) ?>">Appeler</a>
                                <?php else: ?>
                                    <a class="kn-btn <?= in_array($t['kind'], ['close', 'schedule'], true) ? 'kn-btn-primary' : 'kn-btn-ghost' ?> kn-btn-sm" href="/admin/job/<?= (int) $t['job_id'] ?>"><?= $e($t['action']) ?></a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php
                    $moreLinks = [
                        'schedule' => ['/admin/prestations?vue=a-planifier', 'à planifier'],
                        'close' => ['/admin/prestations?vue=a-cloturer', 'à clôturer'],
                        'absent' => ['/admin/prestations?vue=annulees', 'absents'],
                        'edited' => ['/admin/prestations', 'modifiées sur place'],
                        'awaiting' => ['/admin/prestations?vue=attente', 'en attente du client'],
                        'cancelled' => ['/admin/prestations?vue=annulees', 'annulées'],
                    ];
                    ?>
                    <?php if ($data['todo_more'] !== []): ?>
                        <div class="kn-home-foot kn-home-more">
                            <?php foreach ($data['todo_more'] as $kind => $n): ?>
                                <a href="<?= $e($moreLinks[$kind][0]) ?>">+ <?= (int) $n ?> autre<?= $n > 1 ? 's' : '' ?> <?= $e($moreLinks[$kind][1]) ?> ›</a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </section>

            <div class="kn-home-side">
            <?php if ($data['moved'] !== []): ?>
                <section class="kn-home-panel" aria-labelledby="h-moved">
                    <div class="kn-home-panel-head">
                        <h2 id="h-moved">Déplacés par l'équipe</h2>
                        <span>Depuis hier</span>
                    </div>
                    <ul class="kn-home-list kn-home-moved">
                        <?php foreach (array_slice($data['moved'], 0, 6) as $m): ?>
                            <?php
                            $c = TechColor::of($m['by_tech']);
                            $at = Clock::toDisplay(new DateTimeImmutable($m['at'], new DateTimeZone('UTC')));
                            $assign = $m['action'] === 'tech.assign';
                            ?>
                            <li>
                                <span class="kn-avatar" style="background:<?= $c['bg'] ?>;color:<?= $c['fg'] ?>" aria-hidden="true"><?= $e(TechColor::initials($m['by'], $m['by_last'])) ?></span>
                                <span class="kn-home-main">
                                    <a class="kn-home-title" href="/admin/job/<?= $m['job_id'] ?>"><?= $e($m['customer']) ?></a>
                                    <span><s><?= $e($assign ? $m['from_name'] : $m['from']) ?></s> → <b><?= $e($assign ? $m['to_name'] : $m['to']) ?></b></span>
                                    <span class="kn-home-detail"><?= $e(($assign ? $m['to'] . ' · ' : '') . 'Par ' . $m['by'] . ($m['reason'] !== '' ? ' · ' . mb_strtolower($m['reason']) : '')) ?></span>
                                </span>
                                <time><?= $e($at->format('Y-m-d') === $data['today'] ? $at->format('H:i') : 'Hier ' . $at->format('H:i')) ?></time>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (count($data['moved']) > 6): ?><div class="kn-home-foot">+ <?= count($data['moved']) - 6 ?> autre<?= count($data['moved']) > 7 ? 's' : '' ?></div><?php endif; ?>
                </section>
            <?php endif; ?>
            <?php if ($data['payments_fixed'] !== []): ?>
                <section class="kn-home-panel" aria-labelledby="h-payfix">
                    <div class="kn-home-panel-head">
                        <h2 id="h-payfix">Paiements corrigés par l'équipe</h2>
                        <span>Depuis hier</span>
                    </div>
                    <ul class="kn-home-list kn-home-moved">
                        <?php foreach (array_slice($data['payments_fixed'], 0, 6) as $m): ?>
                            <?php
                            $c = TechColor::of($m['by_tech']);
                            $at = Clock::toDisplay(new DateTimeImmutable($m['at'], new DateTimeZone('UTC')));
                            ?>
                            <li>
                                <span class="kn-avatar" style="background:<?= $c['bg'] ?>;color:<?= $c['fg'] ?>" aria-hidden="true"><?= $e(TechColor::initials($m['by'], $m['by_last'])) ?></span>
                                <span class="kn-home-main">
                                    <a class="kn-home-title" href="/admin/job/<?= $m['job_id'] ?>#paiement"><?= $e($m['customer'] . ' · ' . $m['amount']) ?></a>
                                    <span><s><?= $e($m['before']) ?></s> → <b><?= $e($m['after']) ?></b></span>
                                    <span class="kn-home-detail"><?= $e('Par ' . $m['by'] . ($m['effect'] !== '' ? ' · ' . $m['effect'] : '')) ?></span>
                                </span>
                                <time><?= $e($at->format('Y-m-d') === $data['today'] ? $at->format('H:i') : 'Hier ' . $at->format('H:i')) ?></time>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (count($data['payments_fixed']) > 6): ?><div class="kn-home-foot">+ <?= count($data['payments_fixed']) - 6 ?> autre<?= count($data['payments_fixed']) > 7 ? 's' : '' ?></div><?php endif; ?>
                </section>
            <?php endif; ?>
            <section class="kn-home-panel kn-home-route" aria-labelledby="h-route">
                <div class="kn-home-panel-head">
                    <h2 id="h-route">Sur la route</h2>
                    <span><?= $e($plural($working, 'technicien', 'techniciens')) ?> aujourd'hui</span>
                </div>
                <?php if ($data['route'] === []): ?>
                    <p class="kn-home-empty">Aucun technicien actif.</p>
                <?php else: ?>
                    <ul class="kn-home-list">
                        <?php foreach ($data['route'] as $t): ?>
                            <li class="<?= $t['jobs'] === 0 ? 'is-idle' : '' ?>">
                                <span class="kn-avatar" aria-hidden="true"><?= $e($t['initials']) ?></span>
                                <span class="kn-home-main">
                                    <span class="kn-home-title"><?= $e($t['name']) ?> <span class="kn-tag kn-tag-<?= $e($t['variant']) ?>"><?= $e($t['state']) ?></span></span>
                                    <span class="kn-home-detail"><?= $e($t['detail']) ?></span>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <div class="kn-home-foot"><a href="/admin/dispatch">Voir le planning du jour ›</a></div>
            </section>
            </div>
        </div>
    </main>
</body>
</html>
