<?php
/**
 * Onglets du bas : Aujourd'hui, Agenda et, pour qui voit les autres, Équipe.
 * Le jour choisi est gardé d'Agenda à Équipe.
 *
 * @var string $tab 'day' | 'agenda' | 'team'
 * @var bool $tabTeam
 * @var string $tabDate jour choisi (vide : aujourd'hui)
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$tabQuery = $tabDate !== '' ? '?date=' . $tabDate : '';
$tabList = [
    ['day', '/tech', 'list', 'Aujourd\'hui'],
    ['agenda', '/tech/agenda' . $tabQuery, 'calendar', 'Agenda'],
];
if ($tabTeam) {
    $tabList[] = ['team', '/tech/agenda' . ($tabQuery !== '' ? $tabQuery . '&' : '?') . 'qui=equipe', 'team', 'Équipe'];
}
?>
<nav class="tk-tabs" aria-label="Écrans">
    <?php foreach ($tabList as [$tabKey, $tabHref, $tabIcon, $tabLabel]): ?>
        <a href="<?= $e($tabHref) ?>"<?= $tabKey !== 'day' ? ' data-keep-day' : '' ?><?= $tab === $tabKey ? ' aria-current="page"' : '' ?>><?= Ui::icon($tabIcon, 24) ?><span><?= $e($tabLabel) ?></span></a>
    <?php endforeach; ?>
</nav>
