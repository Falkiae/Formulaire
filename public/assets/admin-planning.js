/**
 * Planning du jour : glisser une carte (« À placer » ou rendez-vous déjà
 * planifié) sur la colonne d'un technicien pour la placer à l'heure visée.
 *
 * - Souris : on attrape la carte et on la lâche sur une colonne.
 * - Doigt : appui long (0,35 s) sur la carte, puis on glisse.
 * - Un simple clic ouvre toujours la fiche (panneau latéral).
 *
 * Rien n'est enregistré sans confirmation : une fenêtre rappelle qui, quand,
 * avec quel technicien, et ce que recevra le client. L'enregistrement passe
 * par POST /admin/dispatch/reassign (contrôle des chevauchements et du
 * trajet côté serveur), puis la page se recharge.
 */
(function () {
  "use strict";

  var cfg = window.KN_PLAN;

  var SNAP = 15; // minutes
  var LONG_PRESS = 350; // ms, au doigt
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || "";

  // --- Boutons « Carte » / « Filtrer » ---------------------------------------
  document.addEventListener("click", function (e) {
    var btn = e.target.closest && e.target.closest("[data-kn-toggle]");
    if (!btn) return;
    var box = document.getElementById(btn.getAttribute("data-kn-toggle"));
    if (!box) return;
    var open = box.hidden;
    box.hidden = !open;
    btn.setAttribute("aria-expanded", open ? "true" : "false");
    if (open && window.KeepnewScheduleMap) window.KeepnewScheduleMap.init();
  });

  // --- Message après rechargement --------------------------------------------
  try {
    var flash = sessionStorage.getItem("kn-plan-flash");
    if (flash) {
      sessionStorage.removeItem("kn-plan-flash");
      var f = JSON.parse(flash);
      toast(f.text, f.warning);
    }
  } catch (err) {}

  function toast(text, warning) {
    var el = document.getElementById("kn-plan-toast");
    if (!el) return;
    el.textContent = text;
    el.classList.toggle("is-warning", !!warning);
    el.hidden = false;
    clearTimeout(toast.t);
    toast.t = setTimeout(function () { el.hidden = true; }, warning ? 8000 : 4000);
  }

  // Sans grille (vue Mois) : seuls les boutons et le message ci-dessus servent.
  if (!cfg) return;

  // --- Outils ----------------------------------------------------------------
  function hhmm(min) {
    var h = Math.floor(min / 60), m = min % 60;
    return h + ":" + (m < 10 ? "0" : "") + m;
  }
  function pad(n) { return (n < 10 ? "0" : "") + n; }

  /** Heure locale (Europe/Brussels) → instant ISO avec décalage, pour le serveur. */
  function localToIso(date, min) {
    var parts = date.split("-").map(Number);
    var h = Math.floor(min / 60), m = min % 60;
    // Décalage de Bruxelles à cette date et heure (heure d'été ou d'hiver).
    var guess = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2], h, m));
    var offset = tzOffsetMinutes(guess);
    var utc = new Date(guess.getTime() - offset * 60000);
    return utc.getUTCFullYear() + "-" + pad(utc.getUTCMonth() + 1) + "-" + pad(utc.getUTCDate()) +
      "T" + pad(utc.getUTCHours()) + ":" + pad(utc.getUTCMinutes()) + ":00Z";
  }
  function tzOffsetMinutes(d) {
    try {
      var s = d.toLocaleString("en-US", { timeZone: "Europe/Brussels", hour12: false, year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit" });
      var m = s.match(/(\d+)\/(\d+)\/(\d+),\s*(\d+):(\d+)/);
      var asUtc = Date.UTC(+m[3], +m[1] - 1, +m[2], +m[4] % 24, +m[5]);
      return Math.round((asUtc - d.getTime()) / 60000);
    } catch (err) {
      return -new Date().getTimezoneOffset();
    }
  }
  function frenchDate(date) {
    var d = new Date(date + "T12:00:00");
    try {
      return d.toLocaleDateString("fr-BE", { weekday: "long", day: "numeric", month: "long" });
    } catch (err) {
      return date;
    }
  }

  // --- Glisser-déposer -------------------------------------------------------
  var drag = null; // { card, pointerId, startX, startY, active, ghost, col, minutes, preview }
  var suppressClick = false;
  var pressTimer = null;

  document.addEventListener("pointerdown", function (e) {
    if (e.button !== 0) return;
    var card = e.target.closest && e.target.closest("[data-kn-drag]");
    if (!card) return;
    drag = { card: card, pointerId: e.pointerId, startX: e.clientX, startY: e.clientY, active: false, touch: e.pointerType === "touch" };
    if (drag.touch) {
      pressTimer = setTimeout(function () {
        if (drag && !drag.active) start(e.clientX, e.clientY);
      }, LONG_PRESS);
    }
  });

  document.addEventListener("pointermove", function (e) {
    if (!drag || e.pointerId !== drag.pointerId) return;
    var dx = e.clientX - drag.startX, dy = e.clientY - drag.startY;
    if (!drag.active) {
      if (drag.touch) {
        // Le doigt bouge avant l'appui long : c'est un défilement.
        if (Math.abs(dx) > 8 || Math.abs(dy) > 8) cancel();
        return;
      }
      if (Math.abs(dx) < 6 && Math.abs(dy) < 6) return;
      start(e.clientX, e.clientY);
    }
    e.preventDefault();
    move(e.clientX, e.clientY);
  });

  // Au doigt, empêche la page de défiler pendant qu'on glisse.
  document.addEventListener("touchmove", function (e) {
    if (drag && drag.active) e.preventDefault();
  }, { passive: false });

  document.addEventListener("pointerup", function (e) {
    if (!drag || e.pointerId !== drag.pointerId) return;
    clearTimeout(pressTimer);
    if (drag.active) {
      suppressClick = true;
      setTimeout(function () { suppressClick = false; }, 0);
      var target = drag.col, minutes = drag.minutes, card = drag.card;
      end();
      if (target && minutes != null) ask(card, target, minutes);
    } else {
      drag = null;
    }
  });
  document.addEventListener("pointercancel", function () { cancel(); });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && drag && drag.active) cancel();
  });

  // Après un glisser, le relâchement ne doit pas ouvrir la fiche.
  document.addEventListener("click", function (e) {
    if (suppressClick && e.target.closest && e.target.closest("[data-kn-drag]")) {
      e.preventDefault();
      e.stopImmediatePropagation();
    }
  }, true);
  // Pas de glisser natif du lien (image fantôme du navigateur).
  document.addEventListener("dragstart", function (e) {
    if (e.target.closest && e.target.closest("[data-kn-drag]")) e.preventDefault();
  });

  function start(x, y) {
    drag.active = true;
    var c = drag.card;
    var ghost = document.createElement("div");
    ghost.className = "kn-plan-ghost";
    ghost.textContent = c.getAttribute("data-label") || "Rendez-vous";
    var sub = document.createElement("span");
    sub.textContent = durationLabel(+c.getAttribute("data-duration"));
    ghost.appendChild(sub);
    document.body.appendChild(ghost);
    drag.ghost = ghost;
    c.classList.add("kn-plan-source");
    document.documentElement.classList.add("kn-plan-dragging");
    if (navigator.vibrate && drag.touch) { try { navigator.vibrate(15); } catch (err) {} }
    move(x, y);
  }

  function move(x, y) {
    drag.ghost.style.left = x + "px";
    drag.ghost.style.top = y + "px";
    var el = document.elementFromPoint(x, y);
    var col = el && el.closest ? el.closest("[data-kn-drop]") : null;
    if (col !== drag.col) {
      if (drag.col) drag.col.classList.remove("is-over");
      if (drag.preview) { drag.preview.remove(); drag.preview = null; }
      drag.col = col;
      if (col) col.classList.add("is-over");
    }
    if (!col) { drag.minutes = null; return; }

    var rect = col.getBoundingClientRect();
    var dur = +drag.card.getAttribute("data-duration") || 60;
    var raw = cfg.start + ((y - rect.top) / cfg.hour) * 60 - 15; // la carte se tient par le haut
    var min = Math.round(raw / SNAP) * SNAP;
    // Le début reste dans la grille ; la fin peut la dépasser (soirée).
    min = Math.max(cfg.start, Math.min(min, cfg.end - SNAP));
    drag.minutes = min;

    if (!drag.preview) {
      drag.preview = document.createElement("div");
      drag.preview.className = "kn-plan-drop";
      col.appendChild(drag.preview);
    }
    drag.preview.style.top = ((min - cfg.start) / 60) * cfg.hour + "px";
    drag.preview.style.height = Math.max(20, (dur / 60) * cfg.hour - 2) + "px";
    drag.preview.textContent = hhmm(min) + " – " + hhmm(min + dur);
  }

  function end() {
    if (!drag) return;
    if (drag.ghost) drag.ghost.remove();
    if (drag.preview) drag.preview.remove();
    if (drag.col) drag.col.classList.remove("is-over");
    drag.card.classList.remove("kn-plan-source");
    document.documentElement.classList.remove("kn-plan-dragging");
    drag = null;
  }
  function cancel() {
    clearTimeout(pressTimer);
    end();
  }

  function durationLabel(min) {
    if (!min) return "";
    var h = Math.floor(min / 60), m = min % 60;
    return h ? h + " h" + (m ? " " + pad(m) : "") : m + " min";
  }

  // --- Confirmation et enregistrement ----------------------------------------
  var dialog = document.getElementById("kn-plan-dialog");
  var pending = null;

  function ask(card, col, minutes) {
    var scheduled = card.getAttribute("data-scheduled") === "1";
    var techId = col.getAttribute("data-tech-id");
    var date = col.getAttribute("data-date") || cfg.date;
    var dur = +card.getAttribute("data-duration") || 60;
    if (scheduled && card.getAttribute("data-tech-id") === techId && (card.getAttribute("data-date") || cfg.date) === date &&
        card.getAttribute("data-from") === hhmm(minutes).padStart(5, "0")) {
      return; // lâché au même endroit
    }
    pending = { jobId: card.getAttribute("data-job-id"), techId: techId, date: date, minutes: minutes, scheduled: scheduled, label: card.getAttribute("data-label"), tech: col.getAttribute("data-tech-name") };
    if (!dialog || typeof dialog.showModal !== "function") {
      if (window.confirm(sentence(pending, dur))) save();
      return;
    }
    // Même jour, même heure : seul le technicien change, le client n'est pas prévenu.
    var sameTime = scheduled && (card.getAttribute("data-date") || cfg.date) === date &&
      card.getAttribute("data-from") === hhmm(minutes).padStart(5, "0");
    var fromNobody = scheduled && card.getAttribute("data-tech-id") === "0";
    dialog.querySelector("h2").textContent = sameTime
      ? (fromNobody ? "Assigner ce rendez-vous ?" : "Changer de technicien ?")
      : (scheduled ? "Déplacer ce rendez-vous ?" : "Placer ce rendez-vous ?");
    dialog.querySelector(".kn-plan-dialog-text").textContent = sentence(pending, dur);
    dialog.querySelector(".kn-plan-dialog-note").textContent = sameTime
      ? "Même heure : le client n'est pas prévenu."
      : (scheduled
        ? "Le client recevra un message avec le nouveau créneau."
        : "Le client recevra la confirmation de son rendez-vous.");
    var err = dialog.querySelector(".kn-plan-dialog-error");
    err.hidden = true;
    var ok = dialog.querySelector("[data-kn-confirm]");
    ok.disabled = false;
    ok.textContent = sameTime ? (fromNobody ? "Assigner" : "Changer") : (scheduled ? "Déplacer" : "Placer");
    dialog.showModal();
    ok.focus();
  }

  function sentence(p, dur) {
    return p.label + " avec " + p.tech + ", " + frenchDate(p.date) + " de " + hhmm(p.minutes) + " à " + hhmm(p.minutes + dur) + ".";
  }

  if (dialog) {
    dialog.querySelector("[data-kn-confirm]").addEventListener("click", save);
  }

  function save() {
    if (!pending) return;
    var ok = dialog && dialog.querySelector("[data-kn-confirm]");
    if (ok) { ok.disabled = true; ok.textContent = "Enregistrement…"; }
    fetch("/admin/dispatch/reassign", {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", "Accept": "application/json", "X-CSRF-Token": csrf },
      body: JSON.stringify({ job_id: +pending.jobId, technician_id: +pending.techId, start_utc: localToIso(pending.date, pending.minutes) }),
    })
      .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
      .then(function (res) {
        if (res && res.ok) {
          var text = pending.label + " est placé avec " + pending.tech + ", " + frenchDate(pending.date) + " à " + hhmm(pending.minutes) + ".";
          var warning = res.travel_fits === false;
          if (warning) text += " Attention : le trajet depuis ou vers le rendez-vous voisin ne tient pas dans l'horaire.";
          try { sessionStorage.setItem("kn-plan-flash", JSON.stringify({ text: text, warning: warning })); } catch (err) {}
          location.reload();
          return;
        }
        var msg = res && res.conflict
          ? pending.tech + " a déjà un rendez-vous à ce moment-là. Choisissez une autre heure."
          : "L'enregistrement a échoué. Rechargez la page et réessayez.";
        if (dialog && dialog.open) {
          var err = dialog.querySelector(".kn-plan-dialog-error");
          err.textContent = msg;
          err.hidden = false;
          if (ok) ok.disabled = true;
        } else {
          toast(msg, true);
        }
      })
      .catch(function () {
        toast("Connexion perdue : rien n'a été enregistré.", true);
        if (dialog && dialog.open) dialog.close();
      });
  }
})();
