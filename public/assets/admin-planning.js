/**
 * Planning du jour : glisser une carte (« À placer » ou rendez-vous déjà
 * planifié) sur la colonne d'un technicien pour la placer à l'heure visée.
 *
 * - Souris : on attrape la carte et on la lâche sur une colonne.
 * - Doigt : appui long (0,35 s) sur la carte, puis on glisse.
 * - Un simple clic ouvre toujours la fiche (panneau latéral).
 *
 * Pendant le glisser, la route avant et après chaque rendez-vous apparaît en
 * hachures, calculée depuis le lieu du rendez-vous déplacé. La carte est bleue
 * si l'heure tient, rouge sinon.
 *
 * Une personne en congé ne peut rien recevoir : sa colonne devient rouge et
 * dit jusqu'à quand. Il faut d'abord retirer le congé.
 *
 * Rien n'est enregistré sans confirmation : une fenêtre rappelle qui, quand,
 * avec quel technicien, et ce que recevra le client. Si l'heure est trop juste
 * pour la route, elle explique pourquoi et propose la bonne. L'enregistrement
 * passe par POST /admin/dispatch/reassign (chevauchements et route contrôlés
 * côté serveur), puis la page se recharge.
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
      var target = drag.col, minutes = drag.minutes, card = drag.card, route = drag.route;
      end();
      if (target && minutes != null) {
        // En congé : rien ne se pose, rien n'est demandé.
        if (absentAt(target, minutes, +card.getAttribute("data-duration") || 60)) toast(absence(target) + ". Rien n'a changé.", true);
        else ask(card, target, minutes, route);
      }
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
  // Un clic sur une heure vide : bloquer du temps (voir admin-leave.js).
  document.addEventListener("click", function (e) {
    var col = e.target;
    if (suppressClick || !col.matches || !col.matches("[data-kn-drop]:not(.is-off)")) return;
    var min = cfg.start + ((e.clientY - col.getBoundingClientRect().top) / cfg.hour) * 60;
    min = Math.max(cfg.start, Math.min(Math.floor(min / 30) * 30, cfg.end - 30));
    document.dispatchEvent(new CustomEvent("kn-plan-empty", { detail: { tech: col.getAttribute("data-tech-id"), date: col.getAttribute("data-date") || cfg.date, minutes: min } }));
  });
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
    loadRoutes(c.getAttribute("data-job-id"), drag);
    move(x, y);
  }

  function move(x, y) {
    drag.at = [x, y];
    drag.ghost.style.left = x + "px";
    drag.ghost.style.top = y + "px";
    var under = document.elementFromPoint(x, y);
    var col = under && under.closest ? under.closest("[data-kn-drop]") : null;
    if (col !== drag.col) {
      if (drag.col) drag.col.classList.remove("is-over", "is-refused");
      if (drag.preview) { drag.preview.remove(); drag.preview = null; }
      drag.col = col;
      if (col) col.classList.add("is-over");
    }
    if (!col) { drag.minutes = null; drag.ghost.hidden = false; return; }

    var rect = col.getBoundingClientRect();
    var dur = +drag.card.getAttribute("data-duration") || 60;
    var raw = cfg.start + ((y - rect.top) / cfg.hour) * 60 - 15; // la carte se tient par le haut
    var min = Math.round(raw / SNAP) * SNAP;
    // Le début reste dans la grille ; la fin peut la dépasser (soirée).
    min = Math.max(cfg.start, Math.min(min, cfg.end - SNAP));
    drag.minutes = min;

    if (!drag.preview) {
      drag.preview = document.createElement("div");
      col.appendChild(drag.preview);
    }
    var off = absentAt(col, min, dur);
    col.classList.toggle("is-refused", off);
    if (off) refuse(drag.preview, col, min, dur);
    else paint(drag.preview, min, dur, verdictAt(drag.route, col, min, dur));
    drag.ghost.hidden = true; // la carte posée dans la colonne dit déjà tout
  }

  function end() {
    if (!drag) return;
    if (drag.ghost) drag.ghost.remove();
    if (drag.preview) drag.preview.remove();
    if (drag.col) drag.col.classList.remove("is-over", "is-refused");
    document.querySelectorAll(".kn-plan-road").forEach(function (z) { z.remove(); });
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

  // --- Congés ----------------------------------------------------------------
  /** Ce rendez-vous tomberait-il pendant un congé ? (data-off : « 0-1440 ») */
  function absentAt(col, min, dur) {
    return (col.getAttribute("data-off") || "").split(",").some(function (r) {
      var p = r.split("-");
      return p.length === 2 && min < +p[1] && min + dur > +p[0];
    });
  }
  function until(col) { return col.getAttribute("data-off-until") || ""; }
  /** « Arnaud est en congé jusqu'au vendredi 15 janvier » */
  function absence(col) {
    return col.getAttribute("data-off-first") + " est " + (until(col).indexOf("absent") === 0 ? "" : "en congé ") + until(col);
  }
  /** Où poser la carte à la place : les autres colonnes libres à cette heure. */
  function elsewhere(col, min, dur) {
    var names = [], day = false;
    document.querySelectorAll("[data-kn-drop]").forEach(function (c) {
      if (c === col || absentAt(c, min, dur)) return;
      if (c.getAttribute("data-date")) day = true;
      else names.push(c.getAttribute("data-tech-first") || c.getAttribute("data-tech-name"));
    });
    if (day) return "Glissez-le sur un autre jour.";
    if (!names.length) return "Choisissez un autre jour.";
    if (names.length > 3) return "Glissez-le sur une autre personne.";
    return "Glissez-le sur " + (names.length > 1 ? names.slice(0, -1).join(", ") + " ou " : "") + names[names.length - 1] + ".";
  }
  /** La carte au-dessus d'une personne en congé : pourquoi, et où aller. */
  function refuse(box, col, min, dur) {
    var partial = until(col).indexOf("absent") === 0;
    box.className = "kn-plan-drop is-bad is-leave";
    box.style.height = box.style.paddingTop = box.style.paddingBottom = "";
    box.textContent = "";
    box.appendChild(el("b", "", col.getAttribute("data-off-first") + (partial ? " est absent" : " est en congé")));
    box.appendChild(el("span", "", until(col).replace(/^absent /, "")));
    box.appendChild(el("i", "", drag.card.getAttribute("data-label") + (drag.route && drag.route.town ? " · " + drag.route.town : "")));
    box.appendChild(el("span", "kn-plan-drop-when", elsewhere(col, min, dur)));
    // Toujours lisible en entier, même en bas de la grille.
    box.style.minHeight = Math.max(20, px(dur) - 2) + "px";
    box.style.top = Math.max(0, Math.min(px(min - cfg.start), col.clientHeight - box.offsetHeight)) + "px";
  }

  // --- La route entre deux rendez-vous ---------------------------------------
  // Une fois par rendez-vous et par affichage : la page se recharge après
  // chaque enregistrement.
  var routes = {};

  function loadRoutes(jobId, d) {
    if (routes[jobId]) { d.route = routes[jobId]; drawRoads(d); return; }
    var techs = {}, from = null, to = null;
    document.querySelectorAll("[data-kn-drop]").forEach(function (col) {
      var date = col.getAttribute("data-date") || cfg.date;
      techs[col.getAttribute("data-tech-id")] = true;
      if (!from || date < from) from = date;
      if (!to || date > to) to = date;
    });
    if (!from) return;
    fetch("/admin/dispatch/trajets?job_id=" + encodeURIComponent(jobId) + "&techs=" + Object.keys(techs).join(",") + "&from=" + from + "&to=" + to,
      { credentials: "same-origin", headers: { "Accept": "application/json" } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data || !data.days) return; // sans réponse, le serveur contrôle à l'enregistrement
        routes[jobId] = data;
        d.route = data;
        if (drag === d) { drawRoads(d); if (d.at) move(d.at[0], d.at[1]); }
      })
      .catch(function () {});
  }

  function dayOf(route, col) {
    var t = route && route.days[col.getAttribute("data-tech-id")];
    return (t && t[col.getAttribute("data-date") || cfg.date]) || null;
  }

  function verdictAt(route, col, min, dur) {
    var day = dayOf(route, col);
    return day ? verdict(day, min, dur) : null;
  }

  /** Jumelle de RouteCheck::verdict() (src/Admin/RouteCheck.php) : mêmes règles. */
  function verdict(day, start, dur) {
    var v = fit(day.blocks, start, dur), s;
    if (v.kind === "ok") return v;
    if (v.kind === "tight") {
      v.suggest = v.late_in > 0
        ? snapped(day, dur, v.prev.end + v.before, 1)
        : snapped(day, dur, v.next.start - v.after - dur, -1);
      if (v.suggest !== null) return v;
      v.kind = "noroom";
    }
    day.windows.forEach(function (w) {
      for (s = Math.ceil(Math.max(w[0], day.from) / SNAP) * SNAP; s + dur <= w[1]; s += SNAP) {
        if (fit(day.blocks, s, dur).kind === "ok" && (v.suggest === null || Math.abs(s - start) <= Math.abs(v.suggest - start))) v.suggest = s;
      }
    });
    return v;
  }
  function fit(blocks, start, dur) {
    var stop = start + dur, prev = null, next = null, hit = null;
    blocks.forEach(function (b) {
      // Du temps bloqué n'est nulle part : pas de route, mais rien par-dessus.
      if (b.kind === "blocked") { if (b.start < stop && b.end > start) hit = hit || b; }
      else if (b.start <= start && b.end > start) { hit = hit || b; }
      else if (b.end <= start) { if (!prev || b.end >= prev.end) prev = b; }
      else { next = next || b; }
    });
    var before = prev ? prev.out : 0, after = next ? next["in"] : 0;
    var lateIn = prev ? Math.max(0, prev.end + before - start) : 0;
    var lateOut = next ? Math.max(0, stop + after - next.start) : 0;
    var missing = prev && next ? Math.max(0, before + dur + after - (next.start - prev.end)) : 0;
    return {
      kind: hit ? "busy" : (lateIn + lateOut === 0 ? "ok" : (missing > 0 ? "noroom" : "tight")),
      start: start, duration: dur, before: before, after: after, late_in: lateIn, late_out: lateOut,
      missing: missing, overlap: !!hit || !!(next && stop > next.start), prev: prev, next: next, hit: hit, suggest: null,
    };
  }
  function snapped(day, dur, minute, way) {
    var steps = [SNAP, 5, 1];
    for (var i = 0; i < steps.length; i++) {
      var s = (way > 0 ? Math.ceil(minute / steps[i]) : Math.floor(minute / steps[i])) * steps[i];
      if (s >= day.from && fit(day.blocks, s, dur).kind === "ok") return s;
    }
    return null;
  }

  function px(min) { return (min / 60) * cfg.hour; }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text) n.textContent = text;
    return n;
  }
  function road(min) { return min + " min de route"; }

  /** Hachures avant et après chaque rendez-vous, dans toutes les colonnes. */
  function drawRoads(d) {
    document.querySelectorAll("[data-kn-drop]").forEach(function (col) {
      var day = dayOf(d.route, col);
      if (!day) return;
      day.blocks.forEach(function (b) {
        zone(col, b.start - b["in"], b.start, b["in"]);
        zone(col, b.end, b.end + b.out, b.out);
      });
    });
  }
  function zone(col, from, to, min) {
    var a = Math.max(from, cfg.start), b = Math.min(to, cfg.end);
    if (min <= 0 || b <= a) return;
    var z = el("div", "kn-plan-road");
    z.style.top = px(a - cfg.start) + 1 + "px";
    z.style.height = px(b - a) - 2 + "px";
    if (px(b - a) >= 20) z.appendChild(el("em", "", road(min)));
    col.appendChild(z);
  }

  /** La carte qu'on s'apprête à lâcher : bleue si l'heure tient, rouge sinon. */
  function paint(box, min, dur, v) {
    var bad = v && v.kind !== "ok", why = "", when = "", brief = "Ça passe";
    box.className = "kn-plan-drop" + (bad ? " is-bad" : "");
    box.style.top = px(min - cfg.start) + "px";
    box.style.minHeight = "";
    box.style.height = Math.max(20, px(dur) - 2) + "px";
    box.style.paddingTop = box.style.paddingBottom = "";
    box.textContent = "";
    if (bad) {
      why = v.kind === "busy" ? (v.hit.kind === "blocked" ? "Créneau bloqué" : "Déjà pris à cette heure-là") : (v.kind === "noroom" ? "Pas assez de place ici" : (v.overlap ? "Déborde sur le suivant" : "Trop juste pour la route"));
      brief = v.kind === "busy" ? (v.hit.kind === "blocked" ? "Bloqué" : "Déjà pris") : (v.kind === "noroom" ? "Pas de place" : (v.overlap ? "Déborde" : "Trop juste"));
      if (v.kind === "tight") when = v.late_in > 0 ? "Au plus tôt : " : "Au plus tard : ";
      else if (v.suggest !== null) when = "Place libre à ";
    } else if (v && (v.before || v.after)) {
      why = v.before && v.after ? "Route " + v.before + " min avant, " + v.after + " min après : ça passe"
        : road(v.before || v.after) + (v.before ? "" : " après") + " : ça passe";
    }
    // Bandes rouges : la part de route qui déborde sur le rendez-vous.
    var bands = [];
    if (bad && v.kind !== "busy") {
      if (v.late_in > 0) { bands.push(band("top", v.late_in, v.before)); box.style.paddingTop = px(v.late_in) + 6 + "px"; }
      if (v.late_out > 0) { bands.push(band("bottom", v.late_out, v.after)); box.style.paddingBottom = px(v.late_out) + 6 + "px"; }
    }
    bands.forEach(function (n) { box.appendChild(n); });
    var hours = el("b", "", hhmm(min) + " – " + hhmm(min + dur));
    box.appendChild(hours);
    var town = drag.route && drag.route.town;
    var who = el("i", "", drag.card.getAttribute("data-label") + (town ? " · " + town : ""));
    box.appendChild(who);
    var reason = el("span", "kn-plan-drop-why", why), line = null;
    if (why) box.appendChild(reason);
    if (when) {
      line = el("span", "kn-plan-drop-when", when);
      line.appendChild(el("b", "", hhmm(v.suggest)));
      box.appendChild(line);
    }
    // Rendez-vous court ou colonne étroite : on garde l'essentiel lisible.
    [
      function () { who.remove(); },
      function () { bands.forEach(function (n) { n.remove(); }); box.style.paddingTop = box.style.paddingBottom = ""; },
      function () { box.classList.add("is-small"); if (why) reason.textContent = brief; },
      function () { box.classList.add("is-tiny"); hours.textContent = hhmm(min); if (line) line.remove(); },
    ].some(function (less) {
      if (box.scrollHeight <= box.clientHeight + 1) return true;
      less();
      return false;
    });
  }
  function band(side, late, min) {
    var b = el("span", "kn-plan-drop-band is-" + side);
    b.style.height = px(late) + "px";
    if (px(late) >= 20) b.appendChild(el("em", "", road(min)));
    return b;
  }

  // --- Confirmation et enregistrement ----------------------------------------
  var dialog = document.getElementById("kn-plan-dialog");
  var pending = null;
  var MUTED = "Ses notifications sont coupées : prévenez le client vous-même.";

  function ask(card, col, minutes, route) {
    var scheduled = card.getAttribute("data-scheduled") === "1";
    var techId = col.getAttribute("data-tech-id");
    var date = col.getAttribute("data-date") || cfg.date;
    var dur = +card.getAttribute("data-duration") || 60;
    // Même jour, même heure : seul le technicien change, le client n'est pas prévenu.
    var sameTime = scheduled && (card.getAttribute("data-date") || cfg.date) === date &&
      card.getAttribute("data-from") === hhmm(minutes).padStart(5, "0");
    if (sameTime && card.getAttribute("data-tech-id") === techId) return; // lâché au même endroit
    pending = {
      jobId: card.getAttribute("data-job-id"), techId: techId, date: date, minutes: minutes, dur: dur,
      scheduled: scheduled, sameTime: sameTime, fromNobody: scheduled && card.getAttribute("data-tech-id") === "0",
      muted: card.getAttribute("data-muted") === "1",
      label: card.getAttribute("data-label"), tech: col.getAttribute("data-tech-name"), force: false,
    };
    var v = verdictAt(route, col, minutes, dur);
    if (v && v.kind !== "ok") explain(v, route.town);
    else confirmPlace();
  }

  function confirmPlace() {
    var p = pending;
    show({
      title: p.sameTime
        ? (p.fromNobody ? "Assigner ce rendez-vous ?" : "Changer de technicien ?")
        : (p.scheduled ? "Déplacer ce rendez-vous ?" : "Placer ce rendez-vous ?"),
      text: sentence(p),
      strong: true,
      note: p.sameTime
        ? "Même heure : le client n'est pas prévenu."
        : p.muted ? MUTED : (p.scheduled ? "Le client recevra un message avec le nouveau créneau." : "Le client recevra la confirmation de son rendez-vous."),
      ok: p.sameTime ? (p.fromNobody ? "Assigner" : "Changer") : (p.scheduled ? "Déplacer" : "Placer"),
      onOk: save,
    });
  }

  /** L'heure ne tient pas : pourquoi, et quelle heure tient. */
  function explain(v, town) {
    var p = pending, s = v.suggest, wanted = v.start;
    var here = town || "ce rendez-vous";
    var told = p.muted ? MUTED : p.scheduled ? "Le client recevra un message avec la nouvelle heure." : "Le client recevra la confirmation de son rendez-vous.";
    var title, text, note = told, steps = [];
    if (v.kind === "busy" && v.hit.kind === "blocked") {
      title = "Créneau bloqué";
      text = p.tech + " n'est pas disponible de " + hhmm(v.hit.start) + " à " + hhmm(v.hit.end) + " : " + v.hit.title + ".";
    } else if (v.kind === "busy") {
      title = "Déjà pris à cette heure-là";
      text = p.tech + (v.hit.kind === "tour" ? " est en tournée tapis de " : " a déjà un rendez-vous de ") + hhmm(v.hit.start) + " à " + hhmm(v.hit.end) +
        (v.hit.kind !== "tour" && v.hit.place ? ", " + at(v.hit.place) : "") + ".";
    } else if (v.kind === "noroom") {
      title = "Pas assez de place ici";
      text = (v.before && v.after ? "Avec la route avant et après, " : "Avec la route, ") +
        (v.missing > 0 ? "il manque " + durationLabel(v.missing) + "." : "ça ne tient pas entre ces deux rendez-vous.");
      if (v.prev) { steps.push([v.prev.end, leaving(v.prev)]); steps.push([null, v.before]); }
      steps.push([wanted, (town || "Ce rendez-vous") + ", " + durationLabel(v.duration) + " de travail", "bad"]);
      if (v.next) { steps.push([null, v.after]); steps.push([v.next.start, reaching(v.next)]); }
    } else if (v.late_in > 0) {
      title = "Trop juste pour la route";
      text = p.tech + trip(v.prev.town, town);
      steps = [[v.prev.end, leaving(v.prev)], [null, v.before]];
      if (v.prev.end + v.before < s) steps.push([v.prev.end + v.before, "Arrivée possible " + at(here)]);
      steps.push([s, "Première heure possible", "good"]);
    } else {
      title = v.overlap ? "Ça déborde sur le rendez-vous suivant" : "Trop juste pour la route";
      text = v.overlap ? p.tech + " doit être " + (v.next.place ? at(v.next.place) : "au rendez-vous suivant") + " à " + hhmm(v.next.start) + "." : p.tech + trip(town, v.next.town, v.next.start);
      steps = [[s, "Dernière heure possible pour commencer", "good"], [s + v.duration, "Fin " + at(here)], [null, v.after], [v.next.start, reaching(v.next)]];
    }
    if (v.kind !== "tight") {
      note = s === null ? "Aucune autre place chez " + p.tech + " ce jour-là, dans ses horaires." : "Il y a de la place à " + hhmm(s) + ". " + told;
    }
    show({
      title: title, text: text, steps: steps, note: note,
      cancel: s !== null,
      ok: s !== null ? "Placer à " + hhmm(s) : "Choisir une autre heure",
      onOk: s !== null ? function () { p.minutes = s; save(); } : function () { dialog.close(); },
      // Deux rendez-vous qui se chevauchent : jamais.
      force: v.overlap ? "" : "Placer quand même à " + hhmm(wanted),
    });
  }

  function de(name) { return (/^[aeiouyàâéèêëîïôöûü]/i.test(name) ? "d'" : "de ") + name; }
  function at(place) { return "à " + place; }
  function leaving(b) {
    if (b.kind === "tour") return "Retour de la tournée tapis " + at(b.place);
    return b.place ? "Fin " + at(b.place) : "Fin du rendez-vous précédent";
  }
  function reaching(b) {
    if (b.kind === "tour") return "Départ de la tournée tapis " + at(b.place);
    return "Rendez-vous suivant" + (b.place ? " " + at(b.place) : "");
  }
  function trip(from, to, before) {
    var limit = before != null ? " avant " + hhmm(before) : "";
    if (!from || !to) return " n'a pas le temps de faire la route" + limit + ".";
    if (from === to) return " n'a pas le temps de passer d'une adresse à l'autre, " + at(to) + limit + ".";
    return " n'a pas le temps d'aller " + de(from) + " " + at(to) + limit + ".";
  }

  function show(o) {
    if (!dialog || typeof dialog.showModal !== "function") {
      if (window.confirm(o.text)) o.onOk();
      return;
    }
    dialog.classList.toggle("is-route", !!o.steps);
    dialog.querySelector("h2").textContent = o.title;
    var text = dialog.querySelector(".kn-plan-dialog-text");
    text.textContent = o.text;
    text.classList.toggle("is-strong", !!o.strong);
    dialog.querySelector(".kn-plan-dialog-note").textContent = o.note;
    dialog.querySelector(".kn-plan-dialog-error").hidden = true;
    var list = dialog.querySelector(".kn-plan-steps");
    list.textContent = "";
    (o.steps || []).forEach(function (st) {
      if (st[0] === null) {
        if (st[1] > 0) list.appendChild(el("li", "is-road", road(st[1])));
        return;
      }
      var li = el("li", st[2] ? "is-" + st[2] : "");
      li.appendChild(el("b", "", hhmm(st[0])));
      li.appendChild(el("span", "", st[1]));
      list.appendChild(li);
    });
    list.hidden = !list.children.length;
    var ok = dialog.querySelector("[data-kn-confirm]");
    ok.textContent = o.ok;
    ok.onclick = o.onOk;
    dialog.querySelector("[data-kn-cancel]").hidden = o.cancel === false;
    var force = dialog.querySelector("[data-kn-force]");
    force.parentNode.hidden = !o.force;
    force.textContent = o.force || "";
    force.onclick = o.onForce || function () { pending.force = true; save(); };
    busy(false);
    if (!dialog.open) dialog.showModal();
    ok.focus();
  }

  function busy(on) {
    if (dialog) dialog.querySelectorAll("button").forEach(function (b) { b.disabled = on; });
  }

  function sentence(p) {
    return p.label + " avec " + p.tech + ", " + frenchDate(p.date) + " de " + hhmm(p.minutes) + " à " + hhmm(p.minutes + p.dur) + ".";
  }

  function save() {
    if (!pending) return;
    var p = pending, ok = dialog && dialog.querySelector("[data-kn-confirm]");
    busy(true);
    if (ok) ok.textContent = "Enregistrement…";
    fetch("/admin/dispatch/reassign", {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", "Accept": "application/json", "X-CSRF-Token": csrf },
      body: JSON.stringify({ job_id: +p.jobId, technician_id: +p.techId, start_utc: localToIso(p.date, p.minutes), force: p.force ? 1 : 0, utilities: p.utilities || "" }),
    })
      .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
      .then(function (res) {
        if (res && res.ok) {
          var text = p.label + " est placé avec " + p.tech + ", " + frenchDate(p.date) + " à " + hhmm(p.minutes) + ".";
          try { sessionStorage.setItem("kn-plan-flash", JSON.stringify({ text: text })); } catch (err) {}
          location.reload();
          return;
        }
        // Un véhicule à domicile : pas de date avant « Oui ».
        if (res && res.utilities) {
          show({
            title: "Le client peut-il fournir l'eau et l'électricité ?",
            text: "À domicile, un véhicule ne se nettoie pas sans un robinet et une prise.",
            note: "Le rendez-vous est placé seulement après « Oui ».",
            ok: "Oui, placer",
            onOk: function () { p.utilities = "yes"; save(); },
            force: "Non : atelier ou annulation",
            onForce: function () { location.href = "/admin/job/" + p.jobId + "?eau=non"; },
          });
          return;
        }
        // Le planning a changé entre-temps, ou la route n'était pas encore connue.
        if (res && res.route && res.route.kind !== "ok") {
          p.force = false;
          explain(res.route, res.town);
          return;
        }
        var msg = res && res.off
          ? res.message + ". Choisissez quelqu'un d'autre ou " + (res.off.block ? "une autre heure." : "un autre jour.")
          : res && res.conflict
          ? p.tech + " a déjà un rendez-vous à ce moment-là. Choisissez une autre heure."
          : "L'enregistrement a échoué. Rechargez la page et réessayez.";
        if (dialog && dialog.open) {
          var err = dialog.querySelector(".kn-plan-dialog-error");
          err.textContent = msg;
          err.hidden = false;
          busy(false);
          ok.textContent = "Fermer";
          ok.onclick = function () { dialog.close(); };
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
