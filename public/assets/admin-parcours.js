/* Keepnew — Finances → Parcours : appareil, origine, communes, détail d'une étape. */
(function () {
    'use strict';
    // « Tous / Téléphone / Ordinateur » et « Source / Page du site » : tout est déjà
    // dans la page, on ne montre que la partie choisie.
    document.querySelectorAll('[data-show]').forEach(function (b) {
        b.addEventListener('click', function () {
            b.parentNode.querySelectorAll('[data-show]').forEach(function (o) {
                o.setAttribute('aria-pressed', o === b ? 'true' : 'false');
                document.getElementById(o.dataset.show).hidden = o !== b;
            });
        });
    });

    var all = document.querySelector('[data-all]');
    if (all) {
        all.addEventListener('click', function () {
            all.parentNode.querySelectorAll('.kn-pa-town[hidden]').forEach(function (t) { t.hidden = false; });
            all.remove();
        });
    }

    var drawer = document.getElementById('etape');
    document.querySelectorAll('[data-step]').forEach(function (row) {
        row.addEventListener('click', function () {
            drawer.replaceChildren(document.getElementById(row.dataset.step).content.cloneNode(true));
            drawer.showModal();
        });
    });
    drawer.addEventListener('click', function (ev) {
        if (ev.target === drawer || ev.target.closest('[data-close]')) { drawer.close(); }
    });
})();
