/* Keepnew — « Corriger le paiement » (fenêtre du bureau et app technicien).
 * Un formulaire form[data-payfix] porte les phrases de chaque choix, écrites
 * par Keepnew\Invoice\PaymentCorrection : ce script montre les bonnes, et
 * grise le bouton tant que rien n'a changé. Tout est revérifié à
 * l'enregistrement. */
(function () {
    "use strict";

    var ICONS = {
        cash: '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="3"/>',
        doc: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
        edit: '<path d="M4 20h4L19 9l-4-4L4 16z"/>',
        euro: '<path d="M18 6a7 7 0 1 0 0 12M4 10h9M4 14h9"/>'
    };
    var one = function (form, sel) { return form.querySelector(sel); };
    var show = function (el, on) { if (el) el.hidden = !on; };
    var checked = function (form, name) { var i = one(form, '[name="' + name + '"]:checked'); return i ? i.value : ""; };
    var day = function (v) { return v ? v.split("-").reverse().join("/") : ""; };

    var line = function (icon, text) {
        var li = document.createElement("li"), span = document.createElement("span");
        li.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICONS[icon] + "</svg>";
        span.textContent = text;
        li.appendChild(span);
        return li;
    };

    var refresh = function (form) {
        var C = JSON.parse(form.dataset.payfix), was = C.was;
        var m = checked(form, "method"), asks = m === "qr" || m === "transfer";
        var paid = m === "cash" || (asks && checked(form, "received") === "1");
        var who = one(form, '[name="cash_holder"]'), date = one(form, '[name="paid_on"]');
        var holder = who ? Number(who.value) : (m === "cash" && was.method !== "cash" && C.me ? C.me : was.holder);
        var on = date ? date.value : (was.date || C.today);

        show(one(form, "[data-pf-received]"), asks);
        show(one(form, "[data-pf-holder]"), m === "cash");
        show(one(form, "[data-pf-date]"), paid);
        show(one(form, "[data-pf-more]"), paid);

        var state = m !== was.method || paid !== was.paid;
        var moved = m === "cash" && was.method === "cash" && holder !== was.holder;
        var dated = paid && was.paid && on !== was.date;
        var same = !state && !moved && !dated;
        var left = was.method === "cash" && was.paid && (m !== "cash" || moved);
        var lines = [];
        if (left && C.out) lines.push(["cash", C.out]);
        if (m === "cash" && (was.method !== "cash" || moved) && C.to[holder]) lines.push(["cash", C.to[holder]]);
        if (dated && !left && was.method === "cash" && C.moved) lines.push(["cash", C.moved]);
        if (state || dated) lines = lines.concat(C.states[m + (paid ? 1 : 0)] || []);

        var list = one(form, "[data-pf-list]");
        list.textContent = "";
        if (!same) lines.forEach(function (l) { list.appendChild(line(l[0], l[1].replace("{date}", day(on)))); });
        show(one(form, "[data-pf-changes]"), !same && lines.length > 0);
        show(one(form, "[data-pf-none]"), same);
        show(one(form, "[data-pf-short]"), left && C.short !== "");
        show(one(form, "[data-pf-month]"), state && C.month !== "");

        // Le ticket corrigé ne repart que si sa mention change.
        var mail = one(form, "[data-pf-mail]"), offer = (state || dated) && m !== "invoice";
        if (mail) {
            show(mail, offer);
            if (!offer) one(mail, "input").checked = false;
        }
        var next = C.next && m === "invoice" && !same, save = one(form, "[data-pf-save]");
        show(one(form, "[data-pf-next]"), next);
        save.textContent = next ? "Continuer" : "Enregistrer la correction";
        save.disabled = same || (paid && !!date && !on);
    };

    var formOf = function (ev) { return ev.target.closest ? ev.target.closest("form[data-payfix]") : null; };

    var edited = function (ev) {
        var form = formOf(ev);
        if (!form) return;
        if (ev.target.name === "method" && ev.target.value !== form.dataset.pfMethod) {
            // Retour au mode d'origine : l'état d'origine. Sinon, un QR code
            // vient d'être payé, un virement arrive plus tard.
            var was = JSON.parse(form.dataset.payfix).was, m = ev.target.value;
            var yes = m === was.method ? was.paid : m === "qr";
            one(form, '[name="received"][value="' + (yes ? "1" : "0") + '"]').checked = true;
            form.dataset.pfMethod = m;
        }
        refresh(form);
    };
    document.addEventListener("input", edited);
    document.addEventListener("change", edited);

    document.addEventListener("submit", function (ev) {
        var form = formOf(ev);
        if (!form) return;
        var save = one(form, "[data-pf-save]");
        if (save.disabled) { ev.preventDefault(); return; }
        save.disabled = true;
        save.textContent = "Enregistrement…";
    }, true);

    // ---- Fenêtre du bureau : chargée au clic, retirée à la fermeture ------
    document.addEventListener("click", function (ev) {
        if (!ev.target.closest) return;
        var open = ev.target.closest("[data-payfix-open]");
        if (open) {
            if (open.dataset.busy) return;
            open.dataset.busy = "1";
            var menu = open.closest("details[open]");
            fetch(open.dataset.payfixOpen, { credentials: "same-origin", cache: "no-store" })
                .then(function (r) { if (!r.ok || r.redirected) throw 0; return r.text(); })
                .then(function (html) {
                    var box = document.createElement("div");
                    box.innerHTML = html;
                    var d = one(box, "dialog");
                    // Dans le panneau du planning, la fenêtre reste dedans :
                    // il enregistre et se met à jour sur place.
                    (open.closest(".kn-job-panel-slot") || document.body).appendChild(d);
                    d.addEventListener("close", function () { d.remove(); if (document.contains(open)) open.focus(); });
                    if (menu && menu.matches(".kn-svc-menu")) menu.removeAttribute("open");
                    refresh(one(d, "form"));
                    d.showModal();
                })
                .catch(function () { location.reload(); })
                .then(function () { delete open.dataset.busy; });
            return;
        }
        var d = ev.target.closest("dialog.kn-payfix");
        if (d && (ev.target === d || ev.target.closest("[data-pf-close]"))) d.close();
    });

    var start = function () { document.querySelectorAll("form[data-payfix]").forEach(refresh); };
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start); else start();
    window.addEventListener("pageshow", function (ev) { if (ev.persisted) start(); });
})();
