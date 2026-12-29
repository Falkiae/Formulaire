<?php
/**
 * Fenêtre : remettre un tapis à la bonne étape (erreur de clic).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService;

$r = $data['rug'];
$_ask = ['title' => 'Corriger l\'étape' . ($r['number'] ? ' de ' . $r['number'] : ''), 'sub' => 'Pour réparer une erreur. Le client n\'est prévenu que si tous ses tapis deviennent prêts.', 'action' => '/admin/tapis/tapis/' . (int) $r['id'] . '/etape'];
include __DIR__ . '/_open.php';
?>
            <label class="kn-field"><span>Où est ce tapis ?</span>
                <select name="status">
                    <?php foreach (RugService::STATUSES as $key => $label): ?>
                        <?php if (!in_array($key, ['returned', 'cancelled'], true)): ?><option value="<?= $e($key) ?>"<?= $key === $r['status'] ? ' selected' : '' ?>><?= $e(['to_collect' => 'Pas encore reçu', 'taken' => 'Dans une camionnette', 'control' => 'Revenu du partenaire, à contrôler'][$key] ?? $label) ?></option><?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </label>
<?php $_go = 'Corriger';
include __DIR__ . '/_close.php'; ?>
