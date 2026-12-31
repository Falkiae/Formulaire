/*
 * Nouvelle prestation (admin) : choix du client, du lieu et des prestations,
 * avec le prix calculé en direct par le même moteur que le formulaire public
 * (/api/catalog, /api/services/{id}, /api/quote).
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
  var serviceSelect = $("kn-service");
  var variantField = $("kn-variant-field");
  var variantSelect = $("kn-variant");
  var extrasBox = $("kn-extras");
  var qtyInput = $("kn-qty");
  var addBtn = $("kn-add-line");
  var linePrice = $("kn-line-price");
  var linesTable = $("kn-lines");
  var linesEmpty = $("kn-lines-empty");
  var totalEl = $("kn-total");
  var totalDetail = $("kn-total-detail");
  var submitBtn = $("kn-submit");

  var customer = init.customer || null;
  var lines = Array.isArray(init.lines) ? init.lines : [];
  var catalog = null;
  var vatBp = 2100;
  var currentService = null;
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
  function euro(cents) {
    return (cents / 100).toLocaleString("fr-BE", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + " €";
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
  function quote(ls, at) {
    return getJSON("/api/quote", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        lines: ls.map(function (l) {
          return { service_id: l.service_id, mode: at || mode(), variant_id: l.variant_id || null, extra_ids: l.extra_ids || [], quantity: l.quantity || 1 };
        }),
      }),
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
    fillServices();
    // Une prestation qui n'existe pas dans ce lieu est retirée.
    var before = lines.length;
    lines = lines.filter(function (l) {
      var svc = findService(l.service_id);
      return !svc || svc.modes.indexOf(mode()) >= 0;
    });
    if (catalog && lines.length < before) {
      linePrice.textContent = "Prestation(s) retirée(s) : non proposée(s) dans ce lieu.";
    }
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
  function categoryNames() {
    var names = {};
    (function walk(list) {
      (list || []).forEach(function (c) {
        names[c.id] = c.name;
        walk(c.children);
      });
    })(catalog.categories);
    return names;
  }
  function fillServices() {
    if (!catalog) return;
    var names = categoryNames();
    var groups = {};
    var order = [];
    catalog.services.forEach(function (s) {
      if (s.modes.indexOf(mode()) < 0) return;
      var g = names[s.category_id] || "Autres";
      if (!groups[g]) {
        groups[g] = [];
        order.push(g);
      }
      groups[g].push(s);
    });
    var html = '<option value="">Choisir une prestation…</option>';
    order.forEach(function (g) {
      html += '<optgroup label="' + esc(g) + '">';
      groups[g].forEach(function (s) {
        html += '<option value="' + s.id + '">' + esc(s.name) + (s.booking_mode === "request" ? " (sur devis)" : "") + "</option>";
      });
      html += "</optgroup>";
    });
    serviceSelect.innerHTML = html;
    resetAdder();
  }
  function resetAdder() {
    currentService = null;
    serviceSelect.value = "";
    variantField.hidden = true;
    extrasBox.hidden = true;
    extrasBox.innerHTML = "";
    qtyInput.value = "1";
    addBtn.disabled = true;
    linePrice.textContent = "";
  }

  serviceSelect.addEventListener("change", function () {
    var id = parseInt(serviceSelect.value, 10);
    variantField.hidden = true;
    extrasBox.hidden = true;
    extrasBox.innerHTML = "";
    addBtn.disabled = true;
    linePrice.textContent = "";
    if (!id) return;
    getJSON("/api/services/" + id).then(function (svc) {
      if (parseInt(serviceSelect.value, 10) !== id) return;
      currentService = svc;
      var variants = (svc.variants || []).filter(function (v) {
        return !v.prices || v.prices[mode()] !== undefined;
      });
      if (variants.length) {
        variantSelect.innerHTML = variants.map(function (v) {
          var p = v.prices && v.prices[mode()] !== undefined ? " — " + euro(tvac(v.prices[mode()])) : "";
          return '<option value="' + v.id + '"' + (v.is_default ? " selected" : "") + ">" + esc(v.label) + p + "</option>";
        }).join("");
        variantField.hidden = false;
      }
      if (svc.extras && svc.extras.length) {
        extrasBox.innerHTML = "<label style=\"font-weight:600;\">Options</label>" + svc.extras.map(function (x) {
          return '<label><input type="checkbox" value="' + x.id + '" data-group="' + esc(x.exclusive_group || "") + '"> ' +
            esc(x.label) + (x.price_cents ? " (+ " + euro(tvac(x.price_cents)) + ")" : "") + "</label>";
        }).join("");
        extrasBox.hidden = false;
      }
      addBtn.disabled = false;
      previewLine();
    }).catch(function () {
      linePrice.textContent = "Impossible de charger cette prestation.";
    });
  });
  extrasBox.addEventListener("change", function (e) {
    var box = e.target;
    var group = box.getAttribute("data-group");
    // Options exclusives : une seule par groupe.
    if (box.checked && group) {
      extrasBox.querySelectorAll('input[data-group="' + group + '"]').forEach(function (o) {
        if (o !== box) o.checked = false;
      });
    }
    previewLine();
  });
  variantSelect.addEventListener("change", previewLine);
  qtyInput.addEventListener("input", previewLine);

  function draftLine() {
    if (!currentService) return null;
    var extras = [];
    var extraLabels = [];
    extrasBox.querySelectorAll("input:checked").forEach(function (o) {
      extras.push(parseInt(o.value, 10));
      extraLabels.push(o.parentNode.textContent.replace(/\s*\(\+.*\)\s*$/, "").trim());
    });
    var variantId = variantField.hidden ? null : parseInt(variantSelect.value, 10) || null;
    var variantLabel = variantField.hidden ? "" : (variantSelect.options[variantSelect.selectedIndex] || {}).text || "";
    return {
      service_id: currentService.id,
      variant_id: variantId,
      extra_ids: extras,
      quantity: Math.max(1, Math.min(99, parseInt(qtyInput.value, 10) || 1)),
      _label: currentService.name + (variantLabel ? " — " + variantLabel.replace(/ — [\d\s.,]+ €$/, "") : ""),
      _extras: extraLabels,
    };
  }
  var previewSeq = 0;
  function previewLine() {
    var l = draftLine();
    if (!l) return;
    var mySeq = ++previewSeq;
    quote([l]).then(function (q) {
      if (mySeq !== previewSeq) return;
      linePrice.textContent = "= " + euro(tvac(q.lines[0].line_price_cents)) + " TVAC";
    }).catch(function (err) {
      if (mySeq !== previewSeq) return;
      linePrice.textContent = (err && err.error) || "";
    });
  }

  addBtn.addEventListener("click", function () {
    var l = draftLine();
    if (!l) return;
    lines.push(l);
    resetAdder();
    renderLines();
    serviceSelect.focus();
  });

  var totalSeq = 0;
  function renderLines() {
    linesInput.value = JSON.stringify(lines);
    if (priceEl) priceEl.textContent = "—";
    refreshSeries();
    if (util) syncUtilities();
    var body = linesTable.tBodies[0];
    body.innerHTML = "";
    linesTable.hidden = !lines.length;
    linesEmpty.hidden = !!lines.length;
    lines.forEach(function (l, i) {
      var tr = document.createElement("tr");
      tr.innerHTML = "<td><strong>" + esc(l._label || "Prestation") + "</strong>" +
        (l._extras && l._extras.length ? "<small>" + esc(l._extras.join(", ")) + "</small>" : "") +
        "</td><td>× " + (l.quantity || 1) + '</td><td class="kn-num" data-price></td>' +
        '<td class="kn-num"><button type="button" class="kn-btn kn-btn-ghost kn-btn-sm">Retirer</button></td>';
      tr.querySelector("button").addEventListener("click", function () {
        lines.splice(i, 1);
        renderLines();
      });
      body.appendChild(tr);
    });
    if (!lines.length) {
      totalEl.textContent = "—";
      totalDetail.textContent = "";
      return;
    }
    var mySeq = ++totalSeq;
    quote(lines).then(function (q) {
      if (mySeq !== totalSeq) return;
      q.lines.forEach(function (ql, i) {
        var cell = body.rows[i] && body.rows[i].querySelector("[data-price]");
        if (cell) cell.textContent = ql.line_price_cents ? euro(tvac(ql.line_price_cents)) : "Sur devis";
      });
      totalEl.textContent = q.total_tvac_formatted;
      if (priceEl) priceEl.textContent = q.total_tvac_formatted;
      var parts = [];
      if (q.cumul_discount_cents > 0) parts.push("remise groupée − " + euro(tvac(q.cumul_discount_cents)));
      if (q.total_active_duration_min) {
        var h = Math.floor(q.total_active_duration_min / 60), m = q.total_active_duration_min % 60;
        parts.push("durée " + (h ? h + " h" + (m ? " " + String(m).padStart(2, "0") : "") : m + " min"));
      }
      totalDetail.textContent = parts.length ? "(" + parts.join(" · ") + ")" : "";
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
      var svc = findService(l.service_id);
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
      fill(q[0].total_tvac_formatted === q[1].total_tvac_formatted ? "À l'atelier de Visé, le prix reste le même."
        : "À l'atelier de Visé, ce nettoyage coûte " + q[1].total_tvac_formatted + " au lieu de " + q[0].total_tvac_formatted + ".", true);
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
      if (at) at.textContent = ", " + q.total_tvac_formatted;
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
      linePrice.textContent = "Ajoutez au moins une prestation.";
      serviceSelect.focus();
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
  getJSON("/api/catalog").then(function (d) {
    catalog = d;
    vatBp = d.vat_rate_bp || 2100;
    fillServices();
    syncUtilities();
  }).catch(function () {
    serviceSelect.innerHTML = '<option value="">Catalogue indisponible — rechargez la page</option>';
  });
})();
