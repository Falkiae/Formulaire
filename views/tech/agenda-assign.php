<?php
/**
 * « Confier à quelqu'un d'autre » (gérant et planification) : même jour, même
 * heure, qui est libre.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\TechColor;
use Keepnew\Tech\AgendaService;
use Keepnew\Tech\Ui;

$j = $data['job'];
$s = $j['stop'];
$me = (int) $data['access']['me'];
$title = 'Confier à quelqu\'un d\'autre';
$anyone = array_filter($data['people'], static fn (array $p): bool => $p['level'] !== 'busy') !== [];
include __DIR__ . '/_sheet_top.php';
?>
<form method="post" action="/tech/agenda/rdv/<?= (int) $j['id'] ?>/confier" class="tk-sheet-in" data-assign>
    <?= $data['csrf'] ?>
    <?php if ($data['partial']): ?><button type="button" class="tk-x is-round" data-close aria-label="Fermer"><?= Ui::icon('x', 20, 2.2) ?></button><?php endif; ?>
    <div><?php if ($data['partial']): ?><h2 class="tk-sheet-name"><?= $e($title) ?></h2><?php endif; ?><span class="tk-muted"><?= $e(ucfirst(AgendaService::day($s['date'])) . ', ' . $s['start_local'] . ($s['end_local'] !== null ? ' – ' . $s['end_local'] : '') . ' · ' . ($s['place'] ?: $s['customer'])) ?></span></div>
    <div class="tk-people" role="radiogroup" aria-label="Confier à">
        <?php foreach ($data['people'] as $p): ?>
            <?php $c = TechColor::of($p['id']); $busy = $p['level'] === 'busy'; ?>
            <label class="is-<?= $p['level'] ?>">
                <input type="radio" name="technician_id" value="<?= $p['id'] ?>" data-name="<?= $e($p['id'] === $me ? 'moi' : $p['first']) ?>" required<?= $busy ? ' disabled' : '' ?>>
                <i class="tk-av" style="background:<?= $c['bg'] ?>;color:<?= $c['fg'] ?>" aria-hidden="true"><?= $e(TechColor::initials($p['first'], $p['last'])) ?></i>
                <span><b><?= $e($p['first']) ?><?= $p['id'] === $me ? ' (moi)' : '' ?></b><small><?= $e($p['note']) ?></small></span>
            </label>
        <?php endforeach; ?>
    </div>
    <?php if ($anyone): ?>
        <button class="tk-cta" type="submit" data-assign-go>Confier le rendez-vous</button>
        <span class="tk-foot-hint">Même jour, même heure : le client ne reçoit rien.</span>
    <?php else: ?>
        <p class="tk-muted">Personne n'est libre à ce moment-là. Vous pouvez plutôt déplacer le rendez-vous.</p>
        <a class="tk-btn is-soft" href="/tech/job/<?= (int) $j['id'] ?>/deplacer"><?= Ui::icon('calendar') ?> Déplacer</a>
    <?php endif; ?>
</form>
<?php include __DIR__ . '/_sheet_end.php'; ?>
