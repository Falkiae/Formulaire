<?php
/**
 * Écran « Aujourd'hui » : proposer d'activer les notifications. La carte reste
 * cachée jusqu'à ce que push.js sache si ce téléphone peut les recevoir.
 *
 * @var callable $e
 */
use Keepnew\Tech\Ui;
?>
<section class="tk-card kp-card" data-push-card data-install="/mes-notifications/installer" hidden>
    <div data-when="ask">
        <div class="kp-head"><span class="kp-ico"><?= Ui::icon('bell', 22) ?></span><div><h2>Voyez les changements tout de suite</h2><p>Un rendez-vous ajouté, déplacé ou annulé s'affiche sur votre téléphone, même verrouillé.</p></div></div>
        <button type="button" class="kp-btn" data-push-on>Activer les notifications</button>
        <button type="button" class="kp-link" data-push-later>Plus tard</button>
    </div>
    <div data-when="done" role="status" hidden>
        <div class="kp-head"><span class="kp-ico is-ok"><?= Ui::icon('check', 22) ?></span><div><h2>C'est activé</h2><p>Un exemple vient de partir sur votre téléphone. Vous choisissez ce que vous recevez dans « Mes notifications ».</p></div></div>
        <a class="kp-btn is-ghost" href="/tech/notifications">Choisir ce que je reçois</a>
    </div>
    <div data-when="denied" role="status" hidden>
        <div class="kp-head"><span class="kp-ico is-no"><?= Ui::icon('bell-off', 22) ?></span><div><h2>Notifications refusées</h2><p data-push-how></p></div></div>
        <button type="button" class="kp-btn is-ghost" data-push-later>J'ai compris</button>
    </div>
    <p class="kp-error" data-push-error role="alert" hidden></p>
</section>
