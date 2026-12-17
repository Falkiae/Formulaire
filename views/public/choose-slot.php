<?php
/**
 * Confirmation d'un créneau proposé dans l'e-mail « choisissez votre date ».
 * @var array<string,mixed> $data
 * @var callable $e
 */
$state = $data['state'];
$link = $data['link'] ?? [];
$first = trim((string) ($link['first_name'] ?? ''));
$services = implode(', ', array_map(static fn (array $i): string => (string) $i['label'], $link['items'] ?? []));
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Votre rendez-vous — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <style>
        body { background: var(--kn-paper); }
        .kn-choose { max-width: 560px; margin: 0 auto; padding: 24px 16px 60px; }
        .kn-choose-logo { font-family: var(--kn-font-display); font-weight: 600; font-size: 1rem; text-transform: uppercase; letter-spacing: 0.22em; margin-bottom: 20px; display: block; }
        .kn-choose h1 { font-family: var(--kn-font-display); font-size: 1.7rem; line-height: 1.2; margin: 0 0 8px; }
        .kn-choose-when { margin: 18px 0; padding: 16px 18px; border-radius: 12px; background: var(--kn-blush, #f6eeee); font-weight: 600; font-size: 1.1rem; }
        .kn-choose dl { display: grid; grid-template-columns: auto 1fr; gap: 6px 14px; margin: 0 0 20px; }
        .kn-choose dt { color: var(--kn-muted, #5C6479); }
        .kn-choose dd { margin: 0; }
        .kn-choose-actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
    </style>
</head>
<body>
<main class="kn-choose">
    <span class="kn-choose-logo">Keepnew</span>
    <section class="kn-card">
        <?php if ($state === 'missing'): ?>
            <h1>Lien introuvable</h1>
            <p>Ce lien n'est plus valable. Répondez simplement à notre e-mail, nous vous aidons.</p>
        <?php elseif ($state === 'taken'): ?>
            <h1><?= $first !== '' ? $e($first) . ', ce' : 'Ce' ?> créneau vient d'être pris.</h1>
            <p>Pas de souci : il reste d'autres moments libres. Choisissez celui qui vous arrange.</p>
            <div class="kn-choose-actions">
                <a class="kn-btn kn-btn-primary" href="<?= $e($data['other_url']) ?>">Voir les dates libres</a>
            </div>
        <?php else: ?>
            <h1><?= $first !== '' ? 'Bonjour ' . $e($first) . ',' : 'Bonjour,' ?></h1>
            <p>Il ne reste qu'à confirmer ce rendez-vous :</p>
            <p class="kn-choose-when"><?= $e($data['label']) ?></p>
            <dl>
                <?php if ($services !== ''): ?><dt>Prestation</dt><dd><?= $e($services) ?></dd><?php endif; ?>
                <?php if (($link['place'] ?? '') !== ''): ?><dt><?= ($link['mode'] ?? '') === 'workshop' ? 'Atelier' : 'Où' ?></dt><dd><?= $e($link['place']) ?></dd><?php endif; ?>
                <dt>Total</dt><dd><?= $e($link['total_formatted'] ?? '') ?></dd>
            </dl>
            <form method="post" action="/rdv/<?= $e($data['token']) ?>/choisir" class="kn-choose-actions">
                <?= $data['csrf'] ?>
                <input type="hidden" name="debut" value="<?= $e($data['start']) ?>">
                <button type="submit" class="kn-btn kn-btn-primary">Confirmer ce rendez-vous</button>
                <a class="kn-btn kn-btn-ghost" href="<?= $e($data['other_url']) ?>">Choisir une autre date</a>
            </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
