<?php
/**
 * Les fois précédentes chez ce client : ce que l'équipe a noté à la fin
 * (visage, souci, commentaire). Rien à montrer si $history est vide.
 *
 * @var list<array<string,mixed>> $history SatisfactionService::history()
 * @var callable $e
 */
use Keepnew\Review\Face;

$history = $history ?? [];
if ($history === []) {
    return;
}
$historyLine = static function (array $h) use ($e): void { ?>
    <div class="tk-last-row">
        <?= Face::svg((string) $h['face'], 30) ?>
        <div>
            <b><?= $e($h['title']) ?></b>
            <?php if ($h['note'] !== ''): ?><p>«&nbsp;<?= $e($h['note']) ?>&nbsp;»</p><?php endif; ?>
            <?php if ($h['resolved'] !== ''): ?><p class="is-in"><?= $e($h['resolved']) ?></p><?php endif; ?>
            <small class="tk-muted"><?= $e($h['by']) ?></small>
        </div>
    </div>
<?php };
$historyMore = array_slice($history, 2);
?>
<section class="tk-card tk-last" aria-labelledby="h-last">
    <h2 id="h-last"><?= count($history) > 1 ? 'Les dernières fois' : 'La dernière fois' ?> chez ce client</h2>
    <?php foreach (array_slice($history, 0, 2) as $h) { $historyLine($h); } ?>
    <?php if ($historyMore !== []): ?>
        <details class="tk-more">
            <summary>Voir plus ancien (<?= count($historyMore) ?>)</summary>
            <?php foreach ($historyMore as $h) { $historyLine($h); } ?>
        </details>
    <?php endif; ?>
</section>
