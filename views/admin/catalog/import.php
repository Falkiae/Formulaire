<?php
/**
 * Vue : import de la grille tarifaire Keepnew (aperçu puis application).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$p = $data['preview'];
$eur = static fn (int $c): string => number_format($c / 100, 2, ',', ' ') . ' €';
$modeLabel = ['onsite' => 'À domicile', 'workshop' => 'Atelier'];
$nbOutside = count($p['outside']);
$nothingToDo = $p['to_create'] === 0 && $nbOutside === 0 && $p['emptied'] === [];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Importer la grille tarifaire — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <p class="kn-eyebrow">Services · Catalogue</p>
        <h1>Grille tarifaire Keepnew</h1>
        <p class="kn-muted" style="max-width:68ch;">
            Les prestations, variantes et prix publiés sur le site, prêts à être réservés dans le tunnel.
            Rien n'est écrit tant que vous n'avez pas cliqué sur « Importer » : cette page est un aperçu.
            L'import est sans risque à relancer — ce qui existe déjà n'est ni recréé ni modifié.
        </p>

        <?php if ($nothingToDo): ?>
            <div class="kn-alert kn-alert-ok">La grille Keepnew est entièrement en place. Rien à importer.</div>
        <?php endif; ?>

        <section class="kn-card kn-mt-sm">
            <h2>Prestations</h2>
            <div class="kn-table-wrap">
                <table class="kn-table">
                    <thead><tr><th>Prestation</th><th>Réservation</th><th>Variante</th><th>Lieu</th><th class="kn-num">Prix site</th><th class="kn-num">Prix facturé</th><th>État</th></tr></thead>
                    <tbody>
                    <?php $lastCat = null; foreach ($p['services'] as $s): ?>
                        <?php if ($s['category'] !== $lastCat): $lastCat = $s['category']; ?>
                            <tr><th colspan="7" style="background:var(--kn-surface);text-transform:none;letter-spacing:0;font-size:var(--kn-fs-body);color:var(--kn-ink);"><?= $e($s['category']) ?></th></tr>
                        <?php endif; ?>
                        <?php foreach ($s['prices'] as $i => $pr): ?>
                            <tr>
                                <td><?= $i === 0 ? '<strong>' . $e($s['name']) . '</strong>' . ($s['badge'] ? ' <span class="kn-badge kn-badge-info">' . $e($s['badge']) . '</span>' : '') : '' ?></td>
                                <td><?= $i === 0 ? ($s['booking'] === 'request' ? 'Sur devis' : 'En ligne') : '' ?></td>
                                <td><?= $e($pr['label']) ?></td>
                                <td><span class="kn-badge <?= $pr['mode'] === 'onsite' ? 'kn-badge-onsite' : 'kn-badge-workshop' ?>"><?= $e($modeLabel[$pr['mode']] ?? $pr['mode']) ?></span></td>
                                <td class="kn-num"><?= $pr['advertised'] === 0 ? 'sur devis' : $e($eur($pr['advertised'])) ?></td>
                                <td class="kn-num"><?php if ($pr['advertised'] === 0): ?>—<?php elseif ($pr['charged'] === $pr['advertised']): ?><?= $e($eur($pr['charged'])) ?><?php else: ?><strong style="color:var(--kn-warning);"><?= $e($eur($pr['charged'])) ?></strong><?php endif; ?></td>
                                <td><?= $i === 0 ? ($s['status'] === 'create' ? '<span class="kn-badge kn-badge-scheduled">à créer</span>' : '<span class="kn-badge kn-badge-on">déjà là</span>') : '' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($p['gaps'] > 0): ?>
                <div class="kn-alert kn-alert-warning kn-mt-sm">
                    <div>
                        <strong><?= (int) $p['gaps'] ?> prix sur <?= array_sum(array_map(static fn ($s) => count($s['prices']), $p['services'])) ?> seront facturés un centime sous le prix du site</strong>
                        (par exemple 79,99 € au lieu de 80 €).
                        <div class="kn-muted" style="margin-top:4px;font-size:var(--kn-fs-small);">
                            Les prix sont stockés hors TVA, au centime. À 21 %, environ un montant TVAC sur six n'a aucun
                            équivalent hors TVA exact : 80,00 € tombe entre 79,99 € et 80,01 €. On retient toujours le montant
                            qui ne fait jamais payer plus que le site. Corriger cela à la racine demande de stocker les prix
                            TVA comprise — un chantier à part, qui touche aussi la facturation.
                        </div>
                    </div>
                </div>
            <?php endif; ?>
            <p class="kn-muted kn-mt-sm" style="font-size:var(--kn-fs-small);">
                Les <strong>durées</strong> ne figurent pas sur le site : ce sont des estimations (canapé 1 h 30 à 3 h, matelas 45 min à 1 h,
                véhicule 1 h 30 à 4 h selon la formule et le gabarit). Ajustez-les dans le catalogue après l'import : elles servent au
                planning, pas au prix. Le nettoyage de <strong>tapis</strong> n'est pas inclus : il garde son simulateur et sa prise en
                charge dédiés sur le site.
            </p>
        </section>

        <form method="post" action="/admin/catalogue/importer" class="kn-card kn-mt-sm"
              onsubmit="return confirm('Importer la grille tarifaire Keepnew dans le catalogue ?');">
            <?= $data['csrf'] ?>
            <h2>Avant d'importer</h2>

            <?php if ($nbOutside > 0): ?>
                <p><?= $nbOutside ?> prestation<?= $nbOutside > 1 ? 's' : '' ?> active<?= $nbOutside > 1 ? 's' : '' ?> ne fai<?= $nbOutside > 1 ? 'ent' : 't' ?> pas partie de la grille et ferai<?= $nbOutside > 1 ? 'ent' : 't' ?> doublon dans le tunnel :</p>
                <ul class="kn-muted" style="columns:2;max-width:760px;">
                    <?php foreach ($p['outside'] as $o): ?>
                        <li><?= $e($o['name']) ?> <span style="font-size:var(--kn-fs-small);">(<?= $e($o['category']) ?>)</span></li>
                    <?php endforeach; ?>
                </ul>
                <label class="kn-check">
                    <input type="checkbox" name="deactivate_others" value="1" checked>
                    Les désactiver — recommandé. Désactiver n'efface rien : elles restent dans le catalogue et dans l'historique des commandes, et se réactivent d'un clic.
                </label>
            <?php endif; ?>

            <?php if ($p['emptied'] !== []): ?>
                <p>Anciennes catégories qui n'auront plus aucune prestation active — elles seront masquées et rangées en fin de liste
                    (<?= $e(implode(', ', array_map(static fn (array $c): string => $c['name'], $p['emptied']))) ?>).
                    Le client ne les voit déjà pas ; c'est pour que votre catalogue reste lisible.</p>
            <?php endif; ?>

            <?php if ($p['settings'] !== [] || $p['workshop'] !== null): ?>
                <p>Coordonnées complétées au passage (seulement là où la base contient encore une valeur d'exemple) :</p>
                <ul class="kn-muted">
                    <?php foreach ($p['settings'] as $s): ?>
                        <li><code><?= $e($s['key']) ?></code> : <?= $s['from'] === '' ? '<em>vide</em>' : $e($s['from']) ?> → <strong><?= $e($s['to']) ?></strong></li>
                    <?php endforeach; ?>
                    <?php if ($p['workshop'] !== null): ?>
                        <li>Atelier : <?= $e($p['workshop']['from']) ?> → <strong><?= $e($p['workshop']['to']) ?></strong></li>
                    <?php endif; ?>
                </ul>
            <?php endif; ?>

            <div class="kn-row kn-mt-sm">
                <button type="submit" class="kn-btn kn-btn-primary"<?= $nothingToDo ? ' disabled' : '' ?>>
                    <?php if ($p['to_create'] > 0): ?>
                        Importer la grille (<?= (int) $p['to_create'] ?> élément<?= $p['to_create'] > 1 ? 's' : '' ?>)
                    <?php else: ?>
                        Ranger le catalogue
                    <?php endif; ?>
                </button>
                <a class="kn-btn kn-btn-ghost" href="/admin/catalogue">Retour au catalogue</a>
            </div>
        </form>
    </main>
</body>
</html>
