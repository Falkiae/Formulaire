<?php
/**
 * Fenêtre « Supprimer définitivement » : ce qui part, ce qui reste, ou
 * pourquoi c'est impossible (Keepnew\Admin\EraseService).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$c = $data['card'];
$block = $c['block'];
$n = (int) $c['following'];
$tag = $data['standalone'] ? 'section' : 'dialog';
?>
<<?= $tag ?> class="kn-ask" aria-labelledby="kn-ask-title">
    <form method="post" action="<?= $e($data['action']) ?>" class="kn-ask-in" data-ask-erase>
        <?= $data['csrf'] ?>
        <header>
            <h2 id="kn-ask-title"><?= $block !== null ? 'Suppression impossible pour l\'instant' : $e($c['title']) ?></h2>
            <?php if ($c['sub'] !== ''): ?><p><?= $e($c['sub']) ?></p><?php endif; ?>
        </header>
        <div class="kn-ask-body">
            <?php if ($block !== null): ?>
                <div class="kn-ask-lock"><?= Ui::icon('lock', 20) ?><p><b><?= $e($block['title']) ?></b><?= $e($block['text']) ?></p></div>
            <?php else: ?>
                <?php if ($n > 0): ?>
                    <fieldset>
                        <legend>Lesquels ?</legend>
                        <label class="kn-ask-opt"><input type="radio" name="scope" value="one" checked><span><b>Celui-ci seulement</b>Les autres dates restent</span></label>
                        <label class="kn-ask-opt"><input type="radio" name="scope" value="following"><span><b>Celui-ci et <?= $n > 1 ? 'les ' . $n . ' suivants' : 'le suivant' ?></b>La série s'arrête là</span></label>
                    </fieldset>
                <?php endif; ?>
                <ul>
                    <?php foreach ($c['points'] as $p): ?><li><?= Ui::icon('trash', 17) ?><span><?= $e($p) ?></span></li><?php endforeach; ?>
                </ul>
                <?php foreach ($c['locks'] as [$title, $text]): ?>
                    <div class="kn-ask-lock"><?= Ui::icon('lock', 20) ?><p><b><?= $e($title) ?></b><?= $e($text) ?></p></div>
                <?php endforeach; ?>
                <?php foreach ($c['notes'] as $p): ?><p><?= $e($p) ?></p><?php endforeach; ?>
                <?php foreach ($c['checks'] as [$name, $label, $hint]): ?>
                    <label class="kn-ask-check"><input type="checkbox" name="<?= $e($name) ?>" value="1"><span><?= $e($label) ?><small><?= $e($hint) ?></small></span></label>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <footer>
            <a class="kn-btn kn-btn-ghost" href="<?= $e($data['page']) ?>" data-ask-close><?= $block !== null ? 'Fermer' : 'Garder' ?></a>
            <?php if ($block === null): ?>
                <button type="submit" class="kn-btn kn-ask-go"><?= $e($c['button']) ?></button>
            <?php elseif ($block['fix'] !== ''): ?>
                <?php if (str_starts_with($data['page'], '/admin/job/')): ?>
                    <button type="button" class="kn-btn kn-btn-primary" data-ask-close data-payfix-open="/admin/job/<?= $e($block['fix']) ?>/paiement/corriger"><?= $e($block['fix_label']) ?></button>
                <?php else: ?>
                    <a class="kn-btn kn-btn-primary" href="/admin/job/<?= $e($block['fix']) ?>#paiement"><?= $e($block['fix_label']) ?></a>
                <?php endif; ?>
            <?php endif; ?>
        </footer>
    </form>
</<?= $tag ?>>
