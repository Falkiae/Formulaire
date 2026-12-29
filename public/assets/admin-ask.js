/* Keepnew — fenêtres « Annuler » et « Supprimer définitivement ».
 * Un lien [data-ask] mène à une page qui pose la question ; ici, la même
 * question s'ouvre en fenêtre, sans quitter l'écran. */
(function () {
    "use strict";

    var last = null; // dernière fenêtre, retirée à l'ouverture de la suivante

    var open = function (link) {
        if (link.dataset.busy) return;
        link.dataset.busy = "1";
        var url = link.getAttribute("href");
        fetch(url + (url.indexOf("?") < 0 ? "?" : "&") + "partial=1", { credentials: "same-origin", cache: "no-store" })
            .then(function (r) { if (!r.ok || r.redirected) throw 0; return r.text(); })
            .then(function (html) {
                var box = document.createElement("div");
                box.innerHTML = html;
                var d = box.querySelector("dialog");
                if (!d) throw 0;
                if (last) last.remove();
                last = d;
                // Dans le panneau du planning, la fenêtre reste dedans :
                // « Annuler » y enregistre sur place.
                (link.closest(".kn-job-panel-slot") || document.body).appendChild(d);
                var menu = link.closest("details[open]");
                if (menu) menu.removeAttribute("open");
                d.addEventListener("close", function () {
                    var s = menu && menu.isConnected ? menu.querySelector("summary") : null;
                    if (s && !document.querySelector("dialog[open]")) s.focus();
                });
                d.showModal();
                document.dispatchEvent(new CustomEvent("kn:ask", { detail: d }));
            })
            .catch(function () { location.href = url; })
            .then(function () { delete link.dataset.busy; });
    };

    document.addEventListener("click", function (ev) {
        if (!ev.target.closest || ev.ctrlKey || ev.metaKey || ev.shiftKey) return;
        var link = ev.target.closest("a[data-ask]");
        if (link) {
            ev.preventDefault();
            open(link);
            return;
        }
        var d = ev.target.closest("dialog.kn-ask");
        if (!d) return;
        var close = ev.target.closest("[data-ask-close]");
        if (close) ev.preventDefault();
        if (close || ev.target === d) d.close();
    });

    // D'où l'on vient : le planning sous le panneau, ou la page d'avant.
    var origin = function (form) {
        var slot = form.closest(".kn-job-panel-slot");
        if (slot && slot.dataset.back) return slot.dataset.back;
        var here = location.pathname + location.search;
        try {
            var from = new URL(document.referrer);
            var path = from.pathname + from.search;
            return from.origin === location.origin && path !== here ? path : "";
        } catch (e) { return ""; }
    };

    document.addEventListener("submit", function (ev) {
        var form = ev.target.closest ? ev.target.closest("dialog.kn-ask form") : null;
        if (!form) return;
        var go = form.querySelector(".kn-ask-go");
        if (!go || go.disabled) { ev.preventDefault(); ev.stopPropagation(); return; }
        if (!form.hasAttribute("data-ask-erase")) {
            // « Annuler » : le panneau (ou la page) enregistre et se met à jour.
            setTimeout(function () { go.disabled = true; form.closest("dialog").close(); }, 0);
            return;
        }
        ev.preventDefault();
        ev.stopPropagation();
        go.disabled = true;
        go.textContent = "Suppression…";
        var body = new FormData(form);
        body.set("ajax", "1");
        body.set("back", origin(form));
        fetch(form.getAttribute("action"), { method: "POST", body: body, credentials: "same-origin" })
            .then(function (r) { if (!r.ok) throw 0; return r.json(); })
            // La fiche n'existe plus : elle quitte aussi l'historique.
            .then(function (d) { location.replace(d.to); })
            .catch(function () { form.removeAttribute("data-ask-erase"); location.reload(); });
    }, true);

    // Menus « ⋯ » des fiches : un clic ailleurs les referme.
    document.addEventListener("click", function (ev) {
        document.querySelectorAll("details.kn-more[open]").forEach(function (d) {
            if (!d.contains(ev.target)) d.removeAttribute("open");
        });
    });
})();
