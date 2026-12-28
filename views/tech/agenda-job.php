<?php
/**
 * Fiche courte d'un rendez-vous d'un collègue. Le technicien voit quoi, quand
 * et dans quelle commune ; le gérant voit aussi l'adresse et le montant.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;
use Keepnew\Tech\Ui;

$j = $data['job'];
$s = $j['stop'];
$boss = (bool) $data['access']['manager'];
$move = (bool) $data['can_move'];
$first = trim((string) $j['tech_first']);
$color = TechColor::of((int) $j['technician_id']);
$tel = static fn (?string $p): string => 'tel:' . preg_replace('/[^\d+]/', '', (string) $p);
$state = ['scheduled' => 'Prévu', 'en_route' => 'En route', 'in_progress' => 'Sur place', 'completed' => 'Terminé', 'no_show' => 'Client absent'][$j['status']] ?? '';
$onsite = $j['mode'] !== 'workshop';
$maps = 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode($j['lat'] && $j['lng'] ? $j['lat'] . ',' . $j['lng'] : $s['address']);
$open = in_array($j['status'], ['scheduled', 'en_route', 'in_progress'], true);
$amount = $open ? match (true) {
    $s['due'] > 0 => [Ui::eur($s['due']), 'à encaisser sur place'],
    !empty($j['is_paid']) => ['Déjà payé', ''],
    $s['type'] === 'abo' => ['Rien à encaisser', 'Abonnement déjà payé'],
    default => null,
} : null;
$title = $s['customer'];
include __DIR__ . '/_sheet_top.php';
?>
<div class="tk-sheet-in">
    <?php if ($data['partial']): ?><button type="button" class="tk-x is-round" data-close aria-label="Fermer"><?= Ui::icon('x', 20, 2.2) ?></button><?php endif; ?>
    <div class="tk-row-top"><?= Ui::type($s['type']) ?><?php if ($state !== ''): ?><span class="tk-st <?= $j['status'] === 'scheduled' ? 'is-plain' : $e($j['status']) ?>"><?= $e($state) ?></span><?php endif; ?><?php if ($s['moved']): ?><span class="tk-st is-moved">Déplacé</span><?php endif; ?></div>
    <div><h2 class="tk-sheet-name"><?= $e($s['customer']) ?></h2><span class="tk-muted"><?= $e($s['services']) ?></span></div>
    <div class="tk-facts">
        <p><?= Ui::icon('calendar', 20) ?><span><b><?= $e(ucfirst(DateFmt::long($s['date'], false))) ?></b><small><?= $e($s['start_local'] . ($s['end_local'] !== null ? ' – ' . $s['end_local'] : '')) ?><?= $boss ? ' · confié à ' . $e($first) : '' ?></small></span></p>
        <p><?= Ui::icon('pin', 20) ?><span><b><?= $e($onsite ? ($boss && $s['address'] !== '' ? $s['address'] : ($s['place'] ?: 'Commune inconnue')) : 'À l\'atelier') ?></b><?php if ($boss && trim((string) ($j['access_notes'] ?? '')) !== ''): ?><small><?= $e($j['access_notes']) ?></small><?php endif; ?></span></p>
        <?php if ($boss && $amount !== null): ?><p><?= Ui::icon('euro', 20) ?><span><b><?= $e($amount[0]) ?></b><?php if ($amount[1] !== ''): ?><small><?= $e($amount[1]) ?></small><?php endif; ?></span></p><?php endif; ?>
    </div>
    <?php if ($boss): ?>
        <?php if (($onsite && $s['address'] !== '') || $s['phone']): ?>
            <div class="tk-btns">
                <?php if ($onsite && $s['address'] !== ''): ?><a class="tk-btn" href="<?= $e($maps) ?>" target="_blank" rel="noopener"><?= Ui::icon('nav') ?> Itinéraire</a><?php endif; ?>
                <?php if ($s['phone']): ?><a class="tk-btn" href="<?= $e($tel($s['phone'])) ?>"><?= Ui::icon('phone') ?> Appeler le client</a><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($move): ?>
            <div class="tk-btns has-line">
                <a class="tk-btn is-soft" href="/tech/job/<?= (int) $j['id'] ?>/deplacer"><?= Ui::icon('calendar') ?> Déplacer</a>
                <a class="tk-btn is-soft" href="/tech/agenda/rdv/<?= (int) $j['id'] ?>/confier" data-sheet><?= Ui::icon('swap') ?> Confier à…</a>
            </div>
        <?php endif; ?>
        <a class="tk-cta" href="/admin/job/<?= (int) $j['id'] ?>">Ouvrir la fiche complète</a>
    <?php else: ?>
        <div class="tk-given">
            <i class="tk-av" style="background:<?= $color['bg'] ?>;color:<?= $color['fg'] ?>" aria-hidden="true"><?= $e(TechColor::initials($first, (string) $j['tech_last'])) ?></i>
            <b>Confié à <?= $e($first) ?></b>
            <?php if (trim((string) $j['tech_phone']) !== ''): ?><a class="tk-btn" href="<?= $e($tel($j['tech_phone'])) ?>"><?= Ui::icon('phone') ?> Appeler</a><?php endif; ?>
        </div>
        <?php if ($move): ?><a class="tk-btn is-soft" href="/tech/job/<?= (int) $j['id'] ?>/deplacer"><?= Ui::icon('calendar') ?> Déplacer</a><?php endif; ?>
        <small class="tk-muted"><?= $move ? 'L\'adresse exacte et le prix' : 'L\'adresse exacte, le téléphone du client et le prix' ?> sont visibles par <?= $e($first) ?> et par le bureau.</small>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/_sheet_end.php'; ?>
