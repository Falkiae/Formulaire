<?php
/**
 * Calendrier pour aller à une date : fenêtre du bas, ou page entière. Toujours
 * six semaines, pour que les flèches ne bougent pas d'un mois à l'autre.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Tech\AgendaService;
use Keepnew\Tech\Ui;

$date = (string) $data['date'];
$today = (string) $data['today'];
$first = new DateTimeImmutable($data['month'] . '-01');
$go = static fn (string $day): string => '/tech/agenda?date=' . $day . $data['query'];
$to = static fn (string $shift): string => '/tech/agenda/mois?mois=' . $first->modify($shift)->format('Y-m') . '&date=' . $date . $data['query'];
$week = AgendaService::monday($date);
$people = count($data['shown']);
$title = 'Choisir une date';
include __DIR__ . '/_sheet_top.php';
?>
<div class="tk-sheet-in tk-month">
    <div class="tk-month-top">
        <a class="tk-arrow" href="<?= $e($to('-1 month')) ?>" data-sheet aria-label="Mois précédent"><?= Ui::icon('back', 26, 2.4) ?></a>
        <h2 aria-live="polite"><?= $e(ucfirst(implode(' ', array_slice(explode(' ', DateFmt::long($first->format('Y-m-d'))), 2)))) ?></h2>
        <a class="tk-arrow" href="<?= $e($to('+1 month')) ?>" data-sheet aria-label="Mois suivant"><?= Ui::icon('chev', 26, 2.4) ?></a>
    </div>
    <div class="tk-month-grid">
        <?php foreach (['lu', 'ma', 'me', 'je', 've', 'sa', 'di'] as $l): ?><i aria-hidden="true"><?= $l ?></i><?php endforeach; ?>
        <?php for ($d = new DateTimeImmutable((string) $data['from']); $d->format('Y-m-d') <= $data['to']; $d = $d->modify('+1 day')): ?>
            <?php
            $day = $d->format('Y-m-d');
            $n = (int) ($data['count'][$day] ?? 0);
            $class = implode(' ', array_filter([$day === $today ? 'is-today' : '', AgendaService::monday($day) === $week ? 'is-week' : '', $d->format('Y-m') !== $data['month'] ? 'is-out' : '']));
            ?>
            <a href="<?= $e($go($day)) ?>" data-goto="<?= $day ?>" class="<?= $class ?>"<?= $day === $date ? ' aria-current="date"' : '' ?> aria-label="<?= $e(DateFmt::long($day, false) . ', ' . ($n === 0 ? 'aucun arrêt' : $n . ' arrêt' . ($n > 1 ? 's' : ''))) ?>"><?= (int) $d->format('j') ?><i><?= str_repeat('<u></u>', AgendaService::dots($n, $people)) ?></i></a>
        <?php endfor; ?>
    </div>
    <div class="tk-btns">
        <a class="tk-btn" href="<?= $e($go($today)) ?>" data-goto="<?= $e($today) ?>">Aujourd'hui</a>
        <?php if ($data['partial']): ?><button type="button" class="tk-btn" data-close>Fermer</button><?php endif; ?>
    </div>
</div>
<?php include __DIR__ . '/_sheet_end.php'; ?>
