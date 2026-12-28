<?php
/**
 * Rythme d'un rendez-vous récurrent (création et modification).
 *
 * @var array<string,mixed> $sr      valeurs : freq?, every_n, every_unit, month_mode,
 *                                   first_date, arrival_time, technician_id, end_mode, count, end_date
 * @var list<array<string,mixed>> $srTechs
 * @var array<string,string> $srErrors
 * @var callable $e
 */
$srN = (int) ($sr['every_n'] ?? 1);
$srUnit = ($sr['every_unit'] ?? 'month') === 'week' ? 'week' : 'month';
$srFreq = (string) ($sr['freq'] ?? '');
if (!in_array($srFreq, ['w1', 'w2', 'm1', 'other'], true)) {
    $srFreq = match (true) {
        $srUnit === 'week' && $srN === 1 => 'w1',
        $srUnit === 'week' && $srN === 2 => 'w2',
        $srUnit === 'month' && $srN === 1 => 'm1',
        default => 'other',
    };
}
$srEnd = in_array($sr['end_mode'] ?? '', ['date', 'endless'], true) ? $sr['end_mode'] : 'count';
$srErr = static fn (string $k): string => isset($srErrors['series.' . $k]) ? '<p class="kn-field-error">' . $e($srErrors['series.' . $k]) . '</p>' : '';
?>
<div class="kn-rh" data-kn-rhythm>
    <div class="kn-rh-f">
        <span class="kn-rh-l" id="rh-freq">Fréquence</span>
        <div class="kn-rh-seg" role="radiogroup" aria-labelledby="rh-freq">
            <?php foreach (['w1' => 'Chaque semaine', 'w2' => '2 semaines', 'm1' => 'Chaque mois', 'other' => 'Autre rythme'] as $k => $label): ?>
                <label><input type="radio" name="freq" value="<?= $k ?>"<?= $srFreq === $k ? ' checked' : '' ?>><span><?= $label ?></span></label>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="kn-rh-row">
        <div class="kn-rh-f" data-rh-other<?= $srFreq !== 'other' ? ' hidden' : '' ?>>
            <label class="kn-rh-l" for="rh-n">Tous les</label>
            <div class="kn-rh-every">
                <input type="number" id="rh-n" name="every_n" min="1" max="52" value="<?= max(1, $srN) ?>">
                <select name="every_unit" aria-label="Semaines ou mois">
                    <option value="week"<?= $srUnit === 'week' ? ' selected' : '' ?>>semaines</option>
                    <option value="month"<?= $srUnit === 'month' ? ' selected' : '' ?>>mois</option>
                </select>
            </div>
        </div>
        <div class="kn-rh-f" data-rh-monthly>
            <label class="kn-rh-l" for="rh-day">Quel jour</label>
            <select id="rh-day" name="month_mode">
                <option value="nth"<?= ($sr['month_mode'] ?? 'nth') !== 'day' ? ' selected' : '' ?>>le même jour de semaine</option>
                <option value="day"<?= ($sr['month_mode'] ?? '') === 'day' ? ' selected' : '' ?>>la même date du mois</option>
            </select>
        </div>
    </div>
    <?= $srErr('every_n') ?>
    <div class="kn-rh-row kn-rh-row3">
        <div class="kn-rh-f">
            <label class="kn-rh-l" for="rh-first"><?= $e($srFirstLabel ?? 'Premier rendez-vous') ?></label>
            <input type="date" id="rh-first" name="first_date" value="<?= $e((string) ($sr['first_date'] ?? '')) ?>">
            <?= $srErr('first_date') ?>
        </div>
        <div class="kn-rh-f">
            <label class="kn-rh-l" for="rh-time">Arrivée à</label>
            <input type="time" id="rh-time" name="arrival_time" step="900" value="<?= $e(substr((string) ($sr['arrival_time'] ?? '09:00'), 0, 5)) ?>">
            <?= $srErr('arrival_time') ?>
        </div>
        <div class="kn-rh-f">
            <label class="kn-rh-l" for="rh-tech">Technicien</label>
            <select id="rh-tech" name="technician_id">
                <option value="0">Le premier libre</option>
                <?php foreach ($srTechs as $t): ?>
                    <option value="<?= (int) $t['id'] ?>"<?= (int) ($sr['technician_id'] ?? 0) === (int) $t['id'] ? ' selected' : '' ?>><?= $e(trim($t['first_name'] . ' ' . $t['last_name'])) ?></option>
                <?php endforeach; ?>
            </select>
            <?= $srErr('technician_id') ?>
        </div>
    </div>
    <div class="kn-rh-f">
        <span class="kn-rh-l" id="rh-end">Jusqu'à quand ?</span>
        <div class="kn-rh-seg" role="radiogroup" aria-labelledby="rh-end">
            <?php foreach (['count' => 'Nombre de rendez-vous', 'date' => 'Jusqu\'à une date', 'endless' => 'Sans fin'] as $k => $label): ?>
                <label><input type="radio" name="end_mode" value="<?= $k ?>"<?= $srEnd === $k ? ' checked' : '' ?>><span><?= $label ?></span></label>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="kn-rh-endrow">
        <label data-rh-end="count"<?= $srEnd !== 'count' ? ' hidden' : '' ?>><input type="number" name="count" min="1" max="60" value="<?= (int) ($sr['count'] ?? 6) ?: 6 ?>" aria-label="Nombre de rendez-vous"> rendez-vous</label>
        <label data-rh-end="date"<?= $srEnd !== 'date' ? ' hidden' : '' ?>>jusqu'au <input type="date" name="end_date" value="<?= $e((string) ($sr['end_date'] ?? '')) ?>"></label>
        <p class="kn-muted" data-rh-end="endless"<?= $srEnd !== 'endless' ? ' hidden' : '' ?>>Les 6 prochains mois sont toujours remplis. Vous arrêtez la série quand vous voulez.</p>
    </div>
    <?= $srErr('count') . $srErr('end_date') ?>
</div>
