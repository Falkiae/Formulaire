<?php
/**
 * Vue : app technicien, « Mon cash » (lecture seule).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Tech\Ui;

$title = 'Mon cash';
include __DIR__ . '/_head.php';
$bar = ['title' => 'Mon cash', 'sub' => 'Ce que vous avez sur vous', 'back' => '/tech', 'back_label' => 'Retour à ma journée'];
$signed = static fn (int $c): string => ($c > 0 ? '+ ' : ($c < 0 ? '− ' : '')) . Ui::eur(abs($c));
?>
<body data-refresh>
    <?php include __DIR__ . '/_bar.php'; ?>
    <main class="tk-main">
        <section class="tk-card tk-cash">
            <span class="tk-muted">Vous avez sur vous</span>
            <b class="tk-amount is-xl"><?= $e(Ui::eur($data['balance'])) ?></b>
            <div class="tk-line"><span>Fond de base, à garder</span><b><?= $e(Ui::eur($data['float'])) ?></b></div>
            <div class="tk-line is-strong"><span>À remettre</span><b><?= $e(Ui::eur($data['due'])) ?></b></div>
        </section>
        <section class="tk-card" aria-labelledby="h-moves">
            <h2 id="h-moves">Derniers mouvements</h2>
            <?php if ($data['lines'] === []): ?><p class="tk-muted">Aucun mouvement pour l'instant.</p><?php endif; ?>
            <?php foreach ($data['lines'] as $l): ?>
                <div class="tk-line tk-move">
                    <span><b><?= $e($l['label']) ?></b><small><?= $e(DateFmt::eu($l['date']) . ($l['detail'] !== '' ? ' · ' . $l['detail'] : '')) ?></small></span>
                    <b class="<?= $l['cents'] > 0 ? 'is-in' : '' ?>"><?= $e($signed((int) $l['cents'])) ?></b>
                </div>
            <?php endforeach; ?>
        </section>
        <p class="tk-foot-hint">Une erreur ? Prévenez le bureau : lui seul peut noter une remise ou une correction.</p>
    </main>
</body>
</html>
