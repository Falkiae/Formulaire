<?php
/**
 * Fenêtres « Noter un congé » et « Confier à quelqu'un » du planning, remplies
 * par admin-leave.js.
 *
 * @var array<string, mixed> $data
 * @var callable $e
 * @var callable $offIcon
 */
?>
<dialog class="kn-plan-dialog kn-leave-dialog" id="kn-leave-dialog" aria-labelledby="kn-leave-title">
    <form method="dialog" data-kn-leave-form>
        <h2 id="kn-leave-title">Noter un congé</h2>
        <label class="kn-leave-field"><span>Qui</span>
            <select name="technician_id" required>
                <option value="">À choisir</option>
                <?php foreach ($data['technicians'] as $t): ?>
                    <option value="<?= (int) $t['id'] ?>"><?= $e(trim($t['first_name'] . ' ' . $t['last_name'])) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="kn-leave-row">
            <label class="kn-leave-field"><span>Du</span><input type="date" name="from" required></label>
            <label class="kn-leave-field"><span>Au (inclus)</span><input type="date" name="to" required></label>
        </div>
        <label class="kn-leave-field"><span>Motif (vu par le bureau seulement)</span><input type="text" name="reason" maxlength="190" placeholder="Vacances, formation, maladie…"></label>
        <div class="kn-leave-hits" aria-live="polite" hidden>
            <b></b>
            <ul></ul>
            <p></p>
        </div>
        <p class="kn-plan-dialog-error" role="alert" hidden></p>
        <div class="kn-plan-dialog-actions">
            <button type="button" class="kn-btn kn-btn-ghost" data-kn-close>Annuler</button>
            <button type="submit" class="kn-btn kn-btn-primary">Enregistrer le congé</button>
        </div>
    </form>
</dialog>

<dialog class="kn-plan-dialog kn-leave-dialog" id="kn-entrust-dialog" aria-labelledby="kn-entrust-title">
    <form method="dialog">
        <h2 id="kn-entrust-title">Confier à quelqu'un</h2>
        <p class="kn-entrust-who"><b></b><span></span></p>
        <b class="kn-entrust-day"></b>
        <div class="kn-entrust-slots" role="group" aria-label="Heures possibles"></div>
        <div class="kn-entrust-absent"></div>
        <p class="kn-plan-dialog-note"></p>
        <p class="kn-plan-dialog-error" role="alert" hidden></p>
        <div class="kn-plan-dialog-actions">
            <a class="kn-entrust-other" href="#">Choisir un autre jour</a>
            <button type="button" class="kn-btn kn-btn-ghost" data-kn-close>Annuler</button>
            <button type="submit" class="kn-btn kn-btn-primary" disabled>Confier</button>
        </div>
    </form>
</dialog>
