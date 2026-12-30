<?php
/**
 * « Client absent ou problème » : fenêtre du bas avec la raison.
 *
 * @var string $absentAction
 * @var string $absentPhone
 * @var string $absentHint
 * @var bool   $absentUtilities  le rendez-vous a besoin d'eau et d'électricité
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Tech\TechController;
use Keepnew\Tech\Ui;
?>
<dialog class="tk-sheet" id="tk-absent" aria-labelledby="h-absent">
    <form method="post" action="<?= $e($absentAction) ?>">
        <?= $data['csrf'] ?>
        <input type="hidden" name="status" value="no_show">
        <div class="tk-sighead">
            <h2 id="h-absent">Client absent ou problème</h2>
            <button type="button" class="tk-x" data-close aria-label="Fermer"><?= Ui::icon('x', 20, 2.2) ?></button>
        </div>
        <?php if ($absentPhone !== ''): ?><a class="tk-btn" href="tel:<?= $e((string) preg_replace('/[^\d+]/', '', $absentPhone)) ?>"><?= Ui::icon('phone') ?> Appeler le client</a><?php endif; ?>
        <div class="tk-radios" role="radiogroup" aria-label="Ce qui s'est passé">
            <?php foreach (TechController::absentReasons(!empty($absentUtilities)) as $reason): ?>
                <label><input type="radio" name="reason" value="<?= $e($reason) ?>" required<?= $reason === \Keepnew\Booking\Utilities::REASON ? ' data-hint="Le bureau propose l\'atelier au client ou annule."' : '' ?>><span><?= $e($reason) ?></span></label>
            <?php endforeach; ?>
        </div>
        <label class="tk-field" data-other hidden><span>Expliquez en quelques mots</span><input name="detail" maxlength="120" autocomplete="off"></label>
        <button class="tk-cta" type="submit">Prévenir le bureau</button>
        <span class="tk-foot-hint" data-absent-hint><?= $e($absentHint) ?></span>
    </form>
</dialog>
