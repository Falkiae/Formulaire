/* Keepnew — app technicien : comportements communs à tous les écrans.
 * Chaque bloc ne s'active que si la page contient l'élément visé. La règle
 * ticket / facture est la même que Keepnew\Tech\EndDocument, qui revérifie
 * tout à l'enregistrement. */
(function () {
    "use strict";

    var $ = function (s, r) { return (r || document).querySelector(s); };
    var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
    var show = function (el, on) { if (el) el.hidden = !on; };
    var fmt = function (c) {
        return (c / 100).toFixed(2).replace(".", ",").replace(",00", "").replace(/\B(?=(\d{3})+(?!\d))/g, " ") + " €";
    };
    var duration = function (m) { return m < 60 ? m + " min" : Math.floor(m / 60) + " h " + String(m % 60).padStart(2, "0"); };

    if ("serviceWorker" in navigator) navigator.serviceWorker.register("/tech-sw.js").catch(function () {});

    // Le menu du compte se ferme quand on touche ailleurs.
    document.addEventListener("click", function (ev) {
        $$("details.tk-menu[open]").forEach(function (d) { if (!d.contains(ev.target)) d.removeAttribute("open"); });
    });

    // ---- Chronos : temps sur place et temps de travail -------------------
    $$("[data-since], [data-wd-worked]").forEach(function (el) {
        if (el.dataset.paused === "1") return;
        var offset = Date.now() / 1000 - Number(el.dataset.now);
        var from = Number(el.dataset.since || el.dataset.start), pause = Number(el.dataset.pause || 0);
        var out = el.hasAttribute("data-since") ? $("span", el) : el;
        var tick = function () { out.textContent = duration(Math.max(0, Math.floor((Date.now() / 1000 - offset - from) / 60) - pause)); };
        tick();
        setInterval(tick, 20000);
    });

    // ---- Fenêtres du bas ---------------------------------------------------
    $$("[data-open]").forEach(function (b) {
        b.addEventListener("click", function () { document.getElementById(b.dataset.open).showModal(); });
    });
    $$("dialog.tk-sheet").forEach(function (d) {
        d.addEventListener("click", function (ev) { if (ev.target === d || ev.target.closest("[data-close]")) d.close(); });
        var other = $("[data-other]", d);
        if (!other) return;
        d.addEventListener("change", function () {
            var r = $('input[name="reason"]:checked', d);
            var on = !!r && r.value === "Autre raison";
            show(other, on);
            $("input", other).required = on;
        });
    });

    // ---- Agenda : un rendez-vous s'ouvre dans la fenêtre du bas ------------
    // Sans réseau, session expirée ou autre souci : on suit simplement le lien.
    var part = function (url, done) {
        fetch(url, { credentials: "same-origin", cache: "no-store", headers: { "X-Tech-Sheet": "1" } })
            .then(function (r) { if (!r.ok || r.redirected) throw 0; return r.text(); })
            .then(done)
            .catch(function () { location.href = url; });
    };
    var sheet = $("#tk-agsheet");
    if (sheet) document.addEventListener("click", function (ev) {
        var a = ev.target.closest("a[data-sheet]");
        if (!a || ev.ctrlKey || ev.metaKey) return;
        ev.preventDefault();
        part(a.href, function (html) {
            sheet.innerHTML = html;
            sheet.scrollTop = 0;
            if (!sheet.open) sheet.showModal();
        });
    });
    // « Confier » : le bouton dit à qui.
    document.addEventListener("change", function (ev) {
        var f = ev.target.closest("form[data-assign]");
        if (f) $("[data-assign-go]", f).textContent = "Confier à " + ev.target.dataset.name;
    });
    // La personne affichée reste visible dans la rangée de noms.
    var picked = $(".tk-who [aria-current]");
    if (picked) picked.parentNode.scrollLeft = Math.max(0, picked.offsetLeft - 90);

    // ---- « Votre planning a changé » : J'ai vu ----------------------------
    $$("[data-seen]").forEach(function (b) {
        b.addEventListener("click", function () {
            var box = b.closest("[data-changes]");
            document.cookie = "kn_vu=" + encodeURIComponent(box.dataset.changes) + "; path=/tech; max-age=259200; SameSite=Lax";
            box.remove();
        });
    });
    // Lu entre-temps dans la cloche, puis retour sur cette page.
    window.addEventListener("pageshow", function () {
        var seen = decodeURIComponent((document.cookie.match(/(?:^|; )kn_vu=([^;]*)/) || ["", ""])[1]);
        $$("[data-changes]").forEach(function (box) { if (seen >= box.dataset.changes) box.remove(); });
    });

    // ---- Déplacer : jour, heure, confirmation -----------------------------
    $$("form[data-move]").forEach(function (f) {
        var hours = $("[data-hours]", f), next = $("[data-next]", f);
        var refresh = function () {
            var h = $('input[name="heure"]:checked', f), d = $('input[name="jour"]', f);
            next.disabled = !h;
            if (h) $("[data-new]", f).textContent = d.dataset.label + ", " + h.value;
        };
        f.addEventListener("change", refresh);
        f.addEventListener("click", function (ev) {
            var a = ev.target.closest("a[data-day]");
            if (!a) return;
            ev.preventDefault();
            hours.style.opacity = ".4";
            part(a.href, function (html) {
                hours.innerHTML = html;
                hours.style.opacity = "";
                $$("a[data-day]", f).forEach(function (x) { if (x === a) x.setAttribute("aria-current", "date"); else x.removeAttribute("aria-current"); });
                history.replaceState(null, "", a.href);
                refresh();
                hours.scrollIntoView({ block: "nearest", behavior: "smooth" });
            });
        });
        refresh();
    });

    // ---- Le client est-il satisfait ? --------------------------------------
    // Le visage s'enregistre sans quitter l'écran ; la carte revient à jour.
    document.addEventListener("submit", function (ev) {
        var f = ev.target.closest("form[data-sat]");
        if (!f) return;
        ev.preventDefault();
        var box = f.closest("[data-satbox]"), error = $("[data-sat-error]", box), by = ev.submitter;
        if (box.getAttribute("aria-busy") === "true") return;
        var body = new FormData(f);
        if (by && by.name) {
            body.set(by.name, by.value);
            $$(".tk-face", f).forEach(function (b) { b.setAttribute("aria-pressed", String(b === by)); });
        }
        // Visage changé pendant qu'on écrit : le commentaire suit.
        clearTimeout(noteTimer);
        var typed = $("textarea[name=note]", box);
        if (typed && !f.contains(typed)) body.set("note", typed.value);
        body.set("ajax", "1");
        show(error, false);
        box.setAttribute("aria-busy", "true");
        fetch(f.action, { method: "POST", body: body, credentials: "same-origin" })
            .then(function (r) {
                // Session expirée, client déjà réglé au bureau… : l'écran dit pourquoi.
                if (!r.ok || r.redirected) { location.reload(); return null; }
                return r.text();
            })
            .then(function (html) {
                if (html === null) return;
                var had = by && by.name ? by.value : "";
                box.outerHTML = html;
                var now = $("#avis .tk-face[value='" + had + "']");
                if (!had) now = $("#avis summary, #avis .tk-face[aria-pressed='true']");
                if (now) now.focus({ preventScroll: true });
            })
            .catch(function () { box.removeAttribute("aria-busy"); show(error, true); });
    });
    // Le commentaire s'enregistre aussi tout seul, dès qu'on arrête d'écrire :
    // quitter l'écran sans toucher « Enregistrer » ne le perd pas. (À la
    // fermeture seulement, ce serait trop tard : le service worker laisse
    // tomber le dernier envoi.)
    var noteTimer = 0;
    function keepNote() {
        clearTimeout(noteTimer);
        var t = $("[data-satbox] textarea[name=note]");
        if (!t || t.closest("[aria-busy=true]") || t.value.trim() === t.defaultValue.trim()) return;
        var body = new FormData(t.form), text = t.value;
        body.set("commentaire", "1");
        body.set("ajax", "1");
        fetch(t.form.action, { method: "POST", body: body, credentials: "same-origin", keepalive: true })
            .then(function (r) { if (r.ok && !r.redirected) t.defaultValue = text; })
            .catch(function () {});
    }
    document.addEventListener("input", function (ev) {
        if (!ev.target.matches("[data-satbox] textarea[name=note]")) return;
        clearTimeout(noteTimer);
        noteTimer = setTimeout(keepNote, 700);
    });
    document.addEventListener("change", function (ev) { if (ev.target.matches("[data-satbox] textarea[name=note]")) keepNote(); });
    document.addEventListener("visibilitychange", function () { if (document.visibilityState === "hidden") keepNote(); });

    // ---- Photos ----------------------------------------------------------
    $$(".tk-addphoto input[type=file]").forEach(function (i) {
        i.addEventListener("change", function () {
            if (!i.files || !i.files.length) return;
            var l = i.closest(".tk-addphoto");
            l.classList.add("is-set");
            $("span", l).textContent = i.hasAttribute("data-autosubmit") ? "Envoi…" : "Photo prise";
            if (i.hasAttribute("data-autosubmit")) i.form.submit();
        });
    });

    // Un seul envoi, même si on touche deux fois le bouton.
    $$("form[data-once]").forEach(function (f) {
        f.addEventListener("submit", function () { $$('button[type="submit"]', f).concat($$('[form="' + f.id + '"]')).forEach(function (b) { b.disabled = true; b.textContent = "Enregistrement…"; }); });
    });

    // ---- Tapis : m² et prix pendant la saisie ----------------------------
    $$("[data-rugs]").forEach(function (box) {
        var rates = JSON.parse(box.dataset.rugs);
        $$("[data-rug]", box).forEach(function (card) {
            var dims = $$("[data-dim]", card), out = $("[data-price]", card), skip = $("[data-rug-skip]", card);
            var refresh = function () {
                var l = Number(dims[0].value), w = Number(dims[1].value), m2 = l * w / 10000;
                if (skip) show($("[data-rug-body]", card), !skip.checked);
                show(out, l >= 20 && w >= 20);
                if (out.hidden) return;
                var total = 0, from = 0;
                rates.tiers.forEach(function (t) {
                    var to = t.to === null ? Infinity : t.to;
                    if (m2 > from) total += (Math.min(m2, to) - from) * t.rate;
                    from = to;
                });
                var cents = Math.max(Math.round(total / 100) * 100, rates.min);
                out.innerHTML = "";
                out.append(m2.toFixed(2).replace(".", ",") + " m²", Object.assign(document.createElement("b"), { textContent: fmt(cents) }));
            };
            card.addEventListener("input", refresh);
            card.addEventListener("change", refresh);
            refresh();
        });
    });

    // ---- Signature au doigt ----------------------------------------------
    var signature = null;
    $$("canvas[data-sig]").forEach(function (canvas) {
        var ctx = canvas.getContext("2d"), hint = $("[data-sig-hint]"), drawing = false;
        signature = { signed: false, data: $("[data-sig-data]"), canvas: canvas };
        var reset = function () {
            var r = canvas.getBoundingClientRect(), dpr = window.devicePixelRatio || 1;
            canvas.width = Math.round(r.width * dpr);
            canvas.height = Math.round(r.height * dpr);
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            ctx.lineWidth = 2.5; ctx.lineCap = "round"; ctx.lineJoin = "round"; ctx.strokeStyle = "#1B2A4A";
            signature.signed = false;
            show(hint, true);
        };
        signature.reset = reset;
        reset();
        var pos = function (ev) { var r = canvas.getBoundingClientRect(); return [ev.clientX - r.left, ev.clientY - r.top]; };
        canvas.addEventListener("pointerdown", function (ev) {
            drawing = true;
            canvas.setPointerCapture(ev.pointerId);
            var p = pos(ev);
            ctx.beginPath(); ctx.moveTo(p[0], p[1]);
            show(hint, false);
            ev.preventDefault();
        });
        canvas.addEventListener("pointermove", function (ev) {
            if (!drawing) return;
            var p = pos(ev);
            ctx.lineTo(p[0], p[1]); ctx.stroke();
            signature.signed = true;
        });
        ["pointerup", "pointercancel"].forEach(function (t) { canvas.addEventListener(t, function () { drawing = false; }); });
        $("[data-sig-clear]").addEventListener("click", reset);
    });

    // ---- Fin de prestation, passage d'abonnement, tapis rendus ------------
    var form = $("form[data-end]");
    if (!form) return;
    var C = JSON.parse(form.dataset.end);
    var submit = $("[data-submit]"), hint = $("[data-hint]");
    var val = function (name) { var i = $('[name="' + name + '"]:checked', form); return i ? i.value : null; };
    var on = function (name) { var i = $('[name="' + name + '"]', form); return !!i && i.checked; };
    var plural = function (n, one, many) { return n + " " + (n > 1 ? many : one); };

    // Virement européen (EPC069-12), lu par toutes les apps bancaires belges.
    var drawQr = function () {
        var box = $("[data-qr-box]", form);
        if (!box || box.firstChild || typeof qrcode === "undefined") return;
        var payload = ["BCD", "002", "1", "SCT", C.co.bic || "", (C.co.name || "").slice(0, 70), C.co.iban.replace(/\s/g, ""),
            "EUR" + (C.due / 100).toFixed(2), "", "", (C.co.ref || "").slice(0, 140)].join("\n");
        qrcode.stringToBytes = qrcode.stringToBytesFuncs["UTF-8"];
        var qr = qrcode(0, "M");
        qr.addData(payload, "Byte");
        qr.make();
        box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 8, scalable: true });
    };

    var isMail = function (v) { return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v); };
    var isVat = function (v) { v = v.replace(/[^0-9a-z]/gi, ""); return v.length >= 8; };

    // Le premier champ obligatoire vide, parmi ceux qui sont affichés.
    var firstMissing = function () {
        var first = null;
        $$("[data-need]", form).forEach(function (i) {
            var v = i.value.trim(), hidden = i.closest("[hidden]") !== null;
            var skip = hidden || (i.name === "client_email" && on("no_email"));
            var bad = !skip && (v === "" || (i.type === "email" && !isMail(v)) || (i.name === "bill_vat" && !isVat(v)));
            i.closest(".tk-field").classList.toggle("is-missing", bad);
            i.closest(".tk-field").classList.toggle("is-valid", !skip && !bad);
            if (bad && !first) first = i;
        });
        return first;
    };

    var MENTION = { qr: ["payé par QR code", "pas encore payé (QR code)"], transfer: ["payé par virement", "à payer par virement"], cash: ["payé en cash", ""], invoice: ["", "à payer, sur facture"] };
    var SHORT = { qr: "QR code", transfer: "virement", cash: "cash", invoice: "sur facture" };
    // « bill » : correction vers « sur facture », il ne manque que le nom et l'adresse.
    var bill = C.kind === "bill", touched = bill || val("received") !== null;

    var refreshEnd = function () {
        var m = bill ? "invoice" : val("method");
        var noMethod = !m && !C.paid && C.due > 0;
        if (m && !touched) {
            // QR code : le client vient de payer. Virement : l'argent arrive plus tard.
            $('[name="received"][value="' + (m === "transfer" ? "0" : "1") + '"]', form).checked = true;
        }
        var paid = C.paid || m === "cash" || ((m === "qr" || m === "transfer") && val("received") === "1");
        show($("[data-qr]", form), m === "qr");
        if (m === "qr") drawQr();
        show($("[data-received]", form), m === "qr" || m === "transfer");

        var next = $("[data-next]", form);
        if (next) {
            next.disabled = noMethod;
            next.textContent = noMethod ? "Choisissez le paiement" : "Continuer";
            var sub = $("[data-bar-sub]");
            if (sub) sub.textContent = page === 0 ? C.name : [C.name, fmt(C.due)].concat(C.paid ? ["déjà payé"] : (m ? [SHORT[m] + (m === "invoice" ? "" : paid ? ", payé" : ", pas encore payé")] : [])).join(" · ");
        }
        show($("[data-after-method]", form), !noMethod);

        var big = C.always || C.due >= C.threshold, forced = big || m === "invoice" || C.company;
        var full = C.due > 0 && (forced || on("wants_invoice"));
        var ticket = C.due > 0 && !full;
        $$('[data-doc="ticket"]', form).forEach(function (el) { show(el, ticket); });
        $$('[data-doc="full"]', form).forEach(function (el) { show(el, full); });
        show($('[data-force="amount"]', form), big && C.due > 0);
        show($("[data-wants]", form), !forced && C.due > 0);
        var kind = val("bill_kind");
        $$("[data-kind]", form).forEach(function (el) { show(el, el.dataset.kind === kind); });
        var mention = C.paid ? "déjà payé" + (C.paidBy ? " (" + C.paidBy + ")" : "") : (m ? MENTION[m][paid ? 0 : 1] : "");
        $$("[data-mention]", form).forEach(function (el) { el.textContent = mention ? "Mention : " + mention + "." : ""; });
        var noMail = ticket && !C.mail && on("no_email");
        show($("[data-no-mail]", form), noMail);
        var mail = $('[name="client_email"]', form);
        if (mail) { mail.disabled = noMail; }

        var missing = firstMissing();
        var rug = C.kind === "rug", label = rug ? "Tapis rendus" : "Terminer", tail;
        submit.disabled = noMethod || !!missing;
        if (noMethod) {
            submit.textContent = "Choisissez le paiement";
            hint.textContent = "Ensuite : ticket ou facture";
        } else if (missing) {
            var bad = missing.value.trim() !== "";
            submit.textContent = (bad ? "Vérifiez " : "Ajoutez ") + missing.dataset.need + (bill ? "" : " pour terminer");
            hint.textContent = missing.name === "client_email" ? "Ou « pas d'e-mail » : le ticket est créé, le bureau l'imprime" : "Ensuite : la facture part au bureau";
        } else {
            tail = C.due === 0 || C.later ? "" : full ? " · facture au bureau" : noMail ? " · ticket sans e-mail" : (rug ? " · envoyer le ticket" : " et envoyer le ticket");
            submit.textContent = bill ? "Enregistrer la correction" : label + tail;
            hint.textContent = C.due === 0 ? "Aucun document à envoyer" : C.later ? "Le document part après le dernier rendez-vous" : full ? "La facture attend dans Finances → Factures" : "Rien à valider au bureau";
        }
    };

    var refreshAbo = function () {
        var cars = $('[name="cars"]', form), plus = $('[name="cars_extra"]', form);
        var max = C.debited > 0 ? C.debited : C.balance;
        var n = Math.max(0, Math.min(max, parseInt(cars.value, 10) || 0)), x = plus ? Math.max(0, Math.min(50, parseInt(plus.value, 10) || 0)) : 0;
        if (document.activeElement !== cars || Number(cars.value) > max) cars.value = n;
        $("[data-rest]", form).textContent = C.debited > 0 ? C.balance : C.balance - n;
        show($("[data-empty]", form), C.debited === 0 && n >= max);
        show($("[data-abo-none]", form), n > 0);
        show($("[data-abo-extra]", form), x > 0);
        $("[data-abo-n]", form).textContent = plural(n, "voiture de l'abonnement", "voitures de l'abonnement");
        $("[data-abo-x]", form).textContent = plural(x, "voiture en plus", "voitures en plus");
        $("[data-abo-amount]", form).textContent = fmt(x * C.unitHt) + " HTVA, " + fmt(x * C.unit) + " TVAC";
        submit.disabled = n + x === 0;
        submit.textContent = n + x === 0 ? "Indiquez les voitures nettoyées" : "Valider le passage (" + (n > 0 && x > 0 ? n + " + " + x : n + x) + ")";
        hint.textContent = x > 0 ? "La facture attend dans Finances → Factures" : "Aucun document, juste le décompte";
    };

    var page = 0;
    var refresh = C.kind === "abo" ? refreshAbo : refreshEnd;

    // Étape 1 (paiement) puis étape 2 (ticket ou facture). Le bouton retour
    // du téléphone et celui de la barre ramènent à l'étape 1.
    var go = function (n) {
        page = n;
        $$("[data-page]", form).forEach(function (p) { show(p, Number(p.dataset.page) === n); });
        show($("[data-submit-foot]", form), n === 1);
        window.scrollTo(0, 0);
        refresh();
        if (n === 1 && signature && !signature.signed) signature.reset();
    };
    if (C.kind === "end") {
        $("[data-next]", form).addEventListener("click", function () { history.pushState({ step: 1 }, ""); go(1); });
        window.addEventListener("popstate", function () { go(history.state && history.state.step === 1 ? 1 : 0); });
        $(".tk-bar .tk-back").addEventListener("click", function (ev) {
            if (page === 1) { ev.preventDefault(); if (history.state && history.state.step === 1) history.back(); else go(0); }
        });
        go(C.step);
    }

    $$("[data-counter]", form).forEach(function (c) {
        var i = $("input", c);
        $$("[data-step]", c).forEach(function (b) {
            b.addEventListener("click", function () {
                i.value = Math.max(0, Math.min(50, (parseInt(i.value, 10) || 0) + Number(b.dataset.step)));
                refresh();
            });
        });
    });
    // « input » arrive avant « change » : le choix fait à la main est noté dès
    // le premier des deux, sinon refresh() le remplacerait par la valeur par défaut.
    var onEdit = function (ev) {
        if (ev.target.name === "received") touched = true;
        refresh();
    };
    form.addEventListener("change", function (ev) {
        onEdit(ev);
        if (ev.target.name === "method" && ev.target.value === "qr") $("[data-qr]", form).scrollIntoView({ block: "center", behavior: "smooth" });
    });
    form.addEventListener("input", onEdit);
    // Entrée au clavier : ne valide pas à l'étape 1, ni avec un bouton grisé.
    form.addEventListener("submit", function (ev) {
        if (submit.disabled || (C.kind === "end" && page === 0)) { ev.preventDefault(); return; }
        if (signature && !signature.signed && C.kind === "end" && !window.confirm("Le client n'a pas signé. Terminer quand même ?")) { ev.preventDefault(); return; }
        if (signature && signature.signed) signature.data.value = signature.canvas.toDataURL("image/png");
        submit.disabled = true;
        submit.textContent = "Enregistrement…";
    });
    // Retour arrière du navigateur : le bouton ne reste pas sur « Enregistrement… ».
    window.addEventListener("pageshow", function (ev) { if (ev.persisted) refresh(); });
    refresh();
})();
