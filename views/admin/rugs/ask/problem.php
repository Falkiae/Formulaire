<?php
/**
 * Fenêtre : noter un problème sur un tapis.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugWords;
use Keepnew\Tech\Ui;

$o = $data['o'];
$rugs = $data['rugs'];
$_ask = ['title' => 'Signaler un problème', 'sub' => 'Le client n\'est pas prévenu tant que le problème n\'est pas réglé.', 'action' => '/admin/tapis/commande/' . $o['id'] . '/probleme', 'files' => true];
include __DIR__ . '/_open.php';
?>
            <?php if (count($rugs) > 1): ?>
                <label class="kn-field"><span>Quel tapis ?</span><select name="rug_id" required><option value="">Choisir</option><?php foreach ($rugs as $r): ?><option value="<?= (int) $r['id'] ?>"<?= (int) $r['id'] === $data['rug_id'] ? ' selected' : '' ?>><?= $e($r['number'] . ' · ' . RugWords::size($r)) ?></option><?php endforeach; ?></select></label>
            <?php else: ?><input type="hidden" name="rug_id" value="<?= (int) ($rugs[0]['id'] ?? 0) ?>"><?php endif; ?>
            <div class="kn-tp-def">
                <label class="kn-field"><span>Quel problème ?</span><input type="text" name="anomaly" maxlength="250" placeholder="Tache qui reste, frange abîmée…" required></label>
                <label class="kn-btn kn-btn-ghost kn-tp-photo"><?= Ui::icon('camera', 18) ?><span data-rug-photo-name>Photo</span><input type="file" name="photo" accept="image/*" capture="environment"></label>
            </div>
<?php $_go = 'Noter le problème';
include __DIR__ . '/_close.php'; ?>
