<?php
/**
 * Encadré « Ce que le site propose » (Tapis → Réglages) : ce que
 * le simulateur de keepnew.be peut proposer maintenant, et pourquoi rien.
 *
 * @var array<string,mixed> $data  $data['site_status'] = RugTourService::siteStatus()
 * @var callable $e
 */
$ss = $data['site_status'] ?? null;
if (!is_array($ss)) {
    return;
}
$ok = $ss['warnings'] === [];
?>
<section class="kn-rug-site<?= $ok ? '' : ' is-warn' ?>" aria-label="Ce que le site propose">
    <h2>Ce que le site propose en ce moment</h2>
    <ul class="kn-rug-site-facts">
        <li><b>On va chez le client :</b>
            <?= $ss['open_tours'] > 0
                ? (int) $ss['open_tours'] . ' tournée' . ($ss['open_tours'] > 1 ? 's' : '') . ' ouverte' . ($ss['open_tours'] > 1 ? 's' : '') . ' · prochaine ' . $e((string) $ss['next_tour'])
                : 'aucune tournée ouverte' ?>
            <span class="kn-muted">(selon la place et le trajet jusqu'à l'adresse du client)</span></li>
        <li><b>Le client apporte ses tapis à l'atelier :</b>
            <?= $ss['drop_slots'] > 0
                ? (int) $ss['drop_slots'] . ' créneau' . ($ss['drop_slots'] > 1 ? 'x' : '') . ' · prochain ' . $e((string) $ss['next_drop'])
                : 'aucun créneau' ?></li>
    </ul>
    <?php if (!$ok): ?>
        <ul class="kn-rug-site-warn">
            <?php foreach ($ss['warnings'] as $w): ?><li><?= $e($w) ?></li><?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <p class="kn-muted kn-rug-site-note">Ces réglages sont les seuls utilisés par le simulateur du site : prix, zone, jours de tournée et créneaux à l'atelier se gèrent ici, plus dans l'administration du site.</p>
</section>
