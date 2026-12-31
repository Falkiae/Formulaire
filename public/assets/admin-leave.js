/**
 * Congés et temps bloqué dans le planning (jour, semaine, mois) :
 *
 * - « Bloquer du temps » [data-kn-leave="AAAA-MM-JJ"] : pour une ou plusieurs
 *   personnes, un créneau (une fois ou à répétition) ou un congé en jours
 *   entiers. La fenêtre montre tout de suite ce qui était déjà prévu à ce
 *   moment-là : rien ne bouge tout seul.
 * - Un clic sur une heure vide d'une colonne l'ouvre avec la personne et
 *   l'heure (événement « kn-plan-empty » de admin-planning.js).
 * - Un clic sur un créneau bloqué [data-kn-block] : le changer ou le supprimer.
 * - « Confier à quelqu'un » [data-kn-entrust="<rendez-vous>"] : les heures où
 *   quelqu'un de présent est libre ce jour-là, la même heure d'abord.
 *
 * Le serveur recontrôle tout à l'enregistrement, puis la page se recharge.
 */
(function () {
  "use strict";

  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || "";
  var leave = document.getElementById("kn-leave-dialog");
  var entrust = document.getElementById("kn-entrust-dialog");
  if (!leave || !entrust || typeof leave.showModal !== "function") return;

  function get(url) {
    return fetch(url, { credentials: "same-origin", headers: { "Accept": "application/json" } }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, data: d }; });
    });
  }
  function post(url, body) {
    return fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", "Accept": "application/json", "X-CSRF-Token": csrf },
      body: JSON.stringify(body),
    }).then(function (r) { return r.json().catch(function () { return { ok: false }; }); });
  }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text) n.textContent = text;
    return n;
  }
  function fail(dialog, text) {
    var box = dialog.querySelector(".kn-plan-dialog-error");
    box.textContent = text || "";
    box.hidden = !text;
  }
  /** Enregistre, puis recharge la page avec le message ; sinon dit pourquoi. */
  function send(dialog, button, url, body) {
    var label = button.textContent;
    fail(dialog, "");
    button.disabled = true;
    button.textContent = "Enregistrement…";
    post(url, body)
      .then(function (res) {
        if (res.ok) {
          try { sessionStorage.setItem("kn-plan-flash", JSON.stringify({ text: res.text })); } catch (err) {}
          location.reload();
          return;
        }
        fail(dialog, res.text || "L'enregistrement a échoué. Rechargez la page et réessayez.");
        button.disabled = false;
        button.textContent = label;
      })
      .catch(function () {
        fail(dialog, "Connexion perdue : rien n'a été enregistré.");
        button.disabled = false;
        button.textContent = label;
      });
  }

  var manage = document.getElementById("kn-block-dialog");
  [leave, entrust, manage].forEach(function (d) {
    if (!d) return;
    d.querySelector("[data-kn-close]").addEventListener("click", function () { d.close(); });
    d.addEventListener("click", function (e) { if (e.target === d) d.close(); });
  });

  // La puce « À confier » est posée sur une carte qui ouvre la fiche : on passe
  // avant elle.
  document.addEventListener("click", function (e) {
    var b = e.target.closest && e.target.closest("[data-kn-leave], [data-kn-entrust], [data-kn-block]");
    if (!b || e.defaultPrevented) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    if (b.hasAttribute("data-kn-leave")) openLeave(b.getAttribute("data-kn-leave"), b.getAttribute("data-tech-id"));
    else if (b.hasAttribute("data-kn-block")) openBlock(JSON.parse(b.getAttribute("data-kn-block")));
    else openEntrust(b.getAttribute("data-kn-entrust"));
  }, true);

  // --- Bloquer du temps : un créneau ou un congé -----------------------------
  var form = leave.querySelector("[data-kn-leave-form]"), f = form.elements;
  var slotsOn = leave.getAttribute("data-blocks") === "1";
  var submit = form.querySelector('[type="submit"]');
  var hits = leave.querySelector(".kn-leave-hits");
  var warn = leave.querySelector(".kn-bt-warn");
  var people = [].slice.call(leave.querySelectorAll("[data-tech]"));
  var dayButtons = [].slice.call(leave.querySelectorAll("[data-day]"));
  var tab = "leave", editing = null, asked = 0, timer = null;
  var DAYS = ["", "lundi", "mardi", "mercredi", "jeudi", "vendredi", "samedi", "dimanche"];
  var MONTHS = ["janvier", "février", "mars", "avril", "mai", "juin", "juillet", "août", "septembre", "octobre", "novembre", "décembre"];

  function pressed(b) { return b.getAttribute("aria-pressed") === "true"; }
  function press(b, on) { b.setAttribute("aria-pressed", on ? "true" : "false"); }
  function on(list) { return list.filter(pressed); }
  function show(node, yes) { if (node) node.hidden = !yes; }

  function parse(d) { return new Date(d + "T12:00:00"); }
  function weekday(d) { return parse(d).getDay() || 7; }
  function longDate(d) { return DAYS[weekday(d)] + " " + parse(d).getDate() + " " + MONTHS[parse(d).getMonth()]; }
  function minutes(t) { var p = t.split(":"); return +p[0] * 60 + +p[1]; }
  function clock(t) { var p = t.split(":"); return +p[0] + "\u00a0h" + (p[1] === "00" ? "" : "\u00a0" + p[1]); }
  function cap(t) { return t.charAt(0).toUpperCase() + t.slice(1); }
  function list(a) { return a.length < 2 ? a.join("") : a.slice(0, -1).join(", ") + " et " + a[a.length - 1]; }
  function hhmm(min) { return ("0" + Math.floor(min / 60)).slice(-2) + ":" + ("0" + (min % 60)).slice(-2); }

  /** « Chaque lundi », « Toutes les 3 semaines, le lundi et le jeudi », « Chaque mois, le 3ᵉ lundi ». */
  function rhythmText(rhythm, days, date) {
    if (rhythm === "m1") {
      var k = Math.ceil(parse(date).getDate() / 7);
      return "Chaque mois, le " + (k === 1 ? "1er" : k === 5 ? "dernier" : k + "ᵉ") + " " + DAYS[weekday(date)];
    }
    var n = +rhythm.slice(1), names = days.map(function (d) { return DAYS[d]; });
    var workweek = days.join() === "1,2,3,4,5", every = days.length === 7;
    if (n === 1) return every ? "Tous les jours" : workweek ? "Du lundi au vendredi" : "Chaque " + list(names);
    return "Toutes les " + n + " semaines, " + (every ? "tous les jours" : workweek ? "du lundi au vendredi" : list(names.map(function (d) { return "le " + d; })));
  }
  function forWhom(ids) {
    return people.length > 1 && ids.length === people.length
      ? "toute l'équipe"
      : list(people.filter(function (b) { return ids.indexOf(+b.getAttribute("data-tech")) > -1; }).map(function (b) { return b.getAttribute("data-first"); }));
  }

  /** Ce qui est saisi, dans la forme attendue par le serveur. */
  function read() {
    var rhythm = f.rhythm.value;
    return {
      techs: on(people).map(function (b) { return +b.getAttribute("data-tech"); }),
      title: f.title.value.trim(), on: f.on.value, from: f.start.value, to: f.end.value, rhythm: rhythm,
      days: rhythm.charAt(0) === "w" ? on(dayButtons).map(function (b) { return +b.getAttribute("data-day"); }) : [],
      until: rhythm === "once" ? "" : f.until.value,
    };
  }

  function openLeave(date, techId, slot) {
    form.reset();
    editing = null;
    fail(leave, "");
    show(hits, false);
    show(warn, false);
    people.forEach(function (b) { press(b, b.getAttribute("data-tech") === String(techId || "")); });
    f.from.value = f.to.value = f.to.min = date;
    if (slotsOn) {
      f.on.value = date;
      f.start.value = slot ? slot.from : "13:00";
      f.end.value = slot ? slot.to : "14:00";
      only(weekday(date));
    }
    choose(slotsOn ? "slot" : "leave");
    leave.showModal();
    if (people.some(pressed)) (slotsOn ? f.title : f.from).focus();
  }

  function only(day) { dayButtons.forEach(function (b) { press(b, +b.getAttribute("data-day") === day); }); }

  function choose(which) {
    tab = which;
    leave.querySelectorAll("[data-tab]").forEach(function (b) { press(b, b.getAttribute("data-tab") === tab); });
    leave.querySelectorAll("[data-pane]").forEach(function (p) { show(p, p.getAttribute("data-pane") === tab); });
    show(leave.querySelector(".kn-bt-tabs"), !editing);
    leave.querySelector("h2").textContent = editing ? "Modifier le créneau" : slotsOn ? "Bloquer du temps" : "Noter un congé";
    fail(leave, "");
    refresh();
  }

  /** Après chaque changement : la phrase, le bouton, et ce qui est déjà prévu. */
  function refresh() {
    var ready;
    if (tab === "slot") {
      var v = read(), repeat = v.rhythm !== "once";
      leave.querySelector("[data-on-label]").textContent = repeat ? "À partir du" : "Le";
      show(leave.querySelector("[data-if-repeat]"), repeat);
      show(leave.querySelector("[data-if-week]"), v.rhythm.charAt(0) === "w");
      show(leave.querySelector(".kn-bt-ideas"), !f.title.value);
      f.until.min = v.on;
      var timed = v.on && v.from && v.to && minutes(v.to) > minutes(v.from);
      ready = timed && v.techs.length > 0 && v.title !== "";
      leave.querySelector(".kn-bt-say").textContent = !timed
        ? (v.from && v.to ? "L'heure de fin doit venir après l'heure de début." : "Choisissez une date et des heures.")
        : (repeat ? rhythmText(v.rhythm, v.days, v.on) : cap(longDate(v.on))) + ", de " + clock(v.from) + " à " + clock(v.to) +
          (v.techs.length ? ", pour " + forWhom(v.techs) : "") + "." +
          (repeat ? (v.until ? " Jusqu'au " + longDate(v.until) + "." : " Sans date de fin.") : "");
      submit.textContent = editing ? "Enregistrer" : repeat ? "Bloquer ces créneaux" : "Bloquer ce créneau";
      later(timed && v.techs.length ? function (turn) { overlaps(v, turn); } : null, warn);
    } else {
      ready = on(people).length > 0 && f.from.value && f.to.value;
      submit.textContent = "Enregistrer le congé";
      later(ready ? leavePlanned : null, hits);
    }
    submit.disabled = !ready;
  }
  /** Une seule question au serveur, quand la saisie se calme. */
  function later(ask, box) {
    var turn = ++asked;
    clearTimeout(timer);
    if (ask) timer = setTimeout(function () { ask(turn); }, 250);
    else show(box, false);
  }

  /** Un rendez-vous déjà prévu dans ce créneau : il reste, on prévient. */
  function overlaps(v, turn) {
    get("/admin/dispatch/bloque?" + ["techs", "on", "from", "to", "rhythm", "days", "until"].map(function (k) { return k + "=" + encodeURIComponent(v[k]); }).join("&"))
      .then(function (r) {
        if (turn !== asked) return;
        var found = r.data.planned || [], one = found.length === 1, p = found[0];
        show(warn, found.length > 0);
        if (!found.length) return;
        var tour = p.kind === "tour";
        warn.querySelector("b").textContent = one
          ? p.tech + " a déjà " + (tour ? "une tournée tapis" : "un rendez-vous") + " à ce moment : " +
            (tour ? "" : p.who + ", ") + (p.date === v.on ? "" : p.day + ", ") + clock(p.time) + "."
          : found.length + " rendez-vous sont déjà prévus à " + (v.rhythm === "once" ? "ce moment" : "ces moments") + " :";
        var ul = warn.querySelector("ul");
        ul.textContent = "";
        if (!one) found.slice(0, 4).forEach(function (p) {
          var li = el("li");
          li.appendChild(el("b", "", p.when));
          li.appendChild(document.createTextNode(p.who + " (" + p.tech + ")"));
          ul.appendChild(li);
        });
        if (found.length > 4) ul.appendChild(el("li", "", "et " + (found.length - 4) + " de plus"));
        warn.querySelector("p").textContent = !one ? "Ils restent en place : à vous de les déplacer si besoin."
          : tour ? "Elle reste en place : à vous de la déplacer si besoin."
          : "Il reste en place : à vous de le déplacer si besoin.";
      })
      .catch(function () {});
  }

  /** Ce qui tombe pendant ce congé. */
  function leavePlanned(turn) {
    get("/admin/dispatch/conge?technicians=" + on(people).map(function (b) { return b.getAttribute("data-tech"); }).join(",") + "&from=" + f.from.value + "&to=" + f.to.value)
      .then(function (r) {
        if (turn !== asked) return;
        var found = r.data.planned || [], one = found.length === 1;
        show(hits, found.length > 0);
        if (!found.length) return;
        var tours = found.filter(function (p) { return p.kind === "tour"; }).length, jobs = found.length - tours;
        var what = [];
        if (jobs) what.push(jobs + " rendez-vous");
        if (tours) what.push(tours > 1 ? tours + " tournées tapis" : (jobs ? "une" : "Une") + " tournée tapis");
        hits.querySelector("b").textContent = what.join(" et ") + (one ? " tombe" : " tombent") + " pendant ce congé";
        var ul = hits.querySelector("ul");
        ul.textContent = "";
        found.forEach(function (p) {
          var li = el("li");
          li.appendChild(el("b", "", p.when));
          li.appendChild(document.createTextNode(p.who + (p.where ? " · " + p.where : "")));
          ul.appendChild(li);
        });
        hits.querySelector("p").textContent = one
          ? (tours ? "Elle ne bouge pas toute seule : elle passe" : "Il ne bouge pas tout seul : il passe") + " « À confier » dans le planning. Le client n'est pas prévenu tant que l'heure ne change pas."
          : "Ils ne bougent pas tout seuls : ils passent « À confier » dans le planning. Les clients ne sont pas prévenus tant que l'heure ne change pas.";
      })
      .catch(function () {});
  }

  form.addEventListener("click", function (e) {
    var b = e.target.closest("[data-tab], [data-tech], [data-day], [data-idea]");
    if (!b) return;
    if (b.hasAttribute("data-tab")) { choose(b.getAttribute("data-tab")); return; }
    if (b.hasAttribute("data-idea")) { f.title.value = b.textContent; f.title.focus(); }
    // Une semaine sans aucun jour ne veut rien dire : le dernier reste.
    else if (!b.hasAttribute("data-day") || !pressed(b) || on(dayButtons).length > 1) press(b, !pressed(b));
    refresh();
  });
  form.addEventListener("change", function (e) {
    if (e.target === f.from) {
      f.to.min = f.from.value;
      if (f.from.value && f.to.value < f.from.value) f.to.value = f.from.value;
    }
    if (e.target === f.on && f.on.value) only(weekday(f.on.value));
    // Un début après la fin : la fin suit, une heure plus loin.
    if (e.target === f.start && f.start.value && f.end.value && minutes(f.end.value) <= minutes(f.start.value)) {
      f.end.value = hhmm(Math.min(1439, minutes(f.start.value) + 60));
    }
    refresh();
  });
  if (f.title) f.title.addEventListener("input", refresh);

  form.addEventListener("submit", function (e) {
    e.preventDefault();
    if (submit.disabled) return;
    if (tab === "slot") {
      var v = read();
      if (editing) { v.date = editing.date; v.only = editing.only; }
      send(leave, submit, "/admin/dispatch/bloque" + (editing ? "/" + editing.id : ""), v);
      return;
    }
    if (f.to.value < f.from.value) {
      fail(leave, "La date de fin est avant la date de début.");
      return;
    }
    send(leave, submit, "/admin/dispatch/conge", {
      technicians: on(people).map(function (b) { return +b.getAttribute("data-tech"); }), from: f.from.value, to: f.to.value, reason: f.reason.value,
    });
  });

  // Une heure vide du planning : la fenêtre s'ouvre avec la personne et l'heure.
  document.addEventListener("kn-plan-empty", function (e) {
    if (slotsOn) openLeave(e.detail.date, e.detail.tech, { from: hhmm(e.detail.minutes), to: hhmm(Math.min(1439, e.detail.minutes + 60)) });
  });
  if (slotsOn) document.documentElement.classList.add("kn-plan-can-block");

  // --- Un créneau bloqué : le changer ou le supprimer -------------------------
  var block = null;

  function openBlock(b) {
    if (!manage) return;
    block = b;
    var repeat = b.rhythm !== "once", q = function (s) { return manage.querySelector(s); }, all = forWhom(b.techs);
    fail(manage, "");
    manage.querySelector("form").reset();
    q("h2").textContent = b.title;
    q("[data-block-day]").textContent = cap(longDate(b.date));
    q("[data-block-hours]").textContent = "De " + clock(b.from) + " à " + clock(b.to);
    q("[data-block-who]").textContent = all === "toute l'équipe"
      ? "Toute l'équipe : " + list(people.map(function (p) { return p.getAttribute("data-first"); }))
      : all;
    show(q("[data-block-repeat]"), repeat);
    show(q("[data-block-scope]"), repeat);
    if (repeat) {
      q("[data-block-repeat] > span").textContent = rhythmText(b.rhythm, b.days, b.starts) + (b.until ? ", jusqu'au " + longDate(b.until) : ", sans date de fin");
      q("[data-block-scope] label span").textContent = "Seulement ce " + longDate(b.date);
    }
    manage.showModal();
  }
  function onlyThis() { return block.rhythm !== "once" && manage.querySelector('[name="scope"]:checked').value === "one"; }

  if (manage) {
    manage.querySelector("[data-block-delete]").addEventListener("click", function (e) {
      send(manage, e.target, "/admin/dispatch/bloque/" + block.id + "/supprimer", { date: block.date, only: onlyThis() });
    });
    manage.querySelector("form").addEventListener("submit", function (e) {
      e.preventDefault();
      var b = block, one = onlyThis();
      manage.close();
      form.reset();
      editing = { id: b.id, date: b.date, only: one };
      people.forEach(function (p) { press(p, b.techs.indexOf(+p.getAttribute("data-tech")) > -1); });
      f.title.value = b.title;
      f.on.value = b.date;
      f.start.value = b.from;
      f.end.value = b.to;
      f.rhythm.value = one ? "once" : b.rhythm;
      f.until.value = one ? "" : b.until || "";
      if (!one && b.days.length) dayButtons.forEach(function (d) { press(d, b.days.indexOf(+d.getAttribute("data-day")) > -1); });
      else only(weekday(b.date));
      choose("slot");
      leave.showModal();
    });
  }

  // --- Confier à quelqu'un ---------------------------------------------------
  var slots = entrust.querySelector(".kn-entrust-slots");
  var absent = entrust.querySelector(".kn-entrust-absent");
  var other = entrust.querySelector(".kn-entrust-other");
  var ok = entrust.querySelector('[type="submit"]');
  var note = entrust.querySelector(".kn-plan-dialog-note");
  var current = null; // { id, time, tech }

  function openEntrust(jobId) {
    current = null;
    fail(entrust, "");
    entrust.querySelector(".kn-entrust-who b").textContent = "";
    entrust.querySelector(".kn-entrust-who span").textContent = "";
    entrust.querySelector(".kn-entrust-day").textContent = "";
    slots.textContent = "";
    slots.appendChild(el("p", "kn-muted", "Recherche des personnes libres…"));
    absent.textContent = "";
    other.hidden = true;
    other.href = "/admin/job/" + jobId;
    note.textContent = "";
    ok.disabled = true;
    ok.textContent = "Confier";
    if (!entrust.open) entrust.showModal();
    get("/admin/dispatch/confier/" + jobId)
      .then(function (r) {
        if (r.ok) { fill(r.data); return; }
        slots.textContent = "";
        fail(entrust, r.data.error || "Impossible de lire ce rendez-vous. Rechargez la page.");
      })
      .catch(function () {
        slots.textContent = "";
        fail(entrust, "Connexion perdue. Réessayez.");
      });
  }

  function fill(d) {
    var who = entrust.querySelector(".kn-entrust-who");
    who.querySelector("b").textContent = d.customer + (d.place ? ", " + d.place : "");
    who.querySelector("span").textContent = d.what;
    entrust.querySelector(".kn-entrust-day").textContent = d.day;
    slots.textContent = "";
    if (d.slots.length && !d.slots.some(function (s) { return s.time === d.time; })) {
      slots.appendChild(el("p", "kn-entrust-none", "Personne n'est libre à " + d.time + ", l'heure prévue. Voici les autres heures."));
    }
    d.slots.forEach(function (s) {
      var row = el("div", "kn-entrust-slot");
      row.appendChild(el("b", "", s.time));
      s.techs.forEach(function (t) {
        var b = el("button", "kn-entrust-pick", t.initials);
        b.type = "button";
        b.style.background = t.bg;
        b.style.color = t.fg;
        b.title = t.name;
        b.setAttribute("aria-label", t.name + ", " + s.time);
        b.setAttribute("aria-pressed", "false");
        b.addEventListener("click", function (e) { e.stopPropagation(); pick(row, b, d, s.time, t); });
        row.appendChild(b);
      });
      row.appendChild(el("small", "", s.techs.length + (s.techs.length > 1 ? " libres" : " libre")));
      row.style.cursor = "pointer";
      row.addEventListener("click", function () { pick(row, row.querySelector("button"), d, s.time, s.techs[0]); });
      slots.appendChild(row);
      if (s.time === d.time) pick(row, row.querySelector("button"), d, s.time, s.techs[0]);
    });
    if (!d.slots.length) {
      slots.appendChild(el("p", "kn-muted", "Personne n'est libre ce jour-là pour ce rendez-vous."));
      other.hidden = false;
    } else {
      note.textContent = "Même heure : le client n'est pas prévenu. Autre heure : il reçoit la nouvelle.";
    }
    d.absent.forEach(function (a) {
      var line = el("div", "kn-entrust-off");
      line.appendChild(el("span", "kn-plan-avatar is-sm", a.initials));
      var who = el("span");
      who.appendChild(el("b", "", a.name));
      who.appendChild(document.createTextNode(" · " + a.label));
      line.appendChild(who);
      absent.appendChild(line);
    });
    var on = slots.querySelector(".is-on");
    if (on) slots.scrollTop = Math.max(0, on.offsetTop - slots.offsetTop - 60);
  }

  function pick(row, button, d, time, tech) {
    slots.querySelectorAll(".is-on").forEach(function (r) { r.classList.remove("is-on"); });
    slots.querySelectorAll('[aria-pressed="true"]').forEach(function (b) { b.setAttribute("aria-pressed", "false"); });
    row.classList.add("is-on");
    button.setAttribute("aria-pressed", "true");
    current = { id: d.id, time: time, tech: tech.id };
    ok.disabled = false;
    ok.textContent = "Confier à " + tech.first + ", " + time;
  }

  entrust.querySelector("form").addEventListener("submit", function (e) {
    e.preventDefault();
    if (current) send(entrust, ok, "/admin/dispatch/confier/" + current.id, { technician_id: current.tech, time: current.time });
  });
})();
