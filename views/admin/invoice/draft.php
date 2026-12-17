<?php
/**
 * Vue : brouillon de facture — relire et modifier avant d'émettre.
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Support\Money;

$inv = $data['invoice'];
$id = (int) $inv['id'];
$form = is_array($data['form']) ? $data['form'] : null;
$rate = (int) ($form['vat_rate_bp'] ?? $inv['vat_rate_bp']);
$money = static fn (int $c): string => number_format($c / 100, 2, ',', ' ');
$qtyText = static function ($q): string {
    $f = (float) $q;

    return rtrim(rtrim(number_format($f, 2, ',', ''), '0'), ',');
};
// Valeurs affichées : ce qui vient d'être tapé (après une erreur), sinon le brouillon.
$val = static fn (string $k, string $fallback): string => $form !== null ? (string) ($form[$k] ?? '') : $fallback;
$company = $form !== null ? ($form['bill_kind'] ?? '') === 'entreprise' : (int) $inv['bill_company'] === 1;
$full = $form !== null ? !empty($form['bill_full']) : (int) $inv['bill_full'] === 1;
if ($form !== null) {
    $lines = array_map(static fn (array $l): array => [
        'description' => (string) $l['description'], 'quantity' => (string) $l['quantity'], 'price' => (string) $l['unit_ttc'],
    ], $form['lines'] ?? []);
} else {
    $invRate = (int) $inv['vat_rate_bp'];
    $lines = array_map(static fn (array $l): array => [
        'description' => (string) $l['description'],
        'quantity' => $qtyText($l['quantity']),
        'price' => $money(Money::addVat((int) $l['unit_price_cents'], $invRate)),
    ], $data['lines']);
}
if ($lines === []) {
    $lines[] = ['description' => '', 'quantity' => '1', 'price' => ''];
}
$customerName = trim((string) ($data['customer']['company_name'] ?? '')) !== ''
    ? (string) $data['customer']['company_name']
    : trim(($data['customer']['first_name'] ?? '') . ' ' . ($data['customer']['last_name'] ?? ''));
$kind = $data['kind'];
$isTicket = $kind['series'] === 'T';
$pay = $data['payment'];
$paid = $pay !== null && $pay['status'] === 'paid';
$methodLabels = ['qr' => 'QR code', 'transfer' => 'virement', 'cash' => 'cash', 'invoice' => 'sur facture', 'bancontact' => 'Bancontact', 'card' => 'carte'];
// Accountable enverra lui-même la facture complète pas encore payée.
$viaAccountable = $data['accountable_on'] && !$isTicket && !$paid;
$clientEmail = (string) $data['client_email'];
$threshold = $money((int) $data['threshold']);
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Brouillon de facture — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-dr">
        <p class="kn-dr-back"><a href="/admin/factures">← Factures</a><?php if ($data['job_id'] !== null): ?> · <a href="/admin/job/<?= (int) $data['job_id'] ?>">Fiche prestation</a><?php endif; ?></p>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <header class="kn-dr-head">
            <div>
                <p class="kn-dr-eyebrow">Brouillon · pas encore émis</p>
                <h1>Facture de <?= $e($customerName !== '' ? $customerName : 'client') ?></h1>
                <p class="kn-dr-sub">
                    <?php if ($data['service_date'] !== null): ?>Prestation du <?= $e(DateFmt::long($data['service_date'], false)) ?> · <?php endif; ?>
                    Sera émise comme <b id="kn-dr-kind"><?= $isTicket ? 'ticket simplifié' : 'facture complète' ?></b>.
                    Le numéro est donné à l'émission.
                </p>
            </div>
            <a class="kn-btn kn-btn-ghost kn-dr-pdf-link" href="/admin/factures/<?= $id ?>" target="_blank" rel="noopener">Aperçu PDF</a>
        </header>

        <div class="kn-dr-grid">
            <form method="post" action="/admin/factures/<?= $id ?>/brouillon" class="kn-dr-form" id="kn-dr-form"
                  data-threshold="<?= (int) $data['threshold'] ?>" data-accountable="<?= $data['accountable_on'] ? '1' : '0' ?>"
                  data-paid="<?= $paid ? '1' : '0' ?>" data-customer-email="<?= $e((string) ($data['customer']['email'] ?? '')) ?>">
                <?= $data['csrf'] ?>

                <section class="kn-set-card kn-dr-card" aria-labelledby="h-bill">
                    <h2 id="h-bill">Facturé à</h2>
                    <div class="kn-dr-kind" role="radiogroup" aria-label="Type de client">
                        <label><input type="radio" name="bill_kind" value="particulier"<?= !$company ? ' checked' : '' ?>> Particulier</label>
                        <label><input type="radio" name="bill_kind" value="entreprise"<?= $company ? ' checked' : '' ?>> Entreprise</label>
                    </div>
                    <div class="kn-dr-fields">
                        <label class="kn-dr-f is-wide">
                            <span><span class="kn-dr-if-co">Raison sociale</span><span class="kn-dr-if-pa">Nom du client</span></span>
                            <input type="text" name="bill_name" value="<?= $e($val('bill_name', (string) ($inv['bill_name'] ?? ''))) ?>" required maxlength="190">
                        </label>
                        <label class="kn-dr-f kn-dr-if-co">
                            <span>À l'attention de <small>(facultatif)</small></span>
                            <input type="text" name="bill_contact" value="<?= $e($val('bill_contact', (string) ($inv['bill_contact'] ?? ''))) ?>" maxlength="190">
                        </label>
                        <label class="kn-dr-f kn-dr-if-co">
                            <span>N° de TVA</span>
                            <input type="text" name="bill_vat" value="<?= $e($val('bill_vat', \Keepnew\Customer\BillingProfile::formatVat((string) ($inv['bill_vat'] ?? '')))) ?>" placeholder="BE 0123.456.789" maxlength="30" autocomplete="off">
                        </label>
                        <label class="kn-dr-f is-wide">
                            <span>Adresse de facturation</span>
                            <textarea name="bill_address" rows="3" maxlength="500"><?= $e($val('bill_address', (string) ($inv['bill_address'] ?? ''))) ?></textarea>
                        </label>
                        <label class="kn-dr-f is-wide">
                            <span>E-mail pour la facture <small>(si différent de <?= $e((string) ($data['customer']['email'] ?? '—')) ?>)</small></span>
                            <input type="email" name="bill_email" value="<?= $e($val('bill_email', (string) ($inv['bill_email'] ?? ''))) ?>" maxlength="190">
                        </label>
                        <label class="kn-dr-check kn-dr-if-pa">
                            <input type="checkbox" name="bill_full" value="1"<?= $full ? ' checked' : '' ?>>
                            Le client veut une facture complète <small>(sinon ticket simplifié sous <?= $e($threshold) ?> €)</small>
                        </label>
                    </div>
                </section>

                <section class="kn-set-card kn-dr-card" aria-labelledby="h-lines">
                    <div class="kn-dr-card-head">
                        <h2 id="h-lines">Lignes</h2>
                        <label class="kn-dr-rate">
                            <span>TVA</span>
                            <select name="vat_rate_bp" id="kn-dr-rate">
                                <?php foreach ($data['vat_rates'] as $bp => $label): ?>
                                    <option value="<?= (int) $bp ?>"<?= (int) $bp === $rate ? ' selected' : '' ?>><?= $e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </div>
                    <div class="kn-dr-lines" id="kn-dr-lines">
                        <div class="kn-dr-line kn-dr-line-th" aria-hidden="true">
                            <span>Intitulé</span><span>Qté</span><span>Prix unit. TVAC</span><span>Total TVAC</span><span></span>
                        </div>
                        <?php foreach ($lines as $n => $l): ?>
                            <div class="kn-dr-line">
                                <label class="kn-dr-desc"><span class="kn-visually-hidden">Intitulé</span>
                                    <input type="text" name="line_description[]" value="<?= $e($l['description']) ?>" maxlength="255" placeholder="Intitulé de la prestation"></label>
                                <label class="kn-dr-qty"><span class="kn-dr-mlab">Qté</span>
                                    <input type="text" name="line_quantity[]" value="<?= $e($l['quantity']) ?>" inputmode="decimal"></label>
                                <label class="kn-dr-price"><span class="kn-dr-mlab">Prix unit. TVAC</span>
                                    <span class="kn-dr-eur"><input type="text" name="line_price[]" value="<?= $e($l['price']) ?>" inputmode="decimal"> €</span></label>
                                <output class="kn-dr-total">—</output>
                                <button type="button" class="kn-dr-del" aria-label="Retirer la ligne" title="Retirer la ligne">×</button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <template id="kn-dr-tpl">
                        <div class="kn-dr-line">
                            <label class="kn-dr-desc"><span class="kn-visually-hidden">Intitulé</span>
                                <input type="text" name="line_description[]" value="" maxlength="255" placeholder="Intitulé de la prestation"></label>
                            <label class="kn-dr-qty"><span class="kn-dr-mlab">Qté</span>
                                <input type="text" name="line_quantity[]" value="1" inputmode="decimal"></label>
                            <label class="kn-dr-price"><span class="kn-dr-mlab">Prix unit. TVAC</span>
                                <span class="kn-dr-eur"><input type="text" name="line_price[]" value="" inputmode="decimal"> €</span></label>
                            <output class="kn-dr-total">—</output>
                            <button type="button" class="kn-dr-del" aria-label="Retirer la ligne" title="Retirer la ligne">×</button>
                        </div>
                    </template>
                    <div class="kn-dr-add">
                        <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" id="kn-dr-add">+ Ajouter une ligne</button>
                        <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" id="kn-dr-discount">+ Remise</button>
                    </div>
                    <dl class="kn-dr-sum">
                        <div><dt>Total HTVA</dt><dd id="kn-dr-ht">—</dd></div>
                        <div><dt>TVA <span id="kn-dr-rate-label"></span></dt><dd id="kn-dr-vat">—</dd></div>
                        <div class="is-total"><dt>Total TVAC</dt><dd id="kn-dr-ttc">—</dd></div>
                    </dl>
                    <?php if ($data['booking'] !== null): ?>
                        <p class="kn-dr-hint" id="kn-dr-diff" data-booking="<?= (int) $data['booking']['total_cents'] ?>" hidden>Le total diffère de la prestation (<?= $e($money((int) $data['booking']['total_cents'])) ?> €). Le paiement attendu, lui, ne change pas : ajustez-le sur la fiche prestation si besoin.</p>
                    <?php endif; ?>
                </section>

                <section class="kn-set-card kn-dr-card" aria-labelledby="h-more">
                    <h2 id="h-more">Remarque sur la facture</h2>
                    <label class="kn-dr-f is-wide">
                        <span>Imprimée sous les montants <small>(facultatif : n° de bon de commande, période, référence du client…)</small></span>
                        <input type="text" name="note" value="<?= $e($val('note', (string) ($inv['note'] ?? ''))) ?>" maxlength="255">
                    </label>
                    <p class="kn-dr-pay">
                        <b>Paiement :</b>
                        <?php if ($pay === null): ?>
                            aucun paiement noté.
                        <?php elseif ($paid): ?>
                            payée (<?= $e($methodLabels[$pay['method']] ?? $pay['method']) ?>) — la facture l'indiquera.
                        <?php else: ?>
                            <?= $e($methodLabels[$pay['method']] ?? $pay['method']) ?>, en attente — la facture indiquera comment payer.
                        <?php endif; ?>
                        <?php if ($data['job_id'] !== null): ?><a href="/admin/job/<?= (int) $data['job_id'] ?>">Changer sur la fiche prestation</a><?php endif; ?>
                    </p>
                </section>

                <div class="kn-set-save kn-dr-save">
                    <div class="kn-dr-send">
                        <input type="hidden" name="email_client" value="0">
                        <span id="kn-dr-send-acc"<?= $viaAccountable ? '' : ' hidden' ?>>Elle partira vers Accountable, qui l'enverra au client.</span>
                        <label class="kn-dr-check" id="kn-dr-send-mail"<?= !$viaAccountable && $clientEmail !== '' ? '' : ' hidden' ?>><input type="checkbox" name="email_client" value="1" checked<?= $viaAccountable || $clientEmail === '' ? ' disabled' : '' ?>> L'envoyer au client (<span id="kn-dr-send-to"><?= $e($clientEmail) ?></span>)</label>
                        <span id="kn-dr-send-none"<?= !$viaAccountable && $clientEmail === '' ? '' : ' hidden' ?>>Client sans e-mail : à remettre en main propre.</span>
                    </div>
                    <div class="kn-dr-btns">
                        <button type="submit" name="action" value="enregistrer" class="kn-btn kn-btn-ghost">Enregistrer</button>
                        <button type="submit" name="action" value="apercu" class="kn-btn kn-btn-ghost kn-dr-only-wide">Enregistrer et voir l'aperçu</button>
                        <button type="submit" name="action" value="emettre" class="kn-btn kn-btn-primary" id="kn-dr-issue">Émettre la facture</button>
                    </div>
                </div>
            </form>

            <aside class="kn-dr-preview" aria-label="Aperçu de la facture">
                <iframe src="/admin/factures/<?= $id ?>?v=<?= $e(rawurlencode((string) ($inv['updated_at'] ?? ''))) ?>#toolbar=0&amp;view=FitH" title="Aperçu PDF du brouillon"></iframe>
                <p class="kn-dr-hint">Aperçu du brouillon enregistré. Après une modification : « Enregistrer et voir l'aperçu ».</p>
            </aside>
        </div>

        <div class="kn-dr-other">
            <form method="post" action="/admin/factures/<?= $id ?>/brouillon" onsubmit="return confirm('Reprendre les lignes, les montants et « Facturé à » de la prestation ? Vos modifications seront perdues.');">
                <?= $data['csrf'] ?>
                <input type="hidden" name="action" value="reprendre">
                <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Reprendre depuis la prestation</button>
            </form>
            <form method="post" action="/admin/factures/<?= $id ?>/brouillon/supprimer" onsubmit="return confirm('Supprimer ce brouillon ? La prestation reviendra dans « À facturer ».');">
                <?= $data['csrf'] ?>
                <button type="submit" class="kn-btn kn-btn-danger kn-btn-sm">Supprimer le brouillon</button>
            </form>
        </div>
    </main>

    <script>
    (function () {
        var box = document.getElementById("kn-dr-lines");
        var tpl = document.getElementById("kn-dr-tpl");
        var rateSel = document.getElementById("kn-dr-rate");
        var form = document.getElementById("kn-dr-form");
        var dirty = false;
        var num = function (v) {
            v = String(v || "").replace(/\s|€/g, "").replace(",", ".");
            return v === "" || isNaN(Number(v)) ? null : Number(v);
        };
        var eur = function (c) {
            var neg = c < 0; c = Math.abs(c);
            var s = (c / 100).toFixed(2).replace(".", ",").replace(/\B(?=(\d{3})+(?!\d))/g, " ");
            return (neg ? "− " : "") + s + " €";
        };
        // Même calcul que le serveur : HT unitaire arrondi, TVA sur le total HT.
        function recompute() {
            var rate = Number(rateSel.value);
            var ht = 0;
            box.querySelectorAll(".kn-dr-line:not(.kn-dr-line-th)").forEach(function (row) {
                var q = num(row.querySelector('[name="line_quantity[]"]').value);
                var p = num(row.querySelector('[name="line_price[]"]').value);
                var out = row.querySelector(".kn-dr-total");
                if (q === null) q = 1;
                if (p === null) { out.textContent = "—"; return; }
                var unitHt = Math.round(Math.round(p * 100) * 10000 / (10000 + rate));
                var lineHt = Math.round(q * unitHt);
                ht += lineHt;
                out.textContent = eur(lineHt + Math.round(lineHt * rate / 10000));
            });
            var vat = Math.round(ht * rate / 10000);
            document.getElementById("kn-dr-ht").textContent = eur(ht);
            document.getElementById("kn-dr-vat").textContent = eur(vat);
            document.getElementById("kn-dr-ttc").textContent = eur(ht + vat);
            updateKind(ht + vat);
            document.getElementById("kn-dr-rate-label").textContent = rateSel.options[rateSel.selectedIndex].text;
            var diff = document.getElementById("kn-dr-diff");
            if (diff) diff.hidden = Math.abs(ht + vat - Number(diff.dataset.booking)) < 2;
        }
        // Ticket ou facture complète, et qui l'envoie : suit ce qui est tapé.
        function updateKind(ttc) {
            var d = form.dataset;
            var company = (form.querySelector('[name="bill_kind"]:checked') || {}).value === "entreprise";
            var full = form.querySelector('[name="bill_full"]').checked;
            var ticket = !company && !full && ttc < Number(d.threshold);
            document.getElementById("kn-dr-kind").textContent = ticket ? "ticket simplifié" : "facture complète";
            var viaAcc = d.accountable === "1" && !ticket && d.paid !== "1";
            var to = form.querySelector('[name="bill_email"]').value.trim() || d.customerEmail;
            var mail = document.getElementById("kn-dr-send-mail");
            document.getElementById("kn-dr-send-acc").hidden = !viaAcc;
            mail.hidden = viaAcc || to === "";
            mail.querySelector("input").disabled = mail.hidden;
            document.getElementById("kn-dr-send-to").textContent = to;
            document.getElementById("kn-dr-send-none").hidden = viaAcc || to !== "";
        }
        function addLine(desc, price) {
            var row = tpl.content.firstElementChild.cloneNode(true);
            box.appendChild(row);
            if (desc) row.querySelector('[name="line_description[]"]').value = desc;
            if (price) row.querySelector('[name="line_price[]"]').value = price;
            (price ? row.querySelector('[name="line_price[]"]') : row.querySelector('[name="line_description[]"]')).focus();
            dirty = true;
            recompute();
        }
        document.getElementById("kn-dr-add").addEventListener("click", function () { addLine("", ""); });
        document.getElementById("kn-dr-discount").addEventListener("click", function () { addLine("Remise", "-"); });
        box.addEventListener("click", function (e) {
            var btn = e.target.closest(".kn-dr-del");
            if (!btn) return;
            var rows = box.querySelectorAll(".kn-dr-line:not(.kn-dr-line-th)");
            if (rows.length <= 1) { rows[0].querySelectorAll("input").forEach(function (i) { i.value = i.name === "line_quantity[]" ? "1" : ""; }); }
            else btn.closest(".kn-dr-line").remove();
            dirty = true;
            recompute();
        });
        form.addEventListener("input", function () { dirty = true; recompute(); });
        form.addEventListener("change", recompute);
        form.addEventListener("submit", function (e) {
            var action = e.submitter ? e.submitter.value : "";
            if (action === "emettre") {
                var send = form.querySelector('[name="email_client"][type="checkbox"]:not(:disabled)');
                var msg = "Émettre la facture ? Elle reçoit son numéro et ne pourra plus être modifiée (seulement annulée par une note de crédit).";
                if (send && send.checked) msg += "\n\nElle part ensuite au client par e-mail.";
                if (!confirm(msg)) { e.preventDefault(); return; }
            }
            dirty = false;
        });
        window.addEventListener("beforeunload", function (e) { if (dirty) { e.preventDefault(); e.returnValue = ""; } });
        recompute();
    })();
    </script>
</body>
</html>
