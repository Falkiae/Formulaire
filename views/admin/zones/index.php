<?php
/**
 * Vue : zones d'intervention — une carte par zone (codes postaux,
 * déplacement, techniciens) et un test « que voit un client de 4600 ? ».
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$euro = static fn (int $cents): string => (abs($cents % 100) === 0 ? (string) intdiv($cents, 100) : number_format($cents / 100, 2, ',', ' ')) . ' €';
$travel = static function (array $mods) use ($euro): array {
    $bits = [];
    $refused = false;
    foreach ($mods as $m) {
        if ($m['modifier_type'] === 'refuse') {
            $refused = true;
        } elseif ($m['modifier_type'] === 'surcharge') {
            $bits[] = 'supplément déplacement ' . ($m['calc_type'] === 'percent' ? number_format(((int) $m['calc_value']) / 100, 0, ',', ' ') . ' %' : $euro((int) $m['calc_value']));
        } elseif ($m['modifier_type'] === 'discount') {
            $bits[] = 'remise ' . ($m['calc_type'] === 'percent' ? number_format(((int) $m['calc_value']) / 100, 0, ',', ' ') . ' %' : $euro((int) $m['calc_value']));
        }
    }

    return ['refused' => $refused, 'text' => $refused ? 'non desservie' : ($bits === [] ? 'déplacement offert' : implode(' · ', $bits))];
};
$names = static fn (array $techs): string => implode(', ', array_map(static fn (array $t): string => \Keepnew\Support\TechColor::shortName((string) $t['first_name'], (string) $t['last_name']), $techs));
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Zones d'intervention — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-zn">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Zones d'intervention</h1>
                <p class="kn-cl-sub">Les codes postaux où vous vous déplacez, à quel prix, et avec quels techniciens.</p>
            </div>
            <a class="kn-btn kn-btn-primary" href="/admin/zones/nouvelle">+ Nouvelle zone</a>
        </header>

        <div class="kn-zn-grid">
            <ul class="kn-zn-list">
                <?php foreach ($data['zones'] as $z):
                    $id = (int) $z['id'];
                    $on = (int) $z['is_active'] === 1;
                    $count = (int) $z['postal_count'];
                    $techs = $z['technicians'];
                    $tr = $travel($z['modifiers']);
                    if (!$on) {
                        $state = ['Désactivée', 'muted'];
                    } elseif ($count === 0) {
                        $state = ['Aucun code postal', 'warn'];
                    } elseif ($tr['refused']) {
                        $state = ['Non desservie', 'muted'];
                    } elseif (count($techs) === 0) {
                        $state = ['Aucun technicien', 'warn'];
                    } elseif (count($techs) === 1) {
                        $state = ['1 technicien seulement', 'warn'];
                    } else {
                        $state = ['Active', 'ok'];
                    }
                    ?>
                    <li>
                        <a class="kn-zn-card<?= $on ? '' : ' is-off' ?>" href="/admin/zones/<?= $id ?>">
                            <span class="kn-zn-top">
                                <b><?= $e($z['name']) ?></b>
                                <span class="kn-team-status is-<?= $state[1] ?>"><?= $e($state[0]) ?></span>
                            </span>
                            <span class="kn-team-line">
                                <?= $count ?> code<?= $count > 1 ? 's' : '' ?> postal<?= $count > 1 ? 'aux' : '' ?> · <?= $e($tr['text']) ?> · <?= count($techs) ?> technicien<?= count($techs) > 1 ? 's' : '' ?>
                            </span>
                            <?php if ($z['preview'] !== []): ?>
                                <span class="kn-team-tags">
                                    <?php foreach ($z['preview'] as $p): ?><span><?= $e($p['code']) ?><?= $p['name'] !== null ? ' ' . $e($p['name']) : '' ?></span><?php endforeach; ?>
                                    <?php if ($count > count($z['preview'])): ?><span class="is-more">+ <?= $count - count($z['preview']) ?> autres</span><?php endif; ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($techs !== []): ?><span class="kn-team-line">Techniciens : <?= $e($names($techs)) ?></span><?php endif; ?>
                        </a>
                    </li>
                <?php endforeach; ?>
                <?php if ($data['zones'] === []): ?>
                    <li class="kn-set-card kn-team-empty">
                        <h2>Aucune zone</h2>
                        <p class="kn-muted">Sans zone, aucun client ne peut réserver à domicile. Commencez par votre région principale.</p>
                    </li>
                <?php endif; ?>
            </ul>

            <aside class="kn-cf-card kn-zn-test" aria-labelledby="t-test">
                <h2 id="t-test">Tester un code postal</h2>
                <p class="kn-cf-hint">Voyez ce que verra un client qui tape ce code postal dans le formulaire.</p>
                <form method="get" action="/admin/zones" class="kn-zn-test-form">
                    <input type="text" name="cp" value="<?= $e($data['test']) ?>" inputmode="numeric" maxlength="4" pattern="\d{4}" placeholder="4600" aria-label="Code postal à tester" required>
                    <button type="submit" class="kn-btn kn-btn-ghost">Tester</button>
                </form>
                <?php if ($data['test'] !== ''): ?>
                    <?php
                    $tz = $data['test_zones'];
                    $place = $data['test'] . ($data['test_place'] !== null ? ' ' . $data['test_place'] : '');
                    $mods = [];
                    $techs = [];
                    foreach ($tz as $z) {
                        array_push($mods, ...$z['modifiers']);
                        foreach ($z['technicians'] as $t) {
                            $techs[$t['first_name'] . ' ' . $t['last_name']] = $t;
                        }
                    }
                    $tr = $travel($mods);
                    ?>
                    <?php if ($tz === [] || $tr['refused']): ?>
                        <div class="kn-zn-result is-no">
                            <b><?= $e($place) ?> : pas de déplacement à domicile</b>
                            <span>Le client voit « Nous ne venons pas encore à cette adresse », avec votre téléphone et votre e-mail pour un devis. Il peut toujours choisir l'atelier.</span>
                        </div>
                    <?php else: ?>
                        <div class="kn-zn-result is-yes">
                            <b><?= $e($place) ?> : desservi</b>
                            <span>Zone<?= count($tz) > 1 ? 's' : '' ?> : <?= $e(implode(', ', array_column($tz, 'name'))) ?></span>
                            <span><?= $e(ucfirst($tr['text'])) ?></span>
                            <span><?= $techs === [] ? '⚠ Aucun technicien ne couvre ce code postal : aucun créneau ne sera proposé.' : 'Techniciens : ' . $e($names(array_values($techs))) ?></span>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
                <p class="kn-cf-hint kn-zn-foot">Hors de toutes les zones, le client ne peut pas réserver à domicile : il voit vos coordonnées pour demander un devis, et peut choisir l'atelier.</p>
            </aside>
        </div>
    </main>
</body>
</html>
