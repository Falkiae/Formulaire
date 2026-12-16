<?php
/**
 * Vue : compétences — ce qu'un service demande et ce qu'un technicien sait
 * faire. Un service qui demande une compétence n'est confié qu'aux
 * techniciens qui l'ont.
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
    <title>Compétences — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>
    <main class="kn-wrap kn-jl kn-wrap-narrow">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Compétences</h1>
                <p class="kn-cl-sub">Un service qui demande une compétence n'est confié qu'aux techniciens qui l'ont.</p>
            </div>
        </header>

        <section class="kn-cf-card">
            <form method="post" action="/admin/competences" class="kn-sk-new">
                <?= $data['csrf'] ?>
                <div class="kn-field">
                    <label for="label">Nouvelle compétence</label>
                    <input type="text" id="label" name="label" placeholder="Ex. Nettoyage cuir" required maxlength="120">
                </div>
                <button type="submit" class="kn-btn kn-btn-primary">Ajouter</button>
            </form>
        </section>

        <ul class="kn-sk-list">
            <?php foreach ($data['skills'] as $s):
                $tc = (int) $s['tech_count'];
                $sc = (int) $s['service_count'];
                $used = $tc + $sc > 0;
                ?>
                <li class="kn-sk-row">
                    <form method="post" action="/admin/competences/<?= (int) $s['id'] ?>" class="kn-sk-edit">
                        <?= $data['csrf'] ?>
                        <input type="text" name="label" value="<?= $e($s['label']) ?>" aria-label="Nom de la compétence" required maxlength="120">
                        <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Renommer</button>
                    </form>
                    <span class="kn-sk-use<?= $tc === 0 && $sc > 0 ? ' kn-cf-warn' : '' ?>">
                        <?= $tc ?> technicien<?= $tc > 1 ? 's' : '' ?> · <?= $sc ?> service<?= $sc > 1 ? 's' : '' ?>
                        <?php if ($tc === 0 && $sc > 0): ?> · personne ne peut faire ces services<?php endif; ?>
                    </span>
                    <?php if ($used): ?>
                        <span class="kn-sk-lock" title="Retirez-la d'abord des techniciens et des services">Utilisée</span>
                    <?php else: ?>
                        <form method="post" action="/admin/competences/<?= (int) $s['id'] ?>/supprimer" onsubmit="return confirm('Supprimer cette compétence ?');">
                            <?= $data['csrf'] ?>
                            <button type="submit" class="kn-sv-mini is-danger">Supprimer</button>
                        </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            <?php if ($data['skills'] === []): ?><li class="kn-muted">Aucune compétence : tous les techniciens peuvent faire tous les services.</li><?php endif; ?>
        </ul>
    </main>
</body>
</html>
