<?php
/**
 * Début commun des fenêtres tapis : titre, détail, formulaire.
 *
 * @var array<string,mixed> $data
 * @var array{title:string, sub?:string, action:string, files?:bool, attr?:string} $_ask
 * @var callable $e
 */
$_tag = $data['standalone'] ? 'section' : 'dialog';
?>
<<?= $_tag ?> class="kn-ask kn-tp-ask" aria-labelledby="kn-ask-title">
    <form method="post" action="<?= $e($_ask['action']) ?>" class="kn-ask-in"<?= !empty($_ask['files']) ? ' enctype="multipart/form-data"' : '' ?><?= $_ask['attr'] ?? '' ?>>
        <?= $data['csrf'] ?><input type="hidden" name="back" value="<?= $e($data['page']) ?>">
        <header><h2 id="kn-ask-title" tabindex="-1" autofocus><?= $e($_ask['title']) ?></h2><?php if (($_ask['sub'] ?? '') !== ''): ?><p><?= $e($_ask['sub']) ?></p><?php endif; ?></header>
        <div class="kn-ask-body">
