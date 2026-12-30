/*
 * Rendez-vous récurrents : rythme → dates calculées en direct par le serveur
 * (technicien libre, congés, jours complets). Chaque date peut être changée ou
 * retirée avant d'enregistrer. Partagé par « Nouvelle prestation », « Modifier
 * la série » et « Ajouter des dates ».
 */
(function () {
  "use strict";

  var box = document.querySelector("[data-kn-preview]");
  if (!box) return;
  var form = box.closest("form");
  var kind = box.getAttribute("data-kind");
  var list = box.querySelector("[data-sp-list]");
  var title = box.querySelector("[data-sp-title]");
  var error = box.querySelector("[data-sp-error]");
  var foot = box.querySelector("[data-sp-foot]");
  var rowsInput = box.querySelector("[data-sp-rows]");
  var submit = form.querySelector("[data-sp-submit]");
  var rhythm = form.querySelector("[data-kn-rhythm]");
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

  // --- Champs du rythme ----------------------------------------------------------
  function syncFields() {
    if (!rhythm) return;
    var other = val("freq") === "other";
    var monthly = val("freq") === "m1" || (other && val("every_unit") === "month");
    rhythm.querySelector("[data-rh-other]").hidden = !other;
    rhythm.querySelector("[data-rh-monthly]").hidden = !monthly;
    rhythm.querySelectorAll("[data-rh-end]").forEach(function (el) {
      el.hidden = el.getAttribute("data-rh-end") !== val("end_mode");
    });
  }

  // --- Aperçu ----------------------------------------------------------------------
  function label() {
    var n = rows.length;
    if (kind === "add") return n > 1 ? "Ajouter ces " + n + " dates" : "Ajouter cette date";
    if (kind === "edit") return n > 1 ? "Enregistrer les " + n + " rendez-vous" : "Enregistrer le rendez-vous";
    if (n === 1) return "Créer le rendez-vous";
    return n ? "Créer les " + n + " rendez-vous" : "Créer les rendez-vous";
  }
  function store() {
    rowsInput.value = JSON.stringify(rows.map(function (r) {
      return { date: r.date, series_date: r.series_date, fixed: !!r.fixed };
    }));
  }
  function fail(msg) {
    error.textContent = msg;
    error.hidden = false;
    list.innerHTML = "";
    foot.hidden = true;
    submit.disabled = true;
    submit.textContent = label();
  }
  function render() {
    error.hidden = true;
    var n = rows.length;
    title.textContent = endless ? "Les prochains rendez-vous" : (n === 1 ? "Le rendez-vous" : "Les " + n + " rendez-vous");
    list.innerHTML = "";
    rows.forEach(function (r, i) {
      var li = document.createElement("li");
      var pill = r.state === "free" ? '<span class="kn-sp-pill is-ok">✓ Libre</span>'
        : r.state === "none" ? '<span class="kn-sp-pill is-bad">À vérifier</span>'
          : '<span class="kn-sp-pill is-adapt">Adapté</span>';
      li.innerHTML = '<button type="button" class="kn-sp-row" aria-expanded="' + (open === i) + '"><span class="kn-sp-n">' + (i + 1) + '</span><span class="kn-sp-txt"><b>' + esc(r.label) + "</b><small>" +
        esc(r.hour + (r.tech ? " · " + r.tech : "")) + "</small>" + (r.note ? "<em>" + esc(r.note) + "</em>" : "") + "</span>" + pill + "</button>" +
        '<div class="kn-sp-edit"' + (open === i ? "" : " hidden") + '><label>Autre date <input type="date" value="' + esc(r.date) + '"></label>' +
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
        if (!ev.target.value) return;
        rows[i].date = ev.target.value;
        rows[i].fixed = true;
        open = -1;
        store();
        load(true);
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
      rowsInput.value = "";
    }
    if (rhythm && !val("first_date")) {
      fail("Indiquez la date du premier rendez-vous.");
      return;
    }
    var mySeq = ++seq;
    submit.disabled = true;
    box.classList.add("is-loading");
    var body = new FormData(form);
    body.set("kind", kind);
    body.set("series_id", box.getAttribute("data-series"));
    fetch("/admin/series/apercu", { method: "POST", body: body, credentials: "same-origin", headers: { Accept: "application/json" } })
      .then(function (r) {
        return r.json();
      })
      .then(function (d) {
        if (mySeq !== seq) return;
        box.classList.remove("is-loading");
        if (d.errors || !d.rows) {
          fail(d.errors ? d.errors[Object.keys(d.errors)[0]] : (d.error || "Impossible de calculer les dates."));
          return;
        }
        rows = d.rows;
        endless = d.endless && kind !== "add";
        if (d.days && rhythm) {
          rhythm.querySelector('[name="month_mode"] [value="nth"]').textContent = d.days.nth;
          rhythm.querySelector('[name="month_mode"] [value="day"]').textContent = d.days.day;
        }
        store();
        render();
      })
      .catch(function () {
        if (mySeq !== seq) return;
        box.classList.remove("is-loading");
        fail("Impossible de calculer les dates. Vérifiez votre connexion et réessayez.");
      });
  }
  function later(keep) {
    clearTimeout(timer);
    seq++; // une réponse en route ne correspond plus à la saisie
    submit.disabled = true;
    timer = setTimeout(function () { load(keep); }, 300);
  }

  (rhythm || form).addEventListener("input", function (e) {
    if (box.contains(e.target) || e.target.name === "send_email") return;
    syncFields();
    later(false);
  });
  // « Nouvelle prestation » prévient quand le lieu ou les prestations changent.
  document.addEventListener("kn:series-refresh", function () {
    if (active()) later(rowsInput.value !== "");
  });

  syncFields();
  load(rowsInput.value !== "");
})();
