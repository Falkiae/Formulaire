<?php
/**
 * Vue : Tapis → Tournées (liste, charge, validation) et présence à l'atelier.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugTourService as RT;

$_rugTitle = 'Tournées tapis';
include __DIR__ . '/_top.php';
if (!empty($data['missing'])) {
    echo '<p class="kn-alert kn-alert-warning">Importez d\'abord la migration <b>023_tapis_demandes.sql</b>.</p>';
    include __DIR__ . '/_bottom.php';

    return;
}
$st = static fn (array $t): array => match ($t['status']) {
    'open' => ['Ouverte à la réservation', 'kn-st-plan'],
    'closed' => ((int) $t['pickups'] + (int) $t['returns']) > 0 ? ['À valider', 'kn-st-todo'] : ['Fermée', 'kn-st-off'],
    'validated' => ['Validée · SMS envoyés', 'kn-st-live'],
    default => ['Terminée', 'kn-st-done'],
};
$hm = static fn (string $t): string => str_replace(':', 'h', substr($t, 0, 5));
?>
    <header class="kn-jl-head">
        <div>
            <h1>Tournées tapis</h1>
            <p class="kn-cl-sub">Les tournées se créent seules d'après les réglages et ferment à la réservation 2 jours avant. Validez-les pour envoyer l'heure de passage par SMS. Quand vous changez les réglages, les tournées encore vides disparaissent d'elles-mêmes ; cochez les autres pour les supprimer.</p>
        </div>
        <?php if (!empty($data['can_edit'])): ?>
            <details class="kn-ab-pop">
                <summary class="kn-btn kn-btn-ghost">+ Tournée exceptionnelle</summary>
                <form method="post" action="/admin/tapis/tournees/extra" class="kn-ab-popbox">
                    <?= $data['csrf'] ?>
                    <p class="kn-ab-pophead">Tournée exceptionnelle</p>
                    <label class="kn-field"><span>Date</span><input type="date" name="date" min="<?= $e($data['today']) ?>" required></label>
                    <div class="kn-rug-row">
                        <label class="kn-field"><span>De</span><input type="time" name="from" value="09:00" required></label>
                        <label class="kn-field"><span>À</span><input type="time" name="to" value="12:30" required></label>
                    </div>
                    <label class="kn-field"><span>Technicien</span>
                        <select name="technician_id"><option value="">À choisir</option>
                            <?php foreach ($data['technicians'] as $t): ?><option value="<?= (int) $t['id'] ?>"><?= $e($t['name']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Ajouter</button>
                </form>
            </details>
        <?php endif; ?>
    </header>

    <?php include __DIR__ . '/_site_status.php'; ?>
    <?php $canDel = !empty($data['can_edit']); ?>
    <form method="post" action="/admin/tapis/tournees/supprimer" id="kn-rug-tours-form" data-kn-tours-form>
        <?= $data['csrf'] ?>
    </form>
    <?php if ($canDel): ?>
        <div class="kn-rug-bulk" data-kn-tours-bulk hidden>
            <span data-kn-tours-count></span>
            <button type="submit" form="kn-rug-tours-form" class="kn-btn kn-btn-danger kn-btn-sm" data-kn-tours-del>Supprimer</button>
        </div>
    <?php endif; ?>
    <div class="kn-jl-table kn-rug-tours<?= $canDel ? ' has-check' : '' ?>" role="table" aria-label="Tournées">
        <div class="kn-jl-th" role="row">
            <?php if ($canDel): ?><span role="columnheader"><span class="kn-visually-hidden">Sélection</span></span><?php endif; ?>
            <span role="columnheader">Tournée</span><span role="columnheader">Arrêts</span><span role="columnheader">Charge</span><span role="columnheader">Technicien</span><span role="columnheader">État</span>
        </div>
        <?php if ($data['tours'] === []): ?>
            <p class="kn-jl-empty">Aucune tournée. Réglez les jours de tournée dans Tapis → Réglages.</p>
        <?php endif; ?>
        <?php foreach ($data['tours'] as $t):
            [$label, $cls] = $st($t);
            $s = $t['summary'];
            $pct = $s !== null && $t['window'] > 0 ? min(100, (int) round($s['minutes'] / $t['window'] * 100)) : 0;
            $past = $t['tour_date'] < $data['today'];
        ?>
            <?php $clients = (int) $t['pickups'] + (int) $t['returns']; ?>
            <div class="kn-rug-tour-row<?= $past ? ' is-past' : '' ?>" role="row">
                <?php if ($canDel): ?>
                    <span role="cell" class="kn-rug-tour-check">
                        <?php if (!empty($t['deletable'])): ?>
                            <input type="checkbox" name="tour[]" value="<?= (int) $t['id'] ?>" form="kn-rug-tours-form" data-clients="<?= $clients ?>" data-sms="<?= $t['status'] === 'validated' ? 1 : 0 ?>" aria-label="Sélectionner la tournée du <?= $e(RT::dayLabel((string) $t['tour_date'])) ?>">
                        <?php endif; ?>
                    </span>
                <?php endif; ?>
                <span role="cell"><a class="kn-rug-tour-link" href="/admin/tapis/tournee/<?= (int) $t['id'] ?>"><b><?= $e(RT::dayLabel((string) $t['tour_date'])) ?></b></a><br><small class="kn-muted"><?= $e($hm((string) $t['window_from']) . ' – ' . $hm((string) $t['window_to'])) ?><?= (int) $t['is_extra'] ? ' · exceptionnelle' : '' ?></small><?php if (!empty($t['off_rules'])): ?><br><small class="kn-rug-off">Plus dans les réglages</small><?php endif; ?></span>
                <span role="cell"><?= (int) $t['pickups'] ?> enlèvement<?= (int) $t['pickups'] > 1 ? 's' : '' ?><br><small class="kn-muted"><?= (int) $t['returns'] ?> retour<?= (int) $t['returns'] > 1 ? 's' : '' ?></small></span>
                <span role="cell">
                    <?php if ($s !== null): ?>
                        <span class="kn-rug-bar<?= $pct >= 100 ? ' is-full' : '' ?>" aria-hidden="true"><i style="width: <?= $pct ?>%"></i></span>
                        <small><?= (int) $s['minutes'] ?> / <?= (int) $t['window'] ?> min · <?= $e(str_replace('.', ',', (string) $s['km'])) ?> km</small>
                    <?php else: ?><small class="kn-muted">Vide</small><?php endif; ?>
                </span>
                <span role="cell"><?= $t['tech_name'] ? $e(trim((string) $t['tech_name'])) : '<em class="kn-muted">À choisir</em>' ?></span>
                <span role="cell"><span class="kn-st <?= $cls ?>"><?= $e($label) ?></span></span>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if ($canDel): ?>
    <script>
    (function () {
        var form = document.querySelector('[data-kn-tours-form]');
        var bar = document.querySelector('[data-kn-tours-bulk]');
        if (!form || !bar) return;
        var boxes = document.querySelectorAll('input[name="tour[]"][form="kn-rug-tours-form"]');
        function sel() { return Array.prototype.filter.call(boxes, function (b) { return b.checked; }); }
        function upd() {
            var s = sel(), n = s.length;
            bar.hidden = n === 0;
            bar.querySelector('[data-kn-tours-count]').textContent = n + (n > 1 ? ' tournées sélectionnées' : ' tournée sélectionnée');
        }
        Array.prototype.forEach.call(boxes, function (b) { b.addEventListener('change', upd); });
        form.addEventListener('submit', function (ev) {
            var s = sel(), clients = 0, sms = 0;
            s.forEach(function (b) { clients += +b.dataset.clients; if (+b.dataset.sms && +b.dataset.clients) sms++; });
            var msg = 'Supprimer ' + (s.length > 1 ? 'ces ' + s.length + ' tournées' : 'cette tournée') + ' ?';
            if (clients > 0) msg += '\n\n' + clients + ' client' + (clients > 1 ? 's passeront' : ' passera') + ' dans « à rappeler » : il faudra leur proposer un autre passage.';
            if (sms > 0) msg += '\nAttention : certains ont déjà reçu leur heure de passage par SMS.';
            if (!confirm(msg)) ev.preventDefault();
        });
    })();
    </script>
    <?php endif; ?>

    <section class="kn-cf-card kn-rug-presence" id="atelier">
        <h2>Présence à l'atelier</h2>
        <p class="kn-muted">Créneaux de dépôt et de retrait des 3 prochaines semaines. Un créneau n'est proposé aux clients que si un technicien a un horaire « atelier » qui le couvre en entier (Équipe → horaires).</p>
        <?php if ($data['presence'] === []): ?>
            <p class="kn-jl-empty">Aucun créneau atelier. Réglez-les dans Tapis → Réglages.</p>
        <?php else: ?>
            <ul class="kn-rug-presence-list">
                <?php foreach ($data['presence'] as $p):
                    $names = array_map(static fn (array $w): string => (string) $w['name'], $p['who']);
                    $warn = !$p['closed'] && $names === [];
                ?>
                    <li class="<?= $warn ? ($p['expected'] > 0 ? 'is-alert' : 'is-warn') : '' ?><?= $p['closed'] ? ' is-off' : '' ?>">
                        <span class="kn-rug-presence-when"><b><?= $e($p['label']) ?></b> · <?= $p['kind'] === 'pickup' ? 'retraits' : 'dépôts' ?></span>
                        <span><?= (int) $p['expected'] ?> client<?= (int) $p['expected'] > 1 ? 's' : '' ?> attendu<?= (int) $p['expected'] > 1 ? 's' : '' ?></span>
                        <span>
                            <?php if ($p['closed']): ?>Fermé
                            <?php elseif ($names !== []): ?>✓ <?= $e(implode(', ', $names)) ?>
                            <?php elseif ($p['partial'] !== []): ?>Personne sur tout le créneau (<?= $e(implode(', ', $p['partial'])) ?> en partie) : créneau masqué aux clients
                            <?php else: ?>Personne à l'atelier : créneau masqué aux clients<?php endif; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php include __DIR__ . '/_bottom.php'; ?>
