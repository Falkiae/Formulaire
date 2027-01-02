<?php
/**
 * Vue : app technicien, « Modifier la prestation ».
 * Taille, nombre et options de chaque prestation, prestation ajoutée depuis
 * le catalogue ou à prix libre, retrait. Un seul enregistrement met à jour
 * la commande partout (total, planning, facture, admin).
 *
 * Prix fournis en centimes HTVA ; affichés TVAC (TVA de la commande).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$j = $data['job'];
$id = (int) $j['id'];
$sc = $data['screen'];
$bp = (int) $sc['vat_bp'];
$tvac = static fn (int $ht): int => $ht + \Keepnew\Support\Money::vat($ht, $bp);
$eur = static fn (int $c): string => str_replace(',00', '', number_format($c / 100, 2, ',', ' ')) . ' €';
$back = $data['back'] === 'fin' ? '/tech/job/' . $id . '/fin' : '/tech/job/' . $id;
$depuis = $data['back'] === 'fin' ? 'fin' : '';

/**
 * Une carte de prestation. $name : préfixe des champs (items[12] ou add[__N__]).
 *
 * @param array<string,mixed> $it
 */
$card = static function (array $it, string $name, bool $isNew) use ($e, $eur, $tvac): string {
    ob_start();
    $variants = $it['variants'] ?? [];
    $selected = $it['variant_id'] ?? null;
    if ($isNew && $variants !== []) {
        $selected = null;
        foreach ($variants as $v) {
            if (!empty($v['default'])) { $selected = $v['id']; }
        }
        $selected ??= $variants[0]['id'];
    }
    $unit = (int) ($it['unit_price'] ?? $it['price'] ?? 0);
    ?>
    <section class="tk-card tk-ed-card" data-card<?= $isNew ? ' data-new' : '' ?> data-unit="<?= $unit ?>" aria-label="<?= $e($it['name']) ?>">
        <div class="tk-ed-head">
            <b><?= $e($it['name']) ?></b>
            <?php if ($isNew): ?>
                <input type="hidden" name="<?= $name ?>[service_id]" value="<?= (int) $it['id'] ?>">
                <button type="button" class="tk-link tk-danger-link" data-drop>Retirer</button>
            <?php else: ?>
                <label class="tk-ed-remove"><input type="checkbox" name="<?= $name ?>[remove]" value="1" data-remove><span class="is-off">Retirer</span><span class="is-on">Remettre</span></label>
            <?php endif; ?>
        </div>
        <p class="tk-ed-removed">Sera retirée de la commande.</p>
        <div class="tk-ed-body">
            <?php if (!empty($it['custom'])): ?>
                <span class="tk-muted">Prix libre · <?= $e($eur($tvac($unit))) ?> l'unité</span>
            <?php endif; ?>
            <?php if ($variants !== []): ?>
                <fieldset class="tk-ed-set">
                    <legend class="tk-ed-lab">Taille</legend>
                    <div class="tk-ed-seg">
                        <?php foreach ($variants as $v): ?>
                            <label class="tk-ed-opt"><input type="radio" name="<?= $name ?>[variant]" value="<?= (int) $v['id'] ?>" data-price="<?= (int) $v['price'] ?>"<?= (int) $v['id'] === (int) $selected ? ' checked' : '' ?>><?= $e($v['label']) ?> · <?= $e($eur($tvac((int) $v['price']))) ?></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            <?php endif; ?>
            <div class="tk-ed-row">
                <span class="tk-ed-lab" id="q-<?= $e(md5($name)) ?>">Nombre</span>
                <span class="tk-ed-step">
                    <button type="button" data-step="-1" aria-label="Un de moins">−</button>
                    <input type="number" name="<?= $name ?>[qty]" value="<?= max(1, (int) ($it['qty'] ?? 1)) ?>" min="1" max="50" inputmode="numeric" aria-labelledby="q-<?= $e(md5($name)) ?>" data-qty>
                    <button type="button" data-step="1" aria-label="Un de plus">+</button>
                </span>
            </div>
            <?php if (($it['extras'] ?? []) !== []): ?>
                <fieldset class="tk-ed-set">
                    <legend class="tk-ed-lab">Options</legend>
                    <input type="hidden" name="<?= $name ?>[extras_sent]" value="1">
                    <div class="tk-ed-seg">
                        <?php foreach ($it['extras'] as $x): ?>
                            <label class="tk-ed-chip"><input type="checkbox" name="<?= $name ?>[extras][]" value="<?= (int) $x['id'] ?>" data-price="<?= (int) $x['price'] ?>"<?= !empty($x['on']) ? ' checked' : '' ?>><?= $e($x['label']) ?> · <?= $e($eur($tvac((int) $x['price']))) ?></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            <?php endif; ?>
            <div class="tk-ed-sum">
                <span class="tk-muted"><?= $isNew ? 'Ajoutée' : 'Avant : ' . $e($eur($tvac((int) $it['line_total']))) ?></span>
                <b data-line>—</b>
            </div>
        </div>
    </section>
    <?php
    return (string) ob_get_clean();
};

$title = 'Modifier la prestation';
include __DIR__ . '/_head.php';
?>
<body>
    <header class="tk-bar">
        <a class="tk-back" href="<?= $e($back) ?>" aria-label="Fermer sans enregistrer">✕</a>
        <span class="tk-bar-title">
            <b>Modifier la prestation</b>
            <span><?= $e(trim($j['first_name'] . ' ' . $j['last_name']) . ' · ' . $j['reference']) ?></span>
        </span>
    </header>

    <?php if ($sc['locked'] !== null): ?>
        <main class="tk-main">
            <p class="tk-flash is-error" role="alert"><?= $e($sc['locked']) ?></p>
            <a class="tk-btn" href="<?= $e($back) ?>">Retour</a>
        </main>
    <?php else: ?>
    <form method="post" action="/tech/job/<?= $id ?>/modifier" id="tk-edit">
        <?= $data['csrf'] ?>
        <?php if ($depuis !== ''): ?><input type="hidden" name="depuis" value="fin"><?php endif; ?>

        <main class="tk-main has-foot">
            <?php if (!empty($data['error'])): ?>
                <p class="tk-flash is-error" role="alert"><?= $e($data['error']) ?></p>
            <?php endif; ?>

            <?php foreach ($sc['items'] as $it): ?>
                <?= $card($it, 'items[' . (int) $it['id'] . ']', false) ?>
            <?php endforeach; ?>

            <div id="tk-ed-new" class="tk-ed-new"></div>

            <button type="button" class="tk-ed-add" id="tk-ed-add" aria-expanded="false" aria-controls="tk-ed-cat">+ Ajouter une prestation</button>

            <section class="tk-card tk-ed-cat" id="tk-ed-cat" hidden aria-label="Catalogue">
                <input type="search" class="tk-ed-search" id="tk-ed-search" placeholder="Chercher : canapé, matelas, sièges…" aria-label="Chercher une prestation" autocomplete="off">
                <ul class="tk-ed-list" id="tk-ed-list">
                    <?php foreach ($sc['catalog'] as $s): ?>
                        <li><button type="button" data-add="<?= (int) $s['id'] ?>" data-search="<?= $e(mb_strtolower($s['name'] . ' ' . $s['category'])) ?>">
                            <span><?= $e($s['name']) ?></span><span class="tk-muted"><?= $s['variants'] !== [] ? 'dès ' : '' ?><?= $e($eur($tvac((int) $s['price']))) ?></span>
                        </button></li>
                    <?php endforeach; ?>
                    <li><button type="button" data-add="custom" data-search="autre prix libre"><span>Autre (prix libre)</span><span class="tk-muted">›</span></button></li>
                </ul>
                <p class="tk-muted tk-ed-none" id="tk-ed-none" hidden>Rien trouvé. Utilisez « Autre (prix libre) ».</p>
            </section>

            <p class="tk-muted" style="margin:0;padding:0 4px;font-size:13px;">Prix du catalogue, comme sur le site. Pour une remise, voyez avec le bureau.</p>
        </main>

        <div class="tk-foot">
            <div class="tk-ed-foot">
                <span class="tk-muted">Prévu <?= $e($eur((int) $sc['total'])) ?><span id="tk-ed-delta"></span></span>
                <b id="tk-ed-total"><?= $e($eur((int) $sc['total'])) ?></b>
            </div>
            <button class="tk-cta" type="submit" id="tk-ed-save" disabled>Aucun changement</button>
        </div>
    </form>

    <?php foreach ($sc['catalog'] as $s): ?>
        <template id="tk-tpl-<?= (int) $s['id'] ?>"><?= $card($s + ['qty' => 1], 'add[__N__]', true) ?></template>
    <?php endforeach; ?>
    <template id="tk-tpl-custom">
        <section class="tk-card tk-ed-card" data-card data-new data-custom aria-label="Autre prestation">
            <div class="tk-ed-head">
                <b>Autre (prix libre)</b>
                <button type="button" class="tk-link tk-danger-link" data-drop>Retirer</button>
            </div>
            <div class="tk-ed-body">
                <label class="tk-field">Ce que vous ajoutez
                    <input type="text" name="custom[__N__][label]" maxlength="160" required placeholder="Ex. coussin supplémentaire">
                </label>
                <label class="tk-field">Prix TVAC, à l'unité (€)
                    <input type="text" name="custom[__N__][price]" inputmode="decimal" required placeholder="Ex. 25" data-tvac autocomplete="off">
                </label>
                <div class="tk-ed-row">
                    <span class="tk-ed-lab">Nombre</span>
                    <span class="tk-ed-step">
                        <button type="button" data-step="-1" aria-label="Un de moins">−</button>
                        <input type="number" name="custom[__N__][qty]" value="1" min="1" max="50" inputmode="numeric" aria-label="Nombre" data-qty>
                        <button type="button" data-step="1" aria-label="Un de plus">+</button>
                    </span>
                </div>
                <div class="tk-ed-sum"><span class="tk-muted">Ajoutée</span><b data-line>—</b></div>
            </div>
        </section>
    </template>

    <script>
    (function () {
        "use strict";
        var BP = <?= $bp ?>, DISCOUNT = <?= (int) $sc['discount_tvac'] ?>, TRAVEL = <?= (int) $sc['travel'] ?>, PLANNED = <?= (int) $sc['total'] ?>;
        var form = document.getElementById("tk-edit");
        var save = document.getElementById("tk-ed-save");
        var newBox = document.getElementById("tk-ed-new");
        var n = 0;
        var initial = null;

        function vat(ht) { var a = Math.abs(ht); return (ht < 0 ? -1 : 1) * Math.floor((a * BP + 5000) / 10000); }
        function tvac(ht) { return ht + vat(ht); }
        function fmt(c) {
            var neg = c < 0; c = Math.abs(c);
            var s = (c / 100).toFixed(2).replace(".", ",").replace(",00", "");
            return (neg ? "−" : "") + s.replace(/\B(?=(\d{3})+(?!\d))/g, " ") + " €";
        }
        function money(v) {
            v = String(v || "").replace(/[\s€]/g, "").replace(",", ".");
            return v === "" || isNaN(Number(v)) ? null : Math.max(0, Math.round(Number(v) * 100));
        }

        // Total HTVA d'une carte : (prix de la taille + options) × nombre.
        function lineHt(card) {
            if (card.classList.contains("is-removed")) return 0;
            var qty = Math.max(1, parseInt(card.querySelector("[data-qty]").value, 10) || 1);
            var unit;
            if (card.hasAttribute("data-custom")) {
                var t = money(card.querySelector("[data-tvac]").value);
                unit = t === null ? 0 : Math.round(t * 10000 / (10000 + BP));
            } else {
                var v = card.querySelector('input[type="radio"]:checked');
                unit = v ? parseInt(v.dataset.price, 10) : parseInt(card.dataset.unit, 10) || 0;
                card.querySelectorAll('input[type="checkbox"][data-price]:checked').forEach(function (x) { unit += parseInt(x.dataset.price, 10) || 0; });
            }
            return unit * qty;
        }

        function state() {
            var parts = [];
            form.querySelectorAll("input").forEach(function (i) {
                if (i.type === "hidden" && i.name !== "" && i.name.indexOf("[service_id]") < 0) return;
                if ((i.type === "radio" || i.type === "checkbox") && !i.checked) return;
                parts.push(i.name + "=" + i.value);
            });
            return parts.join("&");
        }

        function refresh() {
            // Total = somme des prix TVAC affichés (comme Money::totalsFromTvacLines).
            var sub = 0, total = 0;
            form.querySelectorAll("[data-card]").forEach(function (card) {
                var removeBox = card.querySelector("[data-remove]");
                card.classList.toggle("is-removed", !!(removeBox && removeBox.checked));
                var ht = lineHt(card);
                sub += ht;
                total += tvac(ht);
                card.querySelector("[data-line]").textContent = card.classList.contains("is-removed") ? "retirée" : fmt(tvac(ht));
            });
            total = Math.max(0, total - Math.min(DISCOUNT, total) + tvac(TRAVEL));
            var delta = total - PLANNED;
            document.getElementById("tk-ed-total").textContent = fmt(total);
            var d = document.getElementById("tk-ed-delta");
            d.innerHTML = "";
            if (delta !== 0) {
                d.append(" · ");
                var b = document.createElement("b");
                b.className = delta > 0 ? "is-up" : "is-down";
                b.textContent = (delta > 0 ? "+" : "") + fmt(delta);
                d.append(b);
            }
            var left = form.querySelectorAll("[data-card]:not(.is-removed)").length;
            var dirty = state() !== initial;
            save.disabled = !dirty || left === 0;
            save.textContent = left === 0 ? "Gardez au moins une prestation" : (dirty ? "Enregistrer les changements" : "Aucun changement");
        }

        function addCard(key) {
            var tpl = document.getElementById("tk-tpl-" + key);
            if (!tpl) return;
            var html = tpl.innerHTML.replace(/__N__/g, String(n++));
            var wrap = document.createElement("div");
            wrap.innerHTML = html;
            var card = wrap.firstElementChild;
            newBox.appendChild(card);
            closeCatalog();
            refresh();
            card.scrollIntoView({ block: "center", behavior: "smooth" });
            var first = card.querySelector('input[type="text"]');
            if (first) first.focus();
        }

        var addBtn = document.getElementById("tk-ed-add");
        var cat = document.getElementById("tk-ed-cat");
        var search = document.getElementById("tk-ed-search");
        function closeCatalog() { cat.hidden = true; addBtn.setAttribute("aria-expanded", "false"); addBtn.hidden = false; }
        addBtn.addEventListener("click", function () {
            cat.hidden = false; addBtn.setAttribute("aria-expanded", "true"); addBtn.hidden = true;
            search.value = ""; filter();
            cat.scrollIntoView({ block: "start", behavior: "smooth" });
        });
        function filter() {
            var q = search.value.trim().toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "");
            var shown = 0;
            document.querySelectorAll("#tk-ed-list [data-add]").forEach(function (b) {
                var hay = b.dataset.search.normalize("NFD").replace(/[\u0300-\u036f]/g, "");
                var ok = q === "" || hay.indexOf(q) >= 0 || b.dataset.add === "custom";
                b.parentNode.hidden = !ok;
                if (ok && b.dataset.add !== "custom") shown++;
            });
            document.getElementById("tk-ed-none").hidden = shown > 0 || q === "";
        }
        search.addEventListener("input", filter);
        cat.addEventListener("click", function (ev) {
            var b = ev.target.closest("[data-add]");
            if (b) addCard(b.dataset.add);
        });

        form.addEventListener("click", function (ev) {
            var step = ev.target.closest("[data-step]");
            if (step) {
                var input = step.parentNode.querySelector("[data-qty]");
                input.value = Math.min(50, Math.max(1, (parseInt(input.value, 10) || 1) + parseInt(step.dataset.step, 10)));
                refresh();
                return;
            }
            var drop = ev.target.closest("[data-drop]");
            if (drop) { drop.closest("[data-card]").remove(); refresh(); }
        });
        form.addEventListener("input", refresh);
        form.addEventListener("change", refresh);
        form.addEventListener("submit", function () { save.disabled = true; save.textContent = "Enregistrement…"; });

        initial = state();
        refresh();
    })();
    </script>
    <?php endif; ?>
</body>
</html>
