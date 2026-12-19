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
            <p class="kn-cl-sub">Les tournées se créent seules d'après les réglages et ferment à la réservation 2 jours avant. Validez-les pour envoyer l'heure de passage par SMS.</p>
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

    <div class="kn-jl-table kn-rug-tours" role="table" aria-label="Tournées">
        <div class="kn-jl-th" role="row">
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
            <a class="kn-rug-tour-row<?= $past ? ' is-past' : '' ?>" role="row" href="/admin/tapis/tournee/<?= (int) $t['id'] ?>">
                <span role="cell"><b><?= $e(RT::dayLabel((string) $t['tour_date'])) ?></b><br><small class="kn-muted"><?= $e($hm((string) $t['window_from']) . ' – ' . $hm((string) $t['window_to'])) ?><?= (int) $t['is_extra'] ? ' · exceptionnelle' : '' ?></small></span>
                <span role="cell"><?= (int) $t['pickups'] ?> enlèvement<?= (int) $t['pickups'] > 1 ? 's' : '' ?><br><small class="kn-muted"><?= (int) $t['returns'] ?> retour<?= (int) $t['returns'] > 1 ? 's' : '' ?></small></span>
                <span role="cell">
                    <?php if ($s !== null): ?>
                        <span class="kn-rug-bar<?= $pct >= 100 ? ' is-full' : '' ?>" aria-hidden="true"><i style="width: <?= $pct ?>%"></i></span>
                        <small><?= (int) $s['minutes'] ?> / <?= (int) $t['window'] ?> min · <?= $e(str_replace('.', ',', (string) $s['km'])) ?> km</small>
                    <?php else: ?><small class="kn-muted">Vide</small><?php endif; ?>
                </span>
                <span role="cell"><?= $t['tech_name'] ? $e(trim((string) $t['tech_name'])) : '<em class="kn-muted">À choisir</em>' ?></span>
                <span role="cell"><span class="kn-st <?= $cls ?>"><?= $e($label) ?></span></span>
            </a>
        <?php endforeach; ?>
    </div>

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
