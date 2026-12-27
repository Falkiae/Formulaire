<?php
/**
 * En-tête HTML commun de l'app technicien. La version (?v=) force le
 * téléphone à prendre la dernière feuille de style et le dernier script.
 * @var string $title
 * @var callable $e
 */
$tkAsset = static function (string $path): string {
    $file = dirname(__DIR__, 2) . '/public' . $path;

    return $path . '?v=' . (is_file($file) ? (string) filemtime($file) : '1');
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#24355C">
    <meta name="robots" content="noindex">
    <title><?= $e($title) ?> — Keepnew</title>
    <link rel="manifest" href="/tech.webmanifest">
    <link rel="icon" href="/assets/tech-icon.svg">
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="<?= $e($tkAsset('/assets/tech.css')) ?>">
    <script src="<?= $e($tkAsset('/assets/tech.js')) ?>" defer></script>
</head>
