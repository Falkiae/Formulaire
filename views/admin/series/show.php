<?php
/**
 * Vue : fiche d'une série de rendez-vous récurrents.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Booking\SeriesNotifier;
use Keepnew\Booking\SeriesService;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

$s = $data['s'];
$sid = (int) $s['id'];
$sum = $data['sum'];
$name = SubscriptionService::customerName($s);
$hasEmail = trim((string) $s['email']) !== '';
$endless = $s['end_mode'] === 'endless' && $s['status'] === 'active';
$local = static fn (?string $utc): ?\DateTimeImmutable => $utc !== null ? Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC')) : null;
$year = Clock::format(Clock::nowUtc(), 'Y');
// « 9 mars », l'année seulement si ce n'est pas la courante.
$day = static function (?\DateTimeImmutable $d) use ($year): string {
    return $d === null ? '—' : implode(' ', array_slice(explode(' ', DateFmt::long($d->format('Y-m-d'), $d->format('Y') !== $year)), 1));
};
$weekday = static fn (\DateTimeImmutable $d): string => mb_strtolower((string) strtok(DateFmt::long($d->format('Y-m-d')), ' '));
$next = $local($sum['next']['scheduled_start'] ?? null);
$live = array_column(array_filter($data['visits'], static fn (array $v): bool => $v['status'] !== 'cancelled'), 'series_date');
$finished = in_array($sum['state'], ['done', 'stopped'], true);
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($name) ?> — Rendez-vous récurrents — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <a class="kn-cf-back" href="/admin/series">‹ Rendez-vous récurrents</a>
        <header class="kn-ab-head">
            <div>
                <h1 class="kn-sh-h1"><a href="/admin/client/<?= (int) $s['customer_id'] ?>"><?= $e($name) ?></a> <span class="kn-rec">↻ Récurrent</span>
                    <?php if (!empty($data['muted'])): ?><span class="kn-ntf-chip">Client non prévenu</span><?php endif; ?>
                    <?php if ($sum['state'] !== 'active'): ?><span class="kn-st <?= $sum['state'] === 'soon' ? 'kn-st-live' : 'kn-st-off' ?>"><?= $e($sum['state_label']) ?></span><?php endif; ?></h1>
                <p class="kn-cl-sub"><?= $e((string) $s['label']) ?> · <?= $e(SeriesService::rhythm($data['rule'])) ?></p>
            </div>
            <?php if ($data['can_edit']): ?>
                <div class="kn-ab-actions">
                    <?php if (!$finished): ?>
                        <details class="kn-ab-pop">
                            <summary class="kn-btn kn-btn-ghost kn-sh-stop">Arrêter la série</summary>
                            <form method="post" action="/admin/serie/<?= $sid ?>/arreter" class="kn-ab-popbox">
                                <?= $data['csrf'] ?>
                                <p class="kn-ab-pophead">Arrêter la série ?</p>
                                <p class="kn-muted" style="margin:0;"><?= (int) $data['upcoming'] ?> rendez-vous à venir <?= $data['upcoming'] > 1 ? 'seront annulés' : 'sera annulé' ?>. Les rendez-vous déjà faits ne changent pas.</p>
                                <?php if ($hasEmail && empty($data['muted'])): ?><label class="kn-check"><input type="checkbox" name="send_email" value="1" checked> Prévenir le client par e-mail</label><?php endif; ?>
                                <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Arrêter la série</button>
                            </form>
                        </details>
                    <?php endif; ?>
                    <?php if ($sum['state'] === 'done' && $s['closed_at'] === null): ?>
                        <form method="post" action="/admin/serie/<?= $sid ?>/terminer"><?= $data['csrf'] ?><button type="submit" class="kn-btn kn-btn-ghost">Ne pas prolonger</button></form>
                    <?php endif; ?>
                    <a class="kn-btn <?= $finished ? 'kn-btn-primary' : 'kn-btn-ghost' ?>" href="/admin/serie/<?= $sid ?>/ajouter">+ <?= $finished ? 'Prolonger la série' : 'Ajouter des dates' ?></a>
                    <?php if ($data['upcoming'] > 0): ?><a class="kn-btn kn-btn-primary" href="/admin/serie/<?= $sid ?>/modifier">Modifier la série</a><?php endif; ?>
                </div>
            <?php endif; ?>
        </header>

        <div class="kn-sh-kpis">
            <section class="kn-card"><h2>Prochain rendez-vous</h2><b><?= $e($day($next)) ?></b>
                <small><?= $next !== null ? $e($weekday($next) . ', ' . SeriesService::hour($next->format('H:i')) . ($sum['next']['tech_name'] !== null ? ' · ' . $sum['next']['tech_name'] : '')) : 'Aucune date à venir' ?></small></section>
            <section class="kn-card"><h2>Faits</h2><b><?= $sum['done'] ?><?= $endless ? '' : ' sur ' . $sum['total'] ?></b>
                <small><?= $sum['last_done'] !== null ? 'dernier : ' . $e($day($local($sum['last_done']['scheduled_start']))) : 'pas encore commencé' ?></small></section>
            <section class="kn-card"><h2>Reste à planifier</h2><b><?= $sum['unplanned'] ?></b>
                <small><?= $endless ? 'sans fin : la suite s\'ajoute toute seule' : ($sum['last'] !== null && $sum['last']['scheduled_start'] !== null ? 'fin prévue le ' . $e($day($local($sum['last']['scheduled_start']))) : '') ?></small></section>
        </div>

        <section class="kn-card">
            <div class="kn-sp-head">
                <h2 class="kn-sp-h">Les rendez-vous de la série</h2>
                <span class="kn-muted">Chaque ligne ouvre la fiche prestation habituelle</span>
            </div>
            <div class="kn-sl kn-sl-visits" role="table" aria-label="Les rendez-vous de la série">
                <div class="kn-sl-row kn-sl-th" role="row">
                    <span role="columnheader">Date</span><span role="columnheader">Arrivée</span><span role="columnheader">Technicien</span>
                    <span role="columnheader" class="kn-sl-num">Prix</span><span role="columnheader">État</span><span></span>
                </div>
                <?php foreach ($data['visits'] as $v): ?>
                    <?php
                    // Date annulée puis remise au programme : seule la nouvelle compte.
                    if ($v['status'] === 'cancelled' && in_array($v['series_date'], $live, true)) {
                        continue;
                    }
                    $d = $local($v['scheduled_start']);
                    $cancelled = $v['status'] === 'cancelled' || $v['job_status'] === 'cancelled';
                    $done = $v['job_status'] === 'completed';
                    $moved = $d !== null && $v['series_date'] !== null && $d->format('Y-m-d') !== $v['series_date'];
                    [$label, $class] = match (true) {
                        $cancelled => ['Annulé', 'kn-st-off'],
                        $done => [$v['paid'] === 'paid' ? 'Terminé · payé' : 'Terminé · à payer', $v['paid'] === 'paid' ? 'kn-st-done' : 'kn-st-late'],
                        $v['job_status'] === 'unscheduled' => ['À planifier', 'kn-st-todo'],
                        $v['job_status'] === 'no_show' => ['Client absent', 'kn-st-off'],
                        $v['job_status'] === 'scheduled' && $d !== null && $v['scheduled_start'] < Clock::nowUtc()->format('Y-m-d H:i:s') => ['À clôturer', 'kn-st-late'],
                        $v['job_status'] === 'scheduled' && $v['tech_name'] === null => ['À attribuer', 'kn-st-todo'],
                        $v['job_status'] === 'scheduled' => ['Prévu', 'kn-st-plan'],
                        default => ['En cours', 'kn-st-live'],
                    };
                    $link = match (true) {
                        $done && $v['invoice_id'] !== null => $v['invoice_type'] === 'simplified' ? 'Ticket TVA' : 'Facture',
                        $cancelled || $done => 'Voir',
                        default => 'Modifier',
                    };
                    ?>
                    <a class="kn-sl-row<?= $cancelled || $done ? ' is-off' : '' ?><?= $cancelled ? ' is-cancelled' : '' ?>" role="row" href="/admin/job/<?= (int) $v['job_id'] ?>">
                        <b role="cell"><?= $e(SeriesService::ucfirst(DateFmt::long($d !== null ? $d->format('Y-m-d') : (string) $v['series_date']))) ?></b>
                        <span role="cell"><?= $d !== null ? $e(SeriesService::hour($d->format('H:i'))) : '—' ?></span>
                        <span role="cell"><?= $v['tech_name'] !== null ? $e((string) $v['tech_name']) : ($cancelled ? '—' : '<em>À choisir</em>') ?>
                            <?php if (!$cancelled && !$done && $v['tech_name'] !== null && $s['technician_id'] !== null && (int) $v['technician_id'] !== (int) $s['technician_id']): ?><em>à la place de <?= $e((string) $s['tech_name']) ?></em><?php endif; ?>
                            <?php if (!$cancelled && !$done && $moved): $t = new \DateTimeImmutable((string) $v['series_date']); ?><em>au lieu du <?= $e($weekday($t) . ' ' . (int) $t->format('j') . ($t->format('Y-m') !== $d->format('Y-m') ? '/' . $t->format('m') : '')) ?></em><?php endif; ?></span>
                        <span role="cell" class="kn-sl-num"><?= $e(SeriesNotifier::euros((int) $v['total_cents'])) ?></span>
                        <span role="cell"><span class="kn-st <?= $class ?>"><?= $e($label) ?></span></span>
                        <span role="cell" class="kn-sl-link"><?= $e($link) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
        <?php if ($data['can_edit'] && !$finished && !empty($data['can_mute'])): ?>
            <section class="kn-card" id="messages">
                <?php
                $nsAction = '/admin/serie/' . $sid . '/notifications';
                $nsMuted = !empty($data['muted']);
                $nsOn = 'Rappels, changements de date, technicien en route.';
                $nsOff = 'Coupées pour toute la série : ni rappel, ni changement de date.';
                $csrf = $data['csrf'];
                include dirname(__DIR__) . '/_notify_switch.php';
                ?>
            </section>
        <?php endif; ?>
        <?php if ($sum['state'] === 'done' && $s['closed_at'] === null): ?>
            <p class="kn-alert kn-alert-warning">Série terminée : prolonger ? Ajoutez des dates au même rythme, ou choisissez « Ne pas prolonger ».</p>
        <?php elseif (!$endless && !$finished && $s['status'] === 'active'): ?>
            <p class="kn-alert kn-alert-warning">Au dernier rendez-vous, un rappel « Série terminée : prolonger ? » arrive sur votre page d'accueil.</p>
        <?php endif; ?>
    </main>
</body>
</html>
