/* Keepnew — Réglages → Lancement. */
(function () {
    'use strict';
    var main = document.querySelector('.kn-la');
    if (!main) { return; }
    var post = function (url, data) {
        return fetch(url, {
            method: 'POST', credentials: 'same-origin', body: new URLSearchParams(data || {}),
            headers: { 'X-CSRF-Token': main.dataset.csrf, 'X-Requested-With': 'fetch' }
        }).then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); });
    };

    // Fenêtres : liste et confirmation.
    document.querySelectorAll('[data-open]').forEach(function (b) {
        b.addEventListener('click', function () { var d = document.getElementById(b.dataset.open); if (d) { d.showModal(); } });
    });
    document.querySelectorAll('dialog').forEach(function (d) {
        d.addEventListener('click', function (ev) { if (ev.target === d || ev.target.closest('[data-close]')) { d.close(); } });
    });

    // Cocher ou décocher : enregistré aussitôt, le nombre suit.
    var show = function (n) {
        document.querySelectorAll('[data-nb]').forEach(function (el) { el.textContent = n.toLocaleString('fr-BE'); });
        document.querySelectorAll('[data-word]').forEach(function (el) { el.textContent = n > 1 ? 'clients' : 'client'; });
        var send = document.querySelector('[data-send]');
        if (send && !document.querySelector('.kn-alert-warning')) { send.disabled = n === 0; }
    };
    document.querySelectorAll('.kn-la-person input').forEach(function (box) {
        box.addEventListener('change', function () {
            var keep = box.checked;
            box.disabled = true;
            post('/admin/lancement/bienvenue/choix', { client: box.value, garder: keep ? '1' : '0' })
                .then(function (r) { box.checked = r.garde; show(r.nombre); })
                .catch(function () { box.checked = !keep; window.alert('Choix non enregistré : vérifiez la connexion, puis réessayez.'); })
                .then(function () { box.disabled = false; box.focus(); });
        });
    });

    // E-mail de test.
    var test = document.querySelector('[data-test]'), told = document.querySelector('[data-tested]');
    if (test) {
        test.addEventListener('click', function () {
            test.disabled = true;
            told.hidden = true;
            post('/admin/lancement/bienvenue/test').catch(function () {
                return { ok: false, message: 'Envoi impossible : vérifiez la connexion.' };
            }).then(function (r) {
                test.disabled = false;
                told.className = r.ok ? 'kn-la-ok' : 'kn-la-bad';
                told.textContent = (r.ok ? '✓ ' : '') + r.message;
                told.hidden = false;
            });
        });
    }
    var sending = document.querySelector('[data-sending]');
    if (sending) {
        sending.addEventListener('submit', function () {
            var b = sending.querySelector('[type=submit]');
            b.disabled = true; b.textContent = 'Envoi…';
        });
    }

    // Relance : la date de fin suit la date et le rythme choisis.
    var form = document.querySelector('[data-relance]');
    if (form && !form.querySelector('[type=submit]').disabled) {
        var out = form.querySelector('[data-end]'), left = +form.dataset.clients;
        var words = function (d) { return d.toLocaleDateString('fr-BE', { weekday: 'long', day: 'numeric', month: 'long' }); };
        var update = function () {
            var per = Math.max(+form.par_jour.min, Math.min(+form.par_jour.max, parseInt(form.par_jour.value, 10) || 0));
            if (!form.depuis.value || !form.par_jour.value) { out.textContent = ''; return; }
            var d = new Date(form.depuis.value + 'T12:00:00'), days = Math.ceil(left / per);
            while (d.getDay() === 0 || --days > 0) { d.setDate(d.getDate() + 1); if (d.getDay() === 0) { d.setDate(d.getDate() + 1); } }
            out.textContent = (left > 1 ? 'Les ' + left.toLocaleString('fr-BE') + ' clients seront relancés' : 'Le client sera relancé') + ' d\'ici au ' + words(d) + '.';
        };
        form.addEventListener('input', update);
        update();
    }
})();
