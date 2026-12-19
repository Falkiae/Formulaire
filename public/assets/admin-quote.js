/* Éditeur de devis (fiche demande) : lignes ajoutées / retirées, totaux
   TVAC → HTVA / TVA 21 % recalculés à la frappe. Le serveur refait le calcul. */
(function () {
    'use strict';
    var form = document.querySelector('[data-kn-quote]');
    if (!form) { return; }
    var list = form.querySelector('[data-kn-lines]');
    var VAT_BP = 2100;

    function num(v) {
        v = String(v || '').replace(/\s|€/g, '').replace(',', '.');
        var n = parseFloat(v);
        return isFinite(n) ? n : 0;
    }
    function fmt(cents) {
        var neg = cents < 0; cents = Math.abs(Math.round(cents));
        var s = Math.floor(cents / 100).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
        return (neg ? '-' : '') + s + ',' + String(cents % 100).padStart(2, '0') + ' €';
    }
    function recompute() {
        var ttc = 0;
        list.querySelectorAll('[data-kn-line]').forEach(function (row) {
            var inputs = row.querySelectorAll('input');
            var qty = num(inputs[1].value) || 0;
            var price = Math.round(num(inputs[2].value) * 100);
            var total = Math.round(qty * price);
            row.querySelector('[data-kn-total]').textContent = inputs[2].value.trim() === '' ? '—' : fmt(total);
            ttc += total;
        });
        var ht = Math.round(ttc * 10000 / (10000 + VAT_BP));
        form.querySelector('[data-kn-ht]').textContent = fmt(ht);
        form.querySelector('[data-kn-vat]').textContent = fmt(ttc - ht);
        form.querySelector('[data-kn-ttc]').innerHTML = '<b>' + fmt(ttc) + '</b>';
    }

    form.querySelector('[data-kn-add]').addEventListener('click', function () {
        var first = list.querySelector('[data-kn-line]');
        var row = first.cloneNode(true);
        var inputs = row.querySelectorAll('input');
        inputs[0].value = ''; inputs[1].value = '1'; inputs[2].value = '';
        list.appendChild(row);
        inputs[0].focus();
        recompute();
    });
    list.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-kn-del]');
        if (!btn) { return; }
        var rows = list.querySelectorAll('[data-kn-line]');
        var row = btn.closest('[data-kn-line]');
        if (rows.length > 1) {
            row.remove();
        } else {
            row.querySelectorAll('input').forEach(function (i, k) { i.value = k === 1 ? '1' : ''; });
        }
        recompute();
    });
    list.addEventListener('input', recompute);
    recompute();
})();
