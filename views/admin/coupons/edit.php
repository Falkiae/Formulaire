<?php
/**
 * Vue : création / modification d'un code promo.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$o = $data['old'];
$err = $data['errors'];
$id = $data['id'];
$isNew = $id === null;
$fieldErr = static function (string $k) use ($err, $e): string {
    return isset($err[$k]) ? '<span class="kn-field-error">' . $e($err[$k]) . '</span>' : '';
};
$checked = static fn (bool $on): string => $on ? ' checked' : '';
$cats = array_map('intval', (array) $o['category_ids']);
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $isNew ? 'Nouveau code promo' : 'Modifier ' . $e($o['code']) ?> — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>
    <main class="kn-wrap kn-jl kn-cp-wrap">
        <p class="kn-cp-back"><a href="<?= $isNew ? '/admin/codes-promo' : '/admin/codes-promo/' . (int) $id ?>">← <?= $isNew ? 'Codes promo' : $e($o['code']) ?></a></p>
        <header class="kn-jl-head">
            <div>
                <h1><?= $isNew ? 'Nouveau code promo' : 'Modifier le code' ?></h1>
                <?php if (!$isNew && (int) $data['uses_count'] > 0): ?>
                    <p class="kn-cl-sub">Déjà utilisé <?= (int) $data['uses_count'] ?> fois : un changement vaut pour les prochaines réservations, pas pour celles déjà faites.</p>
                <?php endif; ?>
            </div>
        </header>
        <?php if ($err !== []): ?><p class="kn-alert kn-alert-error" role="alert">Vérifiez les champs signalés.</p><?php endif; ?>

        <form method="post" action="<?= $isNew ? '/admin/codes-promo' : '/admin/codes-promo/' . (int) $id ?>" class="kn-cp-form" id="cp-form">
            <?= $data['csrf'] ?>
            <div class="kn-cp-main">
                <section class="kn-cf-card">
                    <h2 class="kn-cp-h2">Le code</h2>
                    <div class="kn-cp-grid2">
                        <div class="kn-field">
                            <label for="code">Code <small class="kn-muted">lettres et chiffres, sans espace ; majuscules automatiques</small></label>
                            <input type="text" id="code" name="code" value="<?= $e($o['code']) ?>" required maxlength="40" class="kn-cp-mono" autocomplete="off" placeholder="RETOUR10" style="text-transform:uppercase">
                            <?= $fieldErr('code') ?>
                        </div>
                        <div class="kn-field">
                            <label for="label">Nom interne <small class="kn-muted">pour vous retrouver, jamais montré au client</small></label>
                            <input type="text" id="label" name="label" value="<?= $e($o['label']) ?>" maxlength="190" placeholder="Ex. Relance 18 mois">
                        </div>
                    </div>
                </section>

                <section class="kn-cf-card">
                    <h2 class="kn-cp-h2">La remise</h2>
                    <div class="kn-me-seg" role="radiogroup" aria-label="Type de remise">
                        <label><input type="radio" name="discount_type" value="percent"<?= $checked($o['discount_type'] !== 'fixed') ?>><span>Pourcentage</span></label>
                        <label><input type="radio" name="discount_type" value="fixed"<?= $checked($o['discount_type'] === 'fixed') ?>><span>Montant fixe</span></label>
                    </div>
                    <div class="kn-cp-grid2 kn-cp-mt">
                        <div class="kn-field">
                            <label for="value">Remise <small class="kn-muted" data-unit-hint><?= $o['discount_type'] === 'fixed' ? 'en €, TVAC' : 'en %' ?></small></label>
                            <input type="text" id="value" name="value" value="<?= $e($o['value']) ?>" inputmode="decimal" required placeholder="<?= $o['discount_type'] === 'fixed' ? '20' : '10' ?>">
                            <?= $fieldErr('value') ?>
                        </div>
                        <div class="kn-field">
                            <label for="min_order">Commande minimum <small class="kn-muted">facultatif, TVAC</small></label>
                            <input type="text" id="min_order" name="min_order" value="<?= $e($o['min_order']) ?>" inputmode="decimal" placeholder="Ex. 80">
                        </div>
                    </div>
                </section>

                <section class="kn-cf-card">
                    <h2 class="kn-cp-h2">Valable pour</h2>
                    <div class="kn-me-seg" role="radiogroup" aria-label="Services concernés">
                        <label><input type="radio" name="scope" value="all"<?= $checked($o['scope'] !== 'categories') ?>><span>Tous les services</span></label>
                        <label><input type="radio" name="scope" value="categories"<?= $checked($o['scope'] === 'categories') ?>><span>Certains services</span></label>
                    </div>
                    <div class="kn-cp-cats" data-cats<?= $o['scope'] === 'categories' ? '' : ' hidden' ?>>
                        <div class="kn-cp-chips">
                            <?php foreach ($data['categories'] as $cat): ?>
                                <label class="kn-cp-chk"><input type="checkbox" name="category_ids[]" value="<?= (int) $cat['id'] ?>"<?= $checked(in_array((int) $cat['id'], $cats, true)) ?>> <?= $e($cat['name']) ?></label>
                            <?php endforeach; ?>
                        </div>
                        <p class="kn-muted kn-cp-small">La remise ne porte que sur les services cochés.</p>
                        <?= $fieldErr('category_ids') ?>
                    </div>
                </section>

                <section class="kn-cf-card">
                    <h2 class="kn-cp-h2">Quand et combien de fois</h2>
                    <div class="kn-cp-grid2">
                        <div class="kn-field">
                            <label for="starts_on">Du <small class="kn-muted">vide : dès maintenant</small></label>
                            <input type="date" id="starts_on" name="starts_on" value="<?= $e($o['starts_on']) ?>">
                            <?= $fieldErr('starts_on') ?>
                        </div>
                        <div class="kn-field">
                            <label for="ends_on">Au <small class="kn-muted">vide : sans fin</small></label>
                            <input type="date" id="ends_on" name="ends_on" value="<?= $e($o['ends_on']) ?>">
                            <?= $fieldErr('ends_on') ?>
                        </div>
                        <div class="kn-field">
                            <label for="max_redemptions">Utilisations au total <small class="kn-muted">vide : illimité</small></label>
                            <input type="number" id="max_redemptions" name="max_redemptions" min="1" value="<?= $e($o['max_redemptions']) ?>">
                        </div>
                        <div class="kn-field">
                            <label for="per_customer_limit">Par client <small class="kn-muted">reconnu par son e-mail ; vide : illimité</small></label>
                            <input type="number" id="per_customer_limit" name="per_customer_limit" min="1" value="<?= $e($o['per_customer_limit']) ?>">
                        </div>
                    </div>
                </section>

                <section class="kn-cf-card">
                    <h2 class="kn-cp-h2">Où le code marche</h2>
                    <div class="kn-me-seg" role="radiogroup" aria-label="Où le code marche">
                        <label><input type="radio" name="channel" value="all"<?= $checked($o['channel'] !== 'admin') ?>><span>Formulaire et admin</span></label>
                        <label><input type="radio" name="channel" value="admin"<?= $checked($o['channel'] === 'admin') ?>><span>Admin seulement</span></label>
                    </div>
                    <?php if (!$isNew): ?>
                        <label class="kn-check kn-cp-mt"><input type="checkbox" name="is_active" value="1"<?= $checked((string) $o['is_active'] === '1') ?>> Code actif</label>
                    <?php endif; ?>
                </section>
            </div>

            <aside class="kn-cp-side">
                <section class="kn-cf-card">
                    <h3 class="kn-cp-h3">En résumé</h3>
                    <p id="cp-summary" class="kn-cp-summary">—</p>
                    <h3 class="kn-cp-h3">Avec la remise −10 %</h3>
                    <p class="kn-muted kn-cp-small">Les deux s'ajoutent : d'abord −10 % sur les prestations suivantes, puis le code sur ce qui reste.</p>
                </section>
                <div class="kn-cp-actions">
                    <button type="submit" class="kn-btn kn-btn-primary"><?= $isNew ? 'Créer le code' : 'Enregistrer' ?></button>
                    <a class="kn-btn kn-btn-ghost" href="<?= $isNew ? '/admin/codes-promo' : '/admin/codes-promo/' . (int) $id ?>">Annuler</a>
                </div>
            </aside>
        </form>
    </main>
    <script>
    (function () {
        var f = document.getElementById('cp-form');
        var out = document.getElementById('cp-summary');
        function val(n) { var el = f.querySelector('[name="' + n + '"]:checked') || f.querySelector('[name="' + n + '"]'); return el ? el.value.trim() : ''; }
        function day(d) { if (!d) return ''; var p = d.split('-'); return p[2] + '/' + p[1] + '/' + p[0]; }
        function render() {
            var type = val('discount_type'), v = val('value').replace(',', '.'), code = val('code').toUpperCase().replace(/\s+/g, '');
            var hint = f.querySelector('[data-unit-hint]'); if (hint) hint.textContent = type === 'fixed' ? 'en €, TVAC' : 'en %';
            var cats = f.querySelector('[data-cats]'); if (cats) cats.hidden = val('scope') !== 'categories';
            var amount = v === '' ? '…' : (type === 'fixed' ? '−' + v.replace('.', ',') + ' €' : '−' + v.replace('.', ',') + ' %');
            var names = Array.prototype.map.call(f.querySelectorAll('[name="category_ids[]"]:checked'), function (c) { return c.parentNode.textContent.trim().toLowerCase(); });
            var on = val('scope') === 'categories' ? (names.length ? 'les ' + names.join(', ') : '(aucun service coché)') : 'tous les services';
            var s = (code || 'Le code') + ' donne ' + amount + ' sur ' + on;
            var min = val('min_order'); if (min) s += ', dès ' + min.replace('.', ',') + ' € de commande';
            var a = val('starts_on'), b = val('ends_on');
            if (a && b) s += ', du ' + day(a) + ' au ' + day(b); else if (b) s += ', jusqu\u2019au ' + day(b); else if (a) s += ', à partir du ' + day(a);
            var pc = val('per_customer_limit'); if (pc) s += ', ' + (pc === '1' ? 'une fois' : pc + ' fois') + ' par client';
            var mx = val('max_redemptions'); if (mx) s += ', ' + mx + ' utilisations au total';
            s += val('channel') === 'admin' ? '. Seulement depuis l\u2019admin.' : '.';
            out.textContent = s;
        }
        f.addEventListener('input', render);
        f.addEventListener('change', render);
        render();
    })();
    </script>
</body>
</html>
