<?php
/**
 * Congés dans le planning : morceaux partagés par les vues Jour, Semaine et
 * Mois (icône, bouton, bandeau « a encore des rendez-vous », colonne grisée).
 *
 * @var callable $e
 */
use Keepnew\Technician\Leave;

$offIcon = static fn (int $s = 16): string => '<svg class="kn-plan-officon" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4M9.8 13.2l4.4 4.4M14.2 13.2l-4.4 4.4"/></svg>';

/** Bouton « Noter un congé » ; $techId préremplit la personne affichée. */
$leaveButton = static function (string $date, int $techId = 0) use ($e, $offIcon): void {
    ?>
    <button type="button" class="kn-plan-btn" data-kn-leave="<?= $e($date) ?>"<?= $techId > 0 ? ' data-tech-id="' . $techId . '"' : '' ?>><?= $offIcon(16) ?>Noter un congé</button>
    <?php
};

/**
 * Bandeau : la personne en congé a encore du travail prévu ce jour-là.
 *
 * @param array<int, array<string, mixed>> $items
 */
$leaveBar = static function (string $first, array $items) use ($e): void {
    if ($items === []) {
        return;
    }
    $tours = array_filter($items, static fn (array $j): bool => !empty($j['is_tour']));
    $what = Leave::countText(count($items) - count($tours), count($tours));
    $one = count($items) === 1;
    ?>
    <div class="kn-plan-leavebar<?= $one ? ' is-one' : '' ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4l9 16H3zM12 10.5v4M12 17.3v.1"/></svg>
        <div>
            <b><?= $e($first . ' est en congé et a encore ' . $what . ' :') ?></b>
            <ul>
                <?php foreach ($items as $j): ?>
                    <?php $isTour = !empty($j['is_tour']); $at = $isTour ? $j['where'] : ($j['mode'] === 'workshop' ? 'à l\'atelier' : (($j['city'] ?? '') !== '' ? 'à ' . $j['city'] : '')); ?>
                    <li>
                        <span><?= $e($j['customer'] . ', ' . $j['start_local'] . ($at !== '' ? ($isTour ? ', ' : ' ') . $at : '')) ?>.</span>
                        <?php if ($isTour): ?>
                            <a class="kn-plan-btn" href="<?= $e($j['href']) ?>">Ouvrir la tournée</a>
                        <?php else: ?>
                            <button type="button" class="kn-plan-btn" data-kn-entrust="<?= (int) $j['id'] ?>"><?= $one ? 'Confier à quelqu\'un' : 'Confier' ?></button>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
    <?php
};

/** Ce que admin-planning.js doit savoir d'une colonne : rien ne s'y pose. */
$offAttrs = static function (?array $off, string $date, string $first) use ($e): string {
    if ($off === null) {
        return '';
    }
    $ranges = implode(',', array_map(static fn (array $r): string => $r[0] . '-' . $r[1], $off['ranges']));

    return ' data-off="' . $e($ranges) . '" data-off-until="' . $e($off['full'] ? ($off['until'] > $date ? Leave::label($off, $date) : 'ce jour-là') : 'absent ' . Leave::label($off, $date)) . '" data-off-first="' . $e($first) . '"';
};

/**
 * Fond grisé d'une colonne, avec « En congé jusqu'au … » dans la première
 * place vide (les rendez-vous oubliés restent par-dessus).
 *
 * @param list<array<string, mixed>> $jobs
 */
$offColumn = static function (?array $off, string $date, int $techId, array $jobs, int $startMin, int $endMin, int $pxPerHour) use ($e, $offIcon): void {
    if ($off === null) {
        return;
    }
    $px = static fn (int $min): int => (int) round(($min - $startMin) / 60 * $pxPerHour);
    if (!$off['full']) {
        foreach ($off['ranges'] as [$a, $b]) {
            [$a, $b] = [max($a, $startMin), min($b, $endMin)];
            if ($b > $a) {
                echo '<div class="kn-plan-offpart" style="top: ' . $px($a) . 'px; height: ' . ($px($b) - $px($a)) . 'px">Absent</div>';
            }
        }

        return;
    }
    $need = 124;
    $free = 0;
    $spot = null;
    $min = static fn (?string $t): int => (int) substr((string) $t, 0, 2) * 60 + (int) substr((string) $t, 3, 2);
    foreach ($jobs as $j) {
        if ($px($min($j['start_local'])) - $free >= $need) {
            $spot = $free;
            break;
        }
        $free = max($free, $px($min($j['end_local'] ?? $j['start_local'])));
    }
    $spot ??= $px($endMin) - $free >= $need ? $free : null;
    if ($spot === null) {
        return; // pas de place : l'en-tête le dit déjà
    }
    $tag = $techId > 0 ? 'a' : 'div';
    ?>
    <<?= $tag ?> class="kn-plan-offnote" style="top: <?= $spot + 14 ?>px"<?= $techId > 0 ? ' href="/admin/techniciens/' . $techId . '#conges" title="Voir ou retirer ce congé"' : '' ?>>
        <?= $offIcon(26) ?>
        <b>En congé</b>
        <span><?= $e(Leave::label($off, $date)) ?></span>
        <?php if ($off['reason'] !== ''): ?><span><?= $e($off['reason']) ?></span><?php endif; ?>
    </<?= $tag ?>>
    <?php
};
