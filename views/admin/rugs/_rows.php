<?php
/**
 * Une étape du suivi, la recherche ou les tapis rendus : un client par ligne.
 *
 * @var array<string,mixed> $data
 * @var string $step
 * @var callable $e
 */
use Keepnew\Rug\RugFollowUp;
use Keepnew\Rug\RugWords;
use Keepnew\Tech\Ui;

$rows = $data['rows'];
$cols = [
    'recevoir' => ['how' => 'Arrivée', 'when' => 'Quand'],
    'atelier' => ['numbers' => 'Numéros', 'how' => 'Où ils sont', 'when' => 'Départ'],
    'partenaire' => ['numbers' => 'Numéros', 'left' => 'Partis le', 'when' => 'Reviennent'],
    'rendre' => ['how' => 'Retour', 'when' => 'Quand', 'due' => 'À encaisser'],
    'rendus' => ['numbers' => 'Numéros', 'how' => 'Retour', 'when' => 'Rendus le', 'due' => 'Prix'],
    'recherche' => ['numbers' => 'Numéros', 'where' => 'Où ils en sont', 'when' => 'Quand'],
][$step];
$url = static fn (int $id): string => '?' . http_build_query(($step === 'recherche' ? ['q' => $data['q']] : ['etape' => $step]) + ['fiche' => $id]);
$p = $data['passage'] ?? null;
?>
<?php if ($step === 'recherche'): ?>
    <p class="kn-tp-found"><?= $rows === [] ? 'Aucun client trouvé' : $e(RugWords::count(count($rows), 'client trouvé', 'clients trouvés')) ?> pour «&nbsp;<?= $e($data['q']) ?>&nbsp;» <a href="/admin/tapis">Effacer</a></p>
<?php endif; ?>
<?php if ($p !== null):
    $out = count($p['out']);
    $in = count($p['back']);
?>
    <div class="kn-tp-call">
        <div>
            <b>Le partenaire passe <?= $e($p['is_today'] ? 'aujourd\'hui' : RugWords::soon($p['date'], $data['today'])) ?></b>
            <p><?= $out + $in === 0 ? 'Rien à emporter ni à rapporter pour l\'instant' : $e(ucfirst(implode(' et ', array_filter([$out > 0 ? 'il emporte ' . $out . ' tapis' : '', $in > 0 ? ($out > 0 ? 'en rapporte ' . $in : 'il rapporte ' . $in . ' tapis') : ''])))) ?></p>
        </div>
        <a class="kn-btn <?= $p['is_today'] ? 'kn-btn-primary' : 'kn-btn-ghost' ?>" href="/admin/tapis/partenaire">Ouvrir le passage</a>
    </div>
<?php endif; ?>
<?php if ($rows !== []): ?>
    <div class="kn-tp-table is-<?= $step ?>">
        <div class="kn-tp-th" aria-hidden="true"><span>Client</span><span>Tapis</span><?php foreach ($cols as $label): ?><span><?= $e($label) ?></span><?php endforeach; ?><span></span></div>
        <?php foreach ($rows as $r): ?>
            <a class="kn-tp-row<?= $r['alert'] ? ' is-alert' : '' ?>" href="<?= $e($url((int) $r['id'])) ?>" data-rug-sheet="<?= (int) $r['id'] ?>">
                <span class="kn-tp-c-name"><b><?= $e($r['name']) ?></b><i class="kn-tp-narrow"> · <?= (int) $r['count'] ?> tapis</i><small><?= $e($r['city']) ?></small></span>
                <span class="kn-tp-c-count"><?= (int) $r['count'] ?></span>
                <?php foreach (array_keys($cols) as $c): ?>
                    <?php if ($c === 'how'): ?><span class="kn-tp-c-how"><?= Ui::icon($r['icon'] ?: 'rug', 20) ?><?= $e($r['how']) ?></span>
                    <?php elseif ($c === 'when'): ?><span class="kn-tp-c-when"><em><?= $e($r['main']) ?></em><?php if ($r['sub'] !== ''): ?><small><?= $e($r['sub']) ?></small><?php endif; ?></span>
                    <?php elseif ($c === 'due'): ?><span class="kn-tp-c-due"><?= $e(Ui::eur((int) $r['due'])) ?></span>
                    <?php elseif ($c === 'where'): ?><span class="kn-tp-c-how"><?= $e($r['step'] === 'rendus' ? 'Rendus' : (RugFollowUp::STEPS[$r['step']] ?? '')) ?></span>
                    <?php elseif ($c === 'left'): ?><span class="kn-tp-c-left"><i>Partis </i><?= $e($r['left']) ?></span>
                    <?php else: ?><span class="kn-tp-c-num"><?= $e($r['numbers']) ?></span><?php endif; ?>
                <?php endforeach; ?>
                <span class="kn-tp-c-go"><?= Ui::icon('next', 18) ?></span>
            </a>
        <?php endforeach; ?>
    </div>
<?php elseif ($step !== 'recherche'): ?>
    <div class="kn-tp-empty"><h2><?= $e(['recevoir' => 'Aucun tapis attendu', 'atelier' => 'Aucun tapis à l\'atelier', 'partenaire' => 'Aucun tapis chez le partenaire', 'rendre' => 'Aucun tapis à rendre', 'rendus' => 'Aucun tapis rendu'][$step]) ?></h2></div>
<?php endif; ?>
<?php if ($step === 'rendre'): ?><p class="kn-tp-more"><a href="/admin/tapis?etape=rendus">Voir les tapis déjà rendus</a></p>
<?php elseif ($step === 'rendus'): ?><p class="kn-tp-more"><a href="/admin/tapis?etape=rendre">← Tapis à rendre</a></p><?php endif; ?>
