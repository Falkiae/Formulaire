<?php
/**
 * Vue : Réglages → Messages → Apparence des e-mails. En-tête (logo,
 * couleurs), signature, pied de page et expéditeur, communs à tous les
 * e-mails, avec un aperçu en direct.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$v = $data['values'];
$swatch = static function (string $name, array $colors, string $current) use ($e): string {
    $html = '<div class="kn-ma-sw" role="radiogroup">';
    $inList = false;
    foreach ($colors as $c) {
        $on = strcasecmp($c, $current) === 0;
        $inList = $inList || $on;
        $html .= '<label class="kn-ma-dot" style="--c:' . $e($c) . '" title="' . $e($c) . '"><input type="radio" name="' . $name . '_pick" value="' . $e($c) . '"' . ($on ? ' checked' : '') . '><i></i></label>';
    }
    $html .= '<input type="text" class="kn-ma-hex" name="' . $name . '" value="' . $e($current) . '" maxlength="7" pattern="#[0-9A-Fa-f]{6}" aria-label="Code couleur" spellcheck="false">';

    return $html . '</div>';
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Apparence des e-mails — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>

    <main class="kn-wrap kn-ma">
        <div class="kn-ml-head">
            <div>
                <h1>Apparence des e-mails</h1>
                <p class="kn-muted">Commune aux <?= (int) $data['count'] ?> e-mails envoyés aux clients. Le texte de chaque e-mail se modifie dans <a href="/admin/notifications">Messages aux clients</a>.</p>
            </div>
        </div>
        <?php if (!empty($data['error'])): ?><div class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></div><?php endif; ?>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <p class="kn-alert" role="status" data-status hidden></p>

        <form id="kn-ma" method="post" action="/admin/notifications/apparence" enctype="multipart/form-data" class="kn-ma-grid">
            <?= $data['csrf'] ?>
            <div class="kn-ma-side">
                <div class="kn-set-card">
                    <h2>En-tête</h2>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Logo</b><span class="kn-muted">Pour une autre image : PNG transparent, 600 px de large au plus</span></div>
                        <div class="kn-set-ctl">
                            <div class="kn-me-seg kn-ma-logo" role="radiogroup" aria-label="Logo">
                                <label><input type="radio" name="logo_mode" value="keepnew" <?= !in_array($v['email.logo_mode'], ['image', 'text'], true) ? 'checked' : '' ?>><span>Logo Keepnew</span></label>
                                <label><input type="radio" name="logo_mode" value="image" <?= $v['email.logo_mode'] === 'image' ? 'checked' : '' ?>><span>Autre image</span></label>
                                <label><input type="radio" name="logo_mode" value="text" <?= $v['email.logo_mode'] === 'text' ? 'checked' : '' ?>><span>Nom en lettres</span></label>
                            </div>
                            <div class="kn-ma-logo" data-logo-box <?= $v['email.logo_mode'] === 'image' ? '' : 'hidden' ?>>
                                <?php if ($data['logo_url'] !== ''): ?>
                                    <img src="<?= $e($data['logo_url']) ?>" alt="Logo actuel" style="background:<?= $e($v['email.header_color']) ?>">
                                    <label class="kn-muted"><input type="checkbox" name="logo_remove" value="1"> Retirer ce logo</label>
                                <?php endif; ?>
                                <input type="file" name="logo" accept="image/png,image/jpeg,image/webp">
                                <span class="kn-muted" data-logo-note hidden>Le nouveau logo apparaîtra dans l'aperçu après l'enregistrement.</span>
                            </div>
                        </div>
                    </div>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Couleur de l'en-tête</b></div>
                        <div class="kn-set-ctl"><?= $swatch('header_color', $data['header_swatches'], $v['email.header_color']) ?></div>
                    </div>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Couleur des boutons</b><span class="kn-muted" data-contrast></span></div>
                        <div class="kn-set-ctl"><?= $swatch('button_color', $data['button_swatches'], $v['email.button_color']) ?></div>
                    </div>
                </div>

                <div class="kn-set-card">
                    <h2>Signature</h2>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Fin de chaque e-mail</b><span class="kn-muted">Jamais de prénom : toujours l'équipe.</span></div>
                        <div class="kn-set-ctl"><input type="text" name="signature" value="<?= $e($v['email.signature']) ?>" maxlength="120" placeholder="L'équipe Keepnew"></div>
                    </div>
                </div>

                <div class="kn-set-card">
                    <h2>Pied de page</h2>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Coordonnées</b><span class="kn-muted">Reprises de Réglages → Entreprise</span></div>
                        <div class="kn-set-ctl"><p class="kn-ma-ro"><?= $e($data['company_line'] !== '' ? $data['company_line'] : '—') ?></p></div>
                    </div>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Liens</b><span class="kn-muted">Laissez vide pour ne pas l'afficher</span></div>
                        <div class="kn-set-ctl kn-ma-links">
                            <label><span>Site</span><input type="url" name="link_site" value="<?= $e($v['email.link_site']) ?>" placeholder="https://keepnew.be"></label>
                            <label><span>Facebook</span><input type="url" name="link_facebook" value="<?= $e($v['email.link_facebook']) ?>" placeholder="https://facebook.com/…"></label>
                            <label><span>Instagram</span><input type="url" name="link_instagram" value="<?= $e($v['email.link_instagram']) ?>" placeholder="https://instagram.com/…"></label>
                        </div>
                    </div>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Désinscription</b></div>
                        <div class="kn-set-ctl"><p class="kn-ma-ro">🔒 Ajoutée automatiquement aux relances (obligatoire)</p></div>
                    </div>
                </div>

                <div class="kn-set-card">
                    <h2>Expéditeur</h2>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Nom affiché</b><span class="kn-muted">Ce que le client voit dans sa boîte</span></div>
                        <div class="kn-set-ctl"><input type="text" name="sender_name" value="<?= $e($v['email.sender_name']) ?>" maxlength="60" placeholder="<?= $e($data['default_name']) ?>"></div>
                    </div>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Adresse d'envoi</b><span class="kn-muted">Fixée par le serveur d'envoi</span></div>
                        <div class="kn-set-ctl"><p class="kn-ma-ro"><?= $e($data['from_address'] !== '' ? $data['from_address'] : '—') ?></p></div>
                    </div>
                    <div class="kn-set-row">
                        <div class="kn-set-lab"><b>Réponses vers</b><span class="kn-muted">Quand le client clique sur « Répondre »</span></div>
                        <div class="kn-set-ctl"><input type="email" name="reply_to" value="<?= $e($v['email.reply_to']) ?>" placeholder="<?= $e($data['default_reply'] !== '' ? $data['default_reply'] : $data['from_address']) ?>"></div>
                    </div>
                </div>
            </div>

            <aside class="kn-ma-prev" aria-label="Aperçu">
                <div class="kn-me-prevbar">
                    <b>Aperçu</b>
                    <div class="kn-me-seg" role="group" aria-label="Taille d'écran">
                        <button type="button" data-width="600" aria-pressed="true">Ordinateur</button>
                        <button type="button" data-width="370" aria-pressed="false">Mobile</button>
                    </div>
                </div>
                <div class="kn-me-inbox"><span class="kn-me-from" data-from><?= $e($data['sender']['name']) ?></span><span data-subject></span></div>
                <div class="kn-me-frame"><iframe title="Aperçu de l'e-mail" data-frame sandbox="allow-same-origin" style="width:600px"></iframe></div>
                <button type="button" class="kn-btn kn-btn-ghost" data-test>M'envoyer un e-mail d'exemple<?= $data['test_email'] !== '' ? ' (' . $e($data['test_email']) . ')' : '' ?></button>
            </aside>

            <div class="kn-set-save">
                <span class="kn-muted">S'applique à tous les e-mails envoyés après l'enregistrement.</span>
                <button type="submit" class="kn-btn kn-btn-primary">Enregistrer</button>
            </div>
        </form>
    </main>
    <script>
    (function () {
        var form = document.getElementById('kn-ma');
        var csrf = <?= json_encode($data['csrf_token']) ?>;
        var frame = form.querySelector('[data-frame]');
        var timer = null;
        function data() {
            var fd = new FormData(form);
            fd.delete('logo');
            fd.set('_csrf', csrf);
            return fd;
        }
        function fit() { try { frame.style.height = (frame.contentDocument.documentElement.scrollHeight + 4) + 'px'; } catch (e) { /* rien */ } }
        function preview() {
            fetch('/admin/notifications/apparence/apercu', { method: 'POST', body: data(), headers: { 'X-CSRF-Token': csrf } })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (!res.ok) { say(res.message, false); return; }
                    frame.onload = fit;
                    frame.srcdoc = res.html;
                    form.querySelector('[data-subject]').textContent = res.subject;
                });
        }
        function schedule() { clearTimeout(timer); timer = setTimeout(preview, 400); }
        function say(text, ok) {
            var p = document.querySelector('[data-status]');
            p.textContent = text; p.className = 'kn-alert ' + (ok ? 'kn-alert-ok' : 'kn-alert-error'); p.hidden = false;
        }
        // Contraste du texte blanc sur la couleur des boutons (WCAG).
        function lum(hex) {
            var m = /^#([0-9a-f]{6})$/i.exec(hex); if (!m) return null;
            var c = [0, 2, 4].map(function (i) { var v = parseInt(m[1].substr(i, 2), 16) / 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
            return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
        }
        function contrast() {
            var l = lum(form.button_color.value.trim());
            var out = form.querySelector('[data-contrast]');
            if (l === null) { out.textContent = 'Code couleur au format #RRVVBB'; return; }
            var ratio = 1.05 / (l + 0.05);
            out.textContent = ratio >= 4.5 ? 'Texte blanc bien lisible (' + ratio.toFixed(1) + ':1)' : 'Trop clair : le texte blanc serait difficile à lire (' + ratio.toFixed(1) + ':1)';
            out.classList.toggle('kn-ma-bad', ratio < 4.5);
        }
        form.querySelectorAll('.kn-ma-sw').forEach(function (box) {
            var hex = box.querySelector('.kn-ma-hex');
            box.querySelectorAll('input[type=radio]').forEach(function (r) { r.addEventListener('change', function () { hex.value = r.value; contrast(); schedule(); }); });
            hex.addEventListener('input', function () {
                box.querySelectorAll('input[type=radio]').forEach(function (r) { r.checked = r.value.toLowerCase() === hex.value.trim().toLowerCase(); });
                contrast(); if (/^#[0-9a-f]{6}$/i.test(hex.value.trim())) schedule();
            });
        });
        form.querySelectorAll('input[name=logo_mode]').forEach(function (r) {
            r.addEventListener('change', function () { form.querySelector('[data-logo-box]').hidden = form.logo_mode.value !== 'image'; schedule(); });
        });
        form.logo.addEventListener('change', function () { form.querySelector('[data-logo-note]').hidden = !form.logo.files.length; });
        form.querySelectorAll('input[type=text], input[type=url], input[type=email]').forEach(function (i) {
            if (!i.classList.contains('kn-ma-hex')) i.addEventListener('input', schedule);
        });
        form.sender_name.addEventListener('input', function () { form.querySelector('[data-from]').textContent = form.sender_name.value.trim() || form.sender_name.placeholder; });
        form.querySelectorAll('[data-width]').forEach(function (b) {
            b.addEventListener('click', function () {
                b.parentNode.querySelectorAll('button').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
                frame.style.width = b.dataset.width + 'px'; setTimeout(fit, 60);
            });
        });
        form.querySelector('[data-test]').addEventListener('click', function () {
            var b = this; b.disabled = true;
            fetch('/admin/notifications/apparence/test', { method: 'POST', body: data(), headers: { 'X-CSRF-Token': csrf } })
                .then(function (r) { return r.json(); })
                .then(function (res) { b.disabled = false; say(res.message || (res.ok ? 'E-mail d\'exemple envoyé.' : 'Échec de l\'envoi.'), !!res.ok); })
                .catch(function () { b.disabled = false; say('Envoi impossible : vérifiez la connexion.', false); });
        });
        contrast();
        preview();
    })();
    </script>
</body>
</html>
