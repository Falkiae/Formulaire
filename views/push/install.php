<?php
/**
 * Mettre Keepnew sur l'écran d'accueil, étape par étape (iPhone ou Android).
 * L'adresse ouverte par la nouvelle icône vient du manifeste : l'app du
 * technicien, ou le bureau.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$android = (bool) $data['android'];
$logo = static fn (int $size): string => '<svg class="kp-logo" width="' . $size . '" height="' . $size . '" viewBox="0 0 192 192" aria-hidden="true"><rect width="192" height="192" fill="#586FF3"/><path d="M56 104l28 28 52-64" fill="none" stroke="#fff" stroke-width="16" stroke-linecap="round" stroke-linejoin="round"/></svg>';
$steps = $android ? [
    ['Touchez Installer', 'Le bouton en bas de cet écran', Ui::icon('mobile', 24)],
    ['Confirmez', 'Chrome demande une fois : touchez Installer', Ui::icon('check', 24)],
    ['Ouvrez Keepnew depuis la nouvelle icône', 'Puis activez les notifications', $logo(30)],
] : [
    ['Touchez Partager', 'Dans Safari, en bas de l\'écran ou dans le menu •••', Ui::icon('share', 24)],
    ['Choisissez « Sur l\'écran d\'accueil »', 'Puis touchez Ajouter', Ui::icon('add-box', 24)],
    ['Ouvrez Keepnew depuis la nouvelle icône', 'Reconnectez-vous une fois, puis activez les notifications', $logo(30)],
];
$title = 'Installer Keepnew';
$manifest = $data['office'] ? '/assets/bureau.webmanifest' : '/tech.webmanifest';
include dirname(__DIR__) . '/tech/_head.php';
?>
<body class="kp-install<?= $android ? ' is-android' : '' ?>">
    <header class="tk-bar">
        <a class="tk-back" href="<?= $e($data['back']) ?>" aria-label="Fermer"><?= Ui::icon('x', 22, 2.2) ?></a>
        <span class="tk-bar-title"><b>Installer Keepnew</b><span><?= $android ? 'Une seule fois, sur Android' : 'Une seule fois, sur l\'iPhone' ?></span></span>
    </header>
    <main class="tk-main" data-push-install>
        <div class="kp-hero">
            <?= $logo($android ? 68 : 76) ?>
            <h1>Mettez Keepnew sur votre écran d'accueil</h1>
            <p><?= $android ? 'Sans passer par le Play Store.' : 'L\'iPhone n\'accepte les notifications que d\'une app installée.' ?></p>
        </div>
        <section class="tk-card kp-ok" data-push-installed role="status" hidden>
            <div class="kp-head"><span class="kp-ico is-ok"><?= Ui::icon('check', 22) ?></span><div><h2>C'est installé</h2><p>Keepnew est sur votre écran d'accueil. Ouvrez-le toujours par cette icône.</p></div></div>
        </section>
        <ol class="tk-card kp-steps">
            <?php foreach ($steps as $i => [$what, $how, $icon]): ?>
                <li><i><?= $i + 1 ?></i><span><b><?= $e($what) ?></b><small><?= $e($how) ?></small></span><span class="kp-tile"><?= $icon ?></span></li>
            <?php endforeach; ?>
        </ol>
        <?php if ($android): ?>
            <section class="tk-card kp-help">
                <h2>Pas de bouton « Installer » ?</h2>
                <div><span class="kp-tile"><?= Ui::icon('dots', 22) ?></span><p>Dans Chrome, touchez les trois points en haut à droite, puis <b>Ajouter à l'écran d'accueil</b>, puis <b>Installer</b>.</p></div>
            </section>
        <?php endif; ?>
    </main>
    <?php if ($android): ?>
        <div class="tk-foot" data-push-install-bar hidden><button type="button" class="kp-btn" data-push-install-go>Installer</button></div>
    <?php else: ?>
        <div class="tk-foot"><a class="kp-btn is-ghost" href="<?= $e($data['back']) ?>">C'est fait</a></div>
    <?php endif; ?>
</body>
</html>
