<?php
/**
 * Vue : Réglages → Équipe → Trajets — tarifs des indemnités de mobilité (chacun
 * valable à partir d'un 1er du mois) et clé du calcul des distances.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Money;
use Keepnew\Travel\TravelRates;
use Keepnew\Travel\TravelWorkbook;

$cur = $data['current'];
$rates = $data['rates'];
$row = static function (string $name, string $label, string $help, string $unit) use ($e, $cur): string {
    return '<div class="kn-set-row"><div class="kn-set-lab"><label for="tr-' . $name . '">' . $e($label) . '</label><span id="tr-' . $name . '-help">' . $e($help) . '</span></div>'
        . '<div class="kn-set-ctl kn-tr-rate"><input type="text" class="is-num" id="tr-' . $name . '" name="' . $name . '" value="' . $e($cur[$name]) . '" inputmode="decimal" autocomplete="off" required aria-describedby="tr-' . $name . '-help"><span class="kn-set-suffix">' . $e($unit) . '</span></div></div>';
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Trajets · Réglages — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-set">
        <h1>Trajets</h1>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <form method="post" action="/admin/reglages/trajets/cle">
            <?= $data['csrf'] ?>
            <section class="kn-set-card" id="cle" aria-labelledby="tr-h-key">
                <h2 id="tr-h-key">Calcul des distances</h2>
                <div class="kn-set-row">
                    <div class="kn-set-lab"><label for="tr-key">Clé OpenRouteService</label><span id="tr-key-help">Mesure les kilomètres par la route, d'une adresse à l'autre. <?= $e(\Keepnew\Travel\RoadDistances::RULE) ?> Clé gratuite sur account.heigit.org : copiez-la avec le bouton de copie, elle est essayée dès que vous l'enregistrez.<?php if ($data['key_hint'] !== ''): ?><br>Enregistrée : <?= $e($data['key_hint']) ?>.<?php endif; ?></span></div>
                    <div class="kn-set-ctl kn-tr-key">
                        <input type="text" id="tr-key" name="ors_key"<?= $data['has_key'] ? '' : ' required' ?> autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" placeholder="<?= $data['has_key'] ? 'Coller une autre clé' : 'Aucune clé enregistrée' ?>" aria-describedby="tr-key-help">
                        <button type="submit" class="kn-btn kn-btn-ghost"><?= $data['has_key'] ? 'Remplacer' : 'Enregistrer' ?></button>
                        <?php if ($data['has_key']): ?><button type="submit" form="kn-tr-retry" class="kn-btn kn-btn-ghost">Réessayer</button><?php endif; ?>
                    </div>
                </div>
            </section>
        </form>

        <form method="post" action="/admin/reglages/trajets/cle" id="kn-tr-retry"><?= $data['csrf'] ?></form>
        <form method="post" action="/admin/reglages/trajets" id="kn-tr-rates">
            <?= $data['csrf'] ?>
            <section class="kn-set-card" aria-labelledby="tr-h-home">
                <h2 id="tr-h-home">Domicile et chantiers</h2>
                <?= $row('driver', 'Indemnité de mobilité chauffeurs', 'Au volant, du domicile au premier chantier et du dernier au domicile.', '€ par km') ?>
                <?= $row('passenger', 'Indemnité de mobilité', 'Même trajet, comme passager d\'un collègue.', '€ par km') ?>
            </section>
            <section class="kn-set-card" aria-labelledby="tr-h-site">
                <h2 id="tr-h-site">D'un chantier à l'autre</h2>
                <?= $row('between', 'Tarif', 'Rien n\'est compté jusqu\'à 1 km.', '€ par km') ?>
                <?= $row('min_cents', 'Minimum', 'Pour chaque trajet de plus de 1 km.', '€ par trajet') ?>
            </section>
            <section class="kn-set-card" aria-labelledby="tr-h-old">
                <h2 id="tr-h-old"><?= count($rates) > 1 ? 'Tarifs enregistrés' : 'Tarifs précédents' ?></h2>
                <?php if (count($rates) === 1): ?>
                    <p class="kn-tr-none">Aucun pour l'instant. Chaque mois garde les tarifs de son époque.</p>
                <?php else: ?>
                    <ul class="kn-tr-rates">
                        <?php foreach (array_reverse($rates) as $r): ?>
                            <li>
                                <span><b>À partir du 1er <?= $e(mb_strtolower(TravelWorkbook::monthName($r['valid_from']))) ?></b><small><?= TravelRates::text($r['driver']) ?> € au volant, <?= TravelRates::text($r['passenger']) ?> € passager, <?= TravelRates::text($r['between']) ?> € entre chantiers (minimum <?= Money::format($r['min_cents']) ?>)</small></span>
                                <button type="submit" form="kn-tr-drop" name="from" value="<?= $e($r['valid_from']) ?>" class="kn-btn kn-btn-ghost kn-btn-sm">Retirer</button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
            <div class="kn-set-save">
                <label class="kn-tr-from">Valable à partir du
                    <select name="from">
                        <?php foreach ($data['months'] as $v => $l): ?><option value="<?= $e($v) ?>"<?= $v === $data['from'] ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <button type="submit" class="kn-btn kn-btn-primary">Enregistrer</button>
            </div>
        </form>
        <form method="post" action="/admin/reglages/trajets/supprimer" id="kn-tr-drop" onsubmit="return confirm('Retirer ces tarifs ? Les mois concernés reprendront ceux d\'avant.')"><?= $data['csrf'] ?></form>
    </main>
</body>
</html>
