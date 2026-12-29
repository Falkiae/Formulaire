<?php
/**
 * Vue : Tapis → Suivi. « À faire » (une ligne par action), puis une étape à
 * la fois : à recevoir, à l'atelier, chez le partenaire, à rendre.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugFollowUp;
use Keepnew\Rug\RugWords;
use Keepnew\Tech\Ui;

$_rugTitle = $data['title'] ?? 'Tapis';
include __DIR__ . '/_top.php';
if (!empty($data['missing'])) {
    echo '<p class="kn-alert kn-alert-warning">Importez d\'abord la migration <b>023_tapis_demandes.sql</b> dans la base de la plateforme.</p>';
    include __DIR__ . '/_bottom.php';

    return;
}
$step = $data['step'];
$tasks = $data['tasks'];
$canEdit = !empty($data['can_edit']);
?>
    <header class="kn-tp-head">
        <div>
            <h1>Tapis</h1>
            <p class="kn-tp-sub"><?= $e(ucfirst(RugWords::date($data['today'], $data['today'], true))) ?></p>
        </div>
        <form method="get" action="/admin/tapis" class="kn-tp-search<?= $step === 'recherche' ? ' is-on' : '' ?>" role="search">
            <button type="submit" aria-label="Rechercher"><?= Ui::icon('search', 20) ?></button>
            <input type="search" name="q" value="<?= $e($data['q']) ?>" placeholder="Client, numéro, téléphone" aria-label="Client, numéro ou téléphone">
        </form>
        <?php if ($canEdit): ?><a class="kn-btn kn-btn-primary" href="/admin/tapis/nouvelle"><span>+ Demande<span class="kn-tp-wide"> tapis</span></span></a><?php endif; ?>
    </header>

    <nav class="kn-tp-steps" aria-label="Étapes">
        <a href="/admin/tapis"<?= $step === '' ? ' aria-current="page"' : '' ?>><b>À faire</b> <span><?= count($tasks) ?></span></a>
        <?php foreach (RugFollowUp::STEPS as $key => $label): ?>
            <a href="/admin/tapis?etape=<?= $key ?>"<?= $step === $key ? ' aria-current="page"' : '' ?>><b><?= $key === 'partenaire' ? '<span class="kn-tp-wide">Chez le partenaire</span><span class="kn-tp-narrow">Partenaire</span>' : $e($label) ?></b> <span><?= (int) $data['counts'][$key] ?></span></a>
        <?php endforeach; ?>
    </nav>

    <?php if ($step === ''): ?>
        <?php if ($tasks === []): ?>
            <div class="kn-tp-empty"><?= Ui::icon('check-circle', 30) ?><h2>Rien à faire pour l'instant</h2><p>Une ligne apparaît ici dès qu'un tapis, une tournée ou un client demande une action.</p></div>
        <?php endif; ?>
        <?php foreach (RugFollowUp::GROUPS as $group => $title):
            $lines = array_values(array_filter($tasks, static fn (array $t): bool => $t['group'] === $group));
            if ($lines === []) {
                continue;
            }
        ?>
            <section class="kn-tp-group" aria-label="<?= $e($title) ?>">
                <h2><?= $e($title) ?></h2>
                <ul class="kn-tp-tasks">
                    <?php foreach ($lines as $t): ?>
                        <li class="kn-tp-task<?= $t['icon'] === 'alert' ? ' is-alert' : '' ?><?= $t['go'] === 'post' ? ' is-post' : '' ?>">
                            <span class="kn-tp-ico"><?= Ui::icon($t['icon'], 21) ?></span>
                            <div class="kn-tp-what">
                                <?php if ($t['order'] !== null): ?><a class="kn-tp-title" href="?fiche=<?= (int) $t['order'] ?>" data-rug-sheet="<?= (int) $t['order'] ?>"><?= $e($t['title']) ?></a><?php else: ?><b class="kn-tp-title"><?= $e($t['title']) ?></b><?php endif; ?>
                                <p><?= $e($t['sub']) ?><?php if ($t['phone'] !== ''): ?><span class="kn-tp-dot"> · </span><a class="kn-tp-tel" href="tel:<?= $e(preg_replace('/[^\d+]/', '', $t['phone'])) ?>"><?= $e($t['phone']) ?></a><?php endif; ?></p>
                            </div>
                            <?php if ($t['go'] === 'post' && $canEdit): ?>
                                <form method="post" action="<?= $e($t['href']) ?>"><?= $data['csrf'] ?><input type="hidden" name="back" value="/admin/tapis"><button type="submit" class="kn-btn kn-btn-ghost kn-tp-act"><?= $e($t['label']) ?></button></form>
                            <?php elseif ($t['go'] === 'ask' && $canEdit): ?>
                                <a class="kn-btn kn-btn-ghost kn-tp-act" href="<?= $e($t['href']) ?>?back=/admin/tapis" data-ask><?= $e($t['label']) ?></a>
                            <?php elseif ($t['go'] === 'sheet'): ?>
                                <a class="kn-btn kn-btn-ghost kn-tp-act" href="?fiche=<?= (int) $t['order'] ?>" data-rug-sheet="<?= (int) $t['order'] ?>"><?= $e($t['label']) ?></a>
                            <?php elseif ($t['go'] === 'link'): ?>
                                <a class="kn-btn kn-btn-ghost kn-tp-act" href="<?= $e($t['href']) ?>"><?= $e($t['label']) ?></a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endforeach; ?>
    <?php else: ?>
        <?php include __DIR__ . '/_rows.php'; ?>
    <?php endif; ?>
<?php include __DIR__ . '/_bottom.php'; ?>
