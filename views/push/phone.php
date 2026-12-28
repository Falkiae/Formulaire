<?php
/**
 * App technicien, « Mes notifications ».
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Push\PushDevices;
use Keepnew\Tech\Ui;

$on = ($data['current']['status'] ?? '') === 'on';
$here = lcfirst(PushDevices::thisOne($data['label']));
$title = 'Mes notifications';
include dirname(__DIR__) . '/tech/_head.php';
?>
<body>
    <?php $bar = ['title' => 'Mes notifications', 'sub' => $data['who'], 'back' => '/tech', 'back_label' => 'Retour à ma journée']; include dirname(__DIR__) . '/tech/_bar.php'; ?>
    <main class="tk-main" data-push-choices>
        <section class="tk-card" data-push-device data-install="/mes-notifications/installer">
            <div data-when="on"<?= $on ? '' : ' hidden' ?>>
                <div class="kp-head is-mid"><span class="kp-ico is-ok"><?= Ui::icon('bell', 21) ?></span><div><h2>Activées</h2><small>Sur <?= $e($here) ?></small></div></div>
                <button type="button" class="kp-btn is-ghost" data-push-test><?= Ui::icon('bell', 19) ?> <span>M'envoyer un test</span></button>
            </div>
            <div data-when="off"<?= $on ? ' hidden' : '' ?>>
                <div class="kp-head is-mid"><span class="kp-ico"><?= Ui::icon('bell', 21) ?></span><div><h2>Pas encore activées</h2><small>Sur <?= $e($here) ?></small></div></div>
                <button type="button" class="kp-btn" data-push-on>Activer les notifications</button>
            </div>
            <div data-when="denied" hidden>
                <div class="kp-head"><span class="kp-ico is-no"><?= Ui::icon('bell-off', 21) ?></span><div><h2>Notifications refusées</h2><p data-push-how></p></div></div>
            </div>
            <p class="kp-error" data-push-error role="alert" hidden></p>
        </section>
        <?php foreach (['office' => 'Le bureau', 'tech' => 'Mon planning'] as $group => $label): ?>
            <?php if (empty($data['kinds'][$group])) { continue; } ?>
            <section class="tk-card kp-list" aria-label="<?= $e($label) ?>">
                <h2><?= $e($label) ?></h2>
                <?php $list = $data['kinds'][$group]; include __DIR__ . '/_choices.php'; ?>
            </section>
        <?php endforeach; ?>
        <section class="tk-card kp-list" aria-label="Silence la nuit"><?php include __DIR__ . '/_quiet.php'; ?></section>
        <p class="kp-note">Vos propres changements ne vous sont pas annoncés.</p>
    </main>
</body>
</html>
