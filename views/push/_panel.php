<?php
/**
 * La cloche sur ordinateur : contenu du panneau, chargé par push.js.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
?>
<header class="kb-head"><h1>Notifications</h1><a href="<?= $e($data['settings']) ?>">Réglages</a></header>
<div class="kb-scroll"><?php include __DIR__ . '/_lines.php'; ?></div>
