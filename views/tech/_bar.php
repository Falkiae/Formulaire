<?php
/**
 * Barre du haut d'un écran : retour, titre, sous-titre, étiquette.
 *
 * @var array{title:string, sub?:string, back:string, back_label?:string, chip?:string, close?:bool} $bar
 * @var callable $e
 */
use Keepnew\Tech\Ui;
?>
<header class="tk-bar">
    <?php if (empty($bar['close'])): ?><a class="tk-back" href="<?= $e($bar['back']) ?>" aria-label="<?= $e($bar['back_label'] ?? 'Retour') ?>"><?= Ui::icon('back', 22, 2.2) ?></a><?php endif; ?>
    <span class="tk-bar-title">
        <b><?= $e($bar['title']) ?></b>
        <?php if (($bar['sub'] ?? '') !== ''): ?><span data-bar-sub><?= $e($bar['sub']) ?></span><?php endif; ?>
    </span>
    <?= $bar['chip'] ?? '' ?>
    <?php if (!empty($bar['close'])): ?><a class="tk-back" href="<?= $e($bar['back']) ?>" aria-label="Fermer"><?= Ui::icon('x', 22, 2.2) ?></a><?php endif; ?>
</header>
