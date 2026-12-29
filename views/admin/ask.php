<?php
/**
 * Vue : « Annuler » ou « Supprimer » sur une page (sans JavaScript).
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
    <title>Confirmer — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>
    <main class="kn-wrap">
        <?php include dirname(__DIR__) . '/' . $data['partial'] . '.php'; ?>
    </main>
    <?php if (!empty($data['script'])): ?><script src="<?= $e($data['script']) ?>" defer></script><?php endif; ?>
</body>
</html>
