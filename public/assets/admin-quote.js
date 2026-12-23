/* Éditeur de devis (fiche demande).
   - « Chiffrer » : calcul propre à la demande (terrasse, polissage,
     camping-car, abonnement) qui génère les lignes marquées « auto ». Une
     ligne « auto » modifiée à la main n'est plus recalculée.
   - Deux formules au choix : chaque ligne vaut pour les deux, ou pour une.
   - Prix TVAC (particulier) ou HTVA (professionnel).
   - Totaux et aperçu client recalculés à la frappe. Le serveur refait tout. */
(function () {
    'use strict';
    var form = document.querySelector('[data-kn-quote]');
    if (!form) { return; }
    var list = form.querySelector('[data-kn-lines]');
    var VAT_BP = parseInt(form.getAttribute('data-vat'), 10) || 2100;
    var FIRST = form.getAttribute('data-first') || '';
    var helper = null;
    try { helper = JSON.parse(form.getAttribute('data-helper') || 'null'); } catch (e) { helper = null; }
    var htToggle = form.querySelector('[data-kn-ht-toggle]');
    var optToggle = form.querySelector('[data-kn-opt-toggle]');
    var optBox = form.querySelector('[data-kn-opts]');

    function num(v) {
        v = String(v || '').replace(/\s|€/g, '').replace('−', '-');
        if (v.indexOf(',') >= 0) { v = v.replace(/\./g, '').replace(',', '.'); }
        var n = parseFloat(v);
        return isFinite(n) ? n : 0;
    }
    function fmt(cents) {
        var neg = cents < 0; cents = Math.abs(Math.round(cents));
        var s = Math.floor(cents / 100).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '\u202f');
        return (neg ? '−' : '') + s + ',' + String(cents % 100).padStart(2, '0') + ' €';
    }
    function short(cents) { return cents % 100 === 0 ? fmt(cents).replace(',00', '') : fmt(cents); }
    function money(cents) { return (Math.round(cents) / 100).toFixed(2).replace('.', ','); }
    function qtyStr(q) { return String(Math.round(q * 100) / 100).replace('.', ','); }
    function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function isHt() { return !!(htToggle && htToggle.checked); }
    function optOn() { return !!(optToggle && optToggle.checked); }
    function rows() { return Array.prototype.slice.call(list.querySelectorAll('[data-kn-line]')); }
    function parts(row) {
        var i = row.querySelectorAll('input');
        return { label: i[0], qty: i[1], price: i[2], opt: row.querySelector('[data-kn-lineopt]'), total: row.querySelector('[data-kn-total]') };
    }
    function optLabel(no) {
        var el = form.querySelector('[data-kn-opt-label="' + no + '"]');
        return (el && el.value.trim()) || ('Formule ' + no);
    }

    // --- Lignes ------------------------------------------------------------------
    function blankRow() {
        var row = list.querySelector('[data-kn-line]').cloneNode(true);
        var p = parts(row);
        p.label.value = ''; p.qty.value = '1'; p.price.value = '';
        if (p.opt) { p.opt.value = '0'; }
        row.removeAttribute('data-auto');
        return row;
    }
    function addRow(label, qty, unitCents, opt, auto) {
        var row = blankRow();
        var p = parts(row);
        p.label.value = label || '';
        p.qty.value = qtyStr(qty || 1);
        p.price.value = unitCents === null || unitCents === undefined ? '' : (unitCents === 0 ? '0' : money(unitCents));
        if (p.opt) { p.opt.value = String(opt || 0); }
        if (auto) { row.setAttribute('data-auto', '1'); }
        list.appendChild(row);
        return row;
    }
    function isEmpty(row) { var p = parts(row); return p.label.value.trim() === '' && p.price.value.trim() === ''; }
    /** Remplace les lignes « auto » (et les lignes vides) par celles du calcul. */
    function setAuto(lines) {
        var keep = rows().filter(function (r) { return !r.hasAttribute('data-auto') && !isEmpty(r); });
        var model = blankRow();
        rows().forEach(function (r) { r.remove(); });
        lines.forEach(function (l) { addRowFrom(model, l, true); });
        keep.forEach(function (r) { list.appendChild(r); });
        if (!rows().length) { list.appendChild(model); }
        recompute();
    }
    function addRowFrom(model, l, auto) {
        var row = model.cloneNode(true);
        var p = parts(row);
        p.label.value = l.label; p.qty.value = qtyStr(l.qty || 1);
        p.price.value = l.unit === null ? '' : (l.unit === 0 ? '0' : money(l.unit));
        if (p.opt) { p.opt.value = String(l.opt || 0); }
        if (auto) { row.setAttribute('data-auto', '1'); }
        list.appendChild(row);
    }

    // --- Calculs par type de demande ------------------------------------------
    var calcBox = form.querySelector('[data-kn-calc]');
    function checked(name) { return form.querySelector('input[name="' + name + '"]:checked'); }

    function terraceLines() {
        var s = checked('_surface');
        var m2 = num((form.querySelector('[name="_m2"]') || {}).value);
        var moss = checked('_antimoss');
        if (!s || m2 <= 0) {
            if (calcBox) { calcBox.innerHTML = '<span class="kn-muted">Choisissez le revêtement et la surface.</span>'; }
            return null;
        }
        var rate = parseInt(s.getAttribute('data-rate'), 10);
        var name = s.getAttribute('data-label');
        var lines = [{ label: 'Nettoyage de terrasse — ' + name.toLowerCase(), qty: m2, unit: rate }];
        var sum = Math.round(m2 * rate);
        if (moss) {
            lines.push({ label: 'Traitement anti-mousse longue durée', qty: m2, unit: helper.antimoss_rate });
            sum += Math.round(m2 * helper.antimoss_rate);
        }
        if (sum < helper.min) {
            lines = [{ label: 'Nettoyage de terrasse — ' + name.toLowerCase() + (moss ? ', anti-mousse compris' : '') + ' (' + qtyStr(m2) + ' m², minimum facturé)', qty: 1, unit: helper.min }];
            sum = helper.min;
        }
        lines.push({ label: 'Déplacement', qty: 1, unit: 0 });
        if (calcBox) {
            var html = lines.filter(function (l) { return l.unit > 0; }).map(function (l) {
                return '<span>' + esc(l.label.replace(/^Nettoyage de terrasse — /, '').replace(/^Traitement /, '')) + (l.qty !== 1 ? ' · ' + qtyStr(l.qty) + ' m² × ' + short(l.unit) : '') + ' = <b>' + short(Math.round(l.qty * l.unit)) + '</b></span>';
            }).join('');
            var est = helper.estimate || 0;
            var gap = est > 0 ? sum - est : null;
            html += '<strong>' + short(sum) + ' <small>TVAC</small></strong>';
            if (gap !== null) {
                html += gap === 0
                    ? '<em class="is-same">= Simulateur : même prix que celui annoncé au client.</em>'
                    : '<em class="is-gap">' + (gap > 0 ? '+' : '−') + short(Math.abs(gap)) + ' par rapport au simulateur (' + short(est) + ') : expliquez l\'écart dans votre mot.</em>';
            }
            calcBox.innerHTML = html;
        }
        return lines;
    }

    function polishLines() {
        var g = checked('_gabarit');
        if (!g) { return null; }
        var two = checked('_two');
        var f = checked('_formula');
        var key = f ? f.value : 'cire';
        var gab = g.getAttribute('data-label');
        var price = { cire: parseInt(g.getAttribute('data-cire'), 10) || 0, ceramique: parseInt(g.getAttribute('data-ceramique'), 10) || 0 };
        form.querySelectorAll('[data-kn-fprice]').forEach(function (o) { o.textContent = short(price[o.getAttribute('data-kn-fprice')]); });
        var name = function (k) { return helper.names[k] + ' — ' + gab; };
        var lines;
        if (two) {
            lines = [
                { label: name('cire'), qty: 1, unit: price.cire, opt: 1 },
                { label: name('ceramique'), qty: 1, unit: price.ceramique, opt: 2 },
            ];
            setOptions(true, helper.names.cire, helper.names.ceramique, key === 'cire' ? 1 : 2);
        } else {
            lines = [{ label: name(key), qty: 1, unit: price[key] }];
            setOptions(false);
        }
        if (calcBox) {
            calcBox.innerHTML = two
                ? '<span>Le client choisit : <b>' + short(price.cire) + '</b> ou <b>' + short(price.ceramique) + '</b> (+ lignes communes)</span>'
                : '<strong>' + short(price[key]) + ' <small>TVAC</small></strong>';
        }
        var hint = form.querySelector('[data-kn-two-hint]');
        if (hint) { hint.hidden = !two; }
        return lines;
    }

    function caravanLines() {
        var lines = [{ label: helper.label, qty: 1, unit: null }];
        (helper.options || []).forEach(function (o) {
            if (!/^aucune?$/i.test(o)) { lines.push({ label: o, qty: 1, unit: null }); }
        });
        lines.push({ label: 'Déplacement', qty: 1, unit: 0 });
        return lines;
    }

    function fleetLines() {
        var h = helper;
        var lines = [];
        var base = 0;
        h.vehicles.forEach(function (v) {
            lines.push({ label: 'Nettoyage intérieur & extérieur · ' + v.label + ' (' + v.qty + ' × ' + h.passages + ' passage' + (h.passages > 1 ? 's' : '') + ')', qty: v.qty * h.passages, unit: v.unit_cents });
            base += v.qty * v.unit_cents;
        });
        var afterFleet = Math.round(base * (1 - h.fleet_pct / 100));
        var perPass = Math.round(afterFleet * (1 - h.eng_pct / 100));
        if (h.fleet_pct > 0) { lines.push({ label: 'Remise flotte −' + qtyStr(h.fleet_pct) + ' %', qty: 1, unit: -(base - afterFleet) * h.passages }); }
        if (h.eng_pct > 0) { lines.push({ label: 'Remise engagement ' + (h.eng_label || '') + ' −' + qtyStr(h.eng_pct) + ' %', qty: 1, unit: -(afterFleet - perPass) * h.passages }); }
        lines.push({ label: 'Déplacement', qty: 1, unit: 0 });
        return lines;
    }

    function helperLines() {
        if (!helper) { return null; }
        switch (helper.type) {
            case 'terrace': return terraceLines();
            case 'polish': return polishLines();
            case 'caravan': return caravanLines();
            case 'fleet': return fleetLines();
        }
        return null;
    }
    function applyHelper() {
        var l = helperLines();
        if (l) { setAuto(l); }
    }

    // --- Formules ------------------------------------------------------------------
    var silent = false;
    function setOptions(on, l1, l2, rec) {
        if (!optToggle || silent) { return; }
        optToggle.checked = on;
        if (on) {
            var a = form.querySelector('[data-kn-opt-label="1"]');
            var b = form.querySelector('[data-kn-opt-label="2"]');
            if (a && l1) { a.value = l1; }
            if (b && l2) { b.value = l2; }
            var r = form.querySelector('input[name="opt_rec"][value="' + (rec || 0) + '"]');
            if (r) { r.checked = true; }
        }
        showOptions();
    }
    function showOptions() {
        var on = optOn();
        if (optBox) { optBox.hidden = !on; }
        rows().forEach(function (r) { var o = parts(r).opt; if (o) { o.hidden = !on; } });
    }

    // --- Totaux et aperçu ----------------------------------------------------------
    function sets() {
        var all = rows().map(function (r) {
            var p = parts(r);
            var unit = Math.round(num(p.price.value) * 100);
            var q = num(p.qty.value) || 1;
            return { label: p.label.value.trim(), qty: q, unit: unit, total: Math.round(q * unit), opt: optOn() && p.opt ? parseInt(p.opt.value, 10) || 0 : 0, empty: isEmpty(r), row: r };
        });
        var groups = optOn() ? [1, 2] : [0];
        return groups.map(function (no) {
            var mine = all.filter(function (l) { return !l.empty && (no === 0 || l.opt === 0 || l.opt === no); });
            var sum = mine.reduce(function (a, l) { return a + l.total; }, 0);
            var sub, vat, ttc;
            if (isHt()) { sub = sum; vat = Math.round(sum * VAT_BP / 10000); ttc = sub + vat; }
            else { ttc = sum; sub = Math.round(sum * 10000 / (10000 + VAT_BP)); vat = ttc - sub; }
            return { no: no, label: no ? optLabel(no) : '', lines: mine, sub: sub, vat: vat, ttc: ttc };
        }).concat([{ all: all }]);
    }
    function recompute() {
        var s = sets();
        var all = s.pop().all;
        all.forEach(function (l) {
            var t = parts(l.row).total;
            t.textContent = parts(l.row).price.value.trim() === '' ? '—' : (l.total === 0 && l.label ? 'Offert' : fmt(l.total));
            l.row.classList.toggle('is-auto', l.row.hasAttribute('data-auto'));
            l.row.classList.toggle('is-minus', l.unit < 0);
        });
        var head = form.querySelector('[data-kn-price-head]');
        if (head) { head.textContent = isHt() ? 'Prix HTVA' : 'Prix TVAC'; }
        var tot = form.querySelector('[data-kn-totals]');
        tot.innerHTML = s.map(function (o) {
            return '<dl class="kn-rq-totals">' + (o.no ? '<dt class="kn-qh-tname">' + esc(o.label) + '</dt><dd></dd>' : '') +
                '<dt>Total HTVA</dt><dd>' + (isHt() ? '<b>' + fmt(o.sub) + '</b>' : fmt(o.sub)) + '</dd>' +
                '<dt>TVA 21 %</dt><dd>' + fmt(o.vat) + '</dd>' +
                '<dt>Total TVAC</dt><dd>' + (isHt() ? fmt(o.ttc) : '<b>' + fmt(o.ttc) + '</b>') + '</dd></dl>';
        }).join('');
        preview(s);
    }
    function preview(s) {
        var box = form.querySelector('[data-kn-preview-body]');
        if (!box) { return; }
        var tax = isHt() ? 'HTVA' : 'TVAC';
        var amount = function (o) { return isHt() ? o.sub : o.ttc; };
        var lineHtml = function (l) {
            return '<li><span>' + esc(l.label || '…') + (l.qty !== 1 ? ' · ' + qtyStr(l.qty) : '') + '</span><b>' + (l.total === 0 ? 'Offert' : short(l.total)) + '</b></li>';
        };
        var rec = (form.querySelector('input[name="opt_rec"]:checked') || {}).value;
        var html = s.map(function (o) {
            return '<div class="kn-qh-pv-card' + (o.no && String(o.no) === rec ? ' is-rec' : '') + '">' +
                (o.no ? '<p class="kn-qh-pv-name">' + esc(o.label) + (String(o.no) === rec ? ' <em>conseillée</em>' : '') + '</p>' : '') +
                '<p class="kn-qh-pv-total">' + short(amount(o)) + ' <small>' + tax + '</small></p>' +
                '<ul>' + o.lines.map(lineHtml).join('') + '</ul></div>';
        }).join('');
        html += '<p class="kn-qh-pv-trust">Prix ferme et sans surprise · déplacement offert</p>' +
            '<span class="kn-qh-pv-btn">' + (s.length > 1 ? 'Choisir ma formule et accepter' : 'Voir et accepter mon devis') + '</span>';
        box.innerHTML = '<div class="kn-qh-pv' + (s.length > 1 ? ' is-two' : '') + '">' + html + '</div>';
    }

    // --- Événements -----------------------------------------------------------------
    form.querySelector('[data-kn-add]').addEventListener('click', function () {
        var row = addRow('', 1, null, 0, false);
        showOptions();
        parts(row).label.focus();
        recompute();
    });
    var addDisc = form.querySelector('[data-kn-add-discount]');
    if (addDisc) {
        addDisc.addEventListener('click', function () {
            var row = addRow('Remise', 1, null, 0, false);
            parts(row).price.value = '-';
            showOptions();
            parts(row).price.focus();
            recompute();
        });
    }
    var addTravel = form.querySelector('[data-kn-add-travel]');
    if (addTravel) {
        addTravel.addEventListener('click', function () { addRow('Déplacement', 1, 0, 0, false); showOptions(); recompute(); });
    }
    list.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-kn-del]');
        if (!btn) { return; }
        var row = btn.closest('[data-kn-line]');
        if (rows().length > 1) { row.remove(); }
        else { var p = parts(row); p.label.value = ''; p.qty.value = '1'; p.price.value = ''; row.removeAttribute('data-auto'); }
        recompute();
    });
    list.addEventListener('input', function (ev) {
        var row = ev.target.closest('[data-kn-line]');
        if (row) { row.removeAttribute('data-auto'); }
        recompute();
    });
    list.addEventListener('change', recompute);
    if (htToggle) { htToggle.addEventListener('change', recompute); }
    if (optToggle) { optToggle.addEventListener('change', function () { showOptions(); recompute(); }); }
    if (optBox) { optBox.addEventListener('input', recompute); optBox.addEventListener('change', recompute); }

    var helperBox = form.querySelector('[data-kn-helper]');
    if (helperBox) {
        helperBox.addEventListener('change', applyHelper);
        helperBox.addEventListener('input', function (ev) { if (ev.target.name === '_m2') { applyHelper(); } });
        var again = helperBox.querySelector('[data-kn-apply]');
        if (again) { again.addEventListener('click', applyHelper); }
    }

    form.querySelectorAll('[data-kn-valid]').forEach(function (b) {
        b.addEventListener('click', function () {
            var d = new Date();
            d.setDate(d.getDate() + parseInt(b.getAttribute('data-kn-valid'), 10));
            var input = form.querySelector('input[name="valid_until"]');
            input.value = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            form.querySelectorAll('[data-kn-valid]').forEach(function (x) { x.classList.toggle('is-on', x === b); });
        });
    });
    form.querySelectorAll('[data-kn-tpl]').forEach(function (b) {
        b.addEventListener('click', function () {
            var t = form.querySelector('textarea[name="note"]');
            t.value = b.getAttribute('data-kn-tpl').replace('{first}', FIRST);
            t.focus();
        });
    });

    // Brouillon neuf : les lignes partent du calcul. Brouillon enregistré : on
    // garde ses lignes, le calcul n'affiche que son résultat.
    if (form.getAttribute('data-fresh') === '1') { applyHelper(); }
    else if (helper && (helper.type === 'terrace' || helper.type === 'polish')) {
        silent = true;
        helperLines();
        silent = false;
    }
    showOptions();
    recompute();
})();
