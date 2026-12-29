<?php
/**
 * En-tête commun des écrans Tapis (titre de page, styles, menu, messages).
 * Quand une fiche est ouverte dans le panneau, le message s'affiche dedans.
 *
 * @var string $_rugTitle
 * @var array<string,mixed> $data
 * @var callable $e
 */
$_panel = ($data['here'] ?? '') !== '' && !empty($data['sheet']);
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($_rugTitle) ?> — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>
    <main class="kn-wrap <?= $e($_rugMain ?? 'kn-jl') ?> kn-rug">
        <?php if (!$_panel && !empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!$_panel && !empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>
