<?php
/**
 * Fenêtre : plus rien à demander.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$_tag = $data['standalone'] ? 'section' : 'dialog';
?>
<<?= $_tag ?> class="kn-ask kn-tp-ask" aria-labelledby="kn-ask-title">
    <div class="kn-ask-in">
        <header><h2 id="kn-ask-title" tabindex="-1" autofocus><?= $e($data['title']) ?></h2><p><?= $e($data['sub']) ?></p></header>
        <footer><a class="kn-btn kn-btn-ghost" href="<?= $e($data['page']) ?>" data-ask-close>Fermer</a></footer>
    </div>
</<?= $_tag ?>>
