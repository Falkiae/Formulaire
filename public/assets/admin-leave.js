/**
 * Congés dans le planning (jour, semaine, mois) :
 *
 * - « Noter un congé » [data-kn-leave="AAAA-MM-JJ"] : qui, du, au, motif. La
 *   fenêtre montre tout de suite les rendez-vous qui tombent dedans ; ils ne
 *   bougent pas, ils passent « À confier ».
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

  [leave, entrust].forEach(function (d) {
    d.querySelector("[data-kn-close]").addEventListener("click", function () { d.close(); });
    d.addEventListener("click", function (e) { if (e.target === d) d.close(); });
  });

  // La puce « À confier » est posée sur une carte qui ouvre la fiche : on passe
  // avant elle.
  document.addEventListener("click", function (e) {
    var b = e.target.closest && e.target.closest("[data-kn-leave], [data-kn-entrust]");
    if (!b || e.defaultPrevented) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    if (b.hasAttribute("data-kn-leave")) openLeave(b.getAttribute("data-kn-leave"), b.getAttribute("data-tech-id"));
    else openEntrust(b.getAttribute("data-kn-entrust"));
  }, true);

  // --- Noter un congé --------------------------------------------------------
  var form = leave.querySelector("[data-kn-leave-form]");
  var hits = leave.querySelector(".kn-leave-hits");
  var asked = 0;

  function openLeave(date, techId) {
    form.reset();
    form.elements.from.value = date;
    form.elements.to.value = date;
    form.elements.to.min = date;
    if (techId) form.elements.technician_id.value = techId;
    fail(leave, "");
    hits.hidden = true;
    leave.showModal();
    if (techId) form.elements.from.focus();
    planned();
  }

  form.elements.from.addEventListener("change", function () {
    var from = form.elements.from.value;
    form.elements.to.min = from;
    if (from && form.elements.to.value < from) form.elements.to.value = from;
  });
  form.addEventListener("change", planned);

  /** Ce qui tombe pendant ce congé, dès qu'on sait qui et quand. */
  function planned() {
    var f = form.elements, turn = ++asked;
    if (!f.technician_id.value || !f.from.value || !f.to.value) { hits.hidden = true; return; }
    get("/admin/dispatch/conge?technician_id=" + f.technician_id.value + "&from=" + f.from.value + "&to=" + f.to.value)
      .then(function (r) {
        if (turn !== asked) return;
        var list = r.data.planned || [], one = list.length === 1;
        hits.hidden = !list.length;
        if (!list.length) return;
        var tours = list.filter(function (p) { return p.kind === "tour"; }).length, jobs = list.length - tours;
        var what = [];
        if (jobs) what.push(jobs + " rendez-vous");
        if (tours) what.push(tours > 1 ? tours + " tournées tapis" : (jobs ? "une" : "Une") + " tournée tapis");
        hits.querySelector("b").textContent = what.join(" et ") + (one ? " tombe" : " tombent") + " pendant ce congé";
        var ul = hits.querySelector("ul");
        ul.textContent = "";
        list.forEach(function (p) {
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

  form.addEventListener("submit", function (e) {
    e.preventDefault();
    var f = form.elements;
    if (f.to.value < f.from.value) {
      fail(leave, "La date de fin est avant la date de début.");
      return;
    }
    send(leave, form.querySelector('[type="submit"]'), "/admin/dispatch/conge", {
      technician_id: +f.technician_id.value, from: f.from.value, to: f.to.value, reason: f.reason.value,
    });
  });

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
