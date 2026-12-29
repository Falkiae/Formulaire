/* Keepnew — notifications sur le téléphone ou l'ordinateur : activation,
 * essai, choix, installation de l'app. Chargé dans l'app et au bureau ; ne
 * fait rien tant que la personne n'a rien activé. */
(function () {
    "use strict";

    var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
    var ua = navigator.userAgent;
    var android = /Android/.test(ua);
    var touchMac = /Macintosh/.test(ua) && navigator.maxTouchPoints > 1; // iPad
    var ios = /iPhone|iPad|iPod/.test(ua) || touchMac;
    var installed = navigator.standalone === true || (window.matchMedia && matchMedia("(display-mode: standalone)").matches);
    var capable = "serviceWorker" in navigator && "PushManager" in window && "Notification" in window;
    var store = function (k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } };

    var api = function (path, body, csrf) {
        var opt = { credentials: "same-origin", headers: { "Accept": "application/json" } };
        if (body) {
            opt.method = "POST";
            opt.headers["Content-Type"] = "application/x-www-form-urlencoded";
            opt.headers["X-CSRF-Token"] = csrf;
            opt.body = new URLSearchParams(body).toString();
        }
        return fetch("/mes-notifications/" + path, opt).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) {
                if (!r.ok) throw new Error(d.error || "Ça n'a pas fonctionné. Rechargez la page et réessayez.");
                return d;
            });
        });
    };
    var state = null;
    var getState = function () {
        if (!state) {
            state = api("etat");
            state.catch(function () { state = null; });
        }
        return state;
    };

    var bytes = function (key) {
        var raw = atob(key.replace(/-/g, "+").replace(/_/g, "/"));
        return Uint8Array.from(raw, function (c) { return c.charCodeAt(0); });
    };
    var text = function (buffer) {
        return btoa(String.fromCharCode.apply(null, new Uint8Array(buffer))).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
    };

    // Inscrit ce navigateur auprès d'Apple, Google ou Mozilla, puis l'enregistre ici.
    var register = function (s) {
        return navigator.serviceWorker.register("/tech-sw.js").then(function () { return navigator.serviceWorker.ready; }).then(function (sw) {
            return sw.pushManager.getSubscription().then(function (sub) {
                if (sub && sub.options && sub.options.applicationServerKey && text(sub.options.applicationServerKey) !== s.key) {
                    return sub.unsubscribe().then(function () { return null; }); // la clé du serveur a changé
                }
                return sub;
            }).then(function (sub) {
                return sub || sw.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes(s.key) });
            });
        }).then(function (sub) {
            return api("appareil", { endpoint: sub.endpoint, p256dh: text(sub.getKey("p256dh")), auth: text(sub.getKey("auth")), touch: touchMac ? "1" : "" }, s.csrf);
        }).then(function () { store("kn-push-user", String(s.user)); });
    };

    // ---- Garder l'inscription à jour, sans rien demander -------------------
    // Le navigateur change parfois d'adresse d'envoi : on la redonne une fois
    // par ouverture, à la personne qui avait activé cet appareil.
    var fresh = false;
    try { fresh = sessionStorage.getItem("kn-push") === "1"; } catch (e) { /* navigation privée */ }
    if (capable && Notification.permission === "granted" && store("kn-push-user") && !fresh) {
        getState().then(function (s) {
            if (!s.ready || s.device === "removed" || store("kn-push-user") !== String(s.user)) return;
            return register(s).then(function () { try { sessionStorage.setItem("kn-push", "1"); } catch (e) { /* idem */ } });
        }).catch(function () {});
    }

    var how = ios && !installed ? ""
        : ios ? "Pour changer d'avis, sur " + (/iPhone/.test(ua) ? "l'iPhone" : "l'iPad") + " : Réglages → Notifications → Keepnew."
        : android ? "Pour changer d'avis : restez appuyé sur l'icône Keepnew, touchez Infos sur l'appli, puis Notifications."
        : "Pour changer d'avis : cliquez sur l'icône à gauche de l'adresse du site, puis autorisez les notifications.";
    $$("[data-push-how]").forEach(function (p) { p.textContent = how; });

    // ---- Carte de « Ma journée » et état de cet appareil --------------------
    $$("[data-push-card], [data-push-device]").forEach(function (box) {
        var card = box.hasAttribute("data-push-card");
        var error = box.querySelector("[data-push-error]");
        var set = function (name) {
            $$("[data-when]", box).forEach(function (el) { el.hidden = el.dataset.when !== name; });
            error.hidden = true;
        };
        var fail = function (e) { error.textContent = e.message; error.hidden = false; };
        // Un iPhone n'accepte les notifications que d'une app installée. Sur
        // Android, on propose l'icône d'abord, sans l'imposer aux réglages.
        var mustInstall = !installed && (ios || (android && card));
        var old = !capable && !mustInstall;

        if (card) {
            var until = Number(store("kn-push-later") || 0);
            if (old || until > Date.now() || (capable && Notification.permission === "denied")) return;
            getState().then(function (s) {
                // Reconnecté après une déconnexion : cet appareil, déjà activé
                // par la même personne, reprend sans rien demander.
                if (s.ready && s.device === "" && capable && Notification.permission === "granted" && store("kn-push-user") === String(s.user)) return register(s);
                box.hidden = !s.ready || s.device === "removed" || (s.device === "on" && capable && Notification.permission === "granted");
            }).catch(function () {});
        } else if (capable && !mustInstall && Notification.permission === "denied") {
            set("denied");
        } else if (capable && !mustInstall && Notification.permission !== "granted") {
            set("off"); // autorisation retirée depuis : l'appareil ne reçoit plus rien
        }

        $$("[data-push-later]", box).forEach(function (b) {
            b.addEventListener("click", function () { store("kn-push-later", String(Date.now() + 7 * 864e5)); box.hidden = true; });
        });

        $$("[data-push-on]", box).forEach(function (b) {
            b.addEventListener("click", function () {
                if (mustInstall) { location.href = box.dataset.install; return; }
                if (old) {
                    fail(new Error(ios ? "Mettez d'abord l'iPhone à jour (Réglages → Général → Mise à jour logicielle)." : "Ce navigateur ne permet pas les notifications. Essayez avec Chrome."));
                    return;
                }
                b.disabled = true;
                error.hidden = true;
                // L'autorisation d'abord : le téléphone refuse la question si
                // elle arrive après une attente.
                Promise.resolve(Notification.requestPermission()).then(function (answer) {
                    if (answer === "denied") { set("denied"); return; }
                    if (answer !== "granted") return; // question fermée sans répondre
                    return getState().then(register).then(function () { return getState(); }).then(function (s) {
                        set(card ? "done" : "on");
                        return api("test", { go: "1" }, s.csrf);
                    });
                }).catch(fail).then(function () { b.disabled = false; });
            });
        });

        $$("[data-push-test]", box).forEach(function (b) {
            var label = b.querySelector("span"), text = label.textContent;
            b.addEventListener("click", function () {
                b.disabled = true;
                error.hidden = true;
                getState().then(function (s) { return api("test", { go: "1" }, s.csrf); }).then(function () {
                    label.textContent = "C'est parti";
                    setTimeout(function () { label.textContent = text; }, 4000);
                }).catch(fail).then(function () { b.disabled = false; });
            });
        });
    });

    // ---- Ce que je reçois : enregistré dès qu'on touche ----------------------
    $$("[data-push-choices]").forEach(function (root) {
        var boxes = $$("[data-push-kind]", root), quiet = root.querySelector("[data-push-quiet]");
        var last = Promise.resolve();
        root.addEventListener("change", function (ev) {
            var sw = ev.target;
            if (!sw.classList.contains("kp-sw")) return;
            var name = function (b) { return b.dataset.pushKind; };
            var body = { shown: boxes.map(name).join(","), on: boxes.filter(function (b) { return b.checked; }).map(name).join(","), quiet: quiet.checked ? "1" : "0" };
            last = last.then(getState).then(function (s) { return api("choix", body, s.csrf); }).catch(function (e) {
                sw.checked = !sw.checked;
                alert(e.message);
            });
        });
    });

    // ---- Installer sur Android -----------------------------------------------
    var page = document.querySelector("[data-push-install]");
    if (page) {
        var bar = document.querySelector("[data-push-install-bar]"), prompt = null;
        if ("serviceWorker" in navigator) navigator.serviceWorker.register("/tech-sw.js").catch(function () {});
        window.addEventListener("beforeinstallprompt", function (ev) {
            if (!bar) return;
            ev.preventDefault();
            prompt = ev;
            bar.hidden = false;
        });
        if (bar) bar.querySelector("[data-push-install-go]").addEventListener("click", function () {
            if (prompt) prompt.prompt();
        });
        window.addEventListener("appinstalled", function () {
            page.querySelector("[data-push-installed]").hidden = false;
            $$(".kp-steps, .kp-help, .kp-hero", page).forEach(function (el) { el.hidden = true; });
            if (bar) bar.hidden = true;
        });
    }
})();
