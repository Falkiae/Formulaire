<?php
/**
 * Fenêtre de confirmation du planning (jour et semaine) : placer, déplacer,
 * changer de technicien, ou expliquer pourquoi l'heure visée est trop juste
 * pour la route. Remplie par admin-planning.js.
 */
?>
<dialog class="kn-plan-dialog" id="kn-plan-dialog" aria-labelledby="kn-plan-dialog-title">
    <form method="dialog">
        <h2 id="kn-plan-dialog-title">Placer ce rendez-vous ?</h2>
        <p class="kn-plan-dialog-text"></p>
        <ol class="kn-plan-steps" hidden></ol>
        <p class="kn-plan-dialog-note"></p>
        <p class="kn-plan-dialog-error" role="alert" hidden></p>
        <div class="kn-plan-dialog-actions">
            <button type="submit" value="cancel" class="kn-btn kn-btn-ghost" data-kn-cancel>Annuler</button>
            <button type="button" class="kn-btn kn-btn-primary" data-kn-confirm>Confirmer</button>
        </div>
        <p class="kn-plan-dialog-force" hidden><button type="button" data-kn-force>Placer quand même</button></p>
    </form>
</dialog>
