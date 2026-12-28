<?php
/**
 * « Déplacer » : heures libres du jour choisi (rechargé seul quand on touche
 * un autre jour).
 *
 * @var array{hours:?array{date:string, times:list<string>, others:list<array<string,mixed>>}} $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Tech\AgendaService;

$h = $data['hours'];
?>
<?php if ($h === null): ?>
    <p class="tk-muted">Touchez un jour en vert pour voir les heures libres.</p>
<?php else: ?>
    <?php $others = array_map(static fn (array $s): string => ($s['type'] === 'tap' ? 'tournée tapis' : ($s['place'] ?: $s['customer'])) . ' ' . $s['start_local'], $h['others']); ?>
    <input type="hidden" name="jour" value="<?= $e($h['date']) ?>" data-label="<?= $e(AgendaService::day($h['date'])) ?>">
    <div><h2><?= $e(ucfirst(DateFmt::long($h['date'], false))) ?></h2><span class="tk-muted"><?= $others === [] ? 'Rien d\'autre de prévu ce jour-là' : 'Déjà prévu' . (count($others) > 1 ? 's' : '') . ' : ' . $e(implode(', ', $others)) ?></span></div>
    <?php if ($h['times'] === []): ?>
        <p class="tk-muted">Plus d'heure libre ce jour-là. Choisissez un autre jour.</p>
    <?php else: ?>
        <div class="tk-hours-grid" role="radiogroup" aria-label="Heure d'arrivée">
            <?php foreach ($h['times'] as $t): ?><label><input type="radio" name="heure" value="<?= $e($t) ?>" required><span><?= $e($t) ?></span></label><?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
