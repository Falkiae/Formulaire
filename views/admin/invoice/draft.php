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
        'price' => $money(Money::lineTvac((int) $l['unit_price_cents'], $invRate)),
    ], array_values(array_filter(
        $data['lines'],
        // L'arrondi TVA est recalculé à l'enregistrement : pas une ligne à saisir.
        static fn (array $l): bool => $l['description'] !== \Keepnew\Invoice\InvoiceService::ROUNDING_LABEL,
    )));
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
// Accountable enverra lui-même la facture complète pas encore payée, et
// toute facture qui doit passer par Peppol (entreprise belge, même payée).
$vatText = $val('bill_vat', \Keepnew\Customer\BillingProfile::formatVat((string) ($inv['bill_vat'] ?? '')));
$noVat = $company && trim($vatText) === '';
$peppol = $company && \Keepnew\Invoice\InvoiceService::needsPeppol([
    'bill_company' => 1, 'bill_vat' => \Keepnew\Customer\BillingProfile::normalizeVat($vatText) ?? '',
]);
$viaAccountable = $data['accountable_on'] && !$isTicket && (!$paid || $peppol);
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
        <header class="kn-dr-top">
            <p class="kn-dr-back"><a href="/admin/factures">← Factures</a><?php if ($data['job_id'] !== null): ?> · <a href="/admin/job/<?= (int) $data['job_id'] ?>">Prestation <?= $e((string) ($data['booking']['reference'] ?? '')) ?></a><?php endif; ?></p>
            <div class="kn-dr-top-row">
                <h1>Facture de <?= $e($customerName !== '' ? $customerName : 'client') ?> <span class="kn-dr-chip">Brouillon<span class="kn-dr-chip-kind">&nbsp;· <span id="kn-dr-kind-m"><?= $isTicket ? 'ticket' : 'facture complète' ?></span></span></span></h1>
                <div class="kn-dr-btns">
                    <button type="submit" form="kn-dr-form" name="action" value="apercu" formtarget="_blank" class="kn-btn kn-btn-ghost" id="kn-dr-preview">Aperçu PDF</button>
                    <button type="submit" form="kn-dr-form" name="action" value="enregistrer" class="kn-btn kn-btn-ghost kn-dr-hide-m">Enregistrer</button>
                    <button type="submit" form="kn-dr-form" name="action" value="emettre" class="kn-btn kn-btn-primary kn-dr-hide-m">Émettre la facture</button>
                </div>
            </div>
        </header>

        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <div class="kn-dr-grid">
            <form method="post" action="/admin/factures/<?= $id ?>/brouillon" class="kn-dr-form" id="kn-dr-form"
                  data-threshold="<?= (int) $data['threshold'] ?>" data-accountable="<?= $data['accountable_on'] ? '1' : '0' ?>"
                  data-paid="<?= $paid ? '1' : '0' ?>" data-customer-email="<?= $e((string) ($data['customer']['email'] ?? '')) ?>"
                  data-next-f="<?= $e((string) $data['next_numbers']['F']) ?>" data-next-t="<?= $e((string) $data['next_numbers']['T']) ?>" data-always="<?= $data['always_invoice'] !== null ? '1' : '0' ?>">
                <?= $data['csrf'] ?>

                <section class="kn-dr-card" aria-labelledby="h-bill">
                    <div class="kn-dr-card-head">
                        <h2 id="h-bill">Facturé à</h2>
                        <div class="kn-dr-kind" role="radiogroup" aria-label="Type de client">
                            <label><input type="radio" name="bill_kind" value="particulier"<?= !$company ? ' checked' : '' ?>> Particulier</label>
                            <label><input type="radio" name="bill_kind" value="entreprise"<?= $company ? ' checked' : '' ?>> Entreprise</label>
                        </div>
                    </div>
                    <div class="kn-dr-fields">
                        <label class="kn-dr-f">
                            <span><span class="kn-dr-if-co">Raison sociale</span><span class="kn-dr-if-pa">Nom du client</span></span>
                            <input type="text" name="bill_name" value="<?= $e($val('bill_name', (string) ($inv['bill_name'] ?? ''))) ?>" required maxlength="190">
                        </label>
                        <label class="kn-dr-f kn-dr-if-co">
                            <span>N° de TVA</span>
                            <input type="text" name="bill_vat" value="<?= $e($vatText) ?>" placeholder="BE 0123.456.789" maxlength="30" autocomplete="off">
                        </label>
                        <div class="kn-dr-novat kn-dr-if-co" id="kn-dr-novat"<?= $noVat ? '' : ' hidden' ?>>
                            <p><b>Il manque le n° de TVA.</b> Sans lui, la facture ne peut pas partir par Peppol, et elle ne se modifie plus une fois émise.</p>
                            <label class="kn-dr-check"><input type="checkbox" name="no_vat" value="1"> <span>Ce client n'a pas de n° de TVA <small>(association, copropriété…)</small></span></label>
                        </div>
                        <label class="kn-dr-f kn-dr-if-co">
                            <span>À l'attention de <small>facultatif</small></span>
                            <input type="text" name="bill_contact" value="<?= $e($val('bill_contact', (string) ($inv['bill_contact'] ?? ''))) ?>" maxlength="190">
                        </label>
                        <label class="kn-dr-f">
                            <span>E-mail pour la facture <small>vide : <?= $e((string) (($data['customer']['email'] ?? '') !== '' ? $data['customer']['email'] : 'aucun')) ?></small></span>
                            <input type="email" name="bill_email" value="<?= $e($val('bill_email', (string) ($inv['bill_email'] ?? ''))) ?>" maxlength="190" placeholder="<?= $e((string) ($data['customer']['email'] ?? '')) ?>">
                        </label>
                        <label class="kn-dr-f is-wide">
                            <span>Adresse de facturation</span>
                            <textarea name="bill_address" rows="2" maxlength="500"><?= $e($val('bill_address', (string) ($inv['bill_address'] ?? ''))) ?></textarea>
                        </label>
                        <?php if ($data['always_invoice'] !== null): ?>
                            <input type="hidden" name="bill_full" value="<?= $full ? '1' : '' ?>">
                            <p class="kn-dr-check kn-dr-if-pa"><?= $e($data['always_invoice']) ?> : toujours une facture complète.</p>
                        <?php else: ?>
                        <label class="kn-dr-check kn-dr-if-pa">
                            <input type="checkbox" name="bill_full" value="1"<?= $full ? ' checked' : '' ?>>
                            Le client veut une facture complète <small>(sinon ticket sous <?= $e($threshold) ?> €)</small>
                        </label>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="kn-dr-card" aria-labelledby="h-lines">
                    <div class="kn-dr-card-head">
                        <h2 id="h-lines">Lignes</h2>
                    </div>
                    <div class="kn-dr-lines" id="kn-dr-lines">
                        <div class="kn-dr-line kn-dr-line-th" aria-hidden="true">
                            <span>Intitulé</span><span>Qté</span><span>Prix unit. TVAC</span><span>Total</span><span></span>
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
                    <div class="kn-dr-foot">
                        <div class="kn-dr-add">
                            <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" id="kn-dr-add">+ Ligne</button>
                            <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" id="kn-dr-discount">+ Remise</button>
                        </div>
                        <dl class="kn-dr-sum">
                            <div><dt>Total HTVA</dt><dd id="kn-dr-ht">—</dd></div>
                            <div><dt><label for="kn-dr-rate">TVA</label>
                                <select name="vat_rate_bp" id="kn-dr-rate" class="kn-dr-rate">
                                    <?php foreach ($data['vat_rates'] as $bp => $label): ?>
                                        <option value="<?= (int) $bp ?>"<?= (int) $bp === $rate ? ' selected' : '' ?>><?= $e($label) ?></option>
                                    <?php endforeach; ?>
                                </select></dt><dd id="kn-dr-vat">—</dd></div>
                            <div class="is-total"><dt>Total TVAC</dt><dd id="kn-dr-ttc">—</dd></div>
                        </dl>
                    </div>
                </section>

                <section class="kn-dr-card" aria-labelledby="h-more">
                    <h2 id="h-more">Remarque</h2>
                    <label class="kn-dr-f is-wide">
                        <span>Imprimée sous les montants <small>facultatif : bon de commande, période, référence du client…</small></span>
                        <input type="text" name="note" value="<?= $e($val('note', (string) ($inv['note'] ?? ''))) ?>" maxlength="255">
                    </label>
                </section>
            </form>

            <aside class="kn-dr-side" aria-label="Ce qui se passera à l'émission">
                <section class="kn-dr-box">
                    <h2>Sera émise comme</h2>
                    <p class="kn-dr-big" id="kn-dr-kind"><?= $isTicket ? 'Ticket' : 'Facture complète' ?></p>
                    <p>Numéro donné à l'émission : <b class="kn-dr-nowrap" id="kn-dr-next"><?= $e((string) $data['next_numbers'][$isTicket ? 'T' : 'F']) ?></b>. Ensuite elle ne se modifie plus.</p>
                </section>

                <section class="kn-dr-box kn-dr-send">
                    <h2>Envoi</h2>
                    <input type="hidden" name="email_client" value="0" form="kn-dr-form">
                    <p id="kn-dr-send-acc"<?= $viaAccountable && !$peppol ? '' : ' hidden' ?>>Part vers <b>Accountable</b>, qui l'envoie au client et suit le paiement.</p>
                    <p id="kn-dr-send-pep"<?= $viaAccountable && $peppol ? '' : ' hidden' ?>>Part vers <b>Accountable</b> : c'est de là que vous l'envoyez au client <b>par Peppol</b><?= $paid ? ', même si elle est déjà payée' : '' ?>.</p>
                    <label class="kn-dr-check" id="kn-dr-send-mail"<?= !$viaAccountable && $clientEmail !== '' ? '' : ' hidden' ?>><input type="checkbox" name="email_client" value="1" form="kn-dr-form" checked<?= $viaAccountable || $clientEmail === '' ? ' disabled' : '' ?>> <span>L'envoyer au client par e-mail<br><small id="kn-dr-send-to"><?= $e($clientEmail) ?></small></span></label>
                    <p id="kn-dr-send-none"<?= !$viaAccountable && $clientEmail === '' ? '' : ' hidden' ?>>Client sans e-mail : à remettre en main propre.</p>
                </section>

                <section class="kn-dr-box">
                    <h2>Paiement</h2>
                    <p>
                        <?php if ($pay === null): ?>
                            <b>Aucun paiement noté</b>
                        <?php elseif ($paid): ?>
                            <b>Payée</b> · <?= $e($methodLabels[$pay['method']] ?? $pay['method']) ?>
                        <?php else: ?>
                            <b><?= $e(ucfirst($methodLabels[$pay['method']] ?? $pay['method'])) ?></b> · en attente
                        <?php endif; ?>
                    </p>
                    <?php if ($data['job_id'] !== null): ?><p><a href="/admin/job/<?= (int) $data['job_id'] ?>#paiement">Changer sur la fiche prestation ›</a></p><?php endif; ?>
                </section>

                <?php if ($data['booking'] !== null): ?>
                    <section class="kn-dr-box">
                        <h2>Prestation</h2>
                        <p>
                            <?php if ($data['job_id'] !== null): ?><a href="/admin/job/<?= (int) $data['job_id'] ?>"><?= $e((string) $data['booking']['reference']) ?></a><?php else: ?><?= $e((string) $data['booking']['reference']) ?><?php endif; ?>
                            <?php if ($data['service_date'] !== null): ?> · <?= $e(DateFmt::long($data['service_date'], false)) ?><?php endif; ?>
                        </p>
                        <p>Montant de la prestation : <b><?= $e($money((int) $data['booking']['total_cents'])) ?> €</b></p>
                        <p class="kn-dr-warn" id="kn-dr-diff" data-booking="<?= (int) $data['booking']['total_cents'] ?>" hidden>Le total de la facture est différent. Le montant à payer, lui, ne change pas : ajustez-le sur la fiche prestation si besoin.</p>
                    </section>
                <?php endif; ?>

                <div class="kn-dr-other">
                    <form method="post" action="/admin/factures/<?= $id ?>/brouillon" onsubmit="return confirm('Reprendre les lignes, les montants et « Facturé à » de la prestation ? Vos modifications seront perdues.');">
                        <?= $data['csrf'] ?>
                        <input type="hidden" name="action" value="reprendre">
                        <button type="submit" class="kn-dr-link">Reprendre depuis la prestation</button>
                    </form>
                    <form method="post" action="/admin/factures/<?= $id ?>/brouillon/supprimer" onsubmit="return confirm('Supprimer ce brouillon ? La prestation reviendra dans « À émettre ».');">
                        <?= $data['csrf'] ?>
                        <button type="submit" class="kn-dr-link is-danger">Supprimer le brouillon</button>
                    </form>
                </div>
            </aside>
        </div>

        <div class="kn-dr-mbar">
            <button type="submit" form="kn-dr-form" name="action" value="enregistrer" class="kn-btn kn-btn-ghost">Enregistrer</button>
            <button type="submit" form="kn-dr-form" name="action" value="emettre" class="kn-btn kn-btn-primary">Émettre la facture</button>
        </div>
    </main>

    <script>
    (function () {
        var box = document.getElementById("kn-dr-lines");
        var tpl = document.getElementById("kn-dr-tpl");
        var rateSel = document.getElementById("kn-dr-rate");
        var form = document.getElementById("kn-dr-form");
        var noVat = document.getElementById("kn-dr-novat");
        var dirty = false;
        // Les cases d'envoi sont dans la colonne de droite, hors du <form> :
        // reliées par l'attribut form, elles comptent comme le reste.
        document.querySelectorAll('[form="kn-dr-form"]').forEach(function (el) {
            el.addEventListener("change", function () { dirty = true; });
        });
        var num = function (v) {
            v = String(v || "").replace(/\s|€/g, "").replace(",", ".");
            return v === "" || isNaN(Number(v)) ? null : Number(v);
        };
        var eur = function (c) {
            var neg = c < 0; c = Math.abs(c);
            var s = (c / 100).toFixed(2).replace(".", ",").replace(/\B(?=(\d{3})+(?!\d))/g, " ");
            return (neg ? "− " : "") + s + " €";
        };
        // Même calcul que le serveur : HT unitaire arrondi ; le total TVAC est
        // la somme des lignes TVAC, base et TVA en découlent (Money::totalsFromTvacLines).
        function vatOf(c, rate) { var a = Math.abs(c); return (c < 0 ? -1 : 1) * Math.floor((a * rate + 5000) / 10000); }
        function lineTvac(c, rate) {
            var t = c + vatOf(c, rate);
            if (c >= 0) return t;
            for (var d = -1; d <= 1; d += 2) {
                var a = -t - d; // remise ronde : 10 € reste 10 € (Money::discountTvac)
                if (a % 5 === 0 && Math.floor((a * 10000 + Math.floor((10000 + rate) / 2)) / (10000 + rate)) === -c) return -a;
            }
            return t;
        }
        function netForTvac(t, rate) {
            if (t <= 0) return 0;
            var s = Math.floor((t * 10000 + Math.floor((10000 + rate) / 2)) / (10000 + rate));
            var ds = [0, -1, 1, -2, 2];
            for (var i = 0; i < ds.length; i++) { var n = s + ds[i]; if (n >= 0 && n + vatOf(n, rate) === t) return n; }
            return s;
        }
        function recompute() {
            var rate = Number(rateSel.value);
            var ht = 0, ttc = 0;
            box.querySelectorAll(".kn-dr-line:not(.kn-dr-line-th)").forEach(function (row) {
                var q = num(row.querySelector('[name="line_quantity[]"]').value);
                var p = num(row.querySelector('[name="line_price[]"]').value);
                var out = row.querySelector(".kn-dr-total");
                if (q === null) q = 1;
                if (p === null) { out.textContent = "—"; return; }
                var unitHt = Math.round(Math.round(p * 100) * 10000 / (10000 + rate));
                var lineHt = Math.round(q * unitHt);
                var lineTtc = lineTvac(lineHt, rate);
                ht += lineHt;
                ttc += lineTtc;
                out.textContent = eur(lineTtc);
            });
            ttc = Math.max(0, ttc);
            ht = netForTvac(ttc, rate);
            document.getElementById("kn-dr-ht").textContent = eur(ht);
            document.getElementById("kn-dr-vat").textContent = eur(ttc - ht);
            document.getElementById("kn-dr-ttc").textContent = eur(ttc);
            updateKind(ttc);
            var diff = document.getElementById("kn-dr-diff");
            if (diff) diff.hidden = Math.abs(ttc - Number(diff.dataset.booking)) < 1;
        }
        // Ticket ou facture complète, et qui l'envoie : suit ce qui est tapé.
        function updateKind(ttc) {
            var d = form.dataset;
            var company = (form.querySelector('[name="bill_kind"]:checked') || {}).value === "entreprise";
            var full = form.querySelector('[name="bill_full"]').checked;
            var ticket = d.always !== "1" && !company && !full && ttc < Number(d.threshold);
            document.getElementById("kn-dr-kind").textContent = ticket ? "Ticket" : "Facture complète";
            document.getElementById("kn-dr-next").textContent = ticket ? d.nextT : d.nextF;
            document.getElementById("kn-dr-kind-m").textContent = ticket ? "ticket" : "facture complète";
            var vat = form.querySelector('[name="bill_vat"]').value.replace(/[\s.\-\/]/g, "").toUpperCase();
            var peppol = company && /^(BE)?\d{9,10}$/.test(vat);
            noVat.hidden = !company || vat !== "";
            var viaAcc = d.accountable === "1" && !ticket && (d.paid !== "1" || peppol);
            var to = form.querySelector('[name="bill_email"]').value.trim() || d.customerEmail;
            var mail = document.getElementById("kn-dr-send-mail");
            document.getElementById("kn-dr-send-acc").hidden = !viaAcc || peppol;
            document.getElementById("kn-dr-send-pep").hidden = !viaAcc || !peppol;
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
            if (action === "apercu") { dirty = false; return; }
            if (action === "emettre") {
                if (!noVat.hidden && !noVat.querySelector("input").checked) {
                    e.preventDefault();
                    noVat.classList.add("is-asked");
                    noVat.scrollIntoView({ block: "center", behavior: "smooth" });
                    form.querySelector('[name="bill_vat"]').focus({ preventScroll: true });
                    return;
                }
                var send = document.querySelector('[name="email_client"][type="checkbox"]:not(:disabled)');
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
