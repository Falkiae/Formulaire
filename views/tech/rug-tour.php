<?php
/**
 * Vue : app technicien, tournée tapis (enlèvements et retours dans l'ordre).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugTourService;
use Keepnew\Tech\Ui;

$tour = $data['tour'];
$stops = $data['stops'];
$locked = $data['locked'] ?? null;
$todo = array_values(array_filter($stops, static fn (array $s): bool => $s['status'] === 'planned'));
$doneN = count($stops) - count($todo);
$pickups = count(array_filter($stops, static fn (array $s): bool => $s['kind'] === 'pickup'));
$returns = count($stops) - $pickups;
$name = static fn (array $s): string => trim((string) ($s['company_name'] ?? '')) !== '' ? (string) $s['company_name'] : trim($s['first_name'] . ' ' . $s['last_name']);
$slotOf = static function (array $s): string {
    $slot = $s['notified_slot'] ?: ($s['eta'] !== null ? RugTourService::halfHour((string) $s['eta']) : null);

    return $slot !== null ? RugTourService::halfHourLabel((string) $slot) : '';
};
$currentId = $todo !== [] ? (int) $todo[0]['id'] : 0;

$isToday = (string) $tour['tour_date'] === \Keepnew\Support\Clock::format(\Keepnew\Support\Clock::nowUtc(), 'Y-m-d');
$title = 'Tournée tapis';
include __DIR__ . '/_head.php';
$bar = [
    'title' => 'Tournée tapis',
    'sub' => ucfirst(RugTourService::whenLabel((string) $tour['tour_date'], (string) $tour['window_from'], (string) $tour['window_to'])),
    'back' => $isToday ? '/tech' : '/tech/agenda?date=' . $tour['tour_date'], 'back_label' => $isToday ? 'Retour à ma journée' : 'Retour à l\'agenda', 'chip' => Ui::type('tap'),
];
?>
<body data-refresh>
    <?php include __DIR__ . '/_bar.php'; ?>
    <main class="tk-main<?= $todo !== [] && $locked === null ? ' has-foot' : '' ?>">
        <?php include __DIR__ . '/_flash.php'; ?>
        <?php if (array_filter($todo, static fn (array $s): bool => RugService::isEarly($s + ['tour_date' => $tour['tour_date']])) !== []): ?>
            <p class="tk-flash is-info" role="status">Tournée prévue le <?= $e(lcfirst(RugTourService::dayLabel((string) $tour['tour_date']))) ?><?= $tour['status'] !== 'validated' ? ', pas encore validée par le bureau' : '' ?>. Un client donne ou reçoit ses tapis plus tôt ? Ouvrez-le, puis « Prendre en avance » ou « Rendre en avance ».</p>
        <?php elseif ($locked !== null): ?><p class="tk-flash is-error" role="status"><?= $e($locked) ?></p><?php endif; ?>
        <?php if ($stops !== []): ?>
            <section class="tk-card">
                <div class="tk-sighead"><h2><?= $doneN ?> arrêt<?= $doneN > 1 ? 's' : '' ?> sur <?= count($stops) ?> fait<?= $doneN > 1 ? 's' : '' ?></h2><span class="tk-muted"><?= $returns ?> retour<?= $returns > 1 ? 's' : '' ?> · <?= $pickups ?> enlèvement<?= $pickups > 1 ? 's' : '' ?></span></div>
                <div class="tk-progress"><i style="width:<?= (int) round(100 * $doneN / count($stops)) ?>%"></i></div>
            </section>
        <?php else: ?>
            <p class="tk-empty">Aucun arrêt dans cette tournée.</p>
        <?php endif; ?>
        <?php $taken = $data['rugs_taken']; $vanBack = '/tech/tapis/' . (int) $tour['id']; include __DIR__ . '/_van.php'; ?>

        <?php foreach ($stops as $s): ?>
            <?php
            $address = trim(($s['street'] ?? '') . ' ' . ($s['number'] ?? '') . ', ' . ($s['postal_code'] ?? '') . ' ' . ($s['city'] ?? ''), ' ,');
            $isNow = (int) $s['id'] === $currentId;
            $what = ($s['kind'] === 'pickup' ? 'Enlever ' : 'Rendre ') . (int) $s['rugs'] . ' tapis' . ($s['kind'] === 'return' && $s['status'] === 'planned' ? ' · ' . Ui::eur((int) $s['total_cents'] + (int) $s['fee_cents']) . ' à encaisser' : '');
            ?>
            <?php if ($isNow): ?>
                <section class="tk-card tk-now">
                    <a class="tk-now-link" href="/tech/tapis/arret/<?= (int) $s['id'] ?>">
                        <?php if ($slotOf($s) !== ''): ?><span class="tk-hours"><?= $e($slotOf($s)) ?></span><?php endif; ?>
                        <b><?= $e($name($s)) ?></b>
                        <span><?= $e($what) ?></span>
                        <span><?= $e($address) ?></span>
                    </a>
                    <div class="tk-btns">
                        <a class="tk-btn" href="https://www.google.com/maps/dir/?api=1&amp;destination=<?= $e(urlencode(($s['lat'] && $s['lng']) ? $s['lat'] . ',' . $s['lng'] : $address)) ?>" target="_blank" rel="noopener"><?= Ui::icon('nav') ?> Itinéraire</a>
                        <a class="tk-btn is-primary" href="/tech/tapis/arret/<?= (int) $s['id'] ?>">Ouvrir</a>
                    </div>
                </section>
            <?php else: ?>
                <a class="tk-row is-tap<?= $s['status'] !== 'planned' ? ' is-done' : '' ?>" href="/tech/tapis/arret/<?= (int) $s['id'] ?>">
                    <b class="tk-time"><?= $s['status'] === 'done' ? Ui::icon('check', 20, 2.6) : $e((string) ($s['notified_slot'] ?: $s['eta'] ?: '') !== '' ? substr(RugTourService::halfHour((string) ($s['notified_slot'] ?: $s['eta'])), 0, 5) : '') ?></b>
                    <span class="tk-row-body"><b><?= $e($name($s)) ?></b><span><?= $e($what . ' · ' . (string) ($s['city'] ?? '')) ?></span></span>
                    <?php if ($s['status'] === 'absent'): ?><span class="tk-st no_show">Absent</span><?php endif; ?>
                    <?= Ui::icon('chev', 18) ?>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
    </main>
    <?php if ($todo !== [] && $locked === null): ?>
        <div class="tk-foot"><a class="tk-cta" href="/tech/tapis/arret/<?= $currentId ?>">Arrêt suivant : <?= $e($name($todo[0])) ?></a></div>
    <?php endif; ?>
</body>
</html>
