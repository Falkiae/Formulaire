<?php
/**
 * En-tête HTML commun de l'app technicien.
 * @var string $title
 * @var callable $e
 */
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#1B2A4A">
    <meta name="robots" content="noindex">
    <title><?= $e($title) ?> — Keepnew</title>
    <link rel="manifest" href="/tech.webmanifest">
    <link rel="icon" href="/assets/tech-icon.svg">
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/tech.css">
</head>
