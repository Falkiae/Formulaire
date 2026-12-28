<?php
/**
 * Vue : app technicien, « Terminé » : ce qui est parti, puis la suite.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$title = 'Terminé';
include __DIR__ . '/_head.php';
$bar = ['title' => 'Terminé', 'sub' => $data['customer'], 'back' => '/tech', 'close' => true];
?>
<body>
    <?php include __DIR__ . '/_bar.php'; ?>
    <main class="tk-main has-foot">
        <?php include __DIR__ . '/_flash.php'; ?>
        <?php $doneTitle = $data['title']; $doc = $data['document']; $payment = $data['payment']; $fix = $data['payment_fix']; include __DIR__ . '/_done.php'; ?>
        <?php $sat = $data['satisfaction'] ?? null; include __DIR__ . '/_satisfaction.php'; ?>
        <?php if ($data['balance'] !== null): ?>
            <section class="tk-card"><div class="tk-line"><span>Solde de l'abonnement</span><b><?= (int) $data['balance'] ?> nettoyage<?= (int) $data['balance'] > 1 ? 's' : '' ?></b></div><small class="tk-muted">Le client reçoit son décompte par e-mail.</small></section>
        <?php endif; ?>
        <?php if ($data['next'] !== null): ?>
            <?php $stop = $data['next']; $stopTitle = $data['next_label']; include __DIR__ . '/_next_stop.php'; ?>
        <?php else: ?>
            <p class="tk-empty">C'était le dernier arrêt de la journée.</p>
        <?php endif; ?>
    </main>
    <div class="tk-foot"><a class="tk-btn is-big" href="/tech">Retour à ma journée</a></div>
</body>
</html>
