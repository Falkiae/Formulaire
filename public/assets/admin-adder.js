/*
 * Encart « Ajouter une prestation » (views/admin/job/_adder.php) : du catalogue
 * (taille, options, prix calculé par le même moteur que le formulaire public)
 * ou sur mesure (nom, prix, durée, pour cette commande seulement).
 *
 * KnAdder(encart, { mode: function, onAdd: function (ligne) }) à la création.
 * Sur la fiche d'un rendez-vous, « Modifier » l'ouvre et chaque ajout s'envoie
 * au serveur.
 */
(function () {
  "use strict";

  var catalogPromise = null;

  function getJSON(url, opts) {
    return fetch(url, opts || { credentials: "same-origin" }).then(function (r) {
      return r.json().then(function (d) {
        if (!r.ok) throw d;
        return d;
      });
    });
  }
  function catalog() {
    if (!catalogPromise) {
      catalogPromise = getJSON("/api/catalog");
      catalogPromise.catch(function () { catalogPromise = null; });
    }
    return catalogPromise;
  }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function euro(cents) {
    return (cents / 100).toLocaleString("fr-BE", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + " €";
  }
  function minutes(m) {
    var h = Math.floor(m / 60), r = m % 60;
    return h ? h + " h" + (r ? " " + String(r).padStart(2, "0") : "") : r + " min";
  }
  // « 1 234,50 », « 1234.5 » → centimes ; null si ce n'est pas un prix.
  function cents(text) {
    var s = String(text).replace(/[\s €]/g, "").replace(",", ".");
    return /^\d+(\.\d{1,2})?$/.test(s) ? Math.round(parseFloat(s) * 100) : null;
  }

  function KnAdder(root, opts) {
    var q = function (name) { return root.querySelector("[data-add-" + name + "]"); };
    var service = q("service"), variants = q("variants"), variant = q("variant"), extras = q("extras");
    var name = q("name"), price = q("price"), hours = q("hours"), mins = q("minutes"), vehicle = q("vehicle");
    var ask = q("ask"), yes = q("yes"), error = q("error"), qtyEl = q("qty"), go = q("go");
    var tab = "catalog", qty = 1, vatBp = 2100, cat = null, current = null, linePrice = null, editing = false, seq = 0;

    function tvac(ht) { return Math.round((ht * (10000 + vatBp)) / 10000); }
    function mode() { return opts.mode(); }
    function find(id) {
      return cat ? cat.services.filter(function (s) { return s.id === id; })[0] || null : null;
    }

    function setTab(t) {
      tab = t;
      root.querySelectorAll("[data-add-tab]").forEach(function (b) {
        b.setAttribute("aria-pressed", b.getAttribute("data-add-tab") === t ? "true" : "false");
      });
      root.querySelectorAll("[data-add-pane]").forEach(function (p) {
        p.hidden = p.getAttribute("data-add-pane") !== t;
      });
      say("");
      sync();
    }
    function say(text) {
      error.textContent = text;
      error.hidden = !text;
    }
    function setQty(n) {
      qty = Math.max(1, Math.min(99, n));
      qtyEl.textContent = qty;
      preview();
    }

    // --- Du catalogue ---------------------------------------------------------
    function fill() {
      if (!cat) return;
      var names = {}, groups = {}, order = [];
      (function walk(list) {
        (list || []).forEach(function (c) { names[c.id] = c.name; walk(c.children); });
      })(cat.categories);
      cat.services.forEach(function (s) {
        if (s.modes.indexOf(mode()) < 0) return;
        var g = names[s.category_id] || "Autres";
        if (!groups[g]) { groups[g] = []; order.push(g); }
        groups[g].push(s);
      });
      service.innerHTML = '<option value="">Choisir…</option>' + order.map(function (g) {
        return '<optgroup label="' + esc(g) + '">' + groups[g].map(function (s) {
          return '<option value="' + s.id + '">' + esc(s.name) + (s.booking_mode === "request" ? " (sur devis)" : "") + "</option>";
        }).join("") + "</optgroup>";
      }).join("");
    }
    function clearService() {
      current = null;
      linePrice = null;
      variants.hidden = true;
      extras.hidden = true;
      extras.querySelector("div").innerHTML = "";
    }
    function loadService(id, then) {
      clearService();
      sync();
      if (!id) return;
      getJSON("/api/services/" + id).then(function (svc) {
        if (parseInt(service.value, 10) !== id) return;
        current = svc;
        var sizes = (svc.variants || []).filter(function (v) { return !v.prices || v.prices[mode()] !== undefined; });
        if (sizes.length) {
          variant.innerHTML = sizes.map(function (v) {
            var p = v.prices && v.prices[mode()] !== undefined ? " — " + euro(tvac(v.prices[mode()])) : "";
            return '<option value="' + v.id + '" data-label="' + esc(v.label) + '"' + (v.is_default ? " selected" : "") + ">" + esc(v.label) + p + "</option>";
          }).join("");
          variants.hidden = false;
        }
        if (svc.extras && svc.extras.length) {
          extras.querySelector("div").innerHTML = svc.extras.map(function (x) {
            return '<label class="kn-add-op"><input type="checkbox" value="' + x.id + '" data-label="' + esc(x.label) + '" data-group="' + esc(x.exclusive_group || "") + '"><span>' +
              esc(x.label) + "</span>" + (x.price_cents ? "<b>+ " + euro(tvac(x.price_cents)).replace(",00", "") + "</b>" : "") + "</label>";
          }).join("");
          extras.hidden = false;
        }
        if (then) then();
        preview();
      }).catch(function () {
        say("Impossible de charger cette prestation.");
      });
    }
    service.addEventListener("change", function () {
      say("");
      loadService(parseInt(service.value, 10) || 0);
    });
    variant.addEventListener("change", preview);
    extras.addEventListener("change", function (e) {
      var group = e.target.getAttribute("data-group");
      if (e.target.checked && group) {
        // Options exclusives : une seule par groupe.
        extras.querySelectorAll("input").forEach(function (o) {
          if (o !== e.target && o.getAttribute("data-group") === group) o.checked = false;
        });
      }
      preview();
    });

    // --- La ligne en préparation ----------------------------------------------
    function draft() {
      if (tab === "custom") {
        var c = cents(price.value), m = (parseInt(hours.value, 10) || 0) * 60 + parseInt(mins.value, 10), label = name.value.trim();
        if (!label || c === null || m <= 0) return null;
        return {
          custom: 1, label: label, price_tvac_cents: c, duration_min: m, quantity: qty,
          utilities: mode() === "onsite" && vehicle.checked ? 1 : 0, _label: label,
        };
      }
      if (!current) return null;
      var picked = Array.prototype.slice.call(extras.querySelectorAll("input:checked"));
      var size = variants.hidden ? null : variant.options[variant.selectedIndex];
      return {
        service_id: current.id,
        variant_id: size ? parseInt(size.value, 10) : null,
        extra_ids: picked.map(function (o) { return parseInt(o.value, 10); }),
        quantity: qty,
        _label: current.name + (size ? " — " + size.getAttribute("data-label") : ""),
        _extras: picked.map(function (o) { return o.getAttribute("data-label"); }),
      };
    }
    function needsWater() {
      if (mode() !== "onsite") return false;
      if (tab === "custom") return vehicle.checked;
      var s = current && find(current.id);
      return !!s && !!s.needs_utilities;
    }
    function sync() {
      q("vehicle-row").hidden = mode() !== "onsite";
      // Sur la fiche, une date est déjà fixée : un véhicule attend « Oui ».
      ask.hidden = !root.hasAttribute("data-ask") || !needsWater();
      var l = draft();
      var amount = !l ? null : l.custom ? l.price_tvac_cents * qty : linePrice;
      go.disabled = !l || (!ask.hidden && !yes.checked);
      go.textContent = (editing ? "Enregistrer" : "Ajouter") + (amount !== null ? " · " + euro(amount) : "");
      q("less").disabled = qty <= 1;
    }
    function preview() {
      var l = draft(), mine = ++seq;
      if (!l || l.custom) {
        sync();
        return;
      }
      sync();
      KnAdder.quote([l], mode()).then(function (d) {
        if (mine !== seq) return;
        linePrice = tvac(d.lines[0].line_price_cents);
        say("");
        sync();
      }).catch(function (err) {
        if (mine !== seq) return;
        linePrice = null;
        say((err && err.error) || "");
        sync();
      });
    }
    [name, price, hours, mins, vehicle, yes].forEach(function (el) {
      el.addEventListener("input", sync);
      el.addEventListener("change", sync);
    });
    root.querySelectorAll("[data-add-tab]").forEach(function (b) {
      b.addEventListener("click", function () { setTab(b.getAttribute("data-add-tab")); });
    });
    q("less").addEventListener("click", function () { setQty(qty - 1); });
    q("more").addEventListener("click", function () { setQty(qty + 1); });
    // Entrée dans un champ de l'encart : ajoute la ligne, sans envoyer le formulaire autour.
    root.addEventListener("keydown", function (e) {
      if (e.key !== "Enter" || e.target.tagName !== "INPUT") return;
      e.preventDefault();
      if (!go.disabled) go.click();
    });
    go.addEventListener("click", function () {
      var l = draft();
      if (!l) return;
      if (!ask.hidden) l._yes = yes.checked;
      opts.onAdd(l);
    });

    function reset() {
      editing = false;
      service.value = "";
      clearService();
      name.value = "";
      price.value = "";
      hours.value = "1";
      mins.value = "30";
      vehicle.checked = false;
      yes.checked = false;
      say("");
      setQty(1);
    }
    reset();
    catalog().then(function (d) {
      cat = d;
      vatBp = d.vat_rate_bp || 2100;
      fill();
      sync();
      if (opts.onCatalog) opts.onCatalog(d);
    }).catch(function () {
      service.innerHTML = '<option value="">Catalogue indisponible, rechargez la page</option>';
    });

    return {
      reset: reset,
      say: say,
      focus: function () { (tab === "custom" ? name : service).focus(); },
      // Le lieu a changé : le catalogue de l'autre lieu, le reste ne bouge pas.
      modeChanged: function () {
        fill();
        service.value = "";
        clearService();
        preview();
      },
      edit: function (l) {
        reset();
        editing = true;
        setTab(l.custom ? "custom" : "catalog");
        qty = l.quantity || 1;
        qtyEl.textContent = qty;
        if (l.custom) {
          name.value = l.label;
          price.value = (l.price_tvac_cents / 100).toFixed(2).replace(".", ",").replace(",00", "");
          hours.value = Math.floor(l.duration_min / 60);
          mins.value = String(l.duration_min % 60);
          vehicle.checked = !!l.utilities;
          sync();
          name.focus();
          return;
        }
        service.value = String(l.service_id);
        loadService(l.service_id, function () {
          if (l.variant_id) variant.value = String(l.variant_id);
          extras.querySelectorAll("input").forEach(function (o) {
            o.checked = (l.extra_ids || []).indexOf(parseInt(o.value, 10)) >= 0;
          });
        });
        service.focus();
      },
    };
  }
  KnAdder.quote = function (lines, mode) {
    return getJSON("/api/quote", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        lines: lines.map(function (l) {
          return { service_id: l.service_id, mode: mode, variant_id: l.variant_id || null, extra_ids: l.extra_ids || [], quantity: l.quantity || 1 };
        }),
      }),
    });
  };
  KnAdder.euro = euro;
  KnAdder.minutes = minutes;
  KnAdder.cents = cents;
  window.KnAdder = KnAdder;

  // --- Fiche d'un rendez-vous -------------------------------------------------
  // L'ajout s'envoie par un formulaire caché, comme les autres boutons de la fiche.
  function mountSheet(card) {
    var box = card.querySelector("[data-kn-adder]");
    var form = card.querySelector("[data-kn-adder-form]");
    if (!box || !form || box.hasAttribute("data-ready")) return;
    box.setAttribute("data-ready", "");
    KnAdder(box, {
      mode: function () { return box.getAttribute("data-mode"); },
      onAdd: function (l) {
        var fields = l.custom ? {
          kind: "custom", label: l.label, price: (l.price_tvac_cents / 100).toFixed(2), duration_min: l.duration_min, vehicle: l.utilities ? "1" : "",
        } : { kind: "catalog", service_id: l.service_id, variant_id: l.variant_id || "" };
        fields.quantity = l.quantity;
        fields.utilities = l._yes ? "yes" : "";
        var out = form.querySelector("[data-fields]");
        out.innerHTML = "";
        var put = function (k, v) {
          var i = document.createElement("input");
          i.type = "hidden";
          i.name = k;
          i.value = v;
          out.appendChild(i);
        };
        Object.keys(fields).forEach(function (k) { put(k, fields[k]); });
        (l.extra_ids || []).forEach(function (id) { put("extra_ids[]", id); });
        form.requestSubmit();
      },
    });
  }
  // La fiche se recharge après chaque ajout ou correction : on reste en modification.
  var KEEP = "kn-jf-editing";
  function openEditing(card) {
    card.classList.add("is-editing");
    var toggle = card.querySelector("[data-kn-edit-toggle]");
    if (toggle) toggle.setAttribute("aria-expanded", "true");
    mountSheet(card);
  }
  KnAdder.resume = function (root) {
    var id = null;
    try { id = sessionStorage.getItem(KEEP); sessionStorage.removeItem(KEEP); } catch (e) {}
    var card = id && root.querySelector('.kn-jf-editable[data-job="' + id + '"]');
    if (card) openEditing(card);
  };
  KnAdder.keep = function (form) {
    var card = form.closest(".kn-jf-editable.is-editing[data-job]");
    if (!card || form.hasAttribute("data-kn-nav")) return;
    try { sessionStorage.setItem(KEEP, card.getAttribute("data-job")); } catch (err) {}
  };
  document.addEventListener("submit", function (e) {
    if (!e.defaultPrevented && e.target.closest) KnAdder.keep(e.target);
  });
  document.addEventListener("click", function (e) {
    var t = e.target.closest && e.target.closest("[data-kn-edit-toggle], [data-line-edit]");
    if (!t) return;
    var card = t.closest(".kn-jf-editable");
    if (!card) return;
    if (t.hasAttribute("data-line-edit")) {
      var row = t.closest(".kn-ln");
      var open = row.classList.toggle("is-open");
      t.setAttribute("aria-expanded", open ? "true" : "false");
      t.textContent = open ? "Fermer" : "Modifier";
      return;
    }
    mountSheet(card);
  });
  // Nouvelle taille : le prix du catalogue de cette taille s'affiche.
  document.addEventListener("change", function (e) {
    if (!e.target.matches || !e.target.matches("[data-line-size]")) return;
    var o = e.target.options[e.target.selectedIndex];
    if (o && o.hasAttribute("data-price")) e.target.form.elements.price.value = o.getAttribute("data-price");
  });
})();
