<?php
/**
 * Fiche prestation : le visage choisi par le technicien, et la demande d'avis.
 *
 * @var array<string,mixed> $data
 * @var array<string,mixed> $sat SatisfactionService::officeCard()
 * @var int $jobId
 * @var string $customerName
 * @var string $phoneHref
 * @var callable $e
 */
use Keepnew\Review\Face;

$satOpen = '<form method="post" action="/admin/satisfaction/' . (int) $sat['booking_id'] . '"';
$satIn = $data['csrf'] . '<input type="hidden" name="job" value="' . $jobId . '">';
$satFaces = static function () use ($satOpen, $satIn, $sat, $e): void { ?>
    <?= $satOpen ?> class="kn-sat-faces">
        <?= $satIn ?>
        <?php foreach (Face::LABELS as $k => $label): ?>
            <button type="submit" name="face" value="<?= $k ?>"<?= $sat['face'] === $k ? ' disabled aria-pressed="true"' : '' ?>><?= Face::svg($k, 26) ?><?= $e($label) ?></button>
        <?php endforeach; ?>
    </form>
<?php };
?>
<section class="kn-card kn-jf-card kn-sat">
    <div class="kn-jf-card-head"><h3>Satisfaction</h3></div>
    <?php if ($sat['face'] === null): ?>
        <p class="kn-sat-none">Le technicien n'a pas répondu.</p>
        <?php $satFaces(); ?>
    <?php else: ?>
        <div class="kn-sat-who">
            <div class="kn-sat-top">
                <?= Face::svg($sat['face'], 44) ?>
                <span><b><?= $e($sat['label']) ?></b><small><?= $e($sat['by']) ?></small></span>
            </div>
            <details class="kn-sat-change"><summary>Changer</summary><?php $satFaces(); ?></details>
        </div>
    <?php endif; ?>

    <div class="kn-sat-rows">
        <?php if ($sat['face'] === 'ko'): ?>
            <p><?php if ($sat['reason'] !== ''): ?><b><?= $e($sat['reason']) ?>.</b><?php endif; ?> <?= $sat['note'] !== '' ? '«&nbsp;' . $e($sat['note']) . '&nbsp;»' : ($sat['reason'] === '' ? 'Raison pas précisée.' : '') ?></p>
            <?php if ($sat['resolved'] !== ''): ?><p class="kn-sat-ok">✓ <?= $e($sat['resolved']) ?></p><?php endif; ?>
        <?php elseif ($sat['note'] !== ''): ?>
            <p>«&nbsp;<?= $e($sat['note']) ?>&nbsp;»</p>
        <?php endif; ?>
        <?php if ($sat['note'] !== '' && $sat['note_by'] !== ''): ?><p class="kn-muted">Commentaire de <?= $e($sat['note_by']) ?></p><?php endif; ?>
        <?php if ($sat['face'] !== 'ko' || $sat['resolved'] !== '' || $sat['review'] !== 'non'): ?>
            <p><b>Demande d'avis :</b> <?= $e($sat['review']) ?></p>
        <?php endif; ?>
    </div>

    <?php if (($sat['face'] === 'ko' && $sat['resolved'] === '') || $sat['send'] !== null || $sat['stop']): ?>
        <div class="kn-sat-acts">
            <?php if ($sat['face'] === 'ko' && $sat['resolved'] === ''): ?>
                <?= $satOpen ?>><?= $satIn ?><input type="hidden" name="do" value="regle"><button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">C'est réglé</button></form>
                <?php if ($phoneHref !== ''): ?><a class="kn-btn kn-btn-ghost kn-btn-sm" href="tel:<?= $e($phoneHref) ?>">Appeler</a><?php endif; ?>
            <?php endif; ?>
            <?php if ($sat['send'] !== null): ?>
                <?= $satOpen ?> onsubmit="return confirm(<?= $e(json_encode('Envoyer tout de suite la demande d\'avis à ' . $customerName . ' ?', JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>);"><?= $satIn ?><input type="hidden" name="do" value="envoyer"><button type="submit" class="kn-btn <?= $sat['send'] === 'Envoyer maintenant' ? 'kn-btn-primary' : 'kn-btn-ghost' ?> kn-btn-sm"><?= $e($sat['send']) ?></button></form>
            <?php endif; ?>
            <?php if ($sat['stop']): ?>
                <?= $satOpen ?>><?= $satIn ?><input type="hidden" name="do" value="arreter"><button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Ne pas envoyer</button></form>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
