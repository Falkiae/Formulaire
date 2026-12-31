<?php
/**
 * Rythme d'un rendez-vous récurrent ou d'un abonnement (création et
 * modification) : fréquence, jour, première date, arrivée, technicien.
 *
 * @var array<string,mixed> $sr      valeurs : freq?, every_n, every_unit, month_mode,
 *                                   first_date, arrival_time, technician_id, end_mode, count, end_date
 * @var list<array<string,mixed>> $srTechs  id et name, ou first_name et last_name
 * @var array<string,string> $srErrors
 * @var string|null $srFirstLabel
 * @var array<string,mixed>|null $srSub  abonnement : arrival_from, arrival_to, cars, addresses, address_id, passages (null = pas demandé)
 * @var callable $e
 */
$srSub ??= null;
$srN = (int) ($sr['every_n'] ?? 1);
$srUnit = ($sr['every_unit'] ?? 'month') === 'week' ? 'week' : 'month';
$srFreq = (string) ($sr['freq'] ?? '');
if (!in_array($srFreq, ['w1', 'w2', 'w3', 'm1', 'other'], true)) {
    $srFreq = match (true) {
        $srUnit === 'week' && $srN >= 1 && $srN <= 3 => 'w' . $srN,
        $srUnit === 'month' && $srN === 1 => 'm1',
        default => 'other',
    };
}
$srEnd = in_array($sr['end_mode'] ?? '', ['date', 'endless'], true) ? $sr['end_mode'] : 'count';
$srErr = static function (string $k) use ($srErrors, $e): string {
    $m = $srErrors['series.' . $k] ?? $srErrors[$k] ?? null;

    return $m !== null ? '<p class="kn-field-error">' . $e($m) . '</p>' : '';
};
$srName = static fn (array $t): string => (string) ($t['name'] ?? trim(($t['first_name'] ?? '') . ' ' . ($t['last_name'] ?? '')));
$srMonthly = ($srFreq === 'm1' || ($srFreq === 'other' && $srUnit === 'month'));
$srWeekday = static fn (string $ymd): int => ($d = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd)) !== false ? (int) $d->format('N') : 0;
$srDay = $srWeekday((string) ($sr['first_date'] ?? ''));
?>
<div class="kn-rh" data-kn-rhythm data-today="<?= $e(\Keepnew\Support\Clock::format(\Keepnew\Support\Clock::nowUtc(), 'Y-m-d')) ?>">
    <div class="kn-rh-f">
        <span class="kn-rh-l" id="rh-freq">Fréquence</span>
        <div class="kn-rh-seg" role="radiogroup" aria-labelledby="rh-freq">
            <?php foreach (['w1' => '1 semaine', 'w2' => '2 semaines', 'w3' => '3 semaines', 'm1' => '1 mois', 'other' => 'Autre'] as $k => $label): ?>
                <label><input type="radio" name="freq" value="<?= $k ?>"<?= $srFreq === $k ? ' checked' : '' ?>><span><?= $label ?></span></label>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="kn-rh-other" data-rh-other<?= $srFreq !== 'other' ? ' hidden' : '' ?>>
        <label for="rh-n"><b>Un <?= $srSub !== null ? 'passage' : 'rendez-vous' ?></b> tous les</label>
        <input type="number" id="rh-n" name="every_n" min="1" max="52" value="<?= max(1, $srN) ?>">
        <select name="every_unit" aria-label="Semaines ou mois">
            <option value="week"<?= $srUnit === 'week' ? ' selected' : '' ?>>semaines</option>
            <option value="month"<?= $srUnit === 'month' ? ' selected' : '' ?>>mois</option>
        </select>
    </div>
    <?= $srErr('every_n') . $srErr('rhythm') ?>
    <div class="kn-rh-f" data-rh-monthly<?= $srMonthly ? '' : ' hidden' ?>>
        <label class="kn-rh-l" for="rh-day">Dans le mois</label>
        <select id="rh-day" name="month_mode">
            <option value="nth"<?= ($sr['month_mode'] ?? 'nth') !== 'day' ? ' selected' : '' ?>>le même jour de semaine</option>
            <option value="day"<?= ($sr['month_mode'] ?? '') === 'day' ? ' selected' : '' ?>>la même date du mois</option>
        </select>
    </div>
    <div class="kn-rh-f" data-rh-days<?= $srMonthly && ($sr['month_mode'] ?? '') === 'day' ? ' hidden' : '' ?>>
        <span class="kn-rh-l" id="rh-days">Jour</span>
        <div class="kn-rh-days" role="group" aria-labelledby="rh-days">
            <?php foreach (['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'] as $i => $day): ?>
                <button type="button" data-day="<?= $i + 1 ?>" aria-label="<?= $day ?>" aria-pressed="<?= $srDay === $i + 1 ? 'true' : 'false' ?>"><?= mb_substr($day, 0, 3) ?></button>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="kn-rh-row<?= $srSub === null ? ' kn-rh-row3' : '' ?>">
        <div class="kn-rh-f">
            <label class="kn-rh-l" for="rh-first"><?= $e($srFirstLabel ?? 'Premier rendez-vous') ?></label>
            <input type="date" id="rh-first" name="first_date" value="<?= $e((string) ($sr['first_date'] ?? '')) ?>">
            <?= $srErr('first_date') ?>
        </div>
        <?php if ($srSub === null): ?>
            <div class="kn-rh-f">
                <label class="kn-rh-l" for="rh-time">Arrivée à</label>
                <input type="time" id="rh-time" name="arrival_time" step="900" value="<?= $e(substr((string) ($sr['arrival_time'] ?? '09:00'), 0, 5)) ?>">
                <?= $srErr('arrival_time') ?>
            </div>
        <?php else: ?>
            <div class="kn-rh-f">
                <span class="kn-rh-l">Arrivée entre</span>
                <div class="kn-rh-window">
                    <input type="time" name="arrival_from" step="900" value="<?= $e((string) $srSub['arrival_from']) ?>" aria-label="Arrivée à partir de">
                    <span>et</span>
                    <input type="time" name="arrival_to" step="900" value="<?= $e((string) $srSub['arrival_to']) ?>" aria-label="Arrivée au plus tard à">
                </div>
            </div>
        <?php endif; ?>
        <div class="kn-rh-f">
            <label class="kn-rh-l" for="rh-tech">Technicien</label>
            <select id="rh-tech" name="technician_id">
                <option value="0">Le premier libre</option>
                <?php foreach ($srTechs as $t): ?>
                    <option value="<?= (int) $t['id'] ?>"<?= (int) ($sr['technician_id'] ?? 0) === (int) $t['id'] ? ' selected' : '' ?>><?= $e($srName($t)) ?></option>
                <?php endforeach; ?>
            </select>
            <?= $srErr('technician_id') ?>
        </div>
        <?php if ($srSub !== null): ?>
            <div class="kn-rh-f">
                <label class="kn-rh-l" for="rh-cars">Voitures par passage</label>
                <input type="number" id="rh-cars" name="cars_per_passage" min="1" max="50" value="<?= max(1, (int) $srSub['cars']) ?>">
                <?= $srErr('cars_per_passage') ?>
            </div>
            <?php if ($srSub['passages'] !== null || count($srSub['addresses']) > 1): ?>
                <div class="kn-rh-f">
                    <label class="kn-rh-l" for="rh-address">Adresse des passages</label>
                    <select id="rh-address" name="address_id">
                        <?php foreach ($srSub['addresses'] as $a): ?>
                            <option value="<?= (int) $a['id'] ?>"<?= (int) $srSub['address_id'] === (int) $a['id'] ? ' selected' : '' ?>><?= $e($a['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= $srErr('address_id') ?>
                </div>
            <?php endif; ?>
            <?php if ($srSub['passages'] !== null): ?>
                <div class="kn-rh-f">
                    <label class="kn-rh-l" for="rh-passages">Nombre de passages</label>
                    <input type="number" id="rh-passages" name="passages" min="1" max="200" value="<?= $e((string) $srSub['passages']) ?>" placeholder="Auto">
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php if ($srSub === null): ?>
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
    <?php endif; ?>
    <p class="kn-rh-say" data-rh-say hidden><b></b><span></span></p>
</div>
