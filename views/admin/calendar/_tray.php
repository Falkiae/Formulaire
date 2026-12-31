<?php
/**
 * Partial : liste « À placer » du planning (prestations sans date).
 * Partage la portée de la vue appelante, qui fournit $toPlace (jobs non
 * planifiés), $place, $dur, $e et $trayDraggable (cartes à glisser ou non).
 *
 * @var list<array<string,mixed>> $toPlace
 * @var callable $place
 * @var callable $dur
 * @var callable $e
 * @var bool $trayDraggable
 */
?>
<aside class="kn-plan-tray" aria-labelledby="kn-tray-title">
    <div class="kn-plan-tray-head">
        <h2 id="kn-tray-title">À placer <?php if ($toPlace !== []): ?><span class="kn-plan-pill"><?= count($toPlace) ?></span><?php endif; ?></h2>
        <span class="kn-plan-hint">
            <?= $toPlace === [] ? 'Tout est planifié.' : ($trayDraggable ? 'Glissez une carte sur une colonne, ou ouvrez-la pour choisir un créneau.' : 'Ouvrez une carte pour choisir un créneau.') ?>
        </span>
    </div>
    <?php if ($toPlace !== []): ?>
        <ul class="kn-plan-tray-list">
            <?php foreach ($toPlace as $j): ?>
                <?php
                $meta = array_filter([
                    $place($j) ?: null,
                    $j['active_duration_min'] > 0 ? $dur((int) $j['active_duration_min']) : null,
                    $j['price_to_fix'] ? 'prix à fixer' : null,
                    $j['link_sent'] ? 'lien envoyé' : ($j['requested_local'] ? 'depuis le ' . $j['requested_local'] : null),
                ]);
                $draggable = $trayDraggable && $j['mode'] === 'onsite';
                ?>
                <li>
                    <a class="kn-plan-card<?= $draggable ? ' is-draggable' : '' ?>" href="/admin/job/<?= (int) $j['id'] ?>"
                       <?php if ($draggable): ?>data-kn-drag data-job-id="<?= (int) $j['id'] ?>" data-duration="<?= max(30, (int) $j['active_duration_min']) ?>" data-label="<?= $e($j['customer']) ?>"<?= !empty($j['muted']) ? ' data-muted="1"' : '' ?> data-scheduled="0"<?php endif; ?>>
                        <?php if ($draggable): ?><span class="kn-plan-grip" aria-hidden="true">⠿</span><?php endif; ?>
                        <span class="kn-plan-card-body">
                            <span class="kn-plan-card-who"><?= $e($j['customer']) ?></span>
                            <span class="kn-plan-card-what"><?= $e($j['services'] !== '' ? $j['services'] : 'Prestation') ?></span>
                            <span class="kn-plan-card-meta"><?= $e(implode(' · ', $meta)) ?></span>
                        </span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
        <div class="kn-plan-tray-foot"><a href="/admin/prestations?vue=a-planifier">Voir la liste complète ›</a></div>
    <?php endif; ?>
</aside>
