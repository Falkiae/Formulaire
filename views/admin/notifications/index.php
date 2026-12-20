<?php
/**
 * Vue : Réglages → Messages aux clients. Ce que reçoit le client, et quand,
 * rangé par moment du parcours. Un clic ouvre l'éditeur du message ;
 * l'interrupteur coupe ou réactive le message entier.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$cron = $data['cron'];
$counts = $data['counts'];
$pause = $data['pause'];
$test = $data['test'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Messages aux clients — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>

    <main class="kn-wrap kn-set kn-ml">
        <div class="kn-ml-head">
            <div>
                <h1>Messages aux clients</h1>
                <p class="kn-muted">Ce que reçoit le client, et quand. Cliquez sur un message pour modifier son texte.</p>
            </div>
            <a class="kn-btn kn-btn-ghost" href="/admin/notifications/apparence">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" aria-hidden="true"><path d="M12 3a9 9 0 1 0 0 18c1 0 1.5-.8 1.5-1.5 0-1.3-1-1.5-1-2.5S13.5 15 15 15h2a4 4 0 0 0 4-4c0-4.4-4-8-9-8zM7.5 11h.01M10 7.5h.01M14.5 7.5h.01"/></svg>
                Apparence des e-mails
            </a>
        </div>

        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['flash_error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['flash_error']) ?></p><?php endif; ?>

        <section class="kn-ml-pause<?= $test['on'] ? ' is-test' : '' ?>" id="mode-test" aria-labelledby="kn-ml-test-t">
            <div class="kn-ml-pause-txt">
                <h2 id="kn-ml-test-t"><?= $test['on'] ? 'Mode test : activé' : 'Mode test : désactivé' ?></h2>
                <?php if ($test['on']): ?>
                    <p>Aucun message ne part vers les clients. Tous les e-mails arrivent chez <strong><?= $e($test['email'] ?: 'adresse manquante') ?></strong>, avec en tête le nom du destinataire réel ; les SMS ne partent pas (notés « écartés » dans l'historique) ; rien n'est envoyé à Brevo. Les envois automatiques sont en pause.</p>
                <?php else: ?>
                    <p>Pour tester la plateforme sans rien envoyer aux clients : tous les e-mails sont redirigés vers votre adresse, aucun SMS ne part, rien vers Brevo. À désactiver à la mise en production.</p>
                <?php endif; ?>
            </div>
            <form method="post" action="/admin/notifications/envois"
                  onsubmit="return confirm(<?= $e(json_encode($test['on']
                      ? 'Désactiver le mode test ? Les messages liés à une action (confirmation, déplacement, facture…) repartiront vers les vrais clients. Les envois automatiques restent en pause.'
                      : 'Activer le mode test ? Plus aucun message ne partira vers les clients.', JSON_UNESCAPED_UNICODE)) ?>);">
                <?= $data['csrf'] ?>
                <input type="hidden" name="etat" value="<?= $test['on'] ? 'test_off' : 'test_on' ?>">
                <?php if (!$test['on']): ?>
                    <label class="kn-ml-test-mail">Adresse qui reçoit les e-mails
                        <input type="email" name="test_email" required value="<?= $e($test['email']) ?>" autocomplete="email">
                    </label>
                <?php endif; ?>
                <button type="submit" class="kn-btn <?= $test['on'] ? 'kn-btn-ghost' : 'kn-btn-primary' ?>"><?= $test['on'] ? 'Désactiver le mode test' : 'Activer le mode test' ?></button>
            </form>
        </section>
        <section class="kn-ml-pause<?= $pause['paused'] ? ' is-paused' : '' ?>" id="envois" aria-labelledby="kn-ml-pause-t">
            <div class="kn-ml-pause-txt">
                <h2 id="kn-ml-pause-t"><?= $pause['paused'] ? 'Envois aux clients : en pause' : 'Envois aux clients : actifs' ?></h2>
                <?php if ($pause['paused']): ?>
                    <p>Depuis le <?= $e((string) $pause['since']) ?>. Les rappels, relances (panier, devis, entretien, 18 mois, tapis) et les événements Brevo ne partent pas.
                        <?= $test['on']
                            ? 'Les e-mails liés à une action (réservation, devis envoyé…) partent vers l\'adresse de test (mode test).'
                            : 'Les e-mails liés à une action (réservation, devis envoyé, « M\'envoyer un test ») partent toujours.' ?></p>
                    <?php if ($pause['queued'] > 0): ?><p class="kn-ml-pause-q"><?= (int) $pause['queued'] ?> message<?= $pause['queued'] > 1 ? 's' : '' ?> en attente <?= $pause['queued'] > 1 ? 'seront écartés' : 'sera écarté' ?> à la reprise.</p><?php endif; ?>
                <?php else: ?>
                    <p>Rappels et relances partent normalement<?= $pause['since'] !== null ? ' depuis le ' . $e((string) $pause['since']) : '' ?>. Mettez en pause tant que la plateforme n'est pas en service.</p>
                    <?php $cu = $pause['catchup']; if ($cu['per_day'] > 0): ?>
                        <p class="kn-ml-pause-q">Rattrapage « entretien » en cours : <?= (int) $cu['sent'] ?> ancien<?= $cu['sent'] > 1 ? 's' : '' ?> client<?= $cu['sent'] > 1 ? 's' : '' ?> relancé<?= $cu['sent'] > 1 ? 's' : '' ?>,
                            <?= (int) $cu['remaining'] ?> restant<?= $cu['remaining'] > 1 ? 's' : '' ?> (<?= (int) $cu['per_day'] ?> par jour, du lundi au samedi de 9 h à 19 h<?= $cu['remaining'] > 0 ? ', environ ' . (int) ceil($cu['remaining'] / $cu['per_day']) . ' jour' . (ceil($cu['remaining'] / $cu['per_day']) > 1 ? 's' : '') . ' ouvrable' . (ceil($cu['remaining'] / $cu['per_day']) > 1 ? 's' : '') : '' ?>).</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <form method="post" action="/admin/notifications/envois"
                  data-confirm="<?= $e($pause['paused']
                      ? 'Réactiver les envois ? Les messages en attente sont écartés : seuls les rappels et relances à venir partiront (et le rattrapage « entretien » s\'il est coché).'
                      : 'Mettre en pause tous les rappels et relances automatiques ?') ?>"
                  onsubmit="return confirm(this.dataset.confirm);">
                <?= $data['csrf'] ?>
                <input type="hidden" name="etat" value="<?= $pause['paused'] ? 'reprise' : 'pause' ?>">
                <?php if ($pause['paused'] && $pause['catchup']['remaining'] > 0): ?>
                    <label class="kn-ml-catchup">
                        <input type="checkbox" name="rattrapage" value="1" checked>
                        <span>Relancer aussi les <strong><?= (int) $pause['catchup']['remaining'] ?> anciens clients</strong> dont l'entretien conseillé est dépassé
                            (« Entretien conseillé », un seul e-mail par client), au rythme de
                            <input type="number" name="par_jour" value="<?= \Keepnew\Notification\SendingPause::CATCHUP_DEFAULT ?>" min="<?= \Keepnew\Notification\SendingPause::CATCHUP_MIN ?>" max="<?= \Keepnew\Notification\SendingPause::CATCHUP_MAX ?>" aria-label="Clients relancés par jour"> par jour.</span>
                    </label>
                <?php endif; ?>
                <?php if ($pause['paused'] && $test['on']): ?>
                    <p class="kn-ml-catchup">Désactivez d'abord le mode test pour réactiver les envois.</p>
                <?php endif; ?>
                <button type="submit" class="kn-btn <?= $pause['paused'] ? 'kn-btn-primary' : 'kn-btn-ghost' ?>"<?= $pause['paused'] && $test['on'] ? ' disabled' : '' ?>><?= $pause['paused'] ? 'Réactiver les envois' : 'Mettre en pause' ?></button>
            </form>
            <?php if (!$pause['paused'] && $pause['catchup']['per_day'] > 0): ?>
                <form method="post" action="/admin/notifications/envois" onsubmit="return confirm('Arrêter le rattrapage ? Les anciens clients pas encore relancés ne le seront pas.');">
                    <?= $data['csrf'] ?>
                    <input type="hidden" name="etat" value="stop_rattrapage">
                    <button type="submit" class="kn-btn kn-btn-ghost">Arrêter le rattrapage</button>
                </form>
            <?php endif; ?>
        </section>

        <?php if ($cron['last'] === null || $cron['minutes'] > 15 || ($cron['late'] > 0 && !$pause['paused'])): ?>
            <div class="kn-alert kn-alert-error" role="alert">
                <strong>La tâche planifiée ne tourne pas<?= $cron['last'] !== null ? ' depuis le ' . $e($cron['last']) : '' ?>.</strong>
                Les messages différés (rappels, rendez-vous déplacé depuis le planning, demande d'avis, relances) ne partent pas<?= $cron['late'] > 0 ? ' : ' . (int) $cron['late'] . ' message' . ($cron['late'] > 1 ? 's' : '') . ' en retard' : '' ?>.
                Vérifiez le cron chez OVH (toutes les minutes) ou le service qui appelle l'adresse /cron/….
            </div>
        <?php endif; ?>
        <p class="kn-alert kn-alert-ok" role="status" id="kn-ml-live" hidden></p>

        <div class="kn-ml-tools">
            <label class="kn-ml-search">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <span class="kn-visually-hidden">Rechercher un message</span>
                <input type="search" id="kn-ml-q" placeholder="Rechercher un message (facture, rappel, tapis…)" autocomplete="off">
            </label>
            <div class="kn-ml-chips" role="group" aria-label="Filtrer">
                <button type="button" class="kn-ml-chip" data-filter="all" aria-pressed="true">Tous · <?= (int) $counts['all'] ?></button>
                <button type="button" class="kn-ml-chip" data-filter="sms" aria-pressed="false">Avec SMS · <?= (int) $counts['sms'] ?></button>
                <button type="button" class="kn-ml-chip" data-filter="off" aria-pressed="false">Désactivés · <span data-off-count><?= (int) $counts['off'] ?></span></button>
            </div>
        </div>

        <?php foreach ($data['groups'] as $name => $group): ?>
            <details class="kn-ml-grp" <?= $group['open'] ? 'open' : '' ?> data-default-open="<?= $group['open'] ? '1' : '0' ?>">
                <summary>
                    <b><?= $e($name) ?></b>
                    <span class="kn-ml-sum"><?= $e($group['summary']) ?><?= $group['summary'] !== '' ? ' · ' : '' ?><?= count($group['rows']) ?> message<?= count($group['rows']) > 1 ? 's' : '' ?></span>
                    <span class="kn-ml-chev" aria-hidden="true">›</span>
                </summary>
                <?php foreach ($group['rows'] as $row): ?>
                    <div class="kn-ml-row<?= $row['active'] ? '' : ' is-off' ?>" data-sms="<?= $row['has_sms'] ? '1' : '0' ?>" data-off="<?= $row['active'] ? '0' : '1' ?>"
                         data-search="<?= $e(mb_strtolower($row['label'] . ' ' . $row['when'] . ' ' . $name . ' ' . $group['summary'])) ?>">
                        <a class="kn-ml-link" href="/admin/notifications/<?= (int) $row['id'] ?>">
                            <span class="kn-ml-t"><b><?= $e($row['label']) ?></b><span><?= $e($row['when']) ?></span></span>
                            <span class="kn-ml-ch">
                                <?php foreach ($row['channels'] as $ch): ?>
                                    <span class="kn-chan <?= $ch['on'] && $row['active'] ? 'is-on' : 'is-off' ?>"><?= $ch['on'] && $row['active'] ? '✓ ' : '' ?><?= $ch['channel'] === 'sms' ? 'SMS' : 'E-mail' ?></span>
                                <?php endforeach; ?>
                            </span>
                            <span class="kn-ml-mod" data-status><?= $e($row['status']) ?></span>
                        </a>
                        <form method="post" action="/admin/notifications/<?= (int) $row['id'] ?>/actif" class="kn-ml-toggle">
                            <?= $data['csrf'] ?>
                            <input type="hidden" name="actif" value="<?= $row['active'] ? '0' : '1' ?>">
                            <button type="submit" class="kn-switch" role="switch" aria-checked="<?= $row['active'] ? 'true' : 'false' ?>"
                                    aria-label="Envoyer « <?= $e($row['label']) ?> »"><i></i></button>
                        </form>
                        <a class="kn-ml-chev" href="/admin/notifications/<?= (int) $row['id'] ?>" aria-hidden="true" tabindex="-1">›</a>
                    </div>
                <?php endforeach; ?>
            </details>
        <?php endforeach; ?>
        <p class="kn-muted" id="kn-ml-none" hidden>Aucun message ne correspond.</p>
    </main>
    <script>
    (function () {
        var q = document.getElementById('kn-ml-q');
        var chips = document.querySelectorAll('.kn-ml-chip');
        var filter = 'all';
        function apply() {
            var term = q.value.trim().toLowerCase();
            var any = false;
            document.querySelectorAll('.kn-ml-grp').forEach(function (g) {
                var shown = 0;
                g.querySelectorAll('.kn-ml-row').forEach(function (r) {
                    var ok = (term === '' || r.dataset.search.indexOf(term) >= 0)
                        && (filter === 'all' || (filter === 'sms' && r.dataset.sms === '1') || (filter === 'off' && r.dataset.off === '1'));
                    r.hidden = !ok;
                    if (ok) shown++;
                });
                g.hidden = shown === 0;
                if (term !== '' || filter !== 'all') { g.open = shown > 0; } else { g.open = g.dataset.defaultOpen === '1' || g.dataset.userOpen === '1'; }
                any = any || shown > 0;
            });
            document.getElementById('kn-ml-none').hidden = any;
        }
        document.querySelectorAll('.kn-ml-grp > summary').forEach(function (s) {
            s.addEventListener('click', function () { var g = s.parentNode; setTimeout(function () { g.dataset.userOpen = g.open ? '1' : '0'; }, 0); });
        });
        q.addEventListener('input', apply);
        chips.forEach(function (c) {
            c.addEventListener('click', function () {
                filter = c.dataset.filter;
                chips.forEach(function (o) { o.setAttribute('aria-pressed', o === c ? 'true' : 'false'); });
                apply();
            });
        });

        // Interrupteur : enregistré tout de suite, sans recharger la page.
        var live = document.getElementById('kn-ml-live');
        var offCount = document.querySelector('[data-off-count]');
        document.querySelectorAll('.kn-ml-toggle').forEach(function (form) {
            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                var btn = form.querySelector('button');
                var input = form.querySelector('input[name=actif]');
                var row = form.closest('.kn-ml-row');
                btn.disabled = true;
                fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'fetch' } })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        btn.disabled = false;
                        if (!res.ok) { live.textContent = res.message || 'Erreur.'; live.hidden = false; return; }
                        btn.setAttribute('aria-checked', res.active ? 'true' : 'false');
                        input.value = res.active ? '0' : '1';
                        row.classList.toggle('is-off', !res.active);
                        row.dataset.off = res.active ? '0' : '1';
                        row.querySelectorAll('.kn-chan').forEach(function (c) {
                            var name = c.textContent.replace('✓ ', '');
                            c.className = 'kn-chan ' + (res.active ? 'is-on' : 'is-off');
                            c.textContent = (res.active ? '✓ ' : '') + name;
                        });
                        row.querySelector('[data-status]').textContent = res.active ? 'Activé aujourd\'hui' : 'Désactivé aujourd\'hui';
                        offCount.textContent = document.querySelectorAll('.kn-ml-row[data-off="1"]').length;
                        live.textContent = res.message; live.hidden = false;
                    })
                    .catch(function () { btn.disabled = false; form.submit(); });
            });
        });
    })();
    </script>
</body>
</html>
