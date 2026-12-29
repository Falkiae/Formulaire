<?php
/**
 * Ma journée : les clients terminés que le technicien n'a pas encore notés.
 *
 * @var array<string,mixed> $data (csrf, to_rate)
 * @var callable $e
 */
use Keepnew\Review\Face;
use Keepnew\Review\SatisfactionService;

$toRate = $data['to_rate'] ?? [];
if ($toRate === []) {
    return;
}
?>
<section class="tk-card tk-now tk-torate" aria-labelledby="h-rate">
    <div><h2 id="h-rate"><?= count($toRate) === 1 ? '1 client à noter' : count($toRate) . ' clients à noter' ?></h2><span class="tk-muted">Sans réponse, aucun avis n'est demandé.</span></div>
    <?php foreach ($toRate as $i => $r): ?>
        <?php if ($i === 3): ?><details class="tk-stack"><summary class="tk-link"><?= count($toRate) === 4 ? 'Voir l\'autre client' : 'Voir les ' . (count($toRate) - 3) . ' autres' ?></summary><?php endif; ?>
        <form method="post" action="/tech/job/<?= (int) $r['job_id'] ?>/satisfaction" aria-label="<?= $e($r['customer']) ?>">
            <?= $data['csrf'] ?>
            <input type="hidden" name="retour" value="jour">
            <span><b><?= $e($r['customer']) ?></b><small><?= $e($r['detail']) ?></small></span>
            <details class="tk-sat-more"><summary class="tk-link">Ajouter un commentaire</summary><textarea class="tk-sat-text" name="note" rows="2" maxlength="<?= SatisfactionService::NOTE_MAX ?>" aria-label="Commentaire (facultatif), pour la fiche du client" placeholder="Écrivez, puis touchez un visage pour enregistrer."></textarea></details>
            <div class="tk-faces is-mini">
                <?php foreach (Face::LABELS as $k => $label): ?>
                    <button class="tk-face is-<?= $k ?>" type="submit" name="face" value="<?= $k ?>"><?= Face::svg($k, 26) ?><?= $e($label) ?></button>
                <?php endforeach; ?>
            </div>
        </form>
    <?php endforeach; ?>
    <?php if (count($toRate) > 3): ?></details><?php endif; ?>
</section>
