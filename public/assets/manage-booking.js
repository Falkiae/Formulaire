/* Page client « Mon rendez-vous » : changer la date (calendrier + créneaux,
   puis barre « Confirmer ») et feuille « Annuler ». */
(function () {
  "use strict";

  var MONTHS = ["janvier", "février", "mars", "avril", "mai", "juin", "juillet", "août", "septembre", "octobre", "novembre", "décembre"];
  var DAYS = ["dimanche", "lundi", "mardi", "mercredi", "jeudi", "vendredi", "samedi"];
  var WD = ["L", "M", "M", "J", "V", "S", "D"];

  var home = document.querySelector("[data-rdv-home]");
  var change = document.querySelector("[data-rdv-change]");
  var sheet = document.querySelector("[data-rdv-sheet]");
  var logo = document.querySelector("[data-rdv-logo]");
  var back = document.querySelector("[data-rdv-close]");

  function pad(n) { return n < 10 ? "0" + n : "" + n; }
  function hour(t) {
    var h = parseInt(t, 10), m = t.slice(3, 5);
    return h + " h" + (m === "00" ? "" : " " + m);
  }
  function dayLabel(ds) {
    var p = ds.split("-");
    var d = new Date(+p[0], +p[1] - 1, +p[2]);
    return DAYS[d.getDay()] + " " + d.getDate() + " " + MONTHS[d.getMonth()];
  }
  function cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); }

  // --- Feuille « Annuler » ---------------------------------------------------
  function openSheet() {
    if (!sheet) return;
    sheet.removeAttribute("hidden");
    document.body.classList.add("rdv-open-sheet");
    var sel = sheet.querySelector("select");
    if (sel) sel.focus();
  }
  function closeSheet() {
    if (!sheet) return;
    sheet.setAttribute("hidden", "");
    document.body.classList.remove("rdv-open-sheet");
  }
  document.querySelectorAll("[data-rdv-cancel]").forEach(function (b) { b.addEventListener("click", openSheet); });
  if (sheet) {
    sheet.addEventListener("click", function (ev) { if (ev.target === sheet) closeSheet(); });
    var keep = sheet.querySelector("[data-rdv-keep]");
    if (keep) keep.addEventListener("click", closeSheet);
    var sw = sheet.querySelector("[data-rdv-switch]");
    if (sw) sw.addEventListener("click", function () { closeSheet(); openChange(); });
    sheet.querySelector("form, .rdv-sheet").addEventListener("submit", function (ev) {
      var btn = ev.target.querySelector('button[type="submit"]');
      if (btn) { btn.disabled = true; btn.textContent = "Annulation…"; }
    });
  }
  document.addEventListener("keydown", function (ev) {
    if (ev.key !== "Escape") return;
    if (sheet && !sheet.hasAttribute("hidden")) closeSheet();
    else if (change && !change.hasAttribute("hidden")) closeChange();
  });

  // --- Écran « Changer la date » --------------------------------------------
  if (!change) return;
  var token = change.getAttribute("data-token");
  var jobId = change.getAttribute("data-job-id");
  var current = change.getAttribute("data-current") || "";
  var cal = change.querySelector("[data-rdv-cal]");
  var slotsBox = change.querySelector("[data-rdv-slots]");
  var monthLabel = change.querySelector("[data-rdv-month-label]");
  var prev = change.querySelector("[data-rdv-prev]");
  var next = change.querySelector("[data-rdv-next]");
  var form = change.querySelector("[data-rdv-form]");
  var dateInput = form.querySelector("[data-rdv-date]");
  var timeInput = form.querySelector("[data-rdv-time]");
  var newText = form.querySelector("[data-rdv-new]");
  var submit = form.querySelector("[data-rdv-submit]");
  var hasOld = !!form.querySelector(".rdv-bar-old");

  var today = new Date();
  var minYM = today.getFullYear() * 12 + today.getMonth();
  var start = (change.getAttribute("data-month") || "").split("-");
  var viewYear = start.length === 2 ? +start[0] : today.getFullYear();
  var viewMonth = start.length === 2 ? +start[1] - 1 : today.getMonth();
  if (viewYear * 12 + viewMonth < minYM) { viewYear = today.getFullYear(); viewMonth = today.getMonth(); }
  var loaded = false;
  var selectedDay = null;

  function openChange() {
    home.setAttribute("hidden", "");
    change.removeAttribute("hidden");
    if (logo) logo.setAttribute("hidden", "");
    if (back) back.removeAttribute("hidden");
    window.scrollTo(0, 0);
    if (!loaded) { loaded = true; loadMonth(true); }
    try { history.pushState({ rdv: "change" }, "", "#date"); } catch (e) { /* ignoré */ }
  }
  function closeChange(fromHistory) {
    change.setAttribute("hidden", "");
    home.removeAttribute("hidden");
    if (back) back.setAttribute("hidden", "");
    if (logo) logo.removeAttribute("hidden");
    window.scrollTo(0, 0);
    if (!fromHistory && location.hash === "#date") { try { history.back(); } catch (e) { /* ignoré */ } }
  }
  document.querySelectorAll("[data-rdv-open]").forEach(function (b) { b.addEventListener("click", openChange); });
  if (back) back.addEventListener("click", function () { closeChange(false); });
  window.addEventListener("popstate", function () {
    if (location.hash !== "#date" && !change.hasAttribute("hidden")) closeChange(true);
  });
  if (location.hash === "#date") openChange();

  prev.addEventListener("click", function () { shiftMonth(-1); });
  next.addEventListener("click", function () { shiftMonth(1); });
  function shiftMonth(n) {
    var ym = viewYear * 12 + viewMonth + n;
    if (ym < minYM) return;
    viewYear = Math.floor(ym / 12); viewMonth = ym % 12;
    loadMonth(false);
  }

  function base() { return "/rdv/" + encodeURIComponent(token); }
  function getJson(url) {
    return fetch(url, { headers: { Accept: "application/json" }, credentials: "same-origin" }).then(function (r) { return r.json(); });
  }

  // Au premier affichage, si le mois du rendez-vous n'a plus rien de libre,
  // on avance tout seul (jusqu'à 6 mois) : le client voit tout de suite des dates.
  function loadMonth(autoAdvance, tries) {
    tries = tries || 0;
    monthLabel.textContent = MONTHS[viewMonth] + " " + viewYear;
    prev.disabled = viewYear * 12 + viewMonth <= minYM;
    cal.innerHTML = '<p class="rdv-muted" style="grid-column: 1 / -1">Chargement des disponibilités…</p>';
    var ym = viewYear + "-" + pad(viewMonth + 1);
    getJson(base() + "/creneaux/mois?job_id=" + encodeURIComponent(jobId) + "&month=" + ym)
      .then(function (data) {
        var dates = (data.dates || []).filter(function (d) { return d !== current; });
        if (autoAdvance && dates.length === 0 && tries < 6) {
          var n = viewYear * 12 + viewMonth + 1;
          viewYear = Math.floor(n / 12); viewMonth = n % 12;
          return loadMonth(true, tries + 1);
        }
        renderCalendar(dates);
      })
      .catch(function () {
        cal.innerHTML = '<p class="rdv-muted" style="grid-column: 1 / -1">Impossible de charger les disponibilités. Réessayez dans un instant.</p>';
      });
  }

  function renderCalendar(dates) {
    var avail = {};
    dates.forEach(function (d) { avail[d] = true; });
    cal.innerHTML = "";
    cal.setAttribute("aria-label", "Jours de " + MONTHS[viewMonth] + " " + viewYear);
    WD.forEach(function (w) {
      var s = document.createElement("span");
      s.className = "rdv-wd"; s.textContent = w; s.setAttribute("aria-hidden", "true");
      cal.appendChild(s);
    });
    var first = new Date(viewYear, viewMonth, 1);
    for (var i = 0; i < (first.getDay() + 6) % 7; i++) cal.appendChild(document.createElement("span"));
    var n = new Date(viewYear, viewMonth + 1, 0).getDate();
    for (var day = 1; day <= n; day++) {
      var ds = viewYear + "-" + pad(viewMonth + 1) + "-" + pad(day);
      var el;
      if (avail[ds]) {
        el = document.createElement("button");
        el.type = "button";
        el.setAttribute("aria-label", dayLabel(ds));
        el.setAttribute("aria-pressed", ds === selectedDay ? "true" : "false");
        el.addEventListener("click", pickDay.bind(null, ds, el));
        if (ds === selectedDay) el.classList.add("is-on");
      } else {
        el = document.createElement("span");
        el.setAttribute("aria-hidden", "true");
      }
      el.classList.add("rdv-d");
      if (ds === current) { el.classList.add("is-current"); el.title = "Date actuelle"; }
      el.textContent = String(day);
      cal.appendChild(el);
    }
    if (dates.length === 0) {
      var p = document.createElement("p");
      p.className = "rdv-muted"; p.style.gridColumn = "1 / -1";
      p.textContent = "Plus de date libre ce mois-ci : regardez le mois suivant.";
      cal.appendChild(p);
    }
  }

  function pickDay(ds, el) {
    selectedDay = ds;
    cal.querySelectorAll("button.rdv-d").forEach(function (b) { b.classList.remove("is-on"); b.setAttribute("aria-pressed", "false"); });
    el.classList.add("is-on"); el.setAttribute("aria-pressed", "true");
    resetChoice();
    slotsBox.innerHTML = '<p class="rdv-muted">Chargement des heures…</p>';
    getJson(base() + "/creneaux?job_id=" + encodeURIComponent(jobId) + "&date=" + ds)
      .then(function (data) { renderSlots(ds, data.slots || {}); })
      .catch(function () { slotsBox.innerHTML = '<p class="rdv-muted">Impossible de charger les heures.</p>'; });
  }

  function renderSlots(ds, slots) {
    slotsBox.innerHTML = "";
    var h = document.createElement("h2");
    h.className = "rdv-slot-day"; h.textContent = cap(dayLabel(ds));
    slotsBox.appendChild(h);
    var groups = { "Matin": [], "Après-midi": [], "Soir": [] };
    Object.keys(slots).sort().forEach(function (t) {
      var hh = parseInt(t, 10);
      groups[hh < 12 ? "Matin" : (hh < 18 ? "Après-midi" : "Soir")].push(t);
    });
    var shown = 0;
    Object.keys(groups).forEach(function (g) {
      if (!groups[g].length) return;
      var lab = document.createElement("span");
      lab.className = "rdv-slot-head"; lab.textContent = g;
      slotsBox.appendChild(lab);
      var grid = document.createElement("div");
      grid.className = "rdv-slots";
      groups[g].forEach(function (t) {
        shown++;
        var b = document.createElement("button");
        b.type = "button"; b.className = "rdv-slot"; b.textContent = t;
        b.setAttribute("aria-pressed", "false");
        b.addEventListener("click", function () {
          slotsBox.querySelectorAll(".rdv-slot").forEach(function (x) { x.classList.remove("is-on"); x.setAttribute("aria-pressed", "false"); });
          b.classList.add("is-on"); b.setAttribute("aria-pressed", "true");
          choose(ds, t);
        });
        grid.appendChild(b);
      });
      slotsBox.appendChild(grid);
    });
    if (!shown) {
      var p = document.createElement("p");
      p.className = "rdv-muted"; p.textContent = "Ce jour vient d'être complet. Choisissez un autre jour.";
      slotsBox.appendChild(p);
    }
  }

  function resetChoice() {
    dateInput.value = ""; timeInput.value = "";
    submit.disabled = true;
    newText.textContent = "Choisissez un jour, puis une heure.";
  }

  function choose(ds, t) {
    dateInput.value = ds; timeInput.value = t;
    submit.disabled = false;
    newText.textContent = (hasOld ? "Nouveau : " + dayLabel(ds) : cap(dayLabel(ds))) + ", " + hour(t);
  }

  form.addEventListener("submit", function (ev) {
    if (!dateInput.value || !timeInput.value) { ev.preventDefault(); return; }
    submit.disabled = true;
    submit.textContent = "Enregistrement…";
  });
})();
