<?php
/**
 * Vue : Finances → Parcours. De la visite du site à la réservation : combien
 * avancent, où les autres s'arrêtent, et pourquoi.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Funnel\FunnelStats;

$p = $data['p'];
$now = $data['now'];
$prev = $data['prev'];
$nb = static fn (int $n): string => number_format($n, 0, ',', "\u{202F}");
$pl = static fn (int $n, string $one, string $many): string => number_format($n, 0, ',', "\u{202F}") . ' ' . ($n > 1 ? $many : $one);
$pct = static fn (int $a, int $b): string => ($b > 0 ? round($a / $b * 100) : 0) . "\u{00A0}%";
$eur = static fn (int $c): string => number_format((int) round($c / 100), 0, ',', "\u{202F}") . "\u{00A0}€";
$was = static fn (?string $v): string => $v !== null ? ' (' . $v . ' ' . $p['before'] . ')' : '';

$steps = [1 => 'Lieu', 'Prestation', 'Configuration', 'Rendez-vous', 'Coordonnées', 'Récapitulatif'];
$at = [1 => 'au choix du lieu', 'au choix de la prestation', 'à la configuration', 'au choix du rendez-vous', 'aux coordonnées', 'au récapitulatif'];
// Raison : en toutes lettres dans le panneau, en bref sur la ligne de l'étape.
$why = [
    'zone' => ['Code postal hors de vos zones', 'hors de vos zones'],
    'where' => ['Partent sans indiquer le lieu', ''],
    'what' => ['Parcourent la liste sans rien choisir', ''],
    'water' => ['Pas d\'eau ni d\'électricité sur place', 'sans eau ni électricité'],
    'cart' => ['Ajoutent au panier, sans aller plus loin', ''],
    'price' => ['Voient le prix, sans ajouter au panier', ''],
    'full' => ['Aucun créneau libre dans le mois affiché', 'sans créneau libre'],
    'unseen' => ['Partent avant de voir les créneaux', ''],
    'slots' => ['Voient des créneaux, sans en choisir', ''],
    'error' => ['Une erreur à corriger (téléphone, adresse)', 'à cause d\'une erreur'],
    'form' => ['Partent sans tout remplir', ''],
    'refused' => ['Une erreur au moment de confirmer', 'à cause d\'une erreur'],
    'recap' => ['Relisent le récapitulatif, sans confirmer', ''],
];
$say = ['tous' => 'C\'est ', 'phone' => 'Sur téléphone, c\'est ', 'desktop' => 'Sur ordinateur, c\'est '];
$days = static fn (int $n): string => match ($n) {
    0 => 'le jour même',
    1 => 'le lendemain',
    default => 'dans ' . $n . ' jours',
};
$zones = $data['zones'];
$shownTowns = 5;
$chevron = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg>';
$months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
$first = $data['first'];
$firstLabel = $first !== null ? ($first->format('j') === '1' ? '1er' : $first->format('j')) . ' ' . $months[(int) $first->format('n') - 1] . ' ' . $first->format('Y') : '';
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Parcours de réservation — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <link rel="stylesheet" href="/assets/admin-envois.css">
    <link rel="stylesheet" href="/assets/admin-parcours.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-rp kn-pa">
        <header class="kn-jl-head kn-rp-head">
            <div>
                <h1>Parcours de réservation</h1>
                <p class="kn-cl-sub">De la visite du site à la réservation.<?= $first !== null && $first > $p['from'] ? ' Chiffres depuis le ' . $e($firstLabel) . '.' : '' ?></p>
            </div>
            <div class="kn-rp-period">
                <div class="kn-rp-seg" role="group" aria-label="Période">
                    <?php foreach (FunnelStats::PERIODS as $key => $label): ?>
                        <a href="<?= $e($data['links'][$key]) ?>"<?= $key === $p['kind'] ? ' aria-current="true"' : '' ?>><?= $e($label) ?></a>
                    <?php endforeach; ?>
                </div>
                <div class="kn-rp-nav">
                    <?php if ($data['prev_link'] !== null): ?><a href="<?= $e($data['prev_link']) ?>" aria-label="Période précédente">‹</a><?php else: ?><span aria-hidden="true">‹</span><?php endif; ?>
                    <b><?= $e($p['label']) ?></b>
                    <?php if ($data['next_link'] !== null): ?><a href="<?= $e($data['next_link']) ?>" aria-label="Période suivante">›</a><?php else: ?><span aria-hidden="true">›</span><?php endif; ?>
                </div>
            </div>
        </header>

        <?php if ($first === null): ?>
            <div class="kn-fi-card kn-pa-none">
                <h2>Les chiffres commencent maintenant</h2>
                <p>Chaque ouverture du formulaire de réservation s'ajoutera ici, sans cookie ni donnée personnelle. Revenez dans quelques jours.</p>
            </div>
        <?php else: ?>
        <div class="kn-fi-kpis kn-pa-kpis">
            <div class="kn-fi-kpi">
                <span>Visites du site</span>
                <b><?= $now['visits'] !== null ? $nb($now['visits']) : '—' ?></b>
                <?php if ($now['visits'] === null): ?>
                    <small>pas encore comptées</small>
                <?php elseif ($prev !== null && $prev['visits'] !== null): ?>
                    <small><?= $e($nb($prev['visits']) . (empty($prev['same_day']) ? ' ' : ' au même moment ') . $p['before']) ?></small>
                <?php endif; ?>
            </div>
            <div class="kn-fi-kpi">
                <span>Ouvrent le formulaire</span>
                <b><?= $nb($now['opened']) ?></b>
                <?php if ($now['visit_rate'] !== null): ?><small><?= $e($now['visit_rate'] . "\u{00A0}% des visites" . $was(isset($prev['visit_rate']) ? $prev['visit_rate'] . "\u{00A0}%" : null)) ?></small><?php endif; ?>
            </div>
            <div class="kn-fi-kpi">
                <span>Vont jusqu'au bout</span>
                <b><?= $nb($now['done']) ?></b>
                <?php if ($now['opened'] > 0): ?><small><?= $e($pct($now['done'], $now['opened']) . ' de ceux qui l\'ouvrent' . $was($prev !== null && $prev['opened'] > 0 ? $pct($prev['done'], $prev['opened']) : null)) ?></small><?php endif; ?>
            </div>
            <div class="kn-fi-kpi">
                <span>Montant réservé</span>
                <b><?= $e($eur($now['cents'])) ?></b>
                <?php if ($now['bookings'] > 0): ?><small><?= $e($pl($now['bookings'], 'réservation, ', 'réservations, ') . $eur(intdiv($now['cents'], $now['bookings'])) . ($now['bookings'] > 1 ? ' en moyenne' : '')) ?></small><?php endif; ?>
            </div>
        </div>

        <?php if ($now['opened'] === 0): ?>
            <p class="kn-fi-card kn-pa-none">Personne n'a ouvert le formulaire sur cette période.</p>
        <?php else: ?>
        <section class="kn-fi-card kn-pa-card" aria-labelledby="h-steps">
            <div class="kn-pa-head">
                <h2 id="h-steps">Dans le formulaire, étape par étape</h2>
                <div class="kn-rp-seg" role="group" aria-label="Appareil">
                    <?php foreach (FunnelStats::DEVICES as $d => $label): ?>
                        <button type="button" data-show="etapes-<?= $e($d) ?>" aria-pressed="<?= $d === 'tous' ? 'true' : 'false' ?>"><?= $e($label) ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php foreach (FunnelStats::DEVICES as $d => $label): $f = $data['funnel'][$d]; $all = $f['reached'][1]; $done = $f['reached'][7];
                $w = static fn (int $n): string => 'width:' . ($n > 0 && $all > 0 ? max(.5, round($n / $all * 100, 2)) : 0) . '%'; ?>
                <div id="etapes-<?= $e($d) ?>"<?= $d === 'tous' ? '' : ' hidden' ?>>
                    <?php if ($all === 0): ?>
                        <p class="kn-pa-say">Aucune ouverture du formulaire <?= $d === 'phone' ? 'sur téléphone' : 'sur ordinateur' ?> <?= $e($p['when']) ?>.</p>
                        <?php continue; ?>
                    <?php endif; ?>
                    <p class="kn-pa-say" aria-live="polite">
                        <?php if ($f['worst'] !== null): $x = $f['worst']; ?>
                            <?= $e($say[$d]) ?><b><?= $e($at[$x]) ?> que vous perdez le plus de monde</b> : <?= $e($pl($f['stopped'][$x], 'personne', 'personnes')) ?> sur <?= $nb($f['reached'][$x]) ?>.
                        <?php else: ?>
                            Personne ne s'est arrêté en chemin.
                        <?php endif; ?>
                    </p>
                    <div class="kn-pa-row is-head" aria-hidden="true"><span>Étape</span><span><i class="is-go"></i>Continuent<i class="is-stop"></i>S'arrêtent ici</span></div>
                    <?php foreach ($steps as $i => $name): $stop = $f['stopped'][$i]; $short = '';
                        foreach ($f['why'][$i] as $k => $n) {
                            if ($why[$k][1] !== '') { $short = 'dont ' . $nb($n) . ' ' . $why[$k][1]; break; }
                        } ?>
                        <button type="button" class="kn-pa-row<?= $i === $f['worst'] ? ' is-worst' : '' ?>"<?= $stop > 0 ? ' data-step="detail-' . $e($d) . '-' . $i . '"' : ' disabled' ?>>
                            <span class="kn-pa-name"><?= $e($name) ?></span>
                            <span class="kn-pa-bar"><span><i class="is-go<?= $stop === 0 ? ' is-last' : '' ?>" style="<?= $w($f['reached'][$i + 1]) ?>"></i><?php if ($stop > 0): ?><i class="is-stop" style="<?= $w($stop) ?>"></i><?php endif; ?><em><?= $nb($f['reached'][$i]) ?></em></span></span>
                            <span class="kn-pa-stop"><b><?= $stop > 0 ? $e($pl($stop, 's\'arrête', 's\'arrêtent') . ' (' . $pct($stop, $f['reached'][$i]) . ')') : 'personne ne s\'arrête' ?></b><?php if ($short !== ''): ?><small><?= $e($short) ?></small><?php endif; ?></span>
                            <?= $stop > 0 ? $chevron : '' ?>
                        </button>
                        <?php if ($stop > 0): ?>
                        <template id="detail-<?= $e($d) ?>-<?= $i ?>">
                            <header>
                                <div>
                                    <h2 id="pa-titre"><?= $e($name) ?></h2>
                                    <p><?= $e($pl($stop, 'personne', 'personnes') . ' sur ' . $nb($f['reached'][$i]) . ($stop > 1 ? ' s\'arrêtent' : ' s\'arrête') . ' ici ' . $p['when'] . ['tous' => '', 'phone' => ', sur téléphone', 'desktop' => ', sur ordinateur'][$d]) ?></p>
                                </div>
                                <button type="button" class="kn-ms-x" data-close aria-label="Fermer">✕</button>
                            </header>
                            <div class="kn-pa-detail">
                                <h3>Ce qui s'est passé</h3>
                                <?php foreach ($f['why'][$i] as $k => $n): ?><p><span><?= $e($why[$k][0]) ?></span><b><?= $nb($n) ?></b></p><?php endforeach; ?>
                                <?php if ($i === 4): $far = max(1, (int) $f['leave_days'], (int) $f['book_days']); ?>
                                    <?php if ($f['leave_days'] !== null || $f['book_days'] !== null): ?>
                                        <h3>Premier créneau proposé, en moyenne</h3>
                                        <?php foreach ([['À ceux qui partent', $f['leave_days'], 'is-stop'], ['À ceux qui réservent', $f['book_days'], 'is-go']] as [$who, $n, $color]): if ($n === null) { continue; } ?>
                                            <div><span><?= $e($who) ?></span><span class="kn-pa-bar"><span><i class="<?= $color ?> is-last" style="width:<?= max(1, round($n / $far * 100, 1)) ?>%"></i><em><?= $e($days($n)) ?></em></span></span></div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    <?php if ($f['services'] !== []): ?>
                                        <h3>Pour quelles prestations</h3>
                                        <?php foreach ($f['services'] as $s): ?><p><span><?= $e($s['name']) ?></span><b><?= $e($nb($s['stopped']) . ' sur ' . $nb($s['n']) . ($s['stopped'] > 1 ? ' s\'arrêtent' : ' s\'arrête')) ?></b></p><?php endforeach; ?>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </template>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <div class="kn-pa-row is-end">
                        <span class="kn-pa-name">Confirmé</span>
                        <span class="kn-pa-bar"><span><i class="is-go is-last" style="<?= $w($done) ?>"></i><em><?= $nb($done) ?></em></span></span>
                        <span class="kn-pa-stop"><b><?= $e($pct($done, $all)) ?> <?= $done > 1 ? 'vont' : 'va' ?> jusqu'au bout</b><?php if ($f['quotes'] > 0): ?><small><?= $e($pl($f['bookings'], 'réservation', 'réservations') . ', ' . $pl($f['quotes'], 'devis demandé', 'devis demandés')) ?></small><?php endif; ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>

        <div class="kn-pa-split">
            <section class="kn-fi-card kn-pa-card" aria-labelledby="h-zones">
                <div class="kn-pa-head"><h2 id="h-zones">Demandes hors de vos zones</h2></div>
                <?php if ($zones['people'] === 0): ?>
                    <p class="kn-pa-say">Aucune <?= $e($p['when']) ?>.</p>
                <?php else: ?>
                    <p class="kn-pa-say"><?= $e($pl($zones['people'], 'personne', 'personnes') . ($zones['workshop'] === 0 ? '.' : ', dont ' . $nb($zones['workshop']) . ($zones['workshop'] > 1 ? ' ont' : ' a') . ' choisi l\'atelier.')) ?></p>
                    <?php foreach ($zones['towns'] as $i => $t): ?>
                        <p class="kn-pa-town"<?= $i >= $shownTowns ? ' hidden' : '' ?>><span><?= $e($t['label']) ?></span><b><?= $nb($t['n']) ?></b></p>
                    <?php endforeach; ?>
                    <?php if (($rest = count($zones['towns']) - $shownTowns) > 0): ?><button type="button" class="kn-pa-link" data-all><?= $rest > 1 ? 'Voir les ' . $nb($rest) . ' autres communes' : 'Voir l\'autre commune' ?></button><?php endif; ?>
                <?php endif; ?>
                <a class="kn-pa-link" href="/admin/zones">Voir mes zones</a>
            </section>

            <section class="kn-fi-card kn-pa-card" aria-labelledby="h-from">
                <div class="kn-pa-head">
                    <h2 id="h-from">D'où viennent-ils ?</h2>
                    <div class="kn-rp-seg" role="group" aria-label="Origine">
                        <button type="button" data-show="origine-source" aria-pressed="true">Source</button>
                        <button type="button" data-show="origine-page" aria-pressed="false">Page du site</button>
                    </div>
                </div>
                <?php foreach (['source' => $data['sources'], 'page' => $data['pages']] as $k => $rows): ?>
                    <table id="origine-<?= $k ?>" class="kn-pa-from"<?= $k === 'source' ? '' : ' hidden' ?>>
                        <thead><tr><th><span class="kn-visually-hidden"><?= $k === 'source' ? 'Source' : 'Page du site' ?></span></th><th>Ouvrent</th><th>Vont au bout</th><th>Montant</th></tr></thead>
                        <tbody>
                            <?php foreach ($rows as $r): ?>
                                <tr><td><?= $e($r['label']) ?></td><td><?= $nb($r['opened']) ?></td><td><b><?= $nb($r['done']) ?></b> <small><?= $e($pct($r['done'], $r['opened'])) ?></small></td><td><?= $e($eur($r['cents'])) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endforeach; ?>
            </section>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>

    <dialog class="kn-ms-drawer" id="etape" aria-labelledby="pa-titre"></dialog>
    <script src="/assets/admin-parcours.js" defer></script>
</body>
</html>
