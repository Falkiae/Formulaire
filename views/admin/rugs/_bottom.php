<?php
/**
 * Bas commun des écrans Tapis : panneau de la fiche client, puis script.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$_panel = ($data['here'] ?? '') !== '' && !empty($data['sheet']);
?>
    </main>
    <?php if (($data['here'] ?? '') !== ''): ?>
        <div class="kn-job-panel-overlay<?= $_panel ? ' is-open' : '' ?>" data-rug-overlay></div>
        <aside class="kn-job-panel-slot kn-tp-slot<?= $_panel ? ' is-open' : '' ?>" data-rug-slot data-back="<?= $e($data['here']) ?>" aria-label="Fiche tapis"<?= $_panel ? '' : ' hidden' ?>><?php if ($_panel) { include __DIR__ . '/_sheet.php'; } ?></aside>
    <?php endif; ?>
    <script src="/assets/admin-rug.js" defer></script>
</body>
</html>
