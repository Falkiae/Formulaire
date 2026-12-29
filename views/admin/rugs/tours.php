<?php
/**
 * Vue : Tapis → Tournées et atelier. À gauche on va chez le client, à droite
 * le client vient à l'atelier.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugWords;
use Keepnew\Support\TechColor;
use Keepnew\Tech\Ui;

$_rugTitle = 'Tournées et atelier';
include __DIR__ . '/_top.php';
$today = $data['today'];
$csrf = $data['csrf'];
$canEdit = !empty($data['can_edit']);
$slots = $data['slots'];
$place = trim(trim((string) ($data['atelier']['address_line'] ?? '')) . (trim((string) ($data['atelier']['city'] ?? '')) !== '' ? ', ' . $data['atelier']['city'] : ''), ', ');
$check = static function (array $t) use ($e, $canEdit): string {
    if (!$canEdit || empty($t['deletable'])) {
        return '';
    }

    return '<label class="kn-tp-pick"><input type="checkbox" name="tour[]" value="' . (int) $t['id'] . '" form="kn-rug-tours-form" data-clients="' . ((int) $t['pickups'] + (int) $t['returns']) . '" data-sms="' . ($t['status'] === 'validated' ? 1 : 0) . '"><span class="kn-visually-hidden">Sélectionner la tournée de ' . $e(RugWords::date((string) $t['tour_date'], null, true)) . '</span></label>';
};
$who = static function (array $t) use ($e, $csrf, $canEdit, $data): string {
    $name = trim((string) ($t['tech_name'] ?? ''));
    if ($name !== '') {
        $c = TechColor::of((int) $t['technician_id']);
        [$f, $l] = array_pad(explode(' ', $name, 2), 2, '');

        return '<span class="kn-tp-who"><i style="background:' . $c['bg'] . ';color:' . $c['fg'] . '">' . $e(TechColor::initials($f, $l)) . '</i>' . $e($f) . '</span>';
    }
    if (!$canEdit || $t['status'] === 'done') {
        return '<span class="kn-tp-who is-none">Personne</span>';
    }
    $opts = '<option value="">Choisir qui</option>';
    foreach ($data['technicians'] as $x) {
        $opts .= '<option value="' . (int) $x['id'] . '">' . $e($x['name']) . '</option>';
    }

    return '<form method="post" action="/admin/tapis/tournee/' . (int) $t['id'] . '/technicien" class="kn-tp-choose">' . $csrf . '<input type="hidden" name="back" value="/admin/tapis/tournees"><select name="technician_id" aria-label="Qui fait la tournée ?" data-rug-autosubmit>' . $opts . '</select><noscript><button type="submit" class="kn-btn kn-btn-sm">OK</button></noscript></form>';
};
$line = static function (array $x) use ($e): string {
    $in = $x['kind'] === 'pickup';
    $name = RugService::customerName($x);
    $state = match ($x['status']) {
        'done' => '<i class="kn-st kn-st-done">' . ($in ? 'Pris' : 'Rendu') . '</i>',
        'absent' => '<i class="kn-st kn-st-late">Absent</i>',
        default => '<i class="kn-st ' . ($in ? 'kn-st-plan">À prendre' : 'kn-st-route">À rapporter') . '</i>',
    };

    return '<li><div><a class="kn-tp-title" href="?fiche=' . (int) $x['order_id'] . '" data-rug-sheet="' . (int) $x['order_id'] . '">' . $e($name) . '</a><p>' . (int) $x['rugs'] . ' tapis'
        . (trim((string) $x['city']) !== '' ? ' · ' . $e($x['city']) : '') . ($x['eta'] !== null ? ', vers ' . $e(RugWords::clock((string) $x['eta'])) : '')
        . (!$in ? ' · ' . $e(Ui::eur((int) $x['total_cents'] + (int) $x['fee_cents'])) : '') . '</p></div>' . $state . '</li>';
};
?>
    <header class="kn-tp-head is-long">
        <div>
            <h1>Tournées et atelier</h1>
            <p class="kn-tp-sub">Les clients attendus, selon qui se déplace</p>
        </div>
        <?php if ($canEdit): ?><a class="kn-btn kn-btn-ghost" href="/admin/tapis/tournees/ajouter?back=/admin/tapis/tournees" data-ask>+ Tournée exceptionnelle</a><?php endif; ?>
    </header>

    <form method="post" action="/admin/tapis/tournees/supprimer" id="kn-rug-tours-form" data-kn-tours-form><?= $csrf ?></form>
    <?php if ($canEdit): ?>
        <div class="kn-rug-bulk" data-kn-tours-bulk hidden><span data-kn-tours-count></span><button type="submit" form="kn-rug-tours-form" class="kn-btn kn-btn-danger kn-btn-sm">Supprimer</button></div>
    <?php endif; ?>

    <div class="kn-tp-two">
        <section aria-labelledby="kn-tp-home">
            <header class="kn-tp-colhead"><span class="kn-tp-round"><?= Ui::icon('van', 22) ?></span><div><h2 id="kn-tp-home">On va chez le client</h2><p>Les tournées</p></div></header>
            <?php if ($data['tours'] === []): ?><p class="kn-tp-none is-card">Aucun client dans les tournées à venir.</p><?php endif; ?>
            <?php foreach ($data['tours'] as $t):
                $late = $t['tour_date'] < $today;
                $act = $late || $t['status'] === 'closed' || ($t['changed'] ?? 0) > 0;
                $over = $t['summary']['minutes'] > $t['window'];
            ?>
                <article class="kn-tp-card<?= $act ? ' is-act' : '' ?>">
                    <header><?= !empty($t['off_rules']) ? $check($t) : '' ?><div><h3><?= $e(RugWords::day((string) $t['tour_date'], $today)) ?></h3><p><?= $e(RugWords::span((string) $t['window_from'], (string) $t['window_to'])) ?> · <?= $e(RugWords::minutes((int) $t['summary']['minutes'])) ?> de travail<?= (int) $t['is_extra'] ? ' · exceptionnelle' : '' ?></p></div><?= $who($t) ?></header>
                    <?php if ($over): ?><p class="kn-tp-flag">Dépasse l'horaire prévu</p><?php endif; ?>
                    <?php if (!empty($t['off_rules'])): ?><p class="kn-tp-flag">Ce jour n'est plus dans vos réglages : déplacez ces clients, puis supprimez la tournée.</p><?php endif; ?>
                    <ul class="kn-tp-clients"><?php foreach ($t['stops'] as $x) { echo $line($x); } ?></ul>
                    <a class="kn-btn kn-btn-full <?= $act ? 'kn-btn-primary' : 'kn-btn-ghost' ?>" href="/admin/tapis/tournee/<?= (int) $t['id'] ?>"><?= $late ? 'Encoder ce qui s\'est passé' : ($t['status'] === 'closed' ? 'Voir et valider' : (($t['changed'] ?? 0) > 0 ? 'Voir et prévenir les clients' : ($t['status'] === 'validated' ? 'Voir la tournée validée' : ($t['status'] === 'done' ? 'Voir la tournée terminée' : 'Voir la tournée')))) ?></a>
                    <?php if ($t['status'] === 'open' && !$late): ?><p class="kn-tp-foot">Encore ouverte aux réservations en ligne</p><?php endif; ?>
                </article>
            <?php endforeach; ?>
            <?php if ($data['empty'] !== []): $last = end($data['empty']); ?>
                <details class="kn-tp-fold"><summary><span><b><?= count($data['empty']) ?> tournée<?= count($data['empty']) > 1 ? 's' : '' ?> encore vide<?= count($data['empty']) > 1 ? 's' : '' ?></b>Proposées en ligne jusqu'au <?= $e(RugWords::date((string) $last['tour_date'], $today, true)) ?></span><em>Afficher</em></summary>
                    <ul class="kn-tp-foldlist"><?php foreach ($data['empty'] as $t): ?><li><?= $check($t) ?><a href="/admin/tapis/tournee/<?= (int) $t['id'] ?>"><b><?= $e(RugWords::day((string) $t['tour_date'], $today, true)) ?></b><?= $e(RugWords::span((string) $t['window_from'], (string) $t['window_to'])) ?><?= $t['status'] === 'closed' ? ' · fermée aux réservations' : '' ?><?= (int) $t['is_extra'] ? ' · exceptionnelle' : '' ?></a><?= $who($t) ?></li><?php endforeach; ?></ul></details>
            <?php endif; ?>
            <?php if ($data['past'] !== []): ?>
                <details class="kn-tp-fold"><summary><span><b><?= count($data['past']) ?> tournée<?= count($data['past']) > 1 ? 's' : '' ?> passée<?= count($data['past']) > 1 ? 's' : '' ?></b>Ces 7 derniers jours</span><em>Afficher</em></summary>
                    <ul class="kn-tp-foldlist"><?php foreach ($data['past'] as $t): ?><li><a href="/admin/tapis/tournee/<?= (int) $t['id'] ?>"><b><?= $e(ucfirst(RugWords::date((string) $t['tour_date'], $today, true))) ?></b><?= $e(RugWords::count((int) $t['pickups'] + (int) $t['returns'], 'client')) ?></a><?= $who($t) ?></li><?php endforeach; ?></ul></details>
            <?php endif; ?>
        </section>

        <section id="atelier" aria-labelledby="kn-tp-shop">
            <header class="kn-tp-colhead"><span class="kn-tp-round"><?= Ui::icon('shop', 22) ?></span><div><h2 id="kn-tp-shop">Le client vient à l'atelier</h2><p><?= $place !== '' ? $e($place) : 'Il apporte ou reprend ses tapis' ?></p></div></header>
            <?php if ($slots['wait'] === []): ?><p class="kn-tp-none is-card">Aucun client attendu à l'atelier.</p><?php endif; ?>
            <?php foreach ($slots['wait'] as $x):
                $names = array_map(static fn (array $w): string => explode(' ', (string) $w['name'])[0], $x['who']);
                $none = $names === [] || $x['closed'];
            ?>
                <article class="kn-tp-card<?= $none ? ' is-act' : '' ?>">
                    <header><div><h3><?= $e(RugWords::day((string) $x['date'], $today)) ?></h3><p><?= $e(RugWords::span((string) $x['from'], (string) $x['to'])) ?></p></div>
                        <?php if ($none): ?><a class="kn-btn kn-btn-sm kn-btn-ghost" href="/admin/techniciens">Horaires</a><?php else: $w = $x['who'][0]; $c = TechColor::of((int) $w['id']); [$f, $l] = array_pad(explode(' ', (string) $w['name'], 2), 2, ''); ?><span class="kn-tp-who"><i style="background:<?= $c['bg'] ?>;color:<?= $c['fg'] ?>"><?= $e(TechColor::initials($f, $l)) ?></i><?= $e(implode(', ', $names)) ?></span><?php endif; ?></header>
                    <?php if ($none): ?><p class="kn-tp-flag"><?= $x['closed'] ? 'Jour de fermeture' : 'Personne à l\'atelier' ?> : déplacez <?= count($x['clients']) > 1 ? 'ces clients' : 'ce client' ?><?= $x['closed'] ? '' : ', ou ajoutez un horaire' ?>.</p><?php endif; ?>
                    <ul class="kn-tp-clients">
                        <?php foreach ($x['clients'] as $c): $o = $c['order']; $in = $c['leg'] === 'dropoff'; $n = count($in ? \Keepnew\Rug\RugFollowUp::in($o, ['to_collect']) : $o['rugs']); ?>
                            <li><div><a class="kn-tp-title" href="?fiche=<?= (int) $o['id'] ?>" data-rug-sheet="<?= (int) $o['id'] ?>"><?= $e($o['name']) ?></a><p><?= $n ?> tapis<?= $in ? '' : ' · ' . $e(Ui::eur($o['due'])) ?></p></div><i class="kn-st <?= $in ? 'kn-st-plan">Apporte' : 'kn-st-route">Vient chercher' ?></i>
                                <?php if ($canEdit && ($in || \Keepnew\Rug\RugFollowUp::allReady($o))): ?><a class="kn-btn kn-btn-full kn-btn-ghost" href="/admin/tapis/commande/<?= (int) $o['id'] ?>/<?= $in ? 'arrivee' : 'rendre' ?>?back=/admin/tapis/tournees" data-ask><?= $in ? 'Client arrivé : mesurer les tapis' : 'Client arrivé : rendre et encaisser' ?></a><?php endif; ?></li>
                        <?php endforeach; ?>
                    </ul>
                </article>
            <?php endforeach; ?>
            <?php foreach (array_slice($slots['hidden'], 0, 3) as $x): ?>
                <div class="kn-tp-fold is-row"><span><b><?= $e(RugWords::day((string) $x['date'], $today)) ?></b><?= $e(RugWords::span((string) $x['from'], (string) $x['to'])) ?> · <?= $x['partial'] !== [] ? 'personne pendant tout le créneau' : 'personne à l\'atelier' ?>, donc caché en ligne</span><a href="/admin/techniciens">Horaires</a></div>
            <?php endforeach; ?>
            <?php $rest = array_slice($slots['hidden'], 3); ?>
            <?php if ($slots['free'] !== []): $last = end($slots['free']); ?>
                <details class="kn-tp-fold"><summary><span><b><?= count($slots['free']) ?> créneau<?= count($slots['free']) > 1 ? 'x' : '' ?> encore libre<?= count($slots['free']) > 1 ? 's' : '' ?></b>Proposé<?= count($slots['free']) > 1 ? 's' : '' ?> en ligne jusqu'au <?= $e(RugWords::date((string) $last['date'], $today, true)) ?></span><em>Afficher</em></summary>
                    <ul class="kn-tp-foldlist"><?php foreach ($slots['free'] as $x): ?><li><span><b><?= $e(RugWords::day((string) $x['date'], $today, true)) ?></b><?= $e(RugWords::span((string) $x['from'], (string) $x['to'])) ?> · <?= $x['kind'] === 'pickup' ? 'pour reprendre' : 'pour apporter' ?></span><span class="kn-tp-who"><?= $e(implode(', ', array_map(static fn (array $w): string => explode(' ', (string) $w['name'])[0], $x['who']))) ?></span></li><?php endforeach; ?></ul></details>
            <?php endif; ?>
            <?php if ($rest !== [] || $slots['closed'] !== []): ?>
                <details class="kn-tp-fold"><summary><span><b><?= count($rest) + count($slots['closed']) ?> autre<?= count($rest) + count($slots['closed']) > 1 ? 's' : '' ?> créneau<?= count($rest) + count($slots['closed']) > 1 ? 'x' : '' ?> caché<?= count($rest) + count($slots['closed']) > 1 ? 's' : '' ?></b>Personne à l'atelier, ou jour de fermeture</span><em>Afficher</em></summary>
                    <ul class="kn-tp-foldlist"><?php foreach (array_merge($rest, $slots['closed']) as $x): ?><li><span><b><?= $e(RugWords::day((string) $x['date'], $today, true)) ?></b><?= $e(RugWords::span((string) $x['from'], (string) $x['to'])) ?> · <?= $x['closed'] ? 'fermé' : 'personne à l\'atelier' ?></span></li><?php endforeach; ?></ul></details>
            <?php endif; ?>
            <?php if ($slots['wait'] === [] && $slots['free'] === [] && $slots['hidden'] === [] && $slots['closed'] === []): ?><p class="kn-tp-none is-card">Aucun créneau à l'atelier : ajoutez-les dans Tapis → Réglages.</p><?php endif; ?>
        </section>
    </div>
<?php include __DIR__ . '/_bottom.php'; ?>
