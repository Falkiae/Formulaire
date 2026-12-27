<?php
/**
 * Vue : app technicien, tapis à emporter pendant un rendez-vous à domicile.
 * Mesurer, photographier, puis écrire les numéros sur les étiquettes.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$j = $data['job'];
$job = '/tech/job/' . (int) $j['id'];
$toCollect = array_values(array_filter($data['rugs'], static fn (array $r): bool => $r['status'] === 'to_collect'));
$collected = array_values(array_filter($data['rugs'], static fn (array $r): bool => !in_array($r['status'], ['to_collect', 'cancelled'], true) && (string) $r['number'] !== ''));
$name = trim((string) ($j['company_name'] ?? '')) !== '' ? (string) $j['company_name'] : trim($j['first_name'] . ' ' . $j['last_name']);

$title = 'Tapis à emporter';
include __DIR__ . '/_head.php';
$bar = ['title' => 'Tapis à emporter', 'sub' => $name, 'back' => $job, 'back_label' => 'Retour au rendez-vous', 'chip' => \Keepnew\Tech\Ui::type('tap')];
?>
<body>
    <?php include __DIR__ . '/_bar.php'; ?>
    <main class="tk-main has-foot">
        <?php include __DIR__ . '/_flash.php'; ?>
        <?php if ($collected !== []) { include __DIR__ . '/_rug_numbers.php'; } ?>
        <?php if ($toCollect !== []): ?>
            <form id="tk-main-form" method="post" action="/tech/tapis/rdv/<?= (int) $j['id'] ?>/emporter" enctype="multipart/form-data" data-once>
                <?= $data['csrf'] ?>
                <?php $pricing = $data['pricing']; include __DIR__ . '/_rug_fields.php'; ?>
            </form>
        <?php elseif ($collected === []): ?>
            <p class="tk-empty">Aucun tapis à emporter pour ce rendez-vous.</p>
        <?php endif; ?>
    </main>
    <div class="tk-foot">
        <?php if ($toCollect !== []): ?>
            <button class="tk-cta" type="submit" form="tk-main-form">Enregistrer <?= count($toCollect) > 1 ? 'les ' . count($toCollect) . ' tapis emportés' : 'le tapis emporté' ?></button>
            <span class="tk-foot-hint">Les numéros à écrire s'affichent ensuite</span>
        <?php else: ?>
            <a class="tk-cta" href="<?= $e($job) ?>">Retour au rendez-vous</a>
            <span class="tk-foot-hint">Les tapis sont comptés dans votre camionnette</span>
        <?php endif; ?>
    </div>
</body>
</html>
