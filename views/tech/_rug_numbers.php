<?php
/** Numéros à écrire sur les étiquettes. @var list<array<string,mixed>> $collected @var callable $e */
?>
<section class="tk-card tk-labels" aria-labelledby="h-num">
    <h2 id="h-num">Étiquettes à écrire</h2>
    <?php foreach ($collected as $r): ?>
        <div class="tk-label-num"><b><?= $e((string) $r['number']) ?></b><span><?= $e(\Keepnew\Rug\RugService::size($r)) ?><?= $r['material'] ? ' · ' . $e($r['material']) : '' ?></span></div>
    <?php endforeach; ?>
    <small class="tk-muted">Écrivez chaque numéro sur une étiquette et attachez-la au tapis.</small>
</section>
