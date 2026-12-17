<?php
/**
 * Vue : app technicien, écran 3 « Fin d'intervention ».
 * Détail à payer (modifiable via « Modifier la prestation »), mode de paiement (QR code, virement, cash, sur
 * facture), signature du client, puis un seul bouton qui clôture tout.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$j = $data['job'];
$id = (int) $j['id'];
$due = (int) $j['total_cents'];
$eur = static fn (int $c): string => str_replace(',00', '', number_format($c / 100, 2, ',', ' ')) . ' €';
$paid = $data['paid'];
$changes = $data['changes'];
$bp = (int) $data['vat_bp'];
$tvac = static fn (int $ht): int => $ht + \Keepnew\Support\Money::vat($ht, $bp);
$company = $data['company'];
$min = $data['minutes_on_site'];
$onSite = $min === null ? null : ($min >= 60 ? intdiv($min, 60) . ' h ' . str_pad((string) ($min % 60), 2, '0', STR_PAD_LEFT) : $min . ' min') . ' sur place';
$methods = [
    'qr' => ['QR code', 'scanné par le client'],
    'cash' => ['Cash', 'reçu en main'],
    'transfer' => ['Virement', 'le client le fera'],
    'invoice' => ['Sur facture', 'envoyée par le bureau'],
];

$title = "Fin d'intervention";
include __DIR__ . '/_head.php';
?>
<body>
    <header class="tk-bar">
        <a class="tk-back" href="/tech/job/<?= $id ?>" aria-label="Retour à l'intervention">‹</a>
        <span class="tk-bar-title">
            <b>Fin d'intervention</b>
            <span><?= $e(trim($j['first_name'] . ' ' . $j['last_name']) . ($onSite ? ' · ' . $onSite : '')) ?></span>
        </span>
    </header>

    <form method="post" action="/tech/job/<?= $id ?>/terminer" id="tk-finish">
        <?= $data['csrf'] ?>
        <input type="hidden" name="signature" id="tk-sig-data">

        <main class="tk-main has-foot">
            <?php if (!empty($data['error'])): ?>
                <p class="tk-flash is-error" role="alert"><?= $e($data['error']) ?></p>
            <?php elseif (!empty($data['ok'])): ?>
                <p class="tk-flash" role="status"><?= $e($data['ok']) ?></p>
            <?php endif; ?>

            <section class="tk-card" aria-labelledby="h-total">
                <div class="tk-ed-head">
                    <h2 id="h-total"><?= $paid !== null ? 'Montant' : 'À payer' ?></h2>
                    <?php if ($changes !== null): ?><span class="tk-ed-badge">Modifiée sur place</span><?php endif; ?>
                </div>
                <?php foreach ($data['items'] as $it): ?>
                    <?php $tags = $changes['tags'][(int) $it['id']] ?? []; ?>
                    <div class="tk-line">
                        <span><?= (int) $it['quantity'] > 1 ? (int) $it['quantity'] . ' × ' : '' ?><?= $e($it['label_snapshot'] ?: 'Prestation') ?><?php foreach ($tags as $t): ?> <span class="tk-ed-tag<?= $t === 'ajouté' ? ' is-new' : '' ?>"><?= $e($t) ?></span><?php endforeach; ?></span>
                        <span class="tk-line-price"><?= $e($eur($tvac((int) $it['line_total_cents']))) ?></span>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($changes['removed'] ?? [] as $r): ?>
                    <div class="tk-line is-removed">
                        <span><s><?= (int) $r['qty'] > 1 ? (int) $r['qty'] . ' × ' : '' ?><?= $e($r['label']) ?></s> <span class="tk-ed-tag">retiré</span></span>
                        <span class="tk-line-price"><s><?= $e($eur($tvac((int) $r['line_total']))) ?></s></span>
                    </div>
                <?php endforeach; ?>
                <div class="tk-total">
                    <b>Total TVAC</b>
                    <span class="tk-total-amt">
                        <?php if ($changes !== null && (int) $changes['total'] !== $due): ?><span class="tk-muted">prévu : <s><?= $e($eur((int) $changes['total'])) ?></s></span><?php endif; ?>
                        <b id="tk-total-show"><?= $e($eur($due)) ?></b>
                    </span>
                </div>
                <?php if ($paid !== null): ?>
                    <p class="tk-flash" style="margin:0;">Déjà payé : <?= $e($eur((int) $paid['amount_cents'])) ?>.<?= (int) $paid['amount_cents'] < $due ? ' Reste à encaisser : ' . $e($eur($due - (int) $paid['amount_cents'])) . ', le bureau s\'en occupe.' : ' Rien à encaisser.' ?></p>
                <?php endif; ?>
                <?php if ($data['locked'] === null): ?>
                    <a class="tk-btn" href="/tech/job/<?= $id ?>/modifier?depuis=fin">Modifier la prestation</a>
                    <?php if ($changes !== null): ?><p class="tk-muted" style="margin:0;font-size:13px;">Le client, le bureau, la facture et le planning voient le nouveau détail.</p><?php endif; ?>
                <?php endif; ?>
            </section>

            <?php if ($paid === null): ?>
                <fieldset class="tk-pay">
                    <legend>Paiement</legend>
                    <div class="tk-pay-grid">
                        <?php foreach ($methods as $key => [$label, $hint]): ?>
                            <label class="tk-choice">
                                <input type="radio" name="method" value="<?= $key ?>" required>
                                <?= $e($label) ?><small><?= $e($hint) ?></small>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="tk-qr" id="tk-qr" aria-live="polite">
                        <?php if ($company['iban'] === ''): ?>
                            <p style="margin:0;font-size:15px;">Le QR code n'est pas encore configuré. Le bureau doit saisir l'IBAN dans <b>Réglages → Entreprise</b>.</p>
                        <?php else: ?>
                            <div class="tk-qr-box" id="tk-qr-box" role="img" aria-label="QR code de paiement"></div>
                            <b id="tk-qr-amount"><?= $e($eur($due)) ?></b>
                            <span class="tk-muted">Le client scanne avec l'app de sa banque, puis vous montre la confirmation.</span>
                        <?php endif; ?>
                    </div>
                </fieldset>
            <?php endif; ?>

            <?php
            $bill = $data['bill'];
            $billSummary = \Keepnew\Customer\BillingProfile::summary($bill);
            ?>
            <details class="tk-card tk-bill" id="tk-bill"<?= $bill['kind'] === 'entreprise' ? ' open' : '' ?>>
                <summary><?= $bill['kind'] === 'entreprise' ? 'Facturer à : ' . $e($billSummary) : 'Facture au nom d\'une entreprise ? Compléter la facturation' ?></summary>
                <?php $fieldClass = 'tk-field'; $billId = 'tk-bill'; include dirname(__DIR__) . '/_billing_fields.php'; ?>
                <p class="tk-muted" style="margin:10px 0 0;font-size:13px;">Le bureau relit la facture puis l'envoie au client : il peut encore corriger ces informations.</p>
            </details>

            <section class="tk-card" aria-labelledby="h-sign">
                <div class="tk-sighead">
                    <h2 id="h-sign">Signature du client</h2>
                    <button type="button" class="tk-link" id="tk-sig-clear">Effacer</button>
                </div>
                <div class="tk-sigbox">
                    <canvas id="tk-sig" aria-label="Zone de signature"></canvas>
                    <span id="tk-sig-hint">« Travail réalisé, je suis satisfait »</span>
                </div>
            </section>

            <p class="tk-muted" style="margin:0;padding:0 4px;">La prestation passe « Terminée » dans l'admin dès la validation.</p>
        </main>

        <div class="tk-foot">
            <button class="tk-cta is-go" type="submit" id="tk-submit"<?= $paid === null ? ' disabled' : '' ?>><?= $paid === null ? 'Choisissez le paiement' : 'Valider la fin' ?></button>
        </div>
    </form>

    <script src="/assets/vendor/qrcode/qrcode.js"></script>
    <script>
    (function () {
        "use strict";
        var DUE = <?= (int) $due ?>;
        var PAID = <?= $paid !== null ? 'true' : 'false' ?>;
        var CO = <?= json_encode(['name' => $company['name'], 'iban' => $company['iban'], 'bic' => $company['bic'], 'ref' => (string) $j['reference']], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        var LABEL = { qr: "par QR code", cash: "en cash", transfer: "par virement", invoice: "sur facture" };
        var form = document.getElementById("tk-finish");
        var submit = document.getElementById("tk-submit");
        var billOpened = false;

        function cents() { return DUE; }
        function fmt(c) {
            var s = (c / 100).toFixed(2).replace(".", ",").replace(",00", "");
            return s.replace(/\B(?=(\d{3})+(?!\d))/g, " ") + " €";
        }
        function method() {
            var r = form.querySelector('input[name="method"]:checked');
            return r ? r.value : null;
        }

        // QR code de virement européen (EPC069-12) : lu par toutes les apps bancaires belges.
        function drawQr() {
            var box = document.getElementById("tk-qr-box");
            if (!box || typeof qrcode === "undefined" || !CO.iban) return;
            var c = cents();
            var payload = ["BCD", "002", "1", "SCT", CO.bic || "", (CO.name || "").slice(0, 70), CO.iban,
                c > 0 ? "EUR" + (c / 100).toFixed(2) : "", "", "", (CO.ref || "").slice(0, 140)].join("\n");
            qrcode.stringToBytes = qrcode.stringToBytesFuncs["UTF-8"];
            var qr = qrcode(0, "M");
            qr.addData(payload, "Byte");
            qr.make();
            box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 16, scalable: true });
            var amt = document.getElementById("tk-qr-amount");
            if (amt) amt.textContent = fmt(c);
        }

        function refresh() {
            var c = cents();
            var total = document.getElementById("tk-total-show");
            if (total) total.textContent = fmt(c);
            if (PAID) return;
            var m = method();
            var qrPanel = document.getElementById("tk-qr");
            qrPanel.classList.toggle("is-open", m === "qr");
            if (m === "qr") {
                var wasOpen = qrPanel.dataset.shown === "1";
                drawQr();
                // Le QR s'ouvre sous la barre du bas : on le remonte au centre une fois.
                if (!wasOpen) { qrPanel.dataset.shown = "1"; qrPanel.scrollIntoView({ block: "center", behavior: "smooth" }); }
            } else {
                qrPanel.dataset.shown = "";
            }
            // « Sur facture » : on ouvre « Facturer à » pour vérifier à qui l'adresser.
            if (m === "invoice" && !billOpened) { billOpened = true; var b = document.getElementById("tk-bill"); if (b && !b.open) { b.open = true; b.scrollIntoView({ block: "start", behavior: "smooth" }); } }
            submit.disabled = !m;
            submit.textContent = m ? "Valider · " + fmt(c) + " " + LABEL[m] : "Choisissez le paiement";
        }

        form.addEventListener("change", refresh);

        // Signature au doigt.
        var canvas = document.getElementById("tk-sig");
        var ctx = canvas.getContext("2d");
        var drawing = false, signed = false;
        function resize() {
            var r = canvas.getBoundingClientRect(), dpr = window.devicePixelRatio || 1;
            canvas.width = Math.round(r.width * dpr); canvas.height = Math.round(r.height * dpr);
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            ctx.lineWidth = 2.5; ctx.lineCap = "round"; ctx.lineJoin = "round"; ctx.strokeStyle = "#1B2A4A";
            signed = false; document.getElementById("tk-sig-hint").hidden = false;
        }
        resize();
        function pos(ev) { var r = canvas.getBoundingClientRect(); return { x: ev.clientX - r.left, y: ev.clientY - r.top }; }
        canvas.addEventListener("pointerdown", function (ev) {
            drawing = true; canvas.setPointerCapture(ev.pointerId);
            var p = pos(ev); ctx.beginPath(); ctx.moveTo(p.x, p.y);
            document.getElementById("tk-sig-hint").hidden = true;
            ev.preventDefault();
        });
        canvas.addEventListener("pointermove", function (ev) {
            if (!drawing) return;
            var p = pos(ev); ctx.lineTo(p.x, p.y); ctx.stroke(); signed = true;
        });
        ["pointerup", "pointercancel"].forEach(function (t) { canvas.addEventListener(t, function () { drawing = false; }); });
        document.getElementById("tk-sig-clear").addEventListener("click", function () {
            ctx.clearRect(0, 0, canvas.width, canvas.height); resize();
        });

        form.addEventListener("submit", function (ev) {
            if (!PAID && !method()) { ev.preventDefault(); return; }
            if (!signed && !window.confirm("Le client n'a pas signé. Valider quand même ?")) { ev.preventDefault(); return; }
            if (signed) document.getElementById("tk-sig-data").value = canvas.toDataURL("image/png");
            submit.disabled = true;
            submit.textContent = "Enregistrement…";
        });

        refresh();
    })();
    </script>
</body>
</html>
