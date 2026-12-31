<?php
/**
 * Fenêtre « Annuler la prestation » : lesquels (série), prévenir ou non.
 * Dans le panneau du planning, le formulaire s'enregistre sur place
 * (admin-job-panel.js) ; ailleurs, envoi normal.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$n = (int) $data['following'];
$what = $n > 0 ? 'le rendez-vous' : 'la prestation';
$via = static fn (string $c): string => $c === '' ? '' : mb_strtoupper(mb_substr($c, 0, 1)) . mb_substr($c, 1);
$can = $data['channels'] !== '';
$tag = $data['standalone'] ? 'section' : 'dialog';
?>
<<?= $tag ?> class="kn-ask" aria-labelledby="kn-ask-title">
    <?php if ($data['over']): ?>
        <div class="kn-ask-in">
            <header><h2 id="kn-ask-title">Cette prestation est déjà terminée ou annulée</h2></header>
            <footer><a class="kn-btn kn-btn-ghost" href="<?= $e($data['page']) ?>" data-ask-close>Fermer</a></footer>
        </div>
    <?php else: ?>
    <form method="post" action="/admin/job/<?= (int) $data['job_id'] ?>/annuler-commande" class="kn-ask-in">
        <?= $data['csrf'] ?>
        <header>
            <h2 id="kn-ask-title">Annuler <?= $what ?> <?= $e($data['who']) ?> ?</h2>
            <p><?= $e($data['what']) ?>. <?= $n > 0 ? 'Il reste dans la liste, marqué « Annulé ».' : 'Elle reste dans la liste, marquée « Annulée ».' ?></p>
        </header>
        <div class="kn-ask-body">
            <?php if ($n > 0): ?>
                <fieldset>
                    <legend>Lesquels ?</legend>
                    <label class="kn-ask-opt"><input type="radio" name="scope" value="one" checked><span><b>Celui-ci seulement</b>Les autres dates restent</span></label>
                    <label class="kn-ask-opt"><input type="radio" name="scope" value="following"><span><b>Celui-ci et <?= $n > 1 ? 'les ' . $n . ' suivants' : 'le suivant' ?></b>La série s'arrête là</span></label>
                </fieldset>
            <?php endif; ?>
            <?php if ($can): ?>
                <fieldset>
                    <legend>Prévenir le client ?</legend>
                    <label class="kn-ask-opt"><input type="radio" name="notify" value="1" checked><span><b>Oui, tout de suite</b><i class="kn-ask-one"><?= $e($via($data['channels'])) ?> « Rendez-vous annulé »</i><?php if ($n > 0): ?><i class="kn-ask-all"><?= $data['channels_all'] !== '' ? 'Un seul ' . $e($data['channels_all']) . ' pour toutes les dates' : 'Le message « série arrêtée » est désactivé : prévenez par téléphone' ?></i><?php endif; ?></span></label>
                    <label class="kn-ask-opt"><input type="radio" name="notify" value="0"><span><b>Non</b>Rien n'est envoyé, ses rappels non plus</span></label>
                </fieldset>
            <?php else: ?>
                <input type="hidden" name="notify" value="0">
                <p><?= !empty($data['muted']) ? 'Les notifications au client sont coupées pour ce rendez-vous : rien ne part.' : 'Aucun message ne peut partir (pas d\'adresse, ou message désactivé).' ?> Prévenez le client par téléphone<?= $data['phone'] !== '' ? ' : <a href="tel:' . $e(preg_replace('/[^\d+]/', '', $data['phone'])) . '">' . $e($data['phone']) . '</a>' : '' ?>.</p>
            <?php endif; ?>
        </div>
        <footer>
            <a class="kn-btn kn-btn-ghost" href="<?= $e($data['page']) ?>" data-ask-close>Garder</a>
            <button type="submit" class="kn-btn kn-ask-go"><?php if ($can): ?><span class="kn-ask-yes">Annuler et prévenir</span><span class="kn-ask-no">Annuler sans prévenir</span><?php else: ?>Annuler <?= $what ?><?php endif; ?></button>
        </footer>
    </form>
    <?php endif; ?>
</<?= $tag ?>>
