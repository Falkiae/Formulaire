<?php
/**
 * La cloche, dans un en-tête : le nombre de notifications pas encore vues.
 * Un simple lien ; sur ordinateur, push.js l'ouvre en panneau à côté du menu.
 *
 * @var int|null $bellCount null : pas encore de cloche (cachée)
 * @var string $bellHref
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$bellNew = (int) $bellCount;
?>
<a class="kn-bell" href="<?= $e($bellHref) ?>" data-bell aria-label="Notifications<?= $bellNew > 0 ? ', ' . $bellNew . ' nouvelle' . ($bellNew > 1 ? 's' : '') : '' ?>"<?= $bellCount === null ? ' hidden' : '' ?>><?= Ui::icon('bell', 24) ?><i<?= $bellNew > 0 ? '' : ' hidden' ?>><?= $bellNew > 99 ? '99+' : $bellNew ?></i></a>
