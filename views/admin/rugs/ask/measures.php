<?php
/**
 * Fenêtre : corriger les mesures d'un tapis, ajouter une photo.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$r = $data['rug'];
$_ask = ['title' => 'Tapis ' . $r['number'], 'sub' => 'Le prix est recalculé. Le client n\'est pas prévenu.', 'action' => '/admin/tapis/tapis/' . (int) $r['id'] . '/modifier', 'files' => true];
include __DIR__ . '/_open.php';
?>
            <div class="kn-tp-3">
                <label class="kn-field"><span>Longueur (cm)</span><input type="number" name="length" min="20" max="2000" value="<?= (int) ($r['length_cm'] ?? $r['announced_length_cm']) ?>" inputmode="numeric" required></label>
                <label class="kn-field"><span>Largeur (cm)</span><input type="number" name="width" min="20" max="2000" value="<?= (int) ($r['width_cm'] ?? $r['announced_width_cm']) ?>" inputmode="numeric" required></label>
                <label class="kn-field"><span>Matière</span><input type="text" name="material" maxlength="60" value="<?= $e($r['material'] ?? '') ?>"></label>
            </div>
            <div class="kn-tp-def">
                <label class="kn-field"><span>Défauts constatés</span><input type="text" name="defects" maxlength="500" value="<?= $e($r['defects'] ?? '') ?>"></label>
                <label class="kn-btn kn-btn-ghost kn-tp-photo"><?= Ui::icon('camera', 18) ?><span data-rug-photo-name>Photo</span><input type="file" name="photo" accept="image/*" capture="environment"></label>
            </div>
<?php $_go = 'Enregistrer';
include __DIR__ . '/_close.php'; ?>
