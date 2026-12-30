<?php
/**
 * Vue : page pas encore installée (migration manquante ; sans précision, celle
 * du pointage).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($data['title']) ?> — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>
    <main class="kn-wrap kn-jl">
        <h1><?= $e($data['title']) ?></h1>
        <p class="kn-alert kn-alert-warning">Importez d'abord la migration <b><?= $e($data['file'] ?? '022_pointage.sql') ?></b> dans phpMyAdmin pour activer <?= $e($data['what'] ?? 'le pointage des techniciens') ?>.</p>
    </main>
</body>
</html>
