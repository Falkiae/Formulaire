/* Keepnew — Réglages → Messages envoyés : graphique, liste complète, détail. */
(function () {
    'use strict';
    var drawer = document.getElementById('envoi');
    if (!drawer) { return; }

    // Graphique : la barre survolée, touchée ou atteinte au clavier se lit au-dessus.
    var read = document.querySelector('[data-read]'), bars = document.querySelectorAll('.kn-ms-plot button');
    if (read && window.matchMedia('(hover: hover)').matches) { read.textContent = 'Survolez une barre pour voir le détail.'; }
    bars.forEach(function (b) {
        var show = function () {
            bars.forEach(function (o) { o.classList.toggle('is-on', o === b); });
            read.textContent = b.getAttribute('aria-label');
        };
        ['mouseenter', 'focus', 'click'].forEach(function (ev) { b.addEventListener(ev, show); });
    });

    // Listes longues : le reste s'affiche sur demande.
    document.querySelectorAll('[data-all]').forEach(function (all) {
        all.addEventListener('click', function () {
            var hidden = document.querySelectorAll('.' + all.dataset.all + '[hidden]');
            hidden.forEach(function (r) { r.hidden = false; });
            all.remove();
            var to = hidden[0] && (hidden[0].matches('button') ? hidden[0] : hidden[0].querySelector('a'));
            if (to) { to.focus({ preventScroll: true }); }
        });
    });

    // Détail d'un message.
    var load = function (url) {
        return fetch(url, { credentials: 'same-origin' }).then(function (r) {
            if (!r.ok || r.redirected) { throw new Error(r.status); }
            return r.text();
        });
    };
    var asked = 0;
    var say = function (text) {
        drawer.innerHTML = '<header><div><h2 id="ms-titre"></h2></div><button type="button" class="kn-ms-x" data-close aria-label="Fermer">✕</button></header>';
        drawer.querySelector('h2').textContent = text;
    };
    document.querySelectorAll('[data-detail]').forEach(function (row) {
        row.addEventListener('click', function () {
            var mine = ++asked;
            say('Chargement…');
            drawer.showModal();
            load(row.dataset.detail).then(function (html) {
                if (mine === asked) { drawer.innerHTML = html; drawer.querySelector('[data-close]').focus(); }
            }).catch(function () {
                if (mine === asked) { say('Impossible d\'afficher ce message : vérifiez la connexion, puis réessayez.'); }
            });
        });
    });
    drawer.addEventListener('click', function (ev) {
        if (ev.target === drawer || ev.target.closest('[data-close]')) { drawer.close(); return; }
        var next = ev.target.closest('[data-next]');
        if (!next) { return; }
        next.disabled = true;
        next.textContent = 'Chargement…';
        load(next.dataset.next).then(function (html) {
            next.insertAdjacentHTML('beforebegin', html);
            next.remove();
        }).catch(function () {
            next.disabled = false;
            next.textContent = 'Réessayer';
        });
    });
})();
