<?php
/**
 * Tapis dans la camionnette, à déposer à l'atelier.
 *
 * @var list<array<string,mixed>> $taken
 * @var string $vanBack page où revenir
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Tech\Ui;

if ($taken === []) {
    return;
}
?>
<details class="tk-van">
    <summary><?= Ui::icon('rug', 20) ?><span><b><?= count($taken) ?> tapis dans la camionnette</b>à déposer à l'atelier</span><em>Déposer</em></summary>
    <form method="post" action="/tech/tapis/deposer">
        <?= $data['csrf'] ?>
        <input type="hidden" name="back" value="<?= $e($vanBack) ?>">
        <span class="tk-muted">Cochez les tapis que vous déposez maintenant.</span>
        <?php foreach ($taken as $r): ?>
            <label class="tk-check"><input type="checkbox" name="rug_ids[]" value="<?= (int) $r['id'] ?>" checked><span><b><?= $e((string) $r['number']) ?></b> · <?= (int) $r['length_cm'] ?> × <?= (int) $r['width_cm'] ?> cm · <?= $e(trim((string) ($r['company_name'] ?? '')) !== '' ? (string) $r['company_name'] : trim($r['first_name'] . ' ' . $r['last_name'])) ?></span></label>
        <?php endforeach; ?>
        <button class="tk-btn is-primary" type="submit">J'ai déposé les tapis cochés</button>
    </form>
</details>
