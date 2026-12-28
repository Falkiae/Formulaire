<?php
/**
 * Début d'un écran qui s'ouvre dans la fenêtre du bas, ou en page entière
 * quand on arrive par un lien direct.
 *
 * @var array<string,mixed> $data
 * @var string $title
 * @var callable $e
 */
?>
<?php if (!$data['partial']): ?>
<?php include __DIR__ . '/_head.php'; $bar = ['title' => $title, 'back' => $data['back'], 'close' => true]; ?>
<body>
    <?php include __DIR__ . '/_bar.php'; ?>
    <main class="tk-main"><section class="tk-card">
<?php endif; ?>
