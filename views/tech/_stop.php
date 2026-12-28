<?php
/**
 * Un arrêt dans une liste : heures à gauche, carte à droite.
 *
 * @var array<string,mixed> $s     arrêt de AgendaService::stops()
 * @var string|null $stopHref      null = la ligne ne s'ouvre pas
 * @var bool $stopSheet            s'ouvre dans la fenêtre du bas
 * @var bool $stopMine             ses propres arrêts : notes et tapis à emporter en plus
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$stLabel = ['en_route' => 'En route', 'in_progress' => 'Sur place', 'completed' => 'Terminé', 'no_show' => 'Client absent'];
$stDone = in_array($s['status'], ['completed', 'no_show'], true);
$stTag = $stopHref === null ? 'div' : 'a';
?>
<<?= $stTag ?> class="tk-stop is-<?= $e($s['type']) ?><?= $stDone ? ' is-done' : '' ?>"<?= $stopHref !== null ? ' href="' . $e($stopHref) . '"' . ($stopSheet ? ' data-sheet' : '') : '' ?>>
    <span class="tk-stop-h"><b><?= $e($s['start_local'] ?? '—') ?></b><?php if ($s['end_local'] !== null): ?><small><?= $e($s['end_local']) ?></small><?php endif; ?></span>
    <span class="tk-stop-card">
        <span class="tk-row-top"><?= Ui::type($s['type']) ?><?php if (isset($stLabel[$s['status']])): ?><span class="tk-st <?= $e($s['status']) ?>"><?= $e($stLabel[$s['status']]) ?></span><?php endif; ?><?php if (!empty($s['moved'])): ?><span class="tk-st is-moved">Déplacé</span><?php endif; ?></span>
        <b><?= $e($s['customer']) ?></b>
        <span><?= $e(trim($s['services'] . ($s['place'] !== '' && $s['type'] !== 'atl' ? ' · ' . $s['place'] : ''), ' ·')) ?></span>
        <?php if ($stopMine && !$stDone): ?>
            <?php if (!empty($s['locked'])): ?><span class="tk-note">Tournée à valider par le bureau</span><?php endif; ?>
            <?php if ($s['rugs'] > 0): ?><span><?= (int) $s['rugs'] ?> tapis à emporter</span><?php endif; ?>
            <?php if ($s['notes'] !== ''): ?><span class="tk-note"><?= $e($s['notes']) ?></span><?php endif; ?>
        <?php endif; ?>
    </span>
    <?= $stopHref !== null ? Ui::icon('chev', 18) : '<i></i>' ?>
</<?= $stTag ?>>
