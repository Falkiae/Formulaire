/* Tapis (admin) : lignes de tapis et prix en direct (nouvelle demande),
   ordre des arrêts par glisser-déposer (tournée). */
(function () {
  'use strict';

  var euro = function (c) {
    return (c / 100).toLocaleString('fr-BE', { minimumFractionDigits: c % 100 ? 2 : 0, maximumFractionDigits: 2 }) + ' €';
  };

  // --- Nouvelle demande ----------------------------------------------------
  var form = document.getElementById('kn-rug-new');
  if (form) {
    var cfg = JSON.parse(form.getAttribute('data-pricing') || '{}');
    var rows = document.getElementById('kn-rug-rows');
    var rugPrice = function (l, w) {
      var m2 = (l * w) / 10000;
      if (!(m2 > 0)) { return 0; }
      var total = 0, from = 0;
      (cfg.tiers || []).forEach(function (t) {
        if (m2 <= from) { return; }
        var to = t.to === null ? Infinity : t.to;
        total += (Math.min(m2, to) - from) * t.rate;
        from = to;
      });
      return Math.max(Math.round(total / 100) * 100, cfg.minRug || 0);
    };
    var update = function () {
      var sum = 0, n = 0;
      rows.querySelectorAll('.kn-rug-line').forEach(function (row) {
        var l = parseInt(row.querySelector('[name="length[]"]').value, 10) || 0;
        var w = parseInt(row.querySelector('[name="width[]"]').value, 10) || 0;
        var p = l >= 20 && w >= 20 ? rugPrice(l, w) : 0;
        row.querySelector('output').textContent = p ? euro(p) : '';
        if (p) { sum += p; n++; }
      });
      var mode = (form.querySelector('[name="mode"]:checked') || {}).value;
      var minimum = sum > 0 && sum < cfg.minOrder ? cfg.minOrder - sum : 0;
      var discount = mode === 'atelier' && sum > 0 ? Math.min(cfg.discount, sum + minimum) : 0;
      var total = sum + minimum - discount;
      document.getElementById('kn-rug-total').textContent = total ? euro(total) + ' TVAC' : '—';
      var parts = [];
      if (n) { parts.push(n + ' tapis : ' + euro(sum)); }
      if (minimum) { parts.push('minimum de commande +' + euro(minimum)); }
      if (discount) { parts.push('atelier −' + euro(discount)); }
      document.getElementById('kn-rug-total-detail').textContent = parts.join(' · ');
      form.querySelectorAll('[data-mode]').forEach(function (el) { el.hidden = el.getAttribute('data-mode') !== mode; });
    };
    document.getElementById('kn-rug-add').addEventListener('click', function () {
      var first = rows.querySelector('.kn-rug-line');
      var row = first.cloneNode(true);
      row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
      row.querySelector('output').textContent = '';
      rows.appendChild(row);
      row.querySelector('input').focus();
      update();
    });
    rows.addEventListener('click', function (ev) {
      var btn = ev.target.closest('.kn-rug-del');
      if (!btn) { return; }
      if (rows.querySelectorAll('.kn-rug-line').length > 1) {
        btn.closest('.kn-rug-line').remove();
      } else {
        btn.closest('.kn-rug-line').querySelectorAll('input').forEach(function (i) { i.value = ''; });
      }
      update();
    });
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();
  }

  // --- Tournée : glisser-déposer des arrêts ---------------------------------
  var list = document.getElementById('kn-rug-stops');
  if (list) {
    var orderForm = document.getElementById('kn-rug-order-form');
    var dragged = null;
    var save = function () {
      var ids = [];
      list.querySelectorAll('[data-stop]').forEach(function (li) { ids.push(li.getAttribute('data-stop')); });
      orderForm.querySelector('[name="order"]').value = ids.join(',');
      orderForm.hidden = false;
      list.querySelectorAll('[data-stop]').forEach(function (li, i) {
        var n = li.querySelector('.kn-rug-stop-n');
        if (n) { n.textContent = String(i + 1); }
      });
    };
    list.addEventListener('dragstart', function (ev) {
      dragged = ev.target.closest('[data-stop]');
      if (dragged) { dragged.classList.add('is-dragging'); ev.dataTransfer.effectAllowed = 'move'; }
    });
    list.addEventListener('dragend', function () {
      if (dragged) { dragged.classList.remove('is-dragging'); dragged = null; save(); }
    });
    list.addEventListener('dragover', function (ev) {
      if (!dragged) { return; }
      ev.preventDefault();
      var over = ev.target.closest('[data-stop]');
      if (!over || over === dragged) { return; }
      var r = over.getBoundingClientRect();
      list.insertBefore(dragged, ev.clientY > r.top + r.height / 2 ? over.nextSibling : over);
    });
    // Clavier et tactile : boutons monter / descendre.
    list.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-move]');
      if (!b) { return; }
      var li = b.closest('[data-stop]');
      if (b.getAttribute('data-move') === 'up' && li.previousElementSibling) {
        list.insertBefore(li, li.previousElementSibling);
      } else if (b.getAttribute('data-move') === 'down' && li.nextElementSibling) {
        list.insertBefore(li.nextElementSibling, li);
      }
      b.focus();
      save();
    });
  }
})();
