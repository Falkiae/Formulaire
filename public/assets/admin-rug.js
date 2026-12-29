/* Tapis (admin) : fiche client dans le panneau de droite, fenêtres (arrivée,
   date), retour du partenaire, tournées à supprimer, nouvelle demande et ordre
   de passage d'une tournée. */
(function () {
  'use strict';

  var euro = function (c) {
    return (c / 100).toLocaleString('fr-BE', { minimumFractionDigits: c % 100 ? 2 : 0, maximumFractionDigits: 2 }) + ' €';
  };

  // --- Fiche client dans le panneau -----------------------------------------
  var slot = document.querySelector('[data-rug-slot]');
  var overlay = document.querySelector('[data-rug-overlay]');
  var opener = null; // le lien d'où l'on vient, pour y revenir
  var asked = 0;

  var pageUrl = function (id) {
    var u = new URL(location.href);
    u.hash = '';
    if (id) { u.searchParams.set('fiche', id); } else { u.searchParams.delete('fiche'); }
    return u.pathname + u.search;
  };
  var ready = function (root) {
    root.querySelectorAll('.kn-tp-note').forEach(function (f) {
      var t = f.querySelector('textarea');
      var was = t.value;
      var same = function () { f.classList.toggle('is-same', t.value === was); };
      t.addEventListener('input', same);
      same();
    });
  };
  var hide = function () {
    asked++;
    slot.classList.remove('is-open');
    overlay.classList.remove('is-open');
    document.documentElement.classList.remove('kn-tp-lock');
    slot.hidden = true;
    slot.innerHTML = '';
    if (opener && opener.isConnected) { opener.focus(); }
    opener = null;
  };
  var show = function (id) {
    var mine = ++asked;
    return fetch('/admin/tapis/commande/' + id + '?partial=1', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { if (!r.ok || r.redirected) { throw 0; } return r.text(); })
      .then(function (html) {
        if (mine !== asked) { return; }
        slot.innerHTML = html;
        if (!slot.querySelector('.kn-tp-sheet')) { throw 0; }
        ready(slot);
        slot.hidden = false;
        slot.scrollTop = 0;
        void slot.offsetWidth; // départ de l'animation
        slot.classList.add('is-open');
        overlay.classList.add('is-open');
        document.documentElement.classList.add('kn-tp-lock');
        slot.querySelector('[data-rug-close]').focus({ preventScroll: true });
      })
      .catch(function () { if (mine === asked) { location.href = '/admin/tapis/commande/' + id; } });
  };
  var close = function () {
    hide();
    history.pushState(null, '', pageUrl(null));
  };
  if (slot) {
    ready(slot);
    if (slot.classList.contains('is-open')) { document.documentElement.classList.add('kn-tp-lock'); }
    document.addEventListener('click', function (ev) {
      var a = ev.target.closest('[data-rug-sheet]');
      if (a && !ev.ctrlKey && !ev.metaKey && !ev.shiftKey) {
        ev.preventDefault();
        opener = a;
        var id = a.getAttribute('data-rug-sheet');
        history.pushState(null, '', pageUrl(id));
        show(id);
      } else if (ev.target.closest('[data-rug-close]') || ev.target === overlay) {
        close();
      }
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Escape' || slot.hidden || document.querySelector('dialog[open]')) { return; }
      var menu = slot.querySelector('details.kn-more[open]');
      if (menu) { menu.removeAttribute('open'); menu.querySelector('summary').focus(); return; }
      close();
    });
    window.addEventListener('popstate', function () {
      var id = new URL(location.href).searchParams.get('fiche');
      if (id) { show(id); } else if (!slot.hidden) { hide(); }
    });
  } else {
    ready(document);
  }
  // Une action faite depuis le panneau revient sur le même écran, fiche ouverte.
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!slot || slot.hidden || !f.querySelector) { return; }
    var back = f.querySelector('input[name="back"]');
    if (back && (slot.contains(f) || f.closest('dialog.kn-tp-ask'))) { back.value = location.pathname + location.search; }
  }, true);

  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-rug-photos]');
    if (!b) { return; }
    var box = b.closest('li').querySelector('.kn-tp-shots');
    box.hidden = !box.hidden;
    b.setAttribute('aria-expanded', String(!box.hidden));
  });

  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t.matches('.kn-tp-photo input[type="file"]')) {
      var set = t.files.length > 0;
      t.parentNode.classList.toggle('is-set', set);
      t.parentNode.querySelector('[data-rug-photo-name]').textContent = set ? 'Photo ajoutée' : 'Photo';
    } else if (t.matches('[data-rug-autosubmit]') && (t.value !== '' || t.querySelector('[selected]'))) {
      t.form.submit();
    }
  });

  // --- Fenêtres : prix en direct à l'arrivée, date choisie --------------------
  var livePrice = function (form) {
    var title = form.querySelector('[data-price-title]');
    var sub = form.querySelector('[data-price-sub]');
    var total = form.querySelector('[data-price-total]');
    var kept = [title.textContent, sub.textContent];
    var wait = null, last = 0;
    var ask = function () {
      var q = new URLSearchParams();
      new FormData(form).forEach(function (v, k) { if (/^rug\[\d+\]\[(length|width|absent)\]$/.test(k)) { q.append(k, v); } });
      var mine = ++last;
      fetch(form.getAttribute('data-rug-price') + '?' + q, { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { if (!r.ok) { throw 0; } return r.json(); })
        .then(function (d) {
          if (mine !== last) { return; }
          total.textContent = euro(d.total);
          title.textContent = d.same ? kept[0] : (d.total === d.old ? 'Mesures différentes, même prix' : 'Le prix change');
          sub.textContent = d.same || d.total === d.old ? kept[1] : 'Annoncé : ' + euro(d.old) + '. Le client reçoit les mesures et le nouveau prix par e-mail.';
        })
        .catch(function () { /* le prix juste est calculé à l'enregistrement */ });
    };
    var later = function (ev) {
      if (!/\[(length|width|absent)\]$/.test(ev.target.name || '')) { return; }
      clearTimeout(wait);
      wait = setTimeout(ask, 250);
    };
    form.addEventListener('input', later);
    form.addEventListener('change', later);
  };
  var dateLabel = function (form) {
    var go = form.querySelector('[data-rug-date-go]');
    if (!go) { return; }
    var upd = function () {
      var on = form.querySelector('input[type="radio"]:checked');
      go.textContent = on ? 'Choisir ' + on.getAttribute('data-label') : 'Enregistrer la date';
      var now = form.querySelector('[data-rug-sms-now]');
      if (now) {
        now.hidden = !on || !on.hasAttribute('data-sms');
        form.querySelector('[data-rug-sms]').hidden = !now.hidden;
      }
    };
    form.addEventListener('change', upd);
    upd();
  };
  var asks = function (root) {
    root.querySelectorAll('[data-rug-price]').forEach(livePrice);
    root.querySelectorAll('[data-rug-date]').forEach(dateLabel);
  };
  asks(document);
  document.addEventListener('kn:ask', function (ev) { asks(ev.detail); });

  // --- Passage du partenaire ------------------------------------------------
  var send = document.querySelector('[data-rug-send]');
  if (send && send.querySelector('[data-send-n]')) {
    var rate = +send.getAttribute('data-rate');
    send.addEventListener('change', function () {
      var on = send.querySelectorAll('input[name="rugs[]"]:checked');
      var m2 = 0;
      on.forEach(function (i) { m2 += +i.getAttribute('data-m2'); });
      var two = { minimumFractionDigits: 2, maximumFractionDigits: 2 };
      send.querySelector('[data-send-n]').textContent = String(on.length);
      send.querySelector('[data-send-m2]').textContent = m2.toLocaleString('fr-BE', two) + ' m²';
      send.querySelector('[data-send-cost]').textContent = (Math.round(m2 * rate) / 100).toLocaleString('fr-BE', two) + ' €';
      send.querySelector('footer .kn-btn').disabled = on.length === 0;
    });
  }

  var back = document.querySelector('[data-rug-back]');
  if (back && back.querySelector('[data-rug-told]')) {
    var waiting = JSON.parse(document.getElementById('kn-tp-waiting').textContent || '{}');
    var rugsBack = Array.prototype.slice.call(back.querySelectorAll('.kn-tp-check'));
    var help = back.querySelector('[data-rug-back-help]');
    var told = back.querySelector('[data-rug-told]');
    var join = function (a) { return a.length > 1 ? a.slice(0, -1).join(', ') + ' et ' + a[a.length - 1] : a[0]; };
    var line = function (el, label, names, end) {
      el.hidden = names.length === 0;
      el.textContent = '';
      if (!names.length) { return; }
      el.appendChild(document.createElement('b')).textContent = label + ' : ';
      el.appendChild(document.createTextNode(join(names) + end));
    };
    var refresh = function () {
      var by = {}, any = false;
      rugsBack.forEach(function (f) {
        var on = f.querySelector('input[type="radio"]:checked');
        var id = f.getAttribute('data-order');
        var o = by[id] = by[id] || { name: f.getAttribute('data-client'), n: 0, ok: 0 };
        o.n++;
        if (on) { any = true; }
        if (on && on.value === 'ok') { o.ok++; }
        f.querySelector('.kn-tp-if-pb input[type="text"]').required = !!on && on.value === 'pb';
      });
      var now = [], later = [];
      Object.keys(by).forEach(function (id) {
        if (by[id].ok) { (by[id].ok === by[id].n && !waiting[id] ? now : later).push(by[id].name); }
      });
      back.classList.toggle('is-started', any);
      help.hidden = any;
      told.hidden = !now.length && !later.length;
      line(told.querySelector('[data-told-now]'), now.length > 1 ? 'Prévenus tout de suite' : 'Prévenu tout de suite', now, '.');
      line(told.querySelector('[data-told-later]'), 'Plus tard', later, later.length > 1 ? ', quand leur dernier tapis sera prêt.' : ', quand son dernier tapis sera prêt.');
    };
    back.addEventListener('change', refresh);
    back.addEventListener('submit', function (ev) {
      if ((ev.submitter && ev.submitter.hasAttribute('data-rug-later')) || back.querySelector('input[type="radio"]:checked')) { return; }
      ev.preventDefault();
      help.textContent = 'Répondez d\'abord « OK » ou « Problème » pour au moins un tapis.';
      help.classList.add('is-bad');
      back.querySelector('input[type="radio"]').focus();
    });
    document.querySelectorAll('[data-rug-allok]').forEach(function (b) {
      b.hidden = false;
      b.addEventListener('click', function () {
        rugsBack.forEach(function (f) {
          if (!f.querySelector('input[type="radio"]:checked')) { f.querySelector('input[value="ok"]').checked = true; }
        });
        refresh();
      });
    });
    refresh();
  }

  var pass = document.querySelector('.kn-tp-pass');
  var tabs = document.querySelectorAll('[data-rug-tab]');
  var tab = function (name) {
    pass.setAttribute('data-tab', name);
    tabs.forEach(function (t) { t.setAttribute('aria-selected', String(t.getAttribute('data-rug-tab') === name)); });
  };
  tabs.forEach(function (t) { t.addEventListener('click', function () { tab(t.getAttribute('data-rug-tab')); }); });
  if (tabs.length && (location.hash === '#controle' || location.hash === '#rapporte')) { tab('rapporte'); }

  // --- Tournées à supprimer en une fois -------------------------------------
  var bulk = document.querySelector('[data-kn-tours-bulk]');
  if (bulk) {
    var boxes = Array.prototype.slice.call(document.querySelectorAll('input[name="tour[]"][form="kn-rug-tours-form"]'));
    var picked = function () { return boxes.filter(function (b) { return b.checked; }); };
    var count = function () {
      var n = picked().length;
      bulk.hidden = n === 0;
      bulk.querySelector('[data-kn-tours-count]').textContent = n + (n > 1 ? ' tournées sélectionnées' : ' tournée sélectionnée');
    };
    boxes.forEach(function (b) { b.addEventListener('change', count); });
    count();
    document.querySelector('[data-kn-tours-form]').addEventListener('submit', function (ev) {
      var s = picked(), clients = 0, sms = 0;
      s.forEach(function (b) { clients += +b.dataset.clients; if (+b.dataset.sms && +b.dataset.clients) { sms++; } });
      var msg = 'Supprimer ' + (s.length > 1 ? 'ces ' + s.length + ' tournées' : 'cette tournée') + ' ?';
      if (clients > 0) { msg += '\n\n' + (clients > 1 ? clients + ' clients seront à rappeler' : 'Le client sera à rappeler') + ' pour une autre date.'; }
      if (sms > 0) { msg += '\nAttention : certains ont déjà reçu leur heure de passage par SMS.'; }
      if (!confirm(msg)) { ev.preventDefault(); }
    });
  }

  // Sur téléphone, l'étape choisie reste visible dans la rangée qui défile.
  var here = document.querySelector('.kn-tp-steps [aria-current]');
  if (here) { here.parentNode.scrollLeft = here.offsetLeft - (here.parentNode.clientWidth - here.offsetWidth) / 2; }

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
      // Les heures affichées ne valent plus : elles sont recalculées à l'enregistrement.
      list.querySelectorAll('[draggable] .kn-tp-eta').forEach(function (el) { el.textContent = '…'; });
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
      var menu = b.closest('details');
      if (menu) { menu.removeAttribute('open'); menu.querySelector('summary').focus(); } else { b.focus(); }
      save();
    });
  }
})();
