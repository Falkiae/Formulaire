<?php
/**
 * Vue : app technicien, tapis prêts dont le retour n'a pas encore de date.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Clock;
use Keepnew\Tech\Ui;

$orders = $data['orders'];
$n = count($orders);
$title = 'Tapis prêts';
include __DIR__ . '/_head.php';
$bar = [
    'title' => 'Tapis prêts, sans date', 'sub' => $n === 0 ? 'Aucun client' : $n . ' client' . ($n > 1 ? 's' : ''),
    'back' => '/tech', 'back_label' => 'Retour à ma journée', 'chip' => Ui::type('tap'),
];
?>
<body data-refresh>
    <?php include __DIR__ . '/_bar.php'; ?>
    <main class="tk-main">
        <?php include __DIR__ . '/_flash.php'; ?>
        <?php if ($orders === []): ?>
            <p class="tk-empty">Aucun tapis prêt en attente d'une date de retour.</p>
        <?php else: ?>
            <p class="tk-muted">Leur retour n'est pas encore planifié. Vous passez chez un de ces clients ? Ouvrez-le, puis « Rendre maintenant ».</p>
        <?php endif; ?>
        <?php foreach ($orders as $o): ?>
            <?php
            $name = trim((string) ($o['company_name'] ?? '')) !== '' ? (string) $o['company_name'] : trim($o['first_name'] . ' ' . $o['last_name']);
            $city = trim(($o['postal_code'] ?? '') . ' ' . ($o['city'] ?? ''));
            $since = $o['ready_notified_at'] !== null ? Clock::format(new DateTimeImmutable((string) $o['ready_notified_at'], new DateTimeZone('UTC')), 'd/m') : '';
            ?>
            <a class="tk-row is-tap tk-ready" href="/tech/tapis/commande/<?= (int) $o['id'] ?>">
                <span class="tk-row-body">
                    <b><?= $e($name) ?></b>
                    <span><?= $e(implode(' · ', array_filter([(int) $o['rugs'] . ' tapis', $city]))) ?></span>
                    <span><?= $e(Ui::eur((int) $o['due_cents'])) ?> à encaisser<?= $since !== '' ? ' · prêt' . ((int) $o['rugs'] > 1 ? 's' : '') . ' depuis le ' . $e($since) : '' ?></span>
                </span>
                <?= Ui::icon('chev', 18) ?>
            </a>
        <?php endforeach; ?>
    </main>
</body>
</html>
