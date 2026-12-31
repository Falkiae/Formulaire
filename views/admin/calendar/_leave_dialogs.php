<?php
/**
 * Fenêtres « Bloquer du temps » (un créneau ou un congé), « Créneau bloqué »
 * et « Confier à quelqu'un » du planning, remplies par admin-leave.js. Sans la
 * migration 046, la première ne note que les congés.
 *
 * @var array<string, mixed> $data
 * @var callable $e
 * @var callable $offIcon
 */
use Keepnew\Support\TechColor;
use Keepnew\Technician\TimeBlocks;

$btOn = !empty($data['blocks_on']);
$btDays = [1 => ['Lun', 'lundi'], ['Mar', 'mardi'], ['Mer', 'mercredi'], ['Jeu', 'jeudi'], ['Ven', 'vendredi'], ['Sam', 'samedi'], ['Dim', 'dimanche']];
$btIcon = static fn (string $path): string => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
?>
<dialog class="kn-plan-dialog kn-leave-dialog kn-bt-dialog" id="kn-leave-dialog" aria-labelledby="kn-leave-title" data-blocks="<?= $btOn ? 1 : 0 ?>">
    <form method="dialog" data-kn-leave-form novalidate>
        <h2 id="kn-leave-title"><?= $btOn ? 'Bloquer du temps' : 'Noter un congé' ?></h2>
        <?php if ($btOn): ?>
            <div class="kn-add-tabs kn-bt-tabs" role="group" aria-label="Type">
                <button type="button" data-tab="slot" aria-pressed="true">Un créneau</button>
                <button type="button" data-tab="leave" aria-pressed="false">Un congé</button>
            </div>
        <?php endif; ?>
        <div class="kn-leave-field" role="group" aria-labelledby="kn-bt-who-label">
            <span id="kn-bt-who-label">Qui</span>
            <div class="kn-bt-who">
                <?php foreach ($data['technicians'] as $t): ?>
                    <?php $c = TechColor::of((int) $t['id']); ?>
                    <button type="button" data-tech="<?= (int) $t['id'] ?>" data-first="<?= $e(trim((string) $t['first_name'])) ?>" aria-pressed="false" title="<?= $e(trim($t['first_name'] . ' ' . $t['last_name'])) ?>">
                        <span class="kn-plan-avatar is-sm" style="background: <?= $e($c['bg']) ?>; color: <?= $e($c['fg']) ?>" aria-hidden="true"><?= $e(TechColor::initials($t['first_name'], $t['last_name'])) ?></span><?= $e(trim((string) $t['first_name'])) ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($btOn): ?>
            <div data-pane="slot">
                <div class="kn-leave-field">
                    <label for="kn-bt-title">Pour quoi faire</label>
                    <input type="text" id="kn-bt-title" name="title" maxlength="<?= TimeBlocks::MAX_TITLE ?>" autocomplete="off" placeholder="Réunion, entretien du matériel…">
                    <div class="kn-bt-ideas" aria-label="Suggestions">
                        <?php foreach (['Réunion d\'équipe', 'Entretien du matériel', 'Courses', 'Formation', 'Administratif'] as $idea): ?>
                            <button type="button" data-idea><?= $e($idea) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="kn-bt-when">
                    <label class="kn-leave-field"><span data-on-label>Le</span><input type="date" name="on"></label>
                    <label class="kn-leave-field"><span>De</span><input type="time" name="start" step="900"></label>
                    <label class="kn-leave-field"><span>À</span><input type="time" name="end" step="900"></label>
                </div>
                <div class="kn-leave-row">
                    <label class="kn-leave-field"><span>Se répète</span>
                        <select name="rhythm">
                            <option value="once">Non, une seule fois</option>
                            <option value="w1">Chaque semaine</option>
                            <option value="w2">Toutes les 2 semaines</option>
                            <option value="w3">Toutes les 3 semaines</option>
                            <option value="m1">Chaque mois</option>
                        </select>
                    </label>
                    <label class="kn-leave-field" data-if-repeat hidden><span>Jusqu'au <i>(facultatif)</i></span><input type="date" name="until"></label>
                </div>
                <div class="kn-bt-days" role="group" aria-label="Jours" data-if-week hidden>
                    <?php foreach ($btDays as $n => [$short, $long]): ?>
                        <button type="button" data-day="<?= $n ?>" aria-pressed="false" aria-label="<?= $long ?>"><?= $short ?></button>
                    <?php endforeach; ?>
                </div>
                <p class="kn-bt-say" aria-live="polite"></p>
                <div class="kn-bt-warn" role="status" hidden>
                    <?= $btIcon('<path d="M12 4l9 16H3zM12 10.5v4M12 17.3v.1"/>') ?>
                    <div><b></b><ul></ul><p></p></div>
                </div>
            </div>
        <?php endif; ?>

        <div data-pane="leave"<?= $btOn ? ' hidden' : '' ?>>
            <div class="kn-leave-row">
                <label class="kn-leave-field"><span>Du</span><input type="date" name="from"></label>
                <label class="kn-leave-field"><span>Au (inclus)</span><input type="date" name="to"></label>
            </div>
            <label class="kn-leave-field"><span>Motif (vu par le bureau seulement)</span><input type="text" name="reason" maxlength="190" autocomplete="off" placeholder="Vacances, formation, maladie…"></label>
            <?php if ($btOn): ?><p class="kn-plan-dialog-note">Un congé se note en jours entiers.</p><?php endif; ?>
            <div class="kn-leave-hits" aria-live="polite" hidden>
                <b></b>
                <ul></ul>
                <p></p>
            </div>
        </div>
        <p class="kn-plan-dialog-error" role="alert" hidden></p>
        <div class="kn-plan-dialog-actions">
            <button type="button" class="kn-btn kn-btn-ghost" data-kn-close>Annuler</button>
            <button type="submit" class="kn-btn kn-btn-primary"><?= $btOn ? 'Bloquer ce créneau' : 'Enregistrer le congé' ?></button>
        </div>
    </form>
</dialog>

<?php if ($btOn): ?>
<dialog class="kn-plan-dialog kn-leave-dialog" id="kn-block-dialog" aria-labelledby="kn-block-title">
    <form method="dialog">
        <h2 id="kn-block-title"></h2>
        <ul class="kn-bt-facts">
            <li><?= $btIcon('<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>') ?><span><b data-block-day></b><span data-block-hours></span></span></li>
            <li><?= $btIcon('<circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/>') ?><span data-block-who></span></li>
            <li data-block-repeat><?= $btIcon('<path d="M5 11a7 7 0 0 1 12-4l2 2M19 5v4h-4M19 13a7 7 0 0 1-12 4l-2-2M5 19v-4h4"/>') ?><span></span></li>
        </ul>
        <fieldset class="kn-bt-scope" data-block-scope>
            <legend>Changer</legend>
            <label><input type="radio" name="scope" value="one" checked><span></span></label>
            <label><input type="radio" name="scope" value="next"><span>Ce jour et tous les suivants</span></label>
        </fieldset>
        <p class="kn-plan-dialog-error" role="alert" hidden></p>
        <div class="kn-plan-dialog-actions kn-bt-manage">
            <button type="button" class="kn-btn kn-btn-ghost is-danger" data-block-delete>Supprimer</button>
            <button type="button" class="kn-btn kn-btn-ghost" data-kn-close>Fermer</button>
            <button type="submit" class="kn-btn kn-btn-primary">Modifier</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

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
