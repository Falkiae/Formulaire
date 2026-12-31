<?php
/**
 * Vue : nouvel abonnement (ou renouvellement) — client, ce qui est inclus,
 * passages réguliers, puis aperçu des dates vérifiées avant création.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Subscription\SubscriptionService;

$old = $data['old'];
$errors = $data['errors'];
$customer = $data['customer'];
$renews = $data['renews'];
$val = static fn (string $k, string $d = ''): string => (string) (($old[$k] ?? '') !== '' ? $old[$k] : $d);
$err = static fn (string $k): ?string => $errors[$k] ?? null;
$kind = $val('kind', 'new') === 'reprise' ? 'reprise' : 'new';
$today = \Keepnew\Support\Clock::toDisplay(\Keepnew\Support\Clock::nowUtc());
$service = $val('service');
// Premier passage proposé : le prochain jour ouvrable.
$next = $today->modify('+1 weekday');
while (\Keepnew\TimeClock\BelgianCalendar::isHoliday($next->format('Y-m-d'))) {
    $next = $next->modify('+1 weekday');
}
$next = $next->format('Y-m-d');
$today = $today->format('Y-m-d');
$sr = SubscriptionService::ruleOf($val('rhythm', 'monthly_nth'), $today);
$sr['first_date'] = $val('first_date', $next);
$sr['technician_id'] = (int) $val('technician_id');
$srErrors = $errors;
$srTechs = $data['technicians'];
$srFirstLabel = 'Premier passage';
$srSub = [
    'arrival_from' => $val('arrival_from', '08:30'), 'arrival_to' => $val('arrival_to', '09:30'), 'cars' => (int) $val('cars_per_passage', '1'),
    'addresses' => $customer['addresses'] ?? [], 'address_id' => (int) $val('address_id'), 'passages' => $val('passages'),
];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $renews !== null ? 'Renouveler un abonnement' : 'Nouvel abonnement' ?> — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>

    <main class="kn-wrap kn-ab kn-ab-new">
        <a class="kn-cf-back" href="<?= $renews !== null ? '/admin/abonnement/' . (int) $renews['id'] : '/admin/abonnements' ?>">‹ <?= $renews !== null ? 'Abonnement en cours' : 'Abonnements' ?></a>
        <h1><?= $renews !== null ? 'Renouveler l\'abonnement' : 'Nouvel abonnement' ?></h1>
        <?php if ($errors !== []): ?>
            <p class="kn-alert kn-alert-error" role="alert"><?= $e((string) reset($errors)) ?></p>
        <?php endif; ?>

        <form method="post" action="/admin/abonnements" class="kn-ab-form kn-two-col kn-two-even" id="kn-ab-form">
            <?= $data['csrf'] ?>
            <?php if ($renews !== null): ?><input type="hidden" name="renews_id" value="<?= (int) $renews['id'] ?>"><?php endif; ?>

            <div class="kn-ab-steps">
            <section class="kn-cf-card kn-ab-step">
                <h2><span class="kn-ab-num">1</span> Client et type</h2>
                <input type="hidden" name="customer_id" id="kn-ab-customer" value="<?= $customer !== null ? (int) $customer['id'] : '' ?>">
                <div class="kn-ab-client" id="kn-ab-client"<?= $customer === null ? ' hidden' : '' ?>>
                    <b id="kn-ab-client-name"><?= $e($customer['name'] ?? '') ?></b>
                    <small id="kn-ab-client-mail"><?= $e($customer['email'] ?? '') ?></small>
                    <button type="button" class="kn-linkbtn" id="kn-ab-client-change">Changer</button>
                </div>
                <div class="kn-field kn-ab-search" id="kn-ab-search"<?= $customer !== null ? ' hidden' : '' ?>>
                    <label for="kn-ab-q">Client</label>
                    <input type="search" id="kn-ab-q" placeholder="Nom, entreprise, téléphone ou e-mail…" autocomplete="off">
                    <ul class="kn-ab-results" id="kn-ab-results" role="listbox" hidden></ul>
                    <small class="kn-muted">Client absent ? <a href="/admin/clients/nouveau" target="_blank" rel="noopener">Créez-le</a>, puis cherchez-le ici.</small>
                </div>
                <?php if ($err('customer_id')): ?><p class="kn-ab-err"><?= $e($err('customer_id')) ?></p><?php endif; ?>

                <div class="kn-ab-kinds" role="radiogroup" aria-label="Type d'abonnement">
                    <label class="kn-ab-kind">
                        <input type="radio" name="kind" value="new"<?= $kind === 'new' ? ' checked' : '' ?>>
                        <span><b>Nouvel abonnement</b><small>Le client paie maintenant : un brouillon de facture est créé, à valider dans Finances.</small></span>
                    </label>
                    <label class="kn-ab-kind">
                        <input type="radio" name="kind" value="reprise"<?= $kind === 'reprise' ? ' checked' : '' ?>>
                        <span><b>Reprise d'un abonnement en cours</b><small>Déjà payé dans l'ancien outil : pas de facture. Début dans le passé et nettoyages déjà utilisés.</small></span>
                    </label>
                </div>
            </section>

            <section class="kn-cf-card kn-ab-step">
                <h2><span class="kn-ab-num">2</span> Ce qui est inclus</h2>
                <div class="kn-ab-grid2">
                    <label class="kn-field kn-ab-span2">
                        <span>Prestation incluse (1 voiture = 1 nettoyage)</span>
                        <select name="service" id="kn-ab-service" required>
                            <option value="">Choisir…</option>
                            <?php foreach ($data['services'] as $g): ?>
                                <optgroup label="<?= $e($g['category']) ?>">
                                    <?php foreach ($g['options'] as $o): ?>
                                        <option value="<?= $e($o['value']) ?>" data-price="<?= (int) round($o['price'] * 1.21) ?>"<?= in_array((int) $o['value'], $data['utility_ids'] ?? [], true) ? ' data-utilities="1"' : '' ?><?= $o['value'] === $service ? ' selected' : '' ?>><?= $e($o['label']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($err('service_id')): ?><small class="kn-ab-err"><?= $e($err('service_id')) ?></small><?php endif; ?>
                    </label>
                    <label class="kn-field">
                        <span>Nombre de nettoyages</span>
                        <input type="number" name="total_cleanings" id="kn-ab-total" min="1" max="999" value="<?= $e($val('total_cleanings')) ?>" required>
                        <?php if ($err('total_cleanings')): ?><small class="kn-ab-err"><?= $e($err('total_cleanings')) ?></small><?php endif; ?>
                    </label>
                    <label class="kn-field">
                        <span>Prix total TVAC <small class="kn-ab-reprise-hint">(pour information en reprise)</small></span>
                        <input type="text" name="price" id="kn-ab-price" inputmode="decimal" value="<?= $e($val('price')) ?>" placeholder="1 680,00">
                        <small class="kn-muted" id="kn-ab-unit"></small>
                        <?php if ($err('price')): ?><small class="kn-ab-err"><?= $e($err('price')) ?></small><?php endif; ?>
                    </label>
                    <label class="kn-field kn-ab-reprise">
                        <span>Déjà utilisés avant la reprise</span>
                        <input type="number" name="used_before" min="0" max="998" value="<?= $e($val('used_before', '0')) ?>">
                        <?php if ($err('used_before')): ?><small class="kn-ab-err"><?= $e($err('used_before')) ?></small><?php endif; ?>
                    </label>
                    <label class="kn-field">
                        <span><span class="kn-ab-reprise-hint">Date de début réelle</span><span class="kn-ab-new-hint">Début</span></span>
                        <input type="date" name="start_date" value="<?= $e($val('start_date', $today)) ?>" required>
                        <?php if ($err('start_date')): ?><small class="kn-ab-err"><?= $e($err('start_date')) ?></small><?php endif; ?>
                    </label>
                    <label class="kn-field">
                        <span>Date limite <small>(facultatif)</small></span>
                        <input type="date" name="limit_date" value="<?= $e($val('limit_date')) ?>">
                        <small class="kn-muted">Vide : valable jusqu'à épuisement.</small>
                        <?php if ($err('limit_date')): ?><small class="kn-ab-err"><?= $e($err('limit_date')) ?></small><?php endif; ?>
                    </label>
                    <label class="kn-field kn-ab-span2">
                        <span>Note interne <small>(facultatif)</small></span>
                        <input type="text" name="note" maxlength="2000" value="<?= $e($val('note')) ?>" placeholder="Clés à l'accueil, parking derrière le bâtiment…">
                    </label>
                </div>
            </section>

            <section class="kn-cf-card kn-ab-step">
                <h2><span class="kn-ab-num">3</span> Passages réguliers</h2>
                <?php include dirname(__DIR__) . '/series/_rhythm.php'; ?>
                <div data-ab-util hidden>
                    <?php $uaName = 'utilities'; $uaTitle = null; $uaValue = $val('utilities') ?: null; include dirname(__DIR__) . '/_utilities_ask.php'; ?>
                    <p class="kn-muted kn-mt-sm">Une seule réponse pour tous les passages. Les abonnements se font sur place : sans eau ni électricité, ils ne sont pas possibles.</p>
                    <?php if ($err('utilities')): ?><small class="kn-ab-err"><?= $e($err('utilities')) ?></small><?php endif; ?>
                </div>
            </section>
            <?php include dirname(__DIR__) . '/series/_warn.php'; ?>
            </div>
            <aside class="kn-two-side">
                <?php
                $spKind = 'sub-new';
                $spSeries = 0;
                $spRows = $val('rows_json');
                $spEmail = '';
                $spUrl = '/admin/abonnements/apercu';
                $spTechs = $data['technicians'];
                $spCanMute = $data['can_mute'];
                $spNotify = $val('notify', '1') !== '0';
                include dirname(__DIR__) . '/series/_preview.php';
                ?>
                <?php if (!empty($data['welcome_later'])): ?><p class="kn-muted kn-ab-reprise">L'e-mail de bienvenue d'un abonnement repris part depuis Réglages → Lancement.</p><?php endif; ?>
            </aside>
        </form>
    </main>
    <script>
    (function () {
        var form = document.getElementById("kn-ab-form");
        function setKind() {
            var reprise = form.querySelector("input[name=kind]:checked").value === "reprise";
            form.classList.toggle("is-reprise", reprise);
        }
        form.querySelectorAll("input[name=kind]").forEach(function (r) { r.addEventListener("change", setKind); });
        setKind();

        // Prix par voiture et prix normal.
        var svc = document.getElementById("kn-ab-service"), total = document.getElementById("kn-ab-total"),
            price = document.getElementById("kn-ab-price"), unit = document.getElementById("kn-ab-unit"),
            utilities = form.querySelector("[data-ab-util]");
        var eur = function (c) { return (c / 100).toLocaleString("fr-BE", { minimumFractionDigits: 0, maximumFractionDigits: 2 }) + " €"; };
        function update() {
            var opt = svc.options[svc.selectedIndex], normal = opt && opt.dataset.price ? +opt.dataset.price : 0;
            var n = +total.value || 0, p = parseFloat((price.value || "").replace(/\s/g, "").replace(",", ".")) || 0;
            var parts = [];
            if (n > 0 && p > 0) parts.push(eur(Math.round(p * 100 / n)) + " / voiture");
            if (normal > 0) parts.push("prix normal : " + eur(normal) + " / voiture");
            unit.textContent = parts.join(" · ");
            utilities.hidden = !(opt && opt.dataset.utilities);
        }
        [svc, total, price].forEach(function (el) { el.addEventListener("input", update); el.addEventListener("change", update); });
        update();

        // Recherche du client.
        var q = document.getElementById("kn-ab-q"), list = document.getElementById("kn-ab-results"),
            box = document.getElementById("kn-ab-client"), search = document.getElementById("kn-ab-search"),
            hidden = document.getElementById("kn-ab-customer"), addr = document.getElementById("rh-address"), timer;
        function pick(c) {
            hidden.value = c.id;
            document.getElementById("kn-ab-client-name").textContent = c.name;
            document.getElementById("kn-ab-client-mail").textContent = c.email;
            addr.innerHTML = "";
            c.addresses.forEach(function (a) {
                var o = document.createElement("option"); o.value = a.id; o.textContent = a.label; addr.appendChild(o);
            });
            if (!c.addresses.length) {
                var o = document.createElement("option"); o.value = ""; o.textContent = "Aucune adresse : ajoutez-la sur la fiche client"; addr.appendChild(o);
            }
            box.hidden = false; search.hidden = true; list.hidden = true;
        }
        document.getElementById("kn-ab-client-change").addEventListener("click", function () {
            box.hidden = true; search.hidden = false; q.value = ""; q.focus();
        });
        q.addEventListener("input", function () {
            clearTimeout(timer);
            var v = q.value.trim();
            if (v.length < 2) { list.hidden = true; return; }
            timer = setTimeout(function () {
                fetch("/admin/clients/recherche?q=" + encodeURIComponent(v), { credentials: "same-origin" })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        list.innerHTML = "";
                        (d.customers || []).forEach(function (c) {
                            var li = document.createElement("li"), b = document.createElement("button");
                            b.type = "button"; b.setAttribute("role", "option");
                            var n = document.createElement("b"); n.textContent = c.name;
                            var s = document.createElement("small"); s.textContent = [c.email, c.phone].filter(Boolean).join(" · ");
                            b.appendChild(n); b.appendChild(s);
                            b.addEventListener("click", function () { pick(c); });
                            li.appendChild(b); list.appendChild(li);
                        });
                        if (!list.children.length) {
                            var li = document.createElement("li"); li.className = "kn-muted"; li.textContent = "Aucun client trouvé."; list.appendChild(li);
                        }
                        list.hidden = false;
                    });
            }, 220);
        });
    })();
    </script>
    <script src="/assets/admin-notify.js"></script>
    <script src="/assets/admin-series.js"></script>
</body>
</html>
