<?php
/**
 * La cloche en pleine page (téléphone) : tout ce qui est arrivé depuis 30
 * jours, même si ce téléphone n'a pas sonné.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Push\PushDevices;
use Keepnew\Tech\Ui;

$phone = PushDevices::isPhone((string) $data['label']);
$here = match (true) {
    str_contains((string) $data['label'], 'Tablette') || $data['label'] === 'iPad' => 'Cette tablette',
    $phone => 'Ce téléphone',
    default => 'Cet ordinateur',
};
$title = 'Notifications';
include dirname(__DIR__) . '/tech/_head.php';
?>
<body class="kb-page" data-refresh>
    <?php $bar = ['title' => 'Notifications', 'sub' => $data['who'], 'back' => $data['back'], 'chip' => '<a class="kb-set" href="' . $e($data['settings']) . '">Réglages</a>']; include dirname(__DIR__) . '/tech/_bar.php'; ?>
    <main class="tk-main">
        <section class="tk-card kp-card" data-push-card="cloche" data-install="/mes-notifications/installer<?= $data['back'] === '/admin' ? '?depuis=bureau' : '' ?>" hidden>
            <div data-when="ask">
                <div class="kp-head"><span class="kp-ico is-no"><?= Ui::icon('bell-off', 22) ?></span><div><h2><?= $here ?> ne vous prévient pas</h2><p>Tout arrive quand même ici. Activez pour le voir aussi quand l'app est fermée.</p></div></div>
                <button type="button" class="kp-btn" data-push-on>Activer les notifications</button>
            </div>
            <div data-when="done" role="status" hidden>
                <div class="kp-head"><span class="kp-ico is-ok"><?= Ui::icon('check', 22) ?></span><div><h2>C'est activé</h2><p>Un exemple vient de partir. Vous choisissez ce que vous recevez dans «&nbsp;Réglages&nbsp;».</p></div></div>
            </div>
            <div data-when="denied" role="status" hidden>
                <div class="kp-head"><span class="kp-ico is-no"><?= Ui::icon('bell-off', 22) ?></span><div><h2><?= $here ?> ne vous prévient pas</h2><p>Tout arrive quand même ici. <span data-push-how></span></p></div></div>
            </div>
            <p class="kp-error" data-push-error role="alert" hidden></p>
        </section>
        <?php include __DIR__ . '/_lines.php'; ?>
        <?php if ($data['lines'] !== []): ?><p class="kb-note">Les <?= \Keepnew\Push\Bell::KEEP_DAYS ?> derniers jours sont gardés.</p><?php endif; ?>
    </main>
</body>
</html>
