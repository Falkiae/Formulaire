/*
 * Éditeur de message (Réglages → Messages aux clients → un message).
 * Champs éditables directement : les variables {{clé}} deviennent des
 * étiquettes insécables, **gras**, *italique*, [texte](lien) et « - »
 * deviennent de la mise en forme ; à chaque frappe, le texte est remis au
 * format enregistré dans le champ caché correspondant.
 */
(function () {
    'use strict';
    var cfgEl = document.getElementById('kn-me-config');
    if (!cfgEl) return;
    var cfg = JSON.parse(cfgEl.textContent);
    var form = document.getElementById('kn-me');
    var labels = cfg.labels || {};
    var GSM = '@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
    var EXT = '^{}\\[~]|€';
    var SWAP = { '\u2019': "'", '\u2018': "'", '\u201C': '"', '\u201D': '"', '\u2026': '...', '\u2013': '-', '\u2014': '-', '\u00A0': ' ', '\u202F': ' ' };
    var values = {};

    function esc(s) {
        return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; });
    }
    function pill(key) {
        var known = Object.prototype.hasOwnProperty.call(labels, key);
        if (!known) return esc('{{' + key + '}}');
        var title = values[key] !== undefined && values[key] !== '' ? ' title="Exemple : ' + esc(values[key]) + '"' : '';
        return '<span class="var" contenteditable="false" data-var="' + esc(key) + '"' + title + '>' + esc(labels[key]) + '</span>';
    }
    function inlineHtml(text, rich) {
        var out = esc(text).replace(/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/g, function (m, k) { var h = pill(k); return h.charAt(0) === '<' ? h + '\u200B' : h; });
        if (!rich) return out;
        return out
            .replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, '<a href="$2">$1</a>')
            .replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>')
            .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<i>$2</i>');
    }
    // Texte enregistré → HTML de l'éditeur.
    function toHtml(text, kind) {
        text = String(text || '');
        if (kind === 'line') return inlineHtml(text.replace(/\n/g, ' '), false);
        if (kind === 'sms') return text.split('\n').map(function (l) { return inlineHtml(l, false); }).join('<br>');
        return text.split(/\n\s*\n/).map(function (block) {
            var lines = block.split('\n');
            if (lines.every(function (l) { return /^\s*[-•]\s+/.test(l); })) {
                return '<ul>' + lines.map(function (l) { return '<li>' + inlineHtml(l.replace(/^\s*[-•]\s+/, ''), true) + '</li>'; }).join('') + '</ul>';
            }
            return '<p>' + lines.map(function (l) { return inlineHtml(l, true); }).join('<br>') + '</p>';
        }).join('');
    }
    // HTML de l'éditeur → texte enregistré.
    function inline(node, rich) {
        var s = '';
        node.childNodes.forEach(function (n) {
            if (n.nodeType === 3) { s += n.nodeValue.replace(/\u00A0/g, ' ').replace(/\u200B/g, ''); return; }
            if (n.nodeType !== 1) return;
            var tag = n.tagName;
            if (n.dataset && n.dataset.var) { s += '{{' + n.dataset.var + '}}'; return; }
            if (tag === 'BR') { s += '\n'; return; }
            var inner = inline(n, rich);
            if (!rich) { s += inner; return; }
            if ((tag === 'B' || tag === 'STRONG') && inner.trim() !== '') s += '**' + inner + '**';
            else if ((tag === 'I' || tag === 'EM') && inner.trim() !== '') s += '*' + inner + '*';
            else if (tag === 'A' && n.getAttribute('href')) s += '[' + inner + '](' + n.getAttribute('href') + ')';
            else if (tag === 'DIV' || tag === 'P') s += (s !== '' && !/\n$/.test(s) ? '\n' : '') + inner + '\n';
            else s += inner;
        });
        return s;
    }
    var BLOCK = /^(P|DIV|BLOCKQUOTE|H\d)$/;
    function blocksOf(container, out) {
        var buf = '';
        function flush() { if (buf.trim() !== '') out.push(buf.trim()); buf = ''; }
        container.childNodes.forEach(function (n) {
            var tag = n.nodeType === 1 ? n.tagName : '';
            if (tag === 'UL' || tag === 'OL') {
                flush();
                var items = [];
                n.querySelectorAll('li').forEach(function (li) { var t = inline(li, true).replace(/\s*\n\s*/g, ' ').trim(); if (t !== '') items.push('- ' + t); });
                if (items.length) out.push(items.join('\n'));
            } else if (BLOCK.test(tag)) {
                flush();
                if (n.querySelector('p,div,ul,ol,blockquote')) { blocksOf(n, out); return; }
                inline(n, true).split(/\n\s*\n/).forEach(function (b) { if (b.trim() !== '') out.push(b.replace(/\n+$/, '').trim()); });
            } else {
                buf += inline({ childNodes: [n] }, true);
            }
        });
        flush();
    }
    function serialize(el, kind) {
        if (kind === 'line') return inline(el, false).replace(/\s*\n\s*/g, ' ').trim();
        if (kind === 'sms') return inline(el, false).replace(/\n{3,}/g, '\n\n').replace(/\n+$/, '').trim();
        var blocks = [];
        blocksOf(el, blocks);
        return blocks.join('\n\n');
    }

    // ---- Champs ----
    var fields = [];
    var lastField = null;
    var lastRange = null;
    var dirty = false;
    form.querySelectorAll('[data-field]').forEach(function (el) {
        var channel = el.dataset.channel;
        var name = el.dataset.field;
        var input = form.querySelector('[data-source="' + channel + '.' + name + '"]');
        var kind = channel === 'sms' ? 'sms' : (name === 'body' ? 'body' : 'line');
        var f = { el: el, input: input, kind: kind, channel: channel, name: name };
        fields.push(f);
        el.innerHTML = toHtml(input.value, kind);
        el.addEventListener('focus', function () { lastField = f; });
        el.addEventListener('keyup', saveRange);
        el.addEventListener('mouseup', saveRange);
        el.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' && kind === 'line') { ev.preventDefault(); }
            if (ev.key === 'Enter' && kind === 'sms') { ev.preventDefault(); document.execCommand('insertLineBreak'); }
            if ((ev.ctrlKey || ev.metaKey) && kind !== 'body' && /^[bi]$/i.test(ev.key)) { ev.preventDefault(); }
        });
        el.addEventListener('paste', function (ev) {
            ev.preventDefault();
            var text = (ev.clipboardData || window.clipboardData).getData('text/plain');
            if (kind === 'line') text = text.replace(/\s*\n\s*/g, ' ');
            document.execCommand('insertText', false, text);
        });
        el.addEventListener('input', function () { sync(f); markDirty(); schedule(channel); });
    });
    try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) { /* navigateur ancien */ }

    function saveRange() {
        var sel = window.getSelection();
        if (sel.rangeCount && lastField && lastField.el.contains(sel.anchorNode)) lastRange = sel.getRangeAt(0).cloneRange();
    }
    function sync(f) {
        f.input.value = serialize(f.el, f.kind);
        if (f.channel === 'email' && f.name === 'subject') subjectCount();
        if (f.channel === 'sms') smsMeter();
    }
    function render(f) { f.el.innerHTML = toHtml(f.input.value, f.kind); }
    function field(channel, name) { return fields.filter(function (f) { return f.channel === channel && f.name === name; })[0] || null; }
    function markDirty() {
        if (dirty) return;
        dirty = true;
        var d = form.querySelector('[data-dirty]');
        if (d) d.hidden = false;
    }
    window.addEventListener('beforeunload', function (ev) { if (dirty) { ev.preventDefault(); ev.returnValue = ''; } });
    form.addEventListener('submit', function () { fields.forEach(sync); dirty = false; });
    form.addEventListener('change', function (ev) { if (!ev.target.closest('[data-sample]')) markDirty(); });

    function subjectCount() {
        var f = field('email', 'subject');
        var out = form.querySelector('[data-subject-count]');
        if (!f || !out) return;
        var n = f.input.value.replace(/\{\{[^}]+\}\}/g, 'xxxxxxxx').length;
        out.textContent = n + ' / 70';
        out.classList.toggle('is-over', n > 70);
    }

    // ---- Barre d'outils et variables ----
    form.querySelectorAll('[data-cmd]').forEach(function (b) {
        b.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
        b.addEventListener('click', function () {
            var f = field('email', 'body');
            if (document.activeElement !== f.el) { f.el.focus(); restoreRange(f); }
            var cmd = b.dataset.cmd;
            if (cmd === 'bold' || cmd === 'italic') document.execCommand(cmd);
            if (cmd === 'list') document.execCommand('insertUnorderedList');
            if (cmd === 'link') {
                var url = window.prompt('Adresse du lien (https://…)', 'https://');
                if (url && /^(https?:\/\/|mailto:|tel:|\{\{)/.test(url.trim())) {
                    var sel = window.getSelection();
                    if (sel.isCollapsed) document.execCommand('insertHTML', false, '<a href="' + esc(url.trim()) + '">' + esc(url.trim().replace(/^https?:\/\//, '')) + '</a>');
                    else document.execCommand('createLink', false, url.trim());
                }
            }
            if (cmd === 'var') {
                var pal = b.closest('[data-panel]').querySelector('[data-palette]');
                pal.scrollIntoView({ behavior: 'smooth', block: 'center' });
                pal.classList.add('is-flash');
                setTimeout(function () { pal.classList.remove('is-flash'); }, 900);
                return;
            }
            sync(f); markDirty(); schedule('email');
        });
    });
    function restoreRange(f) {
        if (lastRange && f.el.contains(lastRange.startContainer)) {
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(lastRange);
        } else {
            var r = document.createRange();
            r.selectNodeContents(f.el);
            r.collapse(false);
            var s = window.getSelection();
            s.removeAllRanges();
            s.addRange(r);
        }
    }
    function insertPill(f, key) {
        var sel = window.getSelection();
        if (!sel.rangeCount || !f.el.contains(sel.anchorNode)) restoreRange(f);
        var range = sel.getRangeAt(0);
        range.deleteContents();
        var tmp = document.createElement('span');
        tmp.innerHTML = pill(key);
        var node = tmp.firstChild;
        var after = document.createTextNode('\u200B');
        range.insertNode(after);
        range.insertNode(node);
        range.setStartAfter(after);
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);
    }
    form.querySelectorAll('[data-insert]').forEach(function (b) {
        b.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
        var key = b.dataset.insert;
        b.addEventListener('click', function () {
            var channel = b.closest('[data-panel]').dataset.panel;
            var f = lastField && lastField.channel === channel ? lastField : field(channel, 'body');
            if (document.activeElement !== f.el) { f.el.focus(); restoreRange(f); }
            insertPill(f, key);
            saveRange();
            sync(f); markDirty(); schedule(channel);
        });
        b.addEventListener('mouseenter', function () { if (values[key] !== undefined) b.title = 'Exemple : ' + (values[key] || '(vide)'); });
    });

    // ---- Onglets ----
    var tabInput = form.querySelector('[data-tab-input]');
    function showTab(name) {
        form.querySelectorAll('[data-tab]').forEach(function (t) { t.setAttribute('aria-selected', t.dataset.tab === name ? 'true' : 'false'); });
        form.querySelectorAll('[data-panel]').forEach(function (p) { p.hidden = p.dataset.panel !== name; });
        tabInput.value = name;
        try { history.replaceState(null, '', location.pathname + '?onglet=' + name); } catch (e) { /* rien */ }
        if (name === 'email' || name === 'sms') schedule(name, 0);
    }
    form.querySelectorAll('[data-tab]').forEach(function (t) { t.addEventListener('click', function () { showTab(t.dataset.tab); }); });

    // ---- Aperçu en direct ----
    var timers = {};
    var sample = 0;
    function payload(channel) {
        var fd = new FormData();
        fd.append('_csrf', cfg.csrf);
        fd.append('channel', channel);
        fd.append('sample', String(sample));
        fields.filter(function (f) { return f.channel === channel; }).forEach(function (f) { fd.append(f.name, f.input.value); });
        return fd;
    }
    function schedule(channel, delay) {
        clearTimeout(timers[channel]);
        timers[channel] = setTimeout(function () { preview(channel); }, delay === undefined ? 500 : delay);
    }
    function preview(channel) {
        var panel = form.querySelector('[data-panel="' + channel + '"]');
        if (!panel || panel.hidden) return;
        fetch('/admin/notifications/' + cfg.id + '/apercu', { method: 'POST', body: payload(channel), headers: { 'X-CSRF-Token': cfg.csrf } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res.ok) { status(res.message || 'Aperçu indisponible.', false); return; }
                var first = Object.keys(values).length === 0;
                values = res.values || {};
                if (first) fields.forEach(function (f) { if (document.activeElement !== f.el) render(f); });
                guard(panel, channel, res.unknown || []);
                if (channel === 'email') {
                    var frame = panel.querySelector('[data-frame]');
                    frame.srcdoc = res.html;
                    frame.onload = function () { try { frame.style.height = (frame.contentDocument.documentElement.scrollHeight + 4) + 'px'; } catch (e) { /* rien */ } };
                    panel.querySelector('[data-inbox-subject]').textContent = res.subject;
                    var pre = field('email', 'preheader');
                    panel.querySelector('[data-inbox-pre]').textContent = pre ? '— ' + fill(pre.input.value) : '';
                    samples(panel, res);
                } else {
                    panel.querySelector('[data-sms-preview]').textContent = res.text;
                }
            })
            .catch(function () { status('Aperçu indisponible : vérifiez la connexion.', false); });
    }
    function fill(text) { return text.replace(/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/g, function (m, k) { return values[k] !== undefined ? values[k] : m; }); }
    function samples(panel, res) {
        var sel = panel.querySelector('[data-sample]');
        if (!sel || sel.dataset.filled) return;
        sel.innerHTML = '';
        (res.samples || []).forEach(function (s) {
            var o = document.createElement('option');
            o.value = s.id; o.textContent = 'Exemple : ' + s.label;
            if (s.id === res.sample) o.selected = true;
            sel.appendChild(o);
        });
        if (!sel.options.length) { var o = document.createElement('option'); o.textContent = res.label || 'Exemple'; sel.appendChild(o); }
        sel.dataset.filled = '1';
    }
    form.querySelectorAll('[data-sample]').forEach(function (sel) {
        sel.addEventListener('change', function () { sample = parseInt(sel.value, 10) || 0; schedule('email', 0); schedule('sms', 0); });
    });
    form.querySelectorAll('[data-width]').forEach(function (b) {
        b.addEventListener('click', function () {
            b.parentNode.querySelectorAll('button').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
            var frame = b.closest('[data-panel]').querySelector('[data-frame]');
            frame.style.width = b.dataset.width + 'px';
            setTimeout(function () { try { frame.style.height = (frame.contentDocument.documentElement.scrollHeight + 4) + 'px'; } catch (e) { /* rien */ } }, 60);
        });
    });

    // Variable inconnue : encadré orange avec correction en un clic.
    function guard(panel, channel, unknown) {
        var box = panel.querySelector('[data-guard]');
        if (!box) return;
        if (!unknown.length) { box.hidden = true; box.innerHTML = ''; return; }
        box.hidden = false;
        box.innerHTML = unknown.map(function (u, i) {
            return '<p><b>' + esc(u.raw) + '</b> n\'est pas une variable connue : le client verrait ce texte tel quel.'
                + (u.suggestion ? ' Vouliez-vous dire « ' + esc(u.label) + ' » ? <button type="button" class="kn-btn kn-btn-ghost" data-fix="' + i + '">Corriger</button>' : ' Retirez-la ou choisissez une variable dans la liste.')
                + '</p>';
        }).join('');
        box.querySelectorAll('[data-fix]').forEach(function (b) {
            b.addEventListener('click', function () {
                var u = unknown[parseInt(b.dataset.fix, 10)];
                fields.filter(function (f) { return f.channel === channel; }).forEach(function (f) {
                    if (f.input.value.indexOf(u.raw) >= 0) { f.input.value = f.input.value.split(u.raw).join('{{' + u.suggestion + '}}'); render(f); }
                });
                markDirty(); schedule(channel, 0);
            });
        });
    }

    // ---- Compteur SMS ----
    function smsMeasure(text) {
        var worst = cfg.smsWorst || {};
        var filled = text.replace(/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/g, function (m, k) { return new Array((worst[k] || 20) + 1).join('x'); });
        var bad = [];
        var len = 0;
        for (var i = 0; i < filled.length; i++) {
            var c = filled.charAt(i);
            if (GSM.indexOf(c) >= 0) len += 1;
            else if (EXT.indexOf(c) >= 0) len += 2;
            else { len += 1; if (bad.indexOf(c) < 0) bad.push(c); }
        }
        var unicode = bad.length > 0;
        if (unicode) len = filled.length;
        var single = unicode ? 70 : 160;
        var multi = unicode ? 67 : 153;
        var parts = len === 0 ? 0 : (len <= single ? 1 : Math.ceil(len / multi));
        return { chars: len, parts: parts, unicode: unicode, bad: bad, limit: parts <= 1 ? single : parts * multi };
    }
    function smsMeter() {
        var f = field('sms', 'body');
        if (!f) return;
        var m = smsMeasure(f.input.value);
        var panel = form.querySelector('[data-panel="sms"]');
        panel.querySelector('[data-meter-count]').textContent = m.chars + ' caractères au maximum';
        panel.querySelector('[data-meter-parts]').textContent = m.parts + ' SMS' + (m.parts > 1 ? ' facturés par envoi' : '');
        var bar = panel.querySelector('[data-meter-bar]');
        bar.style.width = Math.min(100, Math.round(m.chars / m.limit * 100)) + '%';
        panel.querySelector('[data-meter]').classList.toggle('is-over', m.parts > 1);
        panel.querySelector('[data-meter-hint]').textContent = m.parts > 1
            ? 'Raccourcissez pour revenir à 1 SMS : chaque SMS en plus est facturé.'
            : 'Il reste ' + (m.limit - m.chars) + ' caractères avant un 2e SMS.';
        var badge = form.querySelector('[data-sms-badge]');
        if (badge) { badge.textContent = m.parts + ' SMS'; badge.classList.toggle('is-over', m.parts > 1); }
        var warn = panel.querySelector('[data-unicode]');
        warn.hidden = !m.unicode;
        if (m.unicode) {
            var fixable = m.bad.every(function (c) { return SWAP[c] !== undefined; });
            panel.querySelector('[data-unicode-text]').textContent = 'Le caractère ' + m.bad.map(function (c) { return '« ' + (c === '\u00A0' ? 'espace insécable' : c) + ' »'; }).join(', ')
                + ' fait passer le SMS au tarif « caractères spéciaux » : 70 caractères par SMS au lieu de 160.'
                + (fixable ? '' : ' Réécrivez le mot concerné (par exemple ê → e, ç → c).');
            panel.querySelector('[data-unicode-fix]').hidden = !fixable;
        }
    }
    var fix = form.querySelector('[data-unicode-fix]');
    if (fix) fix.addEventListener('click', function () {
        var f = field('sms', 'body');
        f.input.value = f.input.value.replace(/./g, function (c) { return SWAP[c] !== undefined && GSM.indexOf(c) < 0 ? SWAP[c] : c; });
        render(f); smsMeter(); markDirty(); schedule('sms', 0);
    });

    // ---- Texte d'origine ----
    var originBtn = form.querySelector('[data-origin]');
    originBtn.addEventListener('click', function () {
        var channel = tabInput.value === 'sms' ? 'sms' : 'email';
        var o = cfg[channel] && cfg[channel].origin;
        if (!o) { status('Pas de texte d\'origine pour ce canal.', false); return; }
        if (!window.confirm('Remplacer le texte ' + (channel === 'sms' ? 'du SMS' : 'de l\'e-mail') + ' par le texte d\'origine Keepnew ? Rien n\'est enregistré tant que vous ne cliquez pas sur Enregistrer.')) return;
        fields.filter(function (f) { return f.channel === channel; }).forEach(function (f) { f.input.value = o[f.name] || ''; render(f); });
        if (tabInput.value !== channel) showTab(channel);
        subjectCount(); smsMeter(); markDirty(); schedule(channel, 0);
        status('Texte d\'origine remis. Cliquez sur Enregistrer pour le garder.', true);
    });

    // ---- Test ----
    var testBtn = form.querySelector('[data-test]');
    testBtn.addEventListener('click', function () {
        var channel = tabInput.value === 'sms' ? 'sms' : (cfg.email ? 'email' : 'sms');
        testBtn.disabled = true;
        fetch('/admin/notifications/' + cfg.id + '/test', { method: 'POST', body: payload(channel), headers: { 'X-CSRF-Token': cfg.csrf } })
            .then(function (r) { return r.json(); })
            .then(function (res) { testBtn.disabled = false; status(res.message || (res.ok ? 'Test envoyé.' : 'Échec de l\'envoi.'), !!res.ok); })
            .catch(function () { testBtn.disabled = false; status('Envoi impossible : vérifiez la connexion.', false); });
    });

    function status(text, ok) {
        var p = form.querySelector('[data-status]');
        p.textContent = text;
        p.className = 'kn-alert ' + (ok ? 'kn-alert-ok' : 'kn-alert-error');
        p.hidden = false;
    }

    // ---- Envoi : délais et interrupteurs ----
    form.querySelectorAll('[data-delay]').forEach(function (box) {
        var sel = box.querySelector('[data-delay-mode]');
        function upd() {
            box.querySelector('[data-when="delay"]').hidden = sel.value !== 'delay';
            box.querySelector('[data-when="time"]').hidden = sel.value === 'delay';
        }
        sel.addEventListener('change', upd);
        upd();
    });
    form.querySelectorAll('.kn-me-sw input').forEach(function (cb) {
        cb.addEventListener('change', function () { cb.parentNode.querySelector('span').textContent = cb.checked ? 'Activé' : 'Désactivé'; });
    });

    subjectCount();
    smsMeter();
    showTab(cfg.tab);
})();
