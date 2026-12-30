<?php
/**
 * Barre de dates, la même dans « Agenda » et « Équipe » : la semaine en
 * toutes lettres entre deux grandes flèches, puis ses sept jours. Toucher la
 * semaine ouvre le calendrier. tech.js change de semaine sans recharger.
 *
 * @var array<string,mixed> $data (date, today, week, query, view)
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Tech\AgendaService;
use Keepnew\Tech\Ui;

$dbDate = (string) $data['date'];
$dbToday = (string) $data['today'];
$dbUrl = static fn (string $day): string => '/tech/agenda?date=' . $day . $data['query'];
$dbWeek = static fn (string $shift): string => $dbUrl(AgendaService::weekStart((new DateTimeImmutable(AgendaService::monday($dbDate)))->modify($shift)->format('Y-m-d'), $dbToday));
$dbName = AgendaService::weekName($dbDate, $dbToday);
$dbRange = AgendaService::weekRange($dbDate);
$dbOff = $data['view'] === 'moi' ? 'congé' : 'absent';
$dbLetters = ['lun', 'mar', 'mer', 'jeu', 'ven', 'sam', 'dim'];
?>
<div class="tk-datebar" data-swap="dates">
    <nav class="tk-weeknav" aria-label="Changer de semaine">
        <a class="tk-arrow" href="<?= $e($dbWeek('-7 days')) ?>" data-week="-1" aria-label="Semaine précédente"><?= Ui::icon('back', 26, 2.4) ?></a>
        <a class="tk-weekname" href="/tech/agenda/mois?date=<?= $e($dbDate . $data['query']) ?>" data-sheet data-keep-day aria-label="<?= $e($dbName . ', ' . $dbRange . '. Choisir une date') ?>"><b><?= $e($dbName) ?><?= Ui::icon('down', 18, 2.4) ?></b><span><?= $e($dbRange) ?></span></a>
        <a class="tk-arrow" href="<?= $e($dbWeek('+7 days')) ?>" data-week="1" aria-label="Semaine suivante"><?= Ui::icon('chev', 26, 2.4) ?></a>
    </nav>
    <nav class="tk-strip" aria-label="Choisir un jour">
        <?php $i = 0; foreach ($data['week'] as $day => $w): ?>
            <a href="<?= $e($dbUrl($day)) ?>" data-goto="<?= $e($day) ?>"<?= $day === $dbToday ? ' class="is-today"' : '' ?><?= $day === $dbDate ? ' aria-current="date"' : '' ?> aria-label="<?= $e(DateFmt::long($day, false) . ', ' . ($w['off'] ? ($data['view'] === 'moi' ? 'en congé' : 'absent') : ($w['n'] === 0 ? 'aucun arrêt' : $w['n'] . ' arrêt' . ($w['n'] > 1 ? 's' : '')))) ?>"><span><?= $dbLetters[$i++] ?></span><b><?= (int) substr($day, 8) ?></b><i><?= $w['off'] ? $dbOff : str_repeat('<u></u>', $w['dots']) ?></i></a>
        <?php endforeach; ?>
    </nav>
</div>
