<?php
/**
 * Vue : modifier un service — une seule page en quatre parties (Description,
 * Tailles et prix, Options, Lieu et équipe) et un seul bouton Enregistrer.
 *
 * Les prix sont saisis TVA comprise et convertis en HT à l'enregistrement.
 * Les tailles montrent leur prix FINAL au lieu principal ; le contrôleur en
 * déduit l'écart que le moteur de prix applique dans chaque lieu.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Money;

$s = $data['service'];
$sid = (int) $s['id'];
$vat = (int) $data['vat_rate_bp'];
$money = static function (int $htCents) use ($vat): string {
    $c = Money::addVat($htCents, $vat);
    $r = (int) round($c / 100);

    return abs($c - $r * 100) <= 1 ? (string) $r : number_format($c / 100, 2, ',', '');
};
$modes = [];
foreach ($data['modes'] as $m) {
    $modes[(string) $m['mode']] = $m;
}
$startPrice = static fn (string $mode): int => isset($modes[$mode]) && $modes[$mode]['price_cents'] !== null ? (int) $modes[$mode]['price_cents'] : (int) $s['base_price_cents'];
$startDur = static fn (string $mode): int => isset($modes[$mode]) && $modes[$mode]['active_duration_min'] !== null ? (int) $modes[$mode]['active_duration_min'] : (int) $s['base_duration_min'];
$main = isset($modes['onsite']) || !isset($modes['workshop']) ? 'onsite' : 'workshop';
$mainPrice = $startPrice($main);
$mainDur = $startDur($main);
$catName = '';
foreach ($data['categories'] as $c) {
    if ((int) $c['id'] === (int) $s['category_id']) {
        $catName = (string) $c['name'];
    }
}
$shop = $data['workshop_name'] !== '' ? $data['workshop_name'] : 'l\'atelier';
$shopLabel = stripos($shop, 'atelier') === 0 ? 'À l\'' . mb_strtolower(mb_substr($shop, 0, 1)) . mb_substr($shop, 1) : 'À l\'atelier de ' . $shop;
$on = (int) $s['is_active'] === 1;
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($s['name']) ?> — Services — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-sv">
        <p class="kn-cf-back"><a href="/admin/catalogue?categorie=<?= (int) $s['category_id'] ?>">‹ Services</a></p>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error"><?= $e($data['error']) ?></p><?php endif; ?>

        <header class="kn-sv-head">
            <div>
                <h1><?= $e($s['name']) ?></h1>
                <p class="kn-cl-sub">Catégorie <?= $e($catName) ?> · <?= $on ? 'réservable en ligne' : '<span class="kn-cf-warn">masqué du formulaire</span>' ?></p>
            </div>
            <?php if ($data['booking_url'] !== '' && $on): ?>
                <a class="kn-cf-link" href="<?= $e($data['booking_url']) ?>" target="_blank" rel="noopener">Voir dans le formulaire ↗</a>
            <?php endif; ?>
        </header>

        <nav class="kn-sv-nav" aria-label="Parties de la fiche">
            <a href="#description">Description</a>
            <a href="#tailles">Tailles et prix</a>
            <a href="#options">Options</a>
            <a href="#lieu">Lieu et équipe</a>
        </nav>

        <form method="post" action="/admin/catalogue/service/<?= $sid ?>" enctype="multipart/form-data" id="sv-form">
            <?= $data['csrf'] ?>

            <section class="kn-set-card kn-sv-card" id="description" aria-labelledby="t-desc">
                <h2 id="t-desc">Description</h2>
                <div class="kn-sv-desc">
                    <div class="kn-sv-desc-fields">
                        <div class="kn-field">
                            <label for="name">Nom affiché au client</label>
                            <input type="text" id="name" name="name" value="<?= $e($s['name']) ?>" required maxlength="160">
                        </div>
                        <div class="kn-grid kn-grid-2">
                            <div class="kn-field">
                                <label for="category_id">Catégorie</label>
                                <select id="category_id" name="category_id" required>
                                    <?php foreach ($data['categories'] as $c): ?>
                                        <option value="<?= (int) $c['id'] ?>"<?= (int) $s['category_id'] === (int) $c['id'] ? ' selected' : '' ?>><?= $e($c['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="kn-field">
                                <label for="badge_label">Pastille de mise en avant</label>
                                <input type="text" id="badge_label" name="badge_label" list="badge-presets" maxlength="40" value="<?= $e($s['badge_label'] ?? '') ?>" placeholder="Aucune">
                                <datalist id="badge-presets">
                                    <option value="Plus demandé"><option value="Le plus complet"><option value="Meilleur rapport qualité-prix"><option value="Nouveau">
                                </datalist>
                            </div>
                        </div>
                        <div class="kn-field">
                            <label for="short_description">Phrase d'accroche</label>
                            <input type="text" id="short_description" name="short_description" value="<?= $e($s['short_description'] ?? '') ?>" maxlength="255" placeholder="Tissu, cuir, microfibre, velours">
                            <small class="kn-cf-hint">Une ligne sous le nom, sur la carte du formulaire.</small>
                        </div>
                        <div class="kn-field">
                            <label for="description">Ce qui est compris</label>
                            <textarea id="description" name="description" rows="4" placeholder="Aspiration en profondeur, détachage, injection-extraction, désodorisation."><?= $e($s['description'] ?? '') ?></textarea>
                        </div>
                        <div class="kn-field">
                            <label for="prep_tips">Conseils de préparation pour le client</label>
                            <textarea id="prep_tips" name="prep_tips" rows="3" placeholder="Dégagez le canapé : coussins, plaids et petits objets.&#10;Une prise électrique à quelques mètres.&#10;Prévoyez 4 à 6 h de séchage avant de vous y asseoir."><?= $e($s['prep_tips'] ?? '') ?></textarea>
                            <small class="kn-cf-hint">Un conseil par ligne. Ils apparaissent dans l'e-mail de confirmation, dans le rappel et sur la page « Mon rendez-vous » du client.</small>
                        </div>
                    </div>
                    <div class="kn-sv-photo">
                        <span class="kn-sv-photo-label">Photo</span>
                        <div class="kn-sv-photo-box">
                            <?php if (($s['image_path'] ?? '') !== ''): ?>
                                <img src="/uploads/<?= $e($s['image_path']) ?>" alt="Photo actuelle du service" id="sv-photo-img">
                            <?php else: ?>
                                <span id="sv-photo-img" class="kn-sv-photo-empty">Pas de photo</span>
                            <?php endif; ?>
                        </div>
                        <label class="kn-btn kn-btn-ghost kn-btn-sm kn-sv-photo-btn">
                            <?= ($s['image_path'] ?? '') !== '' ? 'Changer la photo' : 'Ajouter une photo' ?>
                            <input type="file" name="image" accept="image/jpeg,image/png,image/webp" class="kn-visually-hidden" id="sv-photo-input">
                        </label>
                        <?php if (($s['image_path'] ?? '') !== ''): ?>
                            <label class="kn-check kn-sv-photo-rm"><input type="checkbox" name="remove_image" value="1"> Retirer la photo</label>
                        <?php endif; ?>
                        <small class="kn-cf-hint">JPEG, PNG ou WebP. Recadrée automatiquement.</small>
                    </div>
                </div>
            </section>

            <section class="kn-set-card kn-sv-card" id="tailles" aria-labelledby="t-sizes">
                <h2 id="t-sizes">Tailles et prix</h2>
                <p class="kn-cf-hint">
                    Prix TVA comprise.
                    <?php if (isset($modes['onsite'], $modes['workshop'])): ?>
                        Les prix ci-dessous sont ceux <b>à domicile</b> ; à l'atelier, chaque taille garde le même écart avec le prix de départ de l'atelier (voir « Lieu et équipe »).
                    <?php endif; ?>
                </p>

                <div class="kn-sv-booking">
                    <span>Réservation</span>
                    <?php foreach (['instant' => 'Le client choisit sa date et réserve', 'request' => 'Sur devis : le client envoie une demande'] + ($s['booking_mode'] === 'hybrid' ? ['hybrid' => 'Réservation, devis au-delà d\'un montant'] : []) as $k => $label): ?>
                        <label class="kn-sv-radio"><input type="radio" name="booking_mode" value="<?= $e($k) ?>"<?= $s['booking_mode'] === $k ? ' checked' : '' ?>> <?= $e($label) ?></label>
                    <?php endforeach; ?>
                </div>

                <div class="kn-sv-start">
                    <label for="price_<?= $main ?>">Prix de départ<?= isset($modes['onsite'], $modes['workshop']) ? ' à domicile' : '' ?></label>
                    <span class="kn-sv-money"><input type="text" id="price_<?= $main ?>" name="price_<?= $main ?>" inputmode="decimal" value="<?= $e($money($mainPrice)) ?>" data-kn-start-price> €</span>
                    <label for="duration_<?= $main ?>">Durée</label>
                    <span class="kn-sv-money"><input type="number" id="duration_<?= $main ?>" name="duration_<?= $main ?>" min="0" step="5" value="<?= $mainDur ?>" data-kn-start-dur> min</span>
                    <small class="kn-cf-hint">Sans taille, c'est le prix du service. Avec des tailles, c'est la référence.</small>
                </div>

                <div class="kn-sv-sizes" role="table" aria-label="Tailles">
                    <div class="kn-sv-size kn-jl-th" role="row">
                        <span role="columnheader"><span class="kn-visually-hidden">Ordre</span></span>
                        <span role="columnheader">Par défaut</span>
                        <span role="columnheader">Taille</span>
                        <span role="columnheader">Prix TVAC</span>
                        <span role="columnheader">Durée</span>
                        <span role="columnheader"><span class="kn-visually-hidden">Actions</span></span>
                    </div>
                    <div id="sv-sizes">
                        <?php foreach ($data['variants'] as $i => $v): ?>
                            <?php
                            $vid = (int) $v['id'];
                            $price = $v['price_override_cents'] !== null ? (int) $v['price_override_cents'] : $mainPrice + (int) $v['price_delta_cents'];
                            $vdur = $v['duration_override_min'] !== null ? (int) $v['duration_override_min'] : $mainDur + (int) $v['duration_delta_min'];
                            $k = 'v' . $vid;
                            $hidden = (int) $v['is_active'] !== 1;
                            ?>
                            <div class="kn-sv-size<?= $hidden ? ' is-hidden' : '' ?>" role="row">
                                <input type="hidden" name="sizes[<?= $k ?>][id]" value="<?= $vid ?>">
                                <button type="button" class="kn-sv-grip" data-kn-grip aria-label="Déplacer « <?= $e($v['label']) ?> » (flèches haut et bas)" title="Glisser pour changer l'ordre">⠿</button>
                                <span role="cell"><input type="radio" name="size_default" value="<?= $k ?>"<?= (int) $v['is_default'] === 1 ? ' checked' : '' ?> aria-label="Taille proposée par défaut : <?= $e($v['label']) ?>"></span>
                                <span role="cell"><input type="text" name="sizes[<?= $k ?>][label]" value="<?= $e($v['label']) ?>" aria-label="Nom de la taille" required></span>
                                <span role="cell" class="kn-sv-money"><input type="text" name="sizes[<?= $k ?>][price]" value="<?= $e($money($price)) ?>" inputmode="decimal" aria-label="Prix TVAC"> €</span>
                                <span role="cell" class="kn-sv-money"><input type="number" name="sizes[<?= $k ?>][duration]" value="<?= $vdur ?>" min="0" step="5" aria-label="Durée en minutes"> min</span>
                                <span role="cell" class="kn-sv-size-act">
                                    <label class="kn-sv-mini" title="Masquer cette taille du formulaire sans la supprimer"><input type="checkbox" name="sizes[<?= $k ?>][hidden]" value="1"<?= $hidden ? ' checked' : '' ?>> Masquée</label>
                                    <label class="kn-sv-mini is-danger"><input type="checkbox" name="sizes[<?= $k ?>][remove]" value="1" data-kn-remove> Retirer</label>
                                </span>
                                <div class="kn-sv-size-more">
                                    <input type="text" name="sizes[<?= $k ?>][description]" value="<?= $e($v['description'] ?? '') ?>" maxlength="255" aria-label="Description de la taille « <?= $e($v['label']) ?> »" placeholder="Description (facultatif)">
                                    <span class="kn-sv-size-photo">
                                        <?php if (($v['image_path'] ?? '') !== ''): ?>
                                            <img src="/uploads/<?= $e($v['image_path']) ?>" alt="">
                                        <?php endif; ?>
                                        <label class="kn-sv-mini kn-sv-photo-btn"><?= ($v['image_path'] ?? '') !== '' ? 'Changer la photo' : '+ Photo' ?><input type="file" name="size_image_<?= $k ?>" accept="image/jpeg,image/png,image/webp" class="kn-visually-hidden" data-kn-size-photo></label>
                                        <?php if (($v['image_path'] ?? '') !== ''): ?>
                                            <label class="kn-sv-mini"><input type="checkbox" name="sizes[<?= $k ?>][remove_image]" value="1"> Retirer la photo</label>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <template id="sv-size-tpl">
                        <div class="kn-sv-size is-new" role="row">
                            <button type="button" class="kn-sv-grip" data-kn-grip aria-label="Déplacer cette taille (flèches haut et bas)" title="Glisser pour changer l'ordre">⠿</button>
                            <span role="cell"><input type="radio" name="size_default" value="__K__" aria-label="Taille proposée par défaut"></span>
                            <span role="cell"><input type="text" name="sizes[__K__][label]" aria-label="Nom de la taille" placeholder="Ex. Canapé 4 à 5 places"></span>
                            <span role="cell" class="kn-sv-money"><input type="text" name="sizes[__K__][price]" inputmode="decimal" aria-label="Prix TVAC"> €</span>
                            <span role="cell" class="kn-sv-money"><input type="number" name="sizes[__K__][duration]" min="0" step="5" aria-label="Durée en minutes"> min</span>
                            <span role="cell" class="kn-sv-size-act"><button type="button" class="kn-sv-mini is-danger" data-kn-drop>Retirer</button></span>
                            <div class="kn-sv-size-more">
                                <input type="text" name="sizes[__K__][description]" maxlength="255" aria-label="Description de la taille" placeholder="Description (facultatif)">
                                <span class="kn-sv-size-photo">
                                    <label class="kn-sv-mini kn-sv-photo-btn">+ Photo<input type="file" name="size_image___K__" accept="image/jpeg,image/png,image/webp" class="kn-visually-hidden" data-kn-size-photo></label>
                                </span>
                            </div>
                        </div>
                    </template>
                    <p class="kn-cf-hint kn-sv-order-hint">Glissez la poignée ⠿ pour changer l'ordre dans le formulaire client, puis enregistrez.</p>
                    <p class="kn-visually-hidden" id="sv-order-status" role="status" aria-live="polite"></p>
                    <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" id="sv-add-size">+ Ajouter une taille</button>
                </div>
            </section>

            <section class="kn-set-card kn-sv-card" id="options" aria-labelledby="t-opt">
                <h2 id="t-opt">Options proposées</h2>
                <p class="kn-cf-hint">Cochez les options que le client peut ajouter à ce service. Laissez le prix vide pour garder le prix habituel de l'option.</p>
                <?php if ($data['extras'] === []): ?>
                    <p class="kn-muted">Aucune option active pour l'instant. <a href="/admin/extras">Créer ou activer une option</a>.</p>
                <?php else: ?>
                    <ul class="kn-sv-opts">
                        <?php foreach ($data['extras'] as $x): ?>
                            <?php
                            $xid = (int) $x['id'];
                            $raw = $data['attached_raw'][$xid] ?? null;
                            $checked = $raw !== null && (int) $raw['is_active'] === 1;
                            $defPrice = (int) $x['default_price_cents'];
                            ?>
                            <li class="kn-sv-opt<?= $checked ? ' is-on' : '' ?><?= (int) $x['is_active'] !== 1 ? ' is-retired' : '' ?>">
                                <input type="hidden" name="extras[<?= $xid ?>][present]" value="1">
                                <label class="kn-sv-opt-main">
                                    <input type="checkbox" name="extras[<?= $xid ?>][on]" value="1"<?= $checked ? ' checked' : '' ?>>
                                    <span>
                                        <b><?= $e($x['label']) ?></b>
                                        <small>Habituellement + <?= $e($money($defPrice)) ?> €<?= (int) $x['default_duration_min'] > 0 ? ' · + ' . (int) $x['default_duration_min'] . ' min' : '' ?></small>
                                    </span>
                                </label>
                                <span class="kn-sv-money kn-sv-opt-price">+ <input type="text" name="extras[<?= $xid ?>][price]" inputmode="decimal" value="<?= $raw !== null && $raw['price_cents'] !== null ? $e($money((int) $raw['price_cents'])) : '' ?>" placeholder="<?= $e($money($defPrice)) ?>" aria-label="Prix pour ce service, TVAC"> €</span>
                                <span class="kn-sv-money kn-sv-opt-dur">+ <input type="number" name="extras[<?= $xid ?>][duration]" min="0" step="5" value="<?= $raw !== null && $raw['duration_min'] !== null ? (int) $raw['duration_min'] : '' ?>" placeholder="<?= (int) $x['default_duration_min'] ?>" aria-label="Durée ajoutée en minutes"> min</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="kn-cf-hint"><a href="/admin/extras">Gérer la liste des options</a></p>
                <?php endif; ?>
            </section>

            <section class="kn-set-card kn-sv-card" id="lieu" aria-labelledby="t-lieu">
                <h2 id="t-lieu">Lieu et équipe</h2>
                <fieldset class="kn-sv-fs">
                    <legend>Où se fait ce service ?</legend>
                    <div class="kn-sv-places">
                        <label class="kn-sv-place-card">
                            <input type="checkbox" name="mode_onsite" value="1"<?= isset($modes['onsite']) ? ' checked' : '' ?> data-kn-mode="onsite">
                            <span><b>Chez le client</b><small>Le technicien se déplace.</small></span>
                        </label>
                        <label class="kn-sv-place-card">
                            <input type="checkbox" name="mode_workshop" value="1"<?= isset($modes['workshop']) ? ' checked' : '' ?> data-kn-mode="workshop">
                            <span><b><?= $e($shopLabel) ?></b><small>Le client dépose et reprend.</small></span>
                        </label>
                    </div>
                    <?php if ($main === 'onsite'): ?>
                        <div class="kn-sv-shop" data-kn-shop<?= isset($modes['workshop']) ? '' : ' hidden' ?>>
                            <p class="kn-cf-hint">À l'atelier, le prix de départ peut être différent (pas de déplacement).</p>
                            <div class="kn-sv-start">
                                <label for="price_workshop">Prix de départ à l'atelier</label>
                                <span class="kn-sv-money"><input type="text" id="price_workshop" name="price_workshop" inputmode="decimal" value="<?= $e($money($startPrice('workshop'))) ?>"> €</span>
                                <label for="duration_workshop">Durée de travail</label>
                                <span class="kn-sv-money"><input type="number" id="duration_workshop" name="duration_workshop" min="0" step="5" value="<?= $startDur('workshop') ?>"> min</span>
                                <label for="occupancy_workshop">Poste occupé (séchage compris)</label>
                                <span class="kn-sv-money"><input type="number" id="occupancy_workshop" name="occupancy_workshop" min="0" step="15" value="<?= isset($modes['workshop']) && $modes['workshop']['occupancy_duration_min'] !== null ? (int) $modes['workshop']['occupancy_duration_min'] : '' ?>"> min</span>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="kn-sv-shop">
                            <div class="kn-sv-start">
                                <label for="occupancy_workshop">Poste occupé à l'atelier (séchage compris)</label>
                                <span class="kn-sv-money"><input type="number" id="occupancy_workshop" name="occupancy_workshop" min="0" step="15" value="<?= isset($modes['workshop']) && $modes['workshop']['occupancy_duration_min'] !== null ? (int) $modes['workshop']['occupancy_duration_min'] : '' ?>"> min</span>
                            </div>
                            <p class="kn-cf-hint">Pour proposer aussi ce service à domicile, cochez « Chez le client » puis enregistrez : son prix de départ apparaîtra dans « Tailles et prix ».</p>
                        </div>
                    <?php endif; ?>
                    <?php if ($data['utilities'] !== null): ?>
                        <?php $needs = (int) ($s['needs_utilities'] ?? 0) === 1; ?>
                        <div class="kn-util-set" data-kn-util<?= isset($modes['onsite']) ? '' : ' hidden' ?>>
                            <input type="hidden" name="utilities_shown" value="1">
                            <label class="kn-util-set-head">
                                <span class="kn-util-icos"><?= \Keepnew\Tech\Ui::icon('drop', 18) ?><?= \Keepnew\Tech\Ui::icon('plug', 18) ?></span>
                                <span><b>À domicile, le client doit fournir l'eau et l'électricité</b><small>La question est posée avant l'ajout au panier. « Non » propose l'atelier.</small></span>
                                <input type="checkbox" class="kn-util-switch" role="switch" name="needs_utilities" value="1"<?= $needs ? ' checked' : '' ?>>
                            </label>
                            <div class="kn-util-texts" data-kn-util-texts<?= $needs ? '' : ' hidden' ?>>
                                <p><b>Textes montrés au client</b><small>Communs à tous les services qui posent la question</small></p>
                                <?php foreach (['question' => 'La question', 'help' => 'L\'explication', 'no' => 'Si le client répond non', 'prep' => 'À prévoir (fiche, confirmation, rappel)'] as $uk => $ul): ?>
                                    <div class="kn-field">
                                        <label for="util_<?= $uk ?>"><?= $e($ul) ?></label>
                                        <?php if (in_array($uk, ['help', 'no'], true)): ?>
                                            <textarea id="util_<?= $uk ?>" name="utilities[<?= $uk ?>]" rows="2" maxlength="400"><?= $e($data['utilities'][$uk]) ?></textarea>
                                        <?php else: ?>
                                            <input type="text" id="util_<?= $uk ?>" name="utilities[<?= $uk ?>]" maxlength="400" value="<?= $e($data['utilities'][$uk]) ?>">
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </fieldset>

                <fieldset class="kn-sv-fs">
                    <legend>Compétence requise</legend>
                    <div class="kn-sv-skills">
                        <?php foreach ($data['skills'] as $sk): ?>
                            <label class="kn-sv-chip"><input type="checkbox" name="skills[]" value="<?= (int) $sk['id'] ?>"<?= in_array((int) $sk['id'], $data['skill_ids'], true) ? ' checked' : '' ?>> <?= $e($sk['label']) ?></label>
                        <?php endforeach; ?>
                    </div>
                    <small class="kn-cf-hint">Seuls les techniciens qui ont cette compétence reçoivent ce service. Sans compétence cochée, tous les techniciens peuvent le faire.</small>
                </fieldset>

                <fieldset class="kn-sv-fs">
                    <legend>Visibilité</legend>
                    <label class="kn-sv-chip is-wide"><input type="checkbox" name="is_active" value="1"<?= $on ? ' checked' : '' ?>> En ligne : les clients peuvent réserver ce service</label>
                </fieldset>
            </section>

            <div class="kn-set-save kn-sv-save">
                <span class="kn-sv-dirty" id="sv-dirty" hidden>● Modifications non enregistrées</span>
                <a class="kn-btn kn-btn-ghost" href="/admin/catalogue/service/<?= $sid ?>" id="sv-cancel" hidden>Annuler</a>
                <button type="submit" class="kn-btn kn-btn-primary">Enregistrer</button>
            </div>
        </form>

        <details class="kn-sv-danger">
            <summary>Dupliquer ou supprimer ce service</summary>
            <div>
                <form method="post" action="/admin/catalogue/service/<?= $sid ?>/dupliquer">
                    <?= $data['csrf'] ?>
                    <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Dupliquer</button>
                </form>
                <form method="post" action="/admin/catalogue/service/<?= $sid ?>/supprimer" onsubmit="return confirm('Supprimer ce service ? S\'il a déjà été commandé, il sera seulement masqué.');">
                    <?= $data['csrf'] ?>
                    <button type="submit" class="kn-btn kn-btn-danger kn-btn-sm">Supprimer</button>
                </form>
            </div>
        </details>
    </main>

    <script>
    (function () {
        var form = document.getElementById("sv-form");
        var dirty = false;
        function markDirty() {
            if (dirty) return;
            dirty = true;
            document.getElementById("sv-dirty").hidden = false;
            document.getElementById("sv-cancel").hidden = false;
        }
        form.addEventListener("input", markDirty);
        form.addEventListener("change", markDirty);
        form.addEventListener("submit", function () { dirty = false; });
        // Eau et électricité : seulement pour un service fait chez le client.
        var util = form.querySelector("[data-kn-util]");
        if (util) {
            form.elements.mode_onsite.addEventListener("change", function () { util.hidden = !this.checked; });
            form.elements.needs_utilities.addEventListener("change", function () { util.querySelector("[data-kn-util-texts]").hidden = !this.checked; });
        }
        window.addEventListener("beforeunload", function (ev) {
            if (dirty) { ev.preventDefault(); ev.returnValue = ""; }
        });

        // Tailles : ajout et retrait de lignes.
        var n = 0;
        var list = document.getElementById("sv-sizes");
        document.getElementById("sv-add-size").addEventListener("click", function () {
            var html = document.getElementById("sv-size-tpl").innerHTML.replace(/__K__/g, "n" + (n++));
            list.insertAdjacentHTML("beforeend", html);
            var row = list.lastElementChild;
            var start = form.querySelector("[data-kn-start-price]");
            var dur = form.querySelector("[data-kn-start-dur]");
            row.querySelector("[name$='[price]']").value = start ? start.value : "";
            row.querySelector("[name$='[duration]']").value = dur ? dur.value : "";
            row.querySelector("[name$='[label]']").focus();
            markDirty();
        });
        list.addEventListener("click", function (ev) {
            var b = ev.target.closest("[data-kn-drop]");
            if (b) { b.closest(".kn-sv-size").remove(); markDirty(); }
        });
        list.addEventListener("change", function (ev) {
            if (ev.target.matches("[data-kn-remove]")) {
                var row = ev.target.closest(".kn-sv-size");
                row.classList.toggle("is-removed", ev.target.checked);
                row.querySelectorAll("input[type=text],input[type=number]").forEach(function (i) { i.required = false; i.readOnly = ev.target.checked; });
            }
        });

        // Tailles : ordre par glisser-déposer (souris et doigt) ou au clavier.
        // On déplace seulement les lignes ; l'enregistrement suit leur ordre.
        var status = document.getElementById("sv-order-status");
        function rows() { return Array.prototype.slice.call(list.querySelectorAll(":scope > .kn-sv-size")); }
        function rowName(row) {
            var i = row.querySelector("[name$='[label]']");
            return i && i.value.trim() ? i.value.trim() : "La taille";
        }
        function said(row) {
            var r = rows();
            status.textContent = rowName(row) + " : position " + (r.indexOf(row) + 1) + " sur " + r.length + ".";
        }
        var drag = null;
        list.addEventListener("pointerdown", function (ev) {
            var grip = ev.target.closest("[data-kn-grip]");
            if (!grip || ev.button > 0) return;
            ev.preventDefault();
            var row = grip.closest(".kn-sv-size");
            drag = { row: row, grip: grip, moved: false };
            row.classList.add("is-dragging");
            list.classList.add("is-sorting");
        });
        // Écouté sur le document : déplacer la ligne dans la page ferait perdre
        // la « capture » du pointeur, et les mouvements suivants avec.
        document.addEventListener("pointermove", function (ev) {
            if (!drag) return;
            var r = rows();
            for (var i = 0; i < r.length; i++) {
                var el = r[i];
                if (el === drag.row) continue;
                var box = el.getBoundingClientRect();
                if (ev.clientY > box.top && ev.clientY < box.bottom) {
                    var after = ev.clientY > box.top + box.height / 2;
                    var ref = after ? el.nextElementSibling : el;
                    if (ref !== drag.row && ref !== drag.row.nextElementSibling) {
                        list.insertBefore(drag.row, ref);
                        drag.moved = true;
                    } else if (!after && el.nextElementSibling === drag.row) {
                        list.insertBefore(drag.row, el);
                        drag.moved = true;
                    }
                    break;
                }
            }
        });
        function endDrag() {
            if (!drag) return;
            drag.row.classList.remove("is-dragging");
            list.classList.remove("is-sorting");
            if (drag.moved) { markDirty(); said(drag.row); }
            drag = null;
        }
        // Au doigt : empêcher la page de défiler pendant qu'on tient la poignée.
        list.addEventListener("touchstart", function (ev) {
            if (ev.target.closest("[data-kn-grip]")) ev.preventDefault();
        }, { passive: false });
        list.addEventListener("touchmove", function (ev) {
            if (drag) ev.preventDefault();
        }, { passive: false });
        document.addEventListener("pointerup", endDrag);
        document.addEventListener("pointercancel", endDrag);
        list.addEventListener("keydown", function (ev) {
            var grip = ev.target.closest("[data-kn-grip]");
            if (!grip || (ev.key !== "ArrowUp" && ev.key !== "ArrowDown")) return;
            ev.preventDefault();
            var row = grip.closest(".kn-sv-size");
            if (ev.key === "ArrowUp" && row.previousElementSibling) list.insertBefore(row, row.previousElementSibling);
            else if (ev.key === "ArrowDown" && row.nextElementSibling) list.insertBefore(row.nextElementSibling, row);
            else return;
            grip.focus();
            markDirty();
            said(row);
        });

        // Options : la ligne s'allume quand elle est cochée.
        form.querySelectorAll(".kn-sv-opt input[type=checkbox]").forEach(function (c) {
            c.addEventListener("change", function () { c.closest(".kn-sv-opt").classList.toggle("is-on", c.checked); });
        });

        // Atelier : le bloc de prix n'apparaît que si le lieu est coché.
        var shop = form.querySelector("[data-kn-shop]");
        var shopBox = form.querySelector("[data-kn-mode=workshop]");
        if (shop && shopBox) shopBox.addEventListener("change", function () { shop.hidden = !shopBox.checked; });

        // Aperçu de la nouvelle photo.
        var input = document.getElementById("sv-photo-input");
        input.addEventListener("change", function () {
            if (!input.files || !input.files[0]) return;
            var box = document.querySelector(".kn-sv-photo-box");
            var img = document.createElement("img");
            img.alt = "Nouvelle photo (pas encore enregistrée)";
            img.src = URL.createObjectURL(input.files[0]);
            box.innerHTML = "";
            box.appendChild(img);
        });
        // Photo d'une taille : aperçu immédiat (lignes existantes et ajoutées).
        document.getElementById("sv-sizes").addEventListener("change", function (ev) {
            var f = ev.target;
            if (!f.matches("[data-kn-size-photo]") || !f.files || !f.files[0]) return;
            var wrap = f.closest(".kn-sv-size-photo");
            var img = wrap.querySelector("img");
            if (!img) {
                img = document.createElement("img");
                wrap.insertBefore(img, wrap.firstChild);
            }
            img.alt = "Nouvelle photo (pas encore enregistrée)";
            img.src = URL.createObjectURL(f.files[0]);
        });
    })();
    </script>
</body>
</html>
