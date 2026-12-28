<?php
/**
 * Bureau, « Mes notifications » : ce que je reçois, mes appareils, l'équipe.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Push\PushDevices;
use Keepnew\Support\Clock;
use Keepnew\Tech\Ui;

$since = static fn (array $d): string => 'Activé le ' . Clock::format(new DateTimeImmutable((string) $d['created_at'], new DateTimeZone('UTC')), 'd/m/Y');
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mes notifications — Keepnew</title>
    <link rel="manifest" href="/assets/bureau.webmanifest">
    <link rel="apple-touch-icon" href="/assets/app-180.png">
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <link rel="stylesheet" href="/assets/push.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/admin/_nav.php'; ?>

    <main class="kn-wrap kp-office">
        <h1>Mes notifications</h1>
        <p class="kp-lead">Pour vous seulement. S'ouvre en cliquant sur votre nom, en bas du menu.</p>

        <?php if (!$data['ready']): ?>
            <p class="kn-alert kn-alert-warning">Importez la migration <b>034_notifications_telephone.sql</b> dans phpMyAdmin pour activer les notifications.</p>
        <?php else: ?>
        <?php
        $current = ($data['current']['status'] ?? '') === 'on' ? (int) $data['current']['id'] : 0;
        $others = array_values(array_filter($data['devices'], static fn (array $d): bool => (int) $d['id'] !== $current));
        $here = PushDevices::thisOne($data['label']);
        $onCount = count(array_filter($data['team'], static fn (array $t): bool => $t['on']));
        ?>
        <div class="kp-cols">
            <div data-push-choices>
                <section class="kp-panel kp-list">
                    <h2>Ce que je reçois</h2>
                    <?php $list = $data['kinds']['office']; include __DIR__ . '/_choices.php'; ?>
                </section>
                <?php if (!empty($data['kinds']['tech'])): ?>
                    <section class="kp-panel kp-list">
                        <h2>Mon planning</h2>
                        <?php $list = $data['kinds']['tech']; include __DIR__ . '/_choices.php'; ?>
                    </section>
                <?php endif; ?>
                <section class="kp-panel kp-list"><?php include __DIR__ . '/_quiet.php'; ?></section>
                <p class="kp-note">Vos propres changements ne vous sont pas annoncés.</p>
            </div>
            <div>
                <section class="kp-panel" data-push-device data-install="/mes-notifications/installer?depuis=bureau">
                    <h2>Mes appareils</h2>
                    <?php foreach ($others as $d): ?>
                        <div class="kp-dev">
                            <span class="kp-tile"><?= Ui::icon(PushDevices::isPhone((string) $d['label']) ? 'mobile' : 'screen', 21) ?></span>
                            <span><b><?= $e($d['label']) ?></b><small><?= $e($since($d)) ?></small></span>
                            <form method="post" action="/mes-notifications/retirer"><?= $data['csrf'] ?><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><button type="submit" class="kp-text">Retirer</button></form>
                        </div>
                    <?php endforeach; ?>
                    <div class="kp-dev">
                        <span class="kp-tile"><?= Ui::icon(PushDevices::isPhone($data['label']) ? 'mobile' : 'screen', 21) ?></span>
                        <span><b><?= $e($here) ?></b>
                            <small data-when="on"<?= $current > 0 ? '' : ' hidden' ?>><?= $e($current > 0 ? $since($data['current']) : 'Activé. Un exemple vient de partir.') ?></small>
                            <small data-when="off"<?= $current > 0 ? ' hidden' : '' ?>>Pas encore activé</small>
                            <small data-when="denied" data-push-how hidden></small>
                        </span>
                        <?php if ($current > 0): ?>
                            <form data-when="on" method="post" action="/mes-notifications/retirer"><?= $data['csrf'] ?><input type="hidden" name="id" value="ici"><button type="submit" class="kp-text">Retirer</button></form>
                        <?php endif; ?>
                        <button type="button" class="kn-btn kn-btn-primary kp-on" data-when="off" data-push-on<?= $current > 0 ? ' hidden' : '' ?>><?= Ui::icon('bell', 18) ?> Activer</button>
                    </div>
                    <p class="kp-error" data-push-error role="alert" hidden></p>
                </section>
                <section class="kp-panel">
                    <div class="kp-title"><h2>L'équipe</h2><span><?= $onCount ?> sur <?= count($data['team']) ?></span></div>
                    <?php foreach ($data['team'] as $i => $t): ?>
                        <div class="kp-dev is-person">
                            <span class="kp-face is-<?= $i % 4 ?>" aria-hidden="true"><?= $e(mb_strtoupper(mb_substr($t['first'], 0, 1))) ?></span>
                            <span><b><?= $e($t['first']) ?></b><small><?= $t['on'] ? $e($t['labels']) : 'Pas encore' ?></small></span>
                            <span class="kp-pill<?= $t['on'] ? '' : ' is-off' ?>"><?= $t['on'] ? 'activées' : 'à activer' ?></span>
                        </div>
                    <?php endforeach; ?>
                </section>
            </div>
        </div>
        <?php endif; ?>
    </main>
</body>
</html>
