<?php
/**
 * Onglets du bas : « Ma journée » et « Agenda ».
 *
 * @var string $tab 'day' | 'agenda'
 */
use Keepnew\Tech\Ui;
?>
<nav class="tk-tabs" aria-label="Écrans">
    <a href="/tech"<?= $tab === 'day' ? ' aria-current="page"' : '' ?>><?= Ui::icon('list', 22) ?><span>Ma journée</span></a>
    <a href="/tech/agenda"<?= $tab === 'agenda' ? ' aria-current="page"' : '' ?>><?= Ui::icon('calendar', 22) ?><span>Agenda</span></a>
</nav>
