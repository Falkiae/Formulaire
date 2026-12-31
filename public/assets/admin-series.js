/*
 * Rendez-vous récurrents et abonnements : rythme → dates calculées en direct
 * par le serveur (technicien libre, congés, jours complets, jour hors
 * horaires). Chaque date peut être changée ou retirée avant d'enregistrer.
 * Partagé par « Nouvelle prestation », « Modifier la série », « Ajouter des
 * dates », « Nouvel abonnement » et « Modifier les passages ».
 */
(function () {
  "use strict";

  var box = document.querySelector("[data-kn-preview]");
  if (!box) return;
  var form = box.closest("form");
  var kind = box.getAttribute("data-kind");
  var sub = kind.indexOf("sub-") === 0;
  var list = box.querySelector("[data-sp-list]");
  var title = box.querySelector("[data-sp-title]");
  var error = box.querySelector("[data-sp-error]");
  var hint = box.querySelector("[data-sp-hint]");
  var foot = box.querySelector("[data-sp-foot]");
  var rowsInput = box.querySelector("[data-sp-rows]");
  var submit = form.querySelector("[data-sp-submit]");
  var rhythm = form.querySelector("[data-kn-rhythm]");
  var say = form.querySelector("[data-rh-say]");
  var warn = form.querySelector("[data-rh-warn]");
  var info = form.querySelector("[data-rh-info]");
  var techs = JSON.parse(box.getAttribute("data-techs") || "[]");
  // Champs hors du rythme qui changent les dates d'un nouvel abonnement.
  var WATCH = ["service", "total_cleanings", "used_before", "kind", "limit_date"];
  var rows = [];
  var endless = false;
  var open = -1;
  var seq = 0;
  var timer = null;

  function active() {
    if (kind !== "create") return true;
    var a = form.querySelector('input[name="action"]:checked');
    return !!a && a.value === "repeat";
  }
  function val(name) {
    var el = form.querySelector('[name="' + name + '"]:checked') || form.querySelector('[name="' + name + '"]');
    return el ? el.value : "";
  }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  // --- Jour de la semaine --------------------------------------------------------
  function utc(ymd) {
    var p = ymd.split("-").map(Number);
    return new Date(Date.UTC(p[0], p[1] - 1, p[2]));
  }
  function iso(d) { return d.toISOString().slice(0, 10); }
  function plus(d, n) { return new Date(d.getTime() + n * 864e5); }
  function weekday(d) { return (d.getUTCDay() + 6) % 7; }
  // k-ième « w » du mois ; le dernier s'il n'y en a pas autant.
  function nth(y, m, w, k) {
    var d = new Date(Date.UTC(y, m, 1));
    d = plus(d, ((w - weekday(d) + 7) % 7) + 7 * (k - 1));
    return d.getUTCMonth() === ((m % 12) + 12) % 12 ? d : plus(d, -7);
  }
  function monthly() {
    return val("freq") === "m1" || (val("freq") === "other" && val("every_unit") === "month");
  }
  // Même semaine (rythme en semaines) ou même rang dans le mois ; jamais dans le passé.
  function onDay(w) {
    var today = rhythm.getAttribute("data-today");
    var first = utc(val("first_date") || today);
    if (!monthly()) {
      var d = plus(first, w - weekday(first));
      while (iso(d) <= today) d = plus(d, 7);
      return iso(d);
    }
    var k = Math.ceil(first.getUTCDate() / 7);
    var y = first.getUTCFullYear();
    var m = first.getUTCMonth();
    var x = nth(y, m, w, k);
    while (iso(x) <= today) x = nth(y, ++m, w, k);
    return iso(x);
  }

  // --- Champs du rythme ----------------------------------------------------------
  function syncFields() {
    if (!rhythm) return;
    rhythm.querySelector("[data-rh-other]").hidden = val("freq") !== "other";
    rhythm.querySelector("[data-rh-monthly]").hidden = !monthly();
    rhythm.querySelector("[data-rh-days]").hidden = monthly() && val("month_mode") === "day";
    var first = val("first_date");
    var on = first ? weekday(utc(first)) + 1 : 0;
    rhythm.querySelectorAll("[data-day]").forEach(function (b) {
      b.setAttribute("aria-pressed", String(Number(b.getAttribute("data-day")) === on));
    });
    rhythm.querySelectorAll("[data-rh-end]").forEach(function (el) {
      el.hidden = el.getAttribute("data-rh-end") !== val("end_mode");
    });
  }

  // --- Aperçu ----------------------------------------------------------------------
  function label() {
    var n = rows.length;
    if (kind === "sub-new") return "Créer l'abonnement";
    if (kind === "sub-edit") return n > 1 ? "Enregistrer les " + n + " passages" : "Enregistrer le passage";
    if (kind === "add") return n > 1 ? "Ajouter ces " + n + " dates" : "Ajouter cette date";
    if (kind === "edit") return n > 1 ? "Enregistrer les " + n + " rendez-vous" : "Enregistrer le rendez-vous";
    if (n === 1) return "Créer le rendez-vous";
    return n ? "Créer les " + n + " rendez-vous" : "Créer les rendez-vous";
  }
  function heading() {
    var n = rows.length;
    if (endless) return "Les prochains rendez-vous";
    if (n === 1) return sub ? "Le passage" : "Le rendez-vous";
    return "Les " + (n || "") + (sub ? " passages" : " rendez-vous");
  }
  function store() {
    rowsInput.value = JSON.stringify(rows.map(function (r) {
      return { date: r.date, series_date: r.series_date, fixed: !!r.fixed, tech: r.tech || 0, cars: r.cars || 0 };
    }));
  }
  function lines(el, l) {
    if (!el) return;
    el.hidden = !l;
    if (!l) return;
    el.querySelector("b").textContent = l.title;
    el.querySelector("span").textContent = l.text;
  }
  function empty(target, msg) {
    error.hidden = target !== error;
    hint.hidden = target !== hint;
    target.textContent = msg;
    rows = [];
    title.textContent = heading();
    list.innerHTML = "";
    foot.hidden = true;
    lines(say, null);
    lines(warn, null);
    submit.disabled = true;
    submit.textContent = label();
  }
  function pill(r) {
    if (r.state === "free") return '<span class="kn-sp-pill is-ok">✓ Libre</span>';
    if (r.state === "off") return '<span class="kn-sp-pill is-adapt">Hors horaires</span>';
    if (r.state === "none") return '<span class="kn-sp-pill is-bad">À attribuer</span>';
    return '<span class="kn-sp-pill is-adapt">Adapté</span>';
  }
  function options(selected) {
    return '<option value="0">Comme les autres</option>' + techs.map(function (t) {
      return '<option value="' + t.id + '"' + (t.id === selected ? " selected" : "") + ">" + esc(t.name) + "</option>";
    }).join("");
  }
  function change(i, values) {
    Object.keys(values).forEach(function (k) { rows[i][k] = values[k]; });
    open = -1;
    store();
    load(true);
  }
  function render() {
    error.hidden = true;
    hint.hidden = true;
    var n = rows.length;
    title.textContent = heading();
    list.innerHTML = "";
    rows.forEach(function (r, i) {
      var li = document.createElement("li");
      var detail = [r.hour, r.tech_name, r.cars && sub ? r.cars + (r.cars > 1 ? " voitures" : " voiture") : ""].filter(Boolean).join(" · ");
      li.innerHTML = '<button type="button" class="kn-sp-row" aria-expanded="' + (open === i) + '"><span class="kn-sp-n">' + (i + 1) + '</span><span class="kn-sp-txt"><span>' +
        (r.was ? '<s>' + esc(r.was) + '</s> <i aria-hidden="true">→</i> ' : "") + "<b>" + esc(r.label) + "</b></span><small>" + esc(detail) + "</small>" +
        (r.note ? "<em>" + esc(r.note) + "</em>" : "") + "</span>" + pill(r) + "</button>" +
        '<div class="kn-sp-edit"' + (open === i ? "" : " hidden") + '><label>Autre date <input type="date" value="' + esc(r.date) + '"></label>' +
        '<label>Technicien <select>' + options(r.tech) + "</select></label>" +
        '<button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-del' + (n === 1 ? " disabled" : "") + ">Retirer cette date</button></div>";
      li.querySelector(".kn-sp-row").addEventListener("click", function () {
        open = open === i ? -1 : i;
        render();
        if (open === i) {
          var f = list.children[i] && list.children[i].querySelector("input");
          if (f) f.focus();
        }
      });
      li.querySelector("input").addEventListener("change", function (ev) {
        ev.stopPropagation();
        if (ev.target.value) change(i, { date: ev.target.value, fixed: true });
      });
      li.querySelector("select").addEventListener("change", function (ev) {
        ev.stopPropagation();
        change(i, { tech: Number(ev.target.value) });
      });
      li.querySelector("[data-del]").addEventListener("click", function () {
        rows.splice(i, 1);
        open = -1;
        store();
        load(true);
      });
      list.appendChild(li);
    });
    foot.textContent = "Cliquez sur une date pour la changer ou la retirer." + (endless ? " La suite s'ajoute toute seule, 6 mois à l'avance." : "");
    foot.hidden = !n;
    submit.disabled = !n || form.hasAttribute("data-util-block");
    submit.textContent = label();
  }

  // Eau et électricité sans réponse : les dates se voient, rien ne se crée.
  document.addEventListener("kn:util-block", function () {
    if (!box.classList.contains("is-loading")) submit.disabled = !rows.length || form.hasAttribute("data-util-block");
  });

  function load(keep) {
    if (!active()) return;
    if (!keep) {
      rows = [];
      open = -1;
      rowsInput.value = "";
    }
    if (rhythm && !val("first_date")) {
      empty(error, "Indiquez la date du premier " + (sub ? "passage." : "rendez-vous."));
      return;
    }
    var mySeq = ++seq;
    submit.disabled = true;
    box.classList.add("is-loading");
    var body = new FormData(form);
    // Un abonnement a son propre champ « kind » (nouveau ou reprise).
    if (!sub) {
      body.set("kind", kind);
      body.set("series_id", box.getAttribute("data-series"));
    }
    fetch(box.getAttribute("data-url"), { method: "POST", body: body, credentials: "same-origin", headers: { Accept: "application/json" } })
      .then(function (r) {
        return r.json();
      })
      .then(function (d) {
        if (mySeq !== seq) return;
        box.classList.remove("is-loading");
        if (d.hint) {
          empty(hint, d.hint);
          return;
        }
        if (d.errors || !d.rows) {
          empty(error, d.errors ? d.errors[Object.keys(d.errors)[0]] : (d.error || "Impossible de calculer les dates."));
          return;
        }
        rows = d.rows;
        endless = !!d.endless && kind !== "add";
        if (d.days && rhythm) {
          rhythm.querySelector('[name="month_mode"] [value="nth"]').textContent = d.days.nth;
          rhythm.querySelector('[name="month_mode"] [value="day"]').textContent = d.days.day;
        }
        lines(say, d.say);
        lines(warn, d.warn);
        if (info) info.textContent = d.info || "";
        store();
        render();
      })
      .catch(function () {
        if (mySeq !== seq) return;
        box.classList.remove("is-loading");
        empty(error, "Impossible de calculer les dates. Vérifiez votre connexion et réessayez.");
      });
  }
  function later(keep) {
    clearTimeout(timer);
    seq++; // une réponse en route ne correspond plus à la saisie
    submit.disabled = true;
    timer = setTimeout(function () { load(keep); }, 300);
  }

  form.addEventListener("input", function (e) {
    var t = e.target;
    if (box.contains(t) || t.name === "send_email") return;
    if (rhythm ? !rhythm.contains(t) && !(kind === "sub-new" && WATCH.indexOf(t.name) >= 0) : t.name !== "count") return;
    syncFields();
    later(false);
  });
  if (rhythm) {
    rhythm.addEventListener("click", function (e) {
      var b = e.target.closest("[data-day]");
      if (!b) return;
      rhythm.querySelector('[name="first_date"]').value = onDay(Number(b.getAttribute("data-day")) - 1);
      syncFields();
      later(false);
    });
  }
  // « Nouvelle prestation » prévient quand le lieu ou les prestations changent.
  document.addEventListener("kn:series-refresh", function () {
    if (active()) later(rowsInput.value !== "");
  });

  // Notifications coupées : pas d'e-mail avec les dates.
  var mail = form.querySelector("[data-sp-mail]");
  var mutedChip = form.querySelector("[data-sp-muted]");
  var notify = form.querySelector('[data-kn-notify] input[type="checkbox"]');
  if (mail && mutedChip && notify) {
    var syncMail = function () {
      mail.classList.toggle("is-muted", !notify.checked);
      mail.querySelector("input").disabled = !notify.checked;
      mutedChip.hidden = notify.checked;
    };
    document.addEventListener("kn:notify", syncMail);
    syncMail();
  }

  syncFields();
  load(rowsInput.value !== "");
})();
