<?php
/**
 * Vue : fiche zone (création ou édition). Un seul formulaire : nom, codes
 * postaux, déplacement (offert / supplément / non desservie), techniciens.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\TechColor;

$zone = $data['zone'];
$isNew = $zone === null;
$zoneId = $isNew ? 0 : (int) $zone['id'];
$techZoneIds = $data['zone_technician_ids'];
$mods = $data['modifiers'];
$travel = 'free';
$amount = '';
$others = [];
foreach ($mods as $m) {
    if ($m['modifier_type'] === 'refuse') {
        $travel = 'refuse';
    } elseif ($m['modifier_type'] === 'surcharge' && $m['calc_type'] === 'fixed') {
        if ($travel !== 'refuse') {
            $travel = 'surcharge';
        }
        $c = (int) $m['calc_value'];
        $amount = $c % 100 === 0 ? (string) intdiv($c, 100) : number_format($c / 100, 2, ',', '');
    } else {
        $others[] = $m;
    }
}
$count = count($data['postal_codes']);
$action = $isNew ? '/admin/zones' : '/admin/zones/' . $zoneId;
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $isNew ? 'Nouvelle zone' : $e($zone['name']) ?> — Zones — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-zf">
        <p class="kn-cf-back"><a href="/admin/zones">‹ Zones d'intervention</a></p>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error"><?= $e($data['error']) ?></p><?php endif; ?>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-sv-head">
            <div>
                <h1><?= $isNew ? 'Nouvelle zone' : $e($zone['name']) ?></h1>
                <p class="kn-cl-sub">
                    <?php if ($isNew): ?>
                        Une zone regroupe des codes postaux qui se réservent de la même façon.
                    <?php else: ?>
                        <?= $count ?> code<?= $count > 1 ? 's' : '' ?> postal<?= $count > 1 ? 'aux' : '' ?> · <?= (int) $zone['is_active'] === 1 ? 'active' : '<span class="kn-cf-warn">désactivée</span>' ?>
                    <?php endif; ?>
                </p>
            </div>
            <?php if (!$isNew): ?>
                <details class="kn-svc-menu">
                    <summary aria-label="Plus d'actions">⋯</summary>
                    <div class="kn-svc-menu-pop">
                        <button type="submit" form="zf-delete" class="is-danger">Supprimer la zone…</button>
                    </div>
                </details>
            <?php endif; ?>
        </header>

        <form method="post" action="<?= $action ?>" id="zf-form">
            <?= $data['csrf'] ?>
            <div class="kn-cf-grid">
                <div class="kn-cf-side">
                    <section class="kn-cf-card" aria-labelledby="t-codes">
                        <h2 id="t-codes">Nom et codes postaux</h2>
                        <div class="kn-field">
                            <label for="name">Nom de la zone</label>
                            <input type="text" id="name" name="name" value="<?= $e($zone['name'] ?? '') ?>" required placeholder="Province de Liège">
                        </div>
                        <div class="kn-field">
                            <label for="postal_codes">Codes postaux couverts</label>
                            <textarea id="postal_codes" name="postal_codes" rows="6" placeholder="4000, 4020, 4600&#10;ou une plage : 4000-4999"><?= $e(implode(', ', $data['postal_codes'])) ?></textarea>
                            <span class="kn-cf-hint">Séparés par des virgules ou un par ligne. Une plage comme <b>4000-4999</b> ajoute tous les codes postaux belges entre les deux.</span>
                        </div>
                        <?php if ($data['postal_preview'] !== []): ?>
                            <div class="kn-team-tags">
                                <?php foreach ($data['postal_preview'] as $p): ?><span><?= $e($p['code']) ?><?= $p['name'] !== null ? ' ' . $e($p['name']) : '' ?></span><?php endforeach; ?>
                                <?php if ($count > count($data['postal_preview'])): ?><span class="is-more">+ <?= $count - count($data['postal_preview']) ?> autres</span><?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="kn-cf-card" aria-labelledby="t-travel">
                        <h2 id="t-travel">Déplacement</h2>
                        <div class="kn-zf-travel">
                            <label class="kn-sv-place-card"><input type="radio" name="travel" value="free"<?= $travel === 'free' ? ' checked' : '' ?>><span><b>Offert</b><small>Le client paie seulement les services.</small></span></label>
                            <label class="kn-sv-place-card"><input type="radio" name="travel" value="surcharge"<?= $travel === 'surcharge' ? ' checked' : '' ?>><span><b>Avec supplément</b><small>Ajouté au total de la réservation.</small>
                                <span class="kn-sv-money kn-zf-amount"><input type="text" name="travel_amount" inputmode="decimal" value="<?= $e($amount) ?>" placeholder="15" aria-label="Montant du supplément"> €</span></span></label>
                            <label class="kn-sv-place-card"><input type="radio" name="travel" value="refuse"<?= $travel === 'refuse' ? ' checked' : '' ?>><span><b>Non desservie</b><small>Pas de réservation à domicile : le client voit vos coordonnées pour un devis.</small></span></label>
                        </div>
                        <?php if ($others !== []): ?>
                            <p class="kn-cf-hint">Autres règles déjà en place (gardées telles quelles) :</p>
                            <ul class="kn-tf-off-list is-past">
                                <?php foreach ($others as $m): ?>
                                    <li>
                                        <span><?= $m['modifier_type'] === 'discount' ? 'Remise' : 'Supplément' ?>
                                            <?= $m['calc_type'] === 'percent' ? $e(number_format(((int) $m['calc_value']) / 100, 0, ',', ' ')) . ' %' : $e(number_format(((int) $m['calc_value']) / 100, 2, ',', ' ')) . ' €' ?>
                                            <?= ($m['label'] ?? '') !== '' ? '· ' . $e($m['label']) : '' ?></span>
                                        <button type="submit" form="zf-mod-<?= (int) $m['id'] ?>" class="kn-sv-mini is-danger">Retirer</button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                </div>

                <div class="kn-cf-side">
                    <section class="kn-cf-card" aria-labelledby="t-techs">
                        <h2 id="t-techs">Techniciens qui y vont</h2>
                        <?php if ($data['technicians'] === []): ?>
                            <p class="kn-muted">Aucun technicien actif. <a href="/admin/techniciens/nouveau">En ajouter un</a>.</p>
                        <?php else: ?>
                            <div class="kn-sv-skills">
                                <?php foreach ($data['technicians'] as $t): $c = TechColor::of((int) $t['id']); ?>
                                    <label class="kn-sv-chip"><input type="checkbox" name="technicians[]" value="<?= (int) $t['id'] ?>"<?= in_array((int) $t['id'], $techZoneIds, true) ? ' checked' : '' ?>>
                                        <span class="kn-team-dot" style="background:<?= $c['fg'] ?>"></span><?= $e(trim($t['first_name'] . ' ' . $t['last_name'])) ?></label>
                                <?php endforeach; ?>
                            </div>
                            <p class="kn-cf-hint">Sans technicien, aucun créneau à domicile n'est proposé dans cette zone.</p>
                        <?php endif; ?>
                    </section>

                    <?php if (!$isNew): ?>
                        <section class="kn-cf-card" aria-labelledby="t-adv">
                            <h2 id="t-adv">Statut</h2>
                            <label class="kn-tf-active">
                                <input type="checkbox" name="is_active" value="1"<?= (int) $zone['is_active'] === 1 ? ' checked' : '' ?>>
                                <span><b>Zone active</b><small>Décochez pour la mettre en pause sans perdre ses codes postaux.</small></span>
                            </label>
                            <details class="kn-tf-adv">
                                <summary>Ordre d'évaluation (avancé)</summary>
                                <div class="kn-field">
                                    <label for="priority">Priorité</label>
                                    <input type="number" id="priority" name="priority" value="<?= (int) ($zone['priority'] ?? 100) ?>" class="kn-tf-num">
                                    <span class="kn-cf-hint">Utile seulement si un code postal est dans deux zones : la plus petite valeur passe d'abord. Les suppléments des deux zones s'additionnent.</span>
                                </div>
                            </details>
                        </section>
                    <?php endif; ?>
                </div>
            </div>

            <div class="kn-set-save kn-sv-save">
                <span class="kn-sv-dirty" id="zf-dirty" hidden>● Modifications non enregistrées</span>
                <a class="kn-btn kn-btn-ghost" href="<?= $isNew ? '/admin/zones' : '/admin/zones/' . $zoneId ?>" id="zf-cancel"<?= $isNew ? '' : ' hidden' ?>>Annuler</a>
                <button type="submit" class="kn-btn kn-btn-primary"><?= $isNew ? 'Créer la zone' : 'Enregistrer' ?></button>
            </div>
        </form>

        <?php if (!$isNew): ?>
            <?php foreach ($others as $m): ?>
                <form method="post" action="/admin/zones/<?= $zoneId ?>/regle/<?= (int) $m['id'] ?>/supprimer" id="zf-mod-<?= (int) $m['id'] ?>" hidden onsubmit="return confirm('Retirer cette règle ?');"><?= $data['csrf'] ?></form>
            <?php endforeach; ?>
            <form method="post" action="/admin/zones/<?= $zoneId ?>/supprimer" id="zf-delete" hidden
                  onsubmit="return confirm('Supprimer cette zone ? Ses codes postaux ne seront plus desservis, sauf s\'ils sont dans une autre zone.');"><?= $data['csrf'] ?></form>
        <?php endif; ?>
    </main>
    <script>
    (function () {
        var form = document.getElementById("zf-form");
        var dirty = false;
        function mark() {
            if (dirty) return;
            dirty = true;
            document.getElementById("zf-dirty").hidden = false;
            document.getElementById("zf-cancel").hidden = false;
        }
        form.addEventListener("input", mark);
        form.addEventListener("change", mark);
        form.addEventListener("submit", function () { dirty = false; });
        window.addEventListener("beforeunload", function (ev) { if (dirty) { ev.preventDefault(); ev.returnValue = ""; } });
        var amount = form.querySelector("[name=travel_amount]");
        amount.addEventListener("focus", function () { form.querySelector("[name=travel][value=surcharge]").checked = true; });
    })();
    </script>
</body>
</html>
