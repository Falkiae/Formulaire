/*
 * Nouvelle prestation (admin) : choix du client, du lieu et des prestations
 * (encart commun admin-adder.js), avec le prix calculé en direct.
 */
(function () {
  "use strict";

  var form = document.getElementById("kn-new-form");
  if (!form) return;
  var init = {};
  try {
    init = JSON.parse(form.getAttribute("data-init") || "{}");
  } catch (e) {}

  var $ = function (id) { return document.getElementById(id); };
  var customerIdInput = $("kn-customer-id");
  var linesInput = $("kn-lines-json");
  var chosen = $("kn-chosen");
  var searchBlock = $("kn-search-block");
  var newCustomerBlock = $("kn-new-customer");
  var searchInput = $("kn-customer-search");
  var results = $("kn-results");
  var searchEmpty = $("kn-search-empty");
  var onsiteBlock = $("kn-onsite-block");
  var addressChoices = $("kn-address-choices");
  var addressIdInput = $("kn-address-id");
  var newAddress = $("kn-new-address");
  var linesBox = $("kn-lines");
  var totalEl = $("kn-total");
  var totalDetail = $("kn-total-detail");
  var submitBtn = $("kn-submit");

  var customer = init.customer || null;
  var lines = Array.isArray(init.lines) ? init.lines : [];
  var catalog = null;
  var vatBp = 2100;
  var editing = -1;
  var euro = KnAdder.euro;
  var wasRepeat = $("kn-new-page").classList.contains("is-repeat");
  var priceEl = form.querySelector("[data-sp-price]");

  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function tvac(ht) {
    return Math.round((ht * (10000 + vatBp)) / 10000);
  }
  // Remise HTVA → TVAC : un montant rond reste rond (comme Money::discountTvac).
  function offTvac(ht) {
    var t = tvac(ht);
    for (var d = 1; d >= -1; d -= 2) {
      if ((t + d) % 5 === 0 && Math.round(((t + d) * 10000) / (10000 + vatBp)) === ht) return t + d;
    }
    return t;
  }
  function mode() {
    var r = form.querySelector('input[name="mode"]:checked');
    return r ? r.value : "onsite";
  }
  function getJSON(url, opts) {
    return fetch(url, opts || { credentials: "same-origin" }).then(function (r) {
      return r.json().then(function (d) {
        if (!r.ok) throw d;
        return d;
      });
    });
  }
  // Prix et durée de la commande : les lignes du catalogue par le moteur de
  // prix (remise groupée comprise), les lignes sur mesure telles que saisies.
  function quote(ls, at) {
    var own = ls.filter(function (l) { return l.custom; });
    var cat = ls.filter(function (l) { return !l.custom; });
    return (cat.length ? KnAdder.quote(cat, at || mode()) : Promise.resolve({ lines: [], total_tvac_cents: 0, cumul_discount_cents: 0, total_active_duration_min: 0 })).then(function (q) {
      var i = 0;
      return {
        lines: ls.map(function (l) {
          if (l.custom) return { price: l.price_tvac_cents * l.quantity, minutes: l.duration_min * l.quantity };
          var line = q.lines[i++];
          return { price: line.line_price_cents ? tvac(line.line_price_cents) : null, minutes: line.line_duration_min };
        }),
        total: own.reduce(function (sum, l) { return sum + l.price_tvac_cents * l.quantity; }, q.total_tvac_cents),
        minutes: own.reduce(function (sum, l) { return sum + l.duration_min * l.quantity; }, q.total_active_duration_min),
        discount: offTvac(q.cumul_discount_cents),
      };
    });
  }

  // --- 1. Client ---------------------------------------------------------------
  function showCustomer() {
    if (customer) {
      customerIdInput.value = customer.id;
      $("kn-chosen-name").textContent = customer.name;
      $("kn-chosen-contact").textContent = [customer.email, customer.phone].filter(Boolean).join(" · ");
      chosen.hidden = false;
      searchBlock.hidden = true;
      newCustomerBlock.hidden = true;
    } else {
      customerIdInput.value = "0";
      chosen.hidden = true;
      searchBlock.hidden = false;
    }
    syncChannels();
    renderAddresses();
  }

  var searchTimer = null;
  var searchSeq = 0;
  searchInput.addEventListener("input", function () {
    clearTimeout(searchTimer);
    var q = searchInput.value.trim();
    if (q.length < 2) {
      results.innerHTML = "";
      searchEmpty.hidden = true;
      return;
    }
    searchTimer = setTimeout(function () {
      var mySeq = ++searchSeq;
      getJSON("/admin/clients/recherche?q=" + encodeURIComponent(q)).then(function (d) {
        if (mySeq !== searchSeq) return;
        results.innerHTML = "";
        searchEmpty.hidden = d.customers.length > 0;
        d.customers.forEach(function (c) {
          var li = document.createElement("li");
          li.innerHTML = '<button type="button" role="option"><strong>' + esc(c.name) + "</strong><small>" +
            esc([c.email, c.phone].filter(Boolean).join(" · ")) +
            (c.addresses.length ? " — " + esc(c.addresses[0].label) : "") + "</small></button>";
          li.firstChild.addEventListener("click", function () {
            customer = c;
            init.addressId = 0;
            init.addressNew = false;
            results.innerHTML = "";
            searchInput.value = "";
            showCustomer();
          });
          results.appendChild(li);
        });
      }).catch(function () {});
    }, 250);
  });

  $("kn-change-customer").addEventListener("click", function () {
    customer = null;
    showCustomer();
    searchInput.focus();
  });
  $("kn-new-customer-btn").addEventListener("click", function () {
    customer = null;
    showCustomer();
    newCustomerBlock.hidden = false;
    searchBlock.hidden = true;
    $("c_first").focus();
  });

  // Moyens d'envoi du lien : selon ce que l'on sait du client.
  function syncChannels() {
    var email = customer ? customer.email : $("c_email").value.trim();
    var phone = customer ? customer.phone : $("c_phone").value.trim();
    var chE = $("kn-ch-email");
    var chS = $("kn-ch-sms");
    // Une adresse e-mail devient disponible (client choisi ou saisi) : l'envoi
    // par e-mail est le choix naturel.
    if (chE.disabled && email) chE.checked = true;
    chE.disabled = !email;
    if (!email) chE.checked = false;
    chS.disabled = !phone;
    if (!phone) chS.checked = false;
    var mail = form.querySelector("[data-sp-mail]");
    if (mail) {
      mail.hidden = !email;
      mail.querySelector("input").disabled = !email;
      form.querySelector("[data-sp-nomail]").hidden = !!email || (!customer && newCustomerBlock.hidden);
    }
  }
  ["c_email", "c_phone"].forEach(function (id) {
    $(id).addEventListener("input", syncChannels);
  });

  // --- 2. Lieu -------------------------------------------------------------------
  function renderAddresses() {
    addressChoices.innerHTML = "";
    var list = customer && customer.addresses ? customer.addresses : [];
    if (!list.length) {
      addressIdInput.value = "0";
      newAddress.hidden = false;
      return;
    }
    var selected = init.addressNew ? 0 : (init.addressId || list[0].id);
    if (selected !== 0 && !list.some(function (a) { return a.id === selected; })) selected = list[0].id;
    var options = list.map(function (a) { return { id: a.id, label: a.label }; });
    options.push({ id: 0, label: "Nouvelle adresse" });
    options.forEach(function (o) {
      var lab = document.createElement("label");
      lab.className = "kn-choice";
      lab.innerHTML = '<input type="radio" name="kn-address-pick" value="' + o.id + '"' + (o.id === selected ? " checked" : "") + "><span>" +
        (o.id === 0 ? "<strong>+ Nouvelle adresse</strong>" : esc(o.label)) + "</span>";
      lab.firstChild.addEventListener("change", function () {
        addressIdInput.value = String(o.id);
        newAddress.hidden = o.id !== 0;
        if (o.id === 0) $("a_street").focus();
      });
      addressChoices.appendChild(lab);
    });
    addressIdInput.value = String(selected);
    newAddress.hidden = selected !== 0;
  }

  function syncMode() {
    onsiteBlock.hidden = mode() !== "onsite";
    editing = -1;
    adder.reset();
    adder.modeChanged();
    // Une prestation qui n'existe pas dans ce lieu est retirée ; une
    // prestation sur mesure se fait partout.
    var before = lines.length;
    lines = lines.filter(function (l) {
      var svc = l.custom ? null : findService(l.service_id);
      return !svc || svc.modes.indexOf(mode()) >= 0;
    });
    if (catalog && lines.length < before) adder.say("Prestation(s) retirée(s) : non proposée(s) dans ce lieu.");
    renderLines();
  }
  form.querySelectorAll('input[name="mode"]').forEach(function (r) {
    r.addEventListener("change", syncMode);
  });

  var postal = $("a_postal");
  postal.addEventListener("input", function () {
    var v = postal.value.replace(/\D/g, "").slice(0, 4);
    if (v !== postal.value) postal.value = v;
    var note = $("kn-zone-note");
    if (v.length !== 4) {
      note.hidden = true;
      return;
    }
    getJSON("/api/zones/check?postal=" + v).then(function (d) {
      var dl = $("kn-localities");
      dl.innerHTML = "";
      (d.localities || []).forEach(function (name) {
        var o = document.createElement("option");
        o.value = typeof name === "string" ? name : name.name;
        dl.appendChild(o);
      });
      if (!$("a_city").value && d.localities && d.localities.length) {
        var first = d.localities[0];
        $("a_city").value = typeof first === "string" ? first : first.name;
      }
      note.hidden = !!d.in_zone || d.ok === true;
      note.textContent = "Attention : ce code postal est hors de vos zones d'intervention. La prestation peut être créée, mais le client ne verra peut-être aucun créneau.";
    }).catch(function () {});
  });

  // --- 3. Prestations ----------------------------------------------------------
  function findService(id) {
    if (!catalog) return null;
    for (var i = 0; i < catalog.services.length; i++) if (catalog.services[i].id === id) return catalog.services[i];
    return null;
  }
  var adder = KnAdder(form.querySelector("[data-kn-adder]"), {
    mode: mode,
    onAdd: function (l) {
      if (editing >= 0) lines[editing] = l;
      else lines.push(l);
      editing = -1;
      adder.reset();
      renderLines();
    },
    onCatalog: function (d) {
      catalog = d;
      vatBp = d.vat_rate_bp || 2100;
      syncUtilities();
    },
  });

  // --- Remise ------------------------------------------------------------------
  // En € ou en %, sur le total affiché ; même calcul que le serveur.
  var disc = form.querySelector("[data-new-disc]");
  var discOpen = disc.querySelector("[data-disc-open]"), discRow = disc.querySelector("[data-disc-row]");
  var discInput = $("kn-disc-value"), discOff = disc.querySelector("[data-disc-off]"), discError = disc.querySelector("[data-disc-error]");

  // Centimes, ou centièmes de pour cent ; null si ce n'est pas un nombre.
  function discNumber() {
    var s = discInput.value.replace(/[\s\u00a0\u202f€%]/g, "").replace(",", ".");
    if (s === "") return 0;
    return /^\d{1,6}(\.\d{1,2})?$/.test(s) ? Math.round(parseFloat(s) * 100) : null;
  }
  // { off, total } une fois la remise déduite ; `problem` si elle est impossible.
  function net(q) {
    var n = discNumber(), pct = disc.querySelector('input[value="percent"]').checked;
    if (n === null) return { off: 0, total: q.total, problem: "Indiquez la remise en chiffres, par exemple 10 ou 12,50." };
    if (pct && n > 10000) return { off: 0, total: q.total, problem: "Une remise ne peut pas dépasser 100 %." };
    if (!pct && n > q.total) return { off: 0, total: q.total, problem: "La remise dépasse le total des prestations." };
    var off = pct ? Math.floor((q.total * n + 5000) / 10000) : n;
    if (off <= 0) return { off: 0, total: q.total };
    if (off >= q.total) return { off: q.total, total: 0 };
    var all = offTvac(Math.round(((q.discount + off) * 10000) / (10000 + vatBp))); // remise groupée comprise
    return { off: all - q.discount, total: Math.max(0, q.total + q.discount - all) };
  }
  function syncDiscount(show) {
    discOpen.hidden = show;
    discRow.hidden = !show;
  }
  discOpen.addEventListener("click", function () {
    syncDiscount(true);
    discInput.focus();
  });
  disc.querySelector("[data-disc-clear]").addEventListener("click", function () {
    discInput.value = "";
    syncDiscount(false);
    renderTotal();
    discOpen.focus();
  });
  disc.addEventListener("input", renderTotal);
  disc.addEventListener("change", renderTotal);
  discInput.addEventListener("keydown", function (e) {
    if (e.key === "Enter") e.preventDefault(); // ne crée pas la prestation
  });

  var lastQuote = null;
  function renderTotal() {
    var q = lastQuote;
    var r = q ? net(q) : { off: 0, total: 0 };
    discError.hidden = !r.problem;
    discError.textContent = r.problem || "";
    discInput.setAttribute("aria-invalid", r.problem ? "true" : "false");
    discOff.textContent = r.off > 0 ? "− " + euro(r.off) : "";
    if (!q) return;
    totalEl.textContent = euro(r.total);
    if (priceEl) priceEl.textContent = euro(r.total);
    var parts = [];
    if (q.discount > 0) parts.push("remise groupée − " + euro(q.discount));
    if (r.off > 0) parts.push("remise − " + euro(r.off));
    if (q.minutes) parts.push("durée " + KnAdder.minutes(q.minutes));
    totalDetail.textContent = parts.join(" · ");
  }

  var totalSeq = 0;
  function renderLines() {
    linesInput.value = JSON.stringify(lines);
    if (priceEl) priceEl.textContent = "—";
    refreshSeries();
    if (util) syncUtilities();
    linesBox.innerHTML = "";
    linesBox.hidden = !lines.length;
    lines.forEach(function (l, i) {
      var row = document.createElement("div");
      row.className = "kn-ln";
      row.innerHTML = '<div class="kn-ln-main"><b>' + esc(l._label || "Prestation") + "</b><small><span data-minutes></span>" +
        (l._extras && l._extras.length ? "<span>" + esc(l._extras.join(", ")) + "</span>" : "") +
        (l.custom ? '<span class="kn-ln-own">Sur mesure</span>' : "") +
        "</small></div><span>× " + (l.quantity || 1) + '</span><span class="kn-ln-price" data-price></span>' +
        '<span class="kn-ln-act"><button type="button" data-edit>Modifier</button><button type="button" class="is-danger" data-del>Retirer</button></span>';
      row.querySelector("[data-edit]").addEventListener("click", function () {
        editing = i;
        adder.edit(l);
      });
      row.querySelector("[data-del]").addEventListener("click", function () {
        lines.splice(i, 1);
        editing = -1;
        adder.reset();
        renderLines();
      });
      linesBox.appendChild(row);
    });
    if (!lines.length) {
      lastQuote = null;
      renderTotal();
      totalEl.textContent = "—";
      totalDetail.textContent = "";
      return;
    }
    var mySeq = ++totalSeq;
    quote(lines).then(function (q) {
      if (mySeq !== totalSeq) return;
      q.lines.forEach(function (ql, i) {
        var row = linesBox.children[i];
        if (!row) return;
        row.querySelector("[data-price]").textContent = ql.price === null ? "Sur devis" : euro(ql.price);
        row.querySelector("[data-minutes]").textContent = ql.minutes ? KnAdder.minutes(ql.minutes) : "";
      });
      lastQuote = q;
      renderTotal();
    }).catch(function (err) {
      if (mySeq !== totalSeq) return;
      totalEl.textContent = "—";
      totalDetail.textContent = (err && err.error) || "";
    });
  }

  // --- Eau et électricité ------------------------------------------------------------
  // Un véhicule à domicile : la date se fixe seulement après « Oui ». « Non »
  // propose l'atelier avec son prix. Avec le lien, c'est le client qui répond.
  var util = form.querySelector("[data-new-util]");
  var utilDone = form.querySelector("[data-new-util-done]");
  var utilHint = form.querySelector("[data-new-hint]");
  var utilSeq = 0;
  var broughtToWorkshop = false;

  function action() {
    var a = form.querySelector('input[name="action"]:checked');
    return a ? a.value : "link";
  }
  function utilAnswer() {
    var r = util.querySelector("input:checked");
    return r ? r.value : "";
  }
  function needsUtilities() {
    return mode() === "onsite" && lines.some(function (l) {
      if (l.custom) return !!l.utilities;
      var svc = findService(l.service_id);
      return !!svc && !!svc.needs_utilities;
    });
  }
  function utilBlocks() {
    return needsUtilities() && action() !== "link" && utilAnswer() !== "yes";
  }
  function syncUtilities() {
    var needed = needsUtilities();
    var a = action();
    form.querySelector("[data-new-util-link]").hidden = !needed || a !== "link";
    var repeatNote = form.querySelector("[data-new-util-repeat]");
    if (repeatNote) repeatNote.hidden = !needed || a === "repeat";
    var slot = form.querySelector('[data-new-util-slot="' + a + '"]');
    if (slot && util.parentNode !== slot) slot.appendChild(util);
    util.hidden = !needed || !slot;
    if (mode() === "onsite") broughtToWorkshop = false;
    utilDone.hidden = !broughtToWorkshop;
    var blocked = utilBlocks();
    submitBtn.disabled = blocked && a === "plan";
    utilHint.textContent = !blocked ? "" : utilAnswer() === "no" ? "Passez à l'atelier, ou annulez." : "Répondez à la question pour continuer.";
    form.toggleAttribute("data-util-block", blocked);
    document.dispatchEvent(new CustomEvent("kn:util-block"));
    renderUtilNo();
  }
  function renderUtilNo() {
    var box = util.querySelector("[data-util-no]");
    var mySeq = ++utilSeq;
    if (util.hidden || utilAnswer() !== "no") {
      box.hidden = true;
      return;
    }
    var stuck = lines.filter(function (l) {
      var svc = l.custom ? null : findService(l.service_id);
      return svc && svc.modes.indexOf("workshop") < 0;
    });
    var fill = function (text, button) {
      if (mySeq !== utilSeq) return;
      box.innerHTML = "<p><b>Pas de rendez-vous à domicile</b>" + esc(text) + "</p>";
      if (button) {
        var b = document.createElement("button");
        b.type = "button";
        b.className = "kn-btn kn-btn-primary kn-btn-sm";
        b.textContent = "Passer à l'atelier";
        b.addEventListener("click", bringToWorkshop);
        box.appendChild(b);
      }
      box.hidden = false;
    };
    if (stuck.length) {
      fill("À faire à domicile : " + stuck.map(function (l) { return l._label; }).join(", ") + ". Retirez le véhicule, puis créez-lui une prestation à l'atelier.", false);
      return;
    }
    Promise.all([quote(lines), quote(lines, "workshop")]).then(function (q) {
      var here = net(q[0]).total, there = net(q[1]).total;
      fill(here === there ? "À l'atelier de Visé, le prix reste le même."
        : "À l'atelier de Visé, ce nettoyage coûte " + euro(there) + " au lieu de " + euro(here) + ".", true);
    }).catch(function () { fill("Le nettoyage peut se faire à l'atelier de Visé.", true); });
  }
  function setMode(value) {
    form.querySelectorAll('input[name="mode"]').forEach(function (r) { r.checked = r.value === value; });
    syncMode();
  }
  function bringToWorkshop() {
    util.querySelectorAll("input").forEach(function (r) { r.checked = false; });
    broughtToWorkshop = true;
    setMode("workshop");
    utilDone.innerHTML = "<span style=\"flex:1 1 auto\"><b>Passée à l'atelier de Visé</b><span data-new-util-price></span></span>";
    var b = document.createElement("button");
    b.type = "button";
    b.className = "kn-btn kn-btn-ghost kn-btn-sm";
    b.textContent = "Remettre à domicile";
    b.addEventListener("click", function () { setMode("onsite"); });
    utilDone.appendChild(b);
    quote(lines).then(function (q) {
      var at = utilDone.querySelector("[data-new-util-price]");
      if (at) at.textContent = ", " + euro(net(q).total);
    }).catch(function () {});
  }
  util.addEventListener("change", syncUtilities);

  // --- 5. Envoi ------------------------------------------------------------------
  // Rendez-vous récurrents : l'aperçu des dates (admin-series.js) dépend du
  // lieu et de la durée des prestations.
  function refreshSeries() {
    document.dispatchEvent(new CustomEvent("kn:series-refresh"));
  }
  // Avec le lien, le client doit recevoir ses messages : l'interrupteur reste sur « oui ».
  var notifyBox = form.querySelector("[data-kn-notify]");
  var notifyWish = null;
  function syncNotify(a) {
    if (!notifyBox) return;
    var input = notifyBox.querySelector('input[type="checkbox"]');
    var link = a === "link";
    if (link && !input.disabled) {
      notifyWish = input.checked;
      input.checked = true;
    } else if (!link && input.disabled && notifyWish !== null) {
      input.checked = notifyWish;
    }
    input.disabled = link;
    notifyBox.setAttribute("data-on", link ? "Toujours activées ici : le client doit recevoir son lien."
      : "Confirmation, rappels, changement de date, technicien en route.");
    notifyBox.setAttribute("data-off", (a === "repeat" ? "Ni confirmation, ni rappel, ni changement de date, pour aucun des rendez-vous." : "Ni confirmation, ni rappel, ni changement de date pour ce rendez-vous.") + " Vous prévenez le client vous-même.");
    notifyBox.dispatchEvent(new CustomEvent("kn:notify-sync"));
  }
  function syncSubmit() {
    var a = form.querySelector('input[name="action"]:checked');
    var repeat = !!a && a.value === "repeat";
    if ($("kn-new-page").classList.toggle("is-repeat", repeat) !== wasRepeat) {
      wasRepeat = repeat;
      if (repeat) refreshSeries();
    }
    syncNotify(a ? a.value : "link");
    submitBtn.textContent = a && a.value === "plan" ? "Créer et choisir la date" : "Créer et envoyer le lien";
    syncUtilities();
  }
  form.querySelectorAll('input[name="action"]').forEach(function (r) {
    r.addEventListener("change", syncSubmit);
  });
  ["kn-ch-email", "kn-ch-sms"].forEach(function (id) {
    $(id).addEventListener("change", function () {
      if ($(id).checked) $("kn-act-link").checked = true;
      syncSubmit();
    });
  });

  form.addEventListener("submit", function (e) {
    linesInput.value = JSON.stringify(lines);
    if (!lines.length) {
      e.preventDefault();
      adder.say("Ajoutez au moins une prestation.");
      adder.focus();
      return;
    }
    if (!discError.hidden && discInput.getAttribute("aria-invalid") === "true") {
      e.preventDefault();
      discInput.focus();
      return;
    }
    if (utilBlocks()) {
      e.preventDefault();
      util.scrollIntoView({ behavior: "smooth", block: "center" });
      return;
    }
    [submitBtn, form.querySelector("[data-sp-submit]")].forEach(function (b) {
      if (!b) return;
      b.disabled = true;
      b.textContent = "Création…";
    });
  });

  // --- Démarrage -----------------------------------------------------------------
  if (init.newCustomer) {
    newCustomerBlock.hidden = false;
    searchBlock.hidden = true;
  }
  showCustomer();
  if (init.newCustomer) {
    newCustomerBlock.hidden = false;
    searchBlock.hidden = true;
  }
  onsiteBlock.hidden = mode() !== "onsite";
  syncSubmit();
  renderLines();
})();
