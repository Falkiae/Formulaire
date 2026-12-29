<?php
/**
 * « Le client est-il satisfait ? » : trois visages, la raison d'un souci, et
 * un commentaire facultatif quel que soit le visage.
 * Rien à montrer si $sat est null.
 *
 * @var array<string,mixed> $data (csrf)
 * @var array<string,mixed>|null $sat SatisfactionService::techCard()
 * @var callable $e
 */
use Keepnew\Review\Face;
use Keepnew\Review\SatisfactionService;
use Keepnew\Tech\Ui;

if (($sat ?? null) === null) {
    return;
}
$satUrl = '/tech/job/' . (int) $sat['job_id'] . '/satisfaction';
$satNote = static function (string $face, string $icon, string $strong, string $more = '') use ($e): void { ?>
    <p class="tk-sat-note is-<?= $face ?>" role="status"><?= Ui::icon($icon) ?><span><b><?= $e($strong) ?></b><?= $more !== '' ? '<br>' . $e($more) : '' ?></span></p>
<?php };
[$satFirst, $satRest] = array_pad(explode('. ', (string) $sat['sent_line'], 2), 2, '');
?>
<section class="tk-card tk-sat" id="avis" data-satbox aria-labelledby="h-sat">
    <div><h2 id="h-sat">Le client est-il satisfait ?</h2><span class="tk-muted">Le client ne voit pas votre réponse.</span></div>
    <?php if ($sat['editable']): ?>
        <form class="tk-faces" method="post" action="<?= $e($satUrl) ?>" data-sat>
            <?= $data['csrf'] ?>
            <input type="hidden" name="retour" value="<?= $e($sat['back']) ?>">
            <?php foreach (Face::LABELS as $k => $label): ?>
                <button class="tk-face is-<?= $k ?>" type="submit" name="face" value="<?= $k ?>" aria-pressed="<?= $sat['face'] === $k ? 'true' : 'false' ?>"><?= Face::svg($k, 40) ?><?= $e($label) ?></button>
            <?php endforeach; ?>
        </form>
    <?php else: ?>
        <p class="tk-sat-done"><?= Face::svg($sat['face'], 32) ?><b><?= $e(Face::LABELS[$sat['face']]) ?></b></p>
    <?php endif; ?>

    <?php if ($sat['face'] === null): ?>
        <span class="tk-muted"><?= $e($sat['hint']) ?></span>
    <?php elseif ($sat['face'] === 'ko' && $sat['resolved']): ?>
        <?php $satNote('top', 'check', 'Le bureau a réglé le souci avec le client.'); ?>
    <?php elseif ($sat['face'] === 'ko' && $sat['editable'] && !$sat['told']): ?>
        <form class="tk-stack" method="post" action="<?= $e($satUrl) ?>" data-sat>
            <?= $data['csrf'] ?>
            <input type="hidden" name="retour" value="<?= $e($sat['back']) ?>">
            <input type="hidden" name="face" value="ko">
            <input type="hidden" name="raconter" value="1">
            <fieldset class="tk-tags">
                <legend><b>Que s'est-il passé ?</b></legend>
                <?php foreach (SatisfactionService::REASONS as $k => $label): ?>
                    <label><input type="radio" name="reason" value="<?= $k ?>"<?= $sat['reason'] === $k ? ' checked' : '' ?>><span><?= $e($label) ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <textarea class="tk-sat-text" name="note" rows="2" maxlength="<?= SatisfactionService::NOTE_MAX ?>" aria-label="Quelques mots pour l'équipe (facultatif)" placeholder="Quelques mots pour l'équipe (facultatif)"><?= $e($sat['note']) ?></textarea>
            <button class="tk-cta" type="submit">Prévenir le bureau</button>
        </form>
    <?php elseif ($sat['face'] === 'ko'): ?>
        <?php $satNote('ko', 'phone', 'Le bureau est prévenu.', 'Il rappelle le client. Pas de demande d\'avis.'); ?>
    <?php else: ?>
        <?php $satNote($sat['face'], 'check', $satRest !== '' ? $satFirst . '.' : $satFirst, $satRest); ?>
    <?php endif; ?>

    <?php if ($sat['note'] !== '' && (!$sat['editable'] || $sat['face'] !== 'ko' || $sat['told'])): ?>
        <div class="tk-sat-said"><b>Votre commentaire</b><p>«&nbsp;<?= $e($sat['note']) ?>&nbsp;»</p><small class="tk-muted">Vu par le bureau et par le technicien du prochain rendez-vous.</small></div>
    <?php endif; ?>
    <?php if ($sat['face'] !== null && $sat['editable'] && ($sat['face'] !== 'ko' || $sat['told'])): ?>
        <?php if ($sat['note'] !== ''): ?><details class="tk-sat-more"><summary class="tk-link">Modifier le commentaire</summary><?php endif; ?>
        <form class="tk-stack" method="post" action="<?= $e($satUrl) ?>" data-sat>
            <?= $data['csrf'] ?>
            <input type="hidden" name="retour" value="<?= $e($sat['back']) ?>">
            <input type="hidden" name="commentaire" value="1">
            <label class="tk-sat-label" for="sat-note"><b><?= $sat['note'] !== '' ? 'Votre commentaire' : 'Ajouter un commentaire' ?></b><span class="tk-muted">Facultatif. Vu par le bureau et par le technicien du prochain rendez-vous.</span></label>
            <textarea class="tk-sat-text" id="sat-note" name="note" rows="2" maxlength="<?= SatisfactionService::NOTE_MAX ?>"><?= $e($sat['note']) ?></textarea>
            <button class="tk-btn" type="submit">Enregistrer le commentaire</button>
        </form>
        <?php if ($sat['note'] !== ''): ?></details><?php endif; ?>
    <?php endif; ?>
    <p class="tk-sat-error" data-sat-error role="alert" hidden>Pas de réseau : rien n'est enregistré. Réessayez.</p>
</section>
