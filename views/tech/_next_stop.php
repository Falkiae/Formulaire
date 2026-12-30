<?php
/**
 * Carte « Maintenant » / « Prochain arrêt » avec son action.
 *
 * @var array<string,mixed> $stop  arrêt de AgendaService::stops()
 * @var string $stopTitle
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$stopOn = in_array($stop['status'], ['en_route', 'in_progress'], true);
?>
<section class="tk-card tk-now" aria-labelledby="h-now">
    <div class="tk-now-top"><h2 id="h-now"><?= $e($stopTitle) ?></h2><?= Ui::type($stop['type']) ?></div>
    <a class="tk-now-link" href="<?= $e($stop['href']) ?>">
        <span class="tk-hours"><?= $e(trim(($stop['start_local'] ?? '—') . ($stop['end_local'] !== null ? ' – ' . $stop['end_local'] : ''))) ?></span>
        <b><?= $e($stop['customer']) ?></b>
        <span><?= $e($stop['services']) ?><?= $stop['type'] !== 'atl' && $stop['address'] !== '' ? ' · ' . $e($stop['address']) : '' ?></span>
    </a>
    <?php if ($stop['due'] > 0 || $stop['rugs'] > 0): ?>
        <div class="tk-pills">
            <?php if ($stop['due'] > 0): ?><span><?= $e(Ui::eur($stop['due'])) ?> à encaisser</span><?php endif; ?>
            <?php if ($stop['rugs'] > 0): ?><span><?= (int) $stop['rugs'] ?> tapis à emporter</span><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($stop['notes'] !== ''): ?><span class="tk-note"><?= $e($stop['notes']) ?></span><?php endif; ?>
    <?php if ($stop['type'] === 'tap'): ?>
        <a class="tk-cta" href="<?= $e($stop['href']) ?>"><?= $stopOn ? 'Continuer la tournée' : 'Ouvrir la tournée' ?></a>
    <?php elseif ($stop['status'] === 'in_progress' && $stop['rugs'] > 0): ?>
        <a class="tk-cta" href="<?= $e($stop['href']) ?>">Continuer sur place</a>
    <?php elseif ($stop['status'] === 'in_progress'): ?>
        <div class="tk-btns is-lead">
            <a class="tk-cta" href="<?= $e($stop['href']) ?>/fin">J'ai terminé</a>
            <a class="tk-btn" href="<?= $e($stop['href']) ?>">Voir</a>
        </div>
    <?php else: ?>
        <?php $stopGo = $stop['status'] === 'en_route' || $stop['type'] === 'atl' || $stop['place'] === 'Atelier'; ?>
        <div class="tk-btns is-lead">
            <form class="tk-inline" method="post" action="<?= $e($stop['href']) ?>/statut">
                <?= $data['csrf'] ?>
                <input type="hidden" name="status" value="<?= $stopGo ? 'in_progress' : 'en_route' ?>">
                <button class="tk-cta" type="submit"><?= $stopGo ? ($stop['status'] === 'en_route' ? 'Je suis arrivé' : 'Commencer') : Ui::icon('nav') . ' Je pars' ?></button>
            </form>
            <a class="tk-btn" href="<?= $e($stop['href']) ?>">Voir</a>
        </div>
        <?php if (!$stopGo): ?><span class="tk-foot-hint">« Je pars » envoie le SMS « en route » au client</span><?php endif; ?>
    <?php endif; ?>
</section>
