<?php
/**
 * Fenêtre : ajouter une tournée un jour qui n'est pas dans les réglages.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$_ask = ['title' => 'Tournée exceptionnelle', 'sub' => 'Un jour en plus de vos tournées habituelles. Les clients peuvent la choisir en ligne.', 'action' => '/admin/tapis/tournees/extra'];
include __DIR__ . '/_open.php';
?>
            <div class="kn-tp-3">
                <label class="kn-field"><span>Date</span><input type="date" name="date" min="<?= $e($data['today']) ?>" required></label>
                <label class="kn-field"><span>De</span><input type="time" name="from" value="09:00" required></label>
                <label class="kn-field"><span>À</span><input type="time" name="to" value="12:30" required></label>
            </div>
            <label class="kn-field"><span>Qui la fait ?</span><select name="technician_id"><option value="">À choisir plus tard</option><?php foreach ($data['technicians'] as $t): ?><option value="<?= (int) $t['id'] ?>"><?= $e($t['name']) ?></option><?php endforeach; ?></select></label>
<?php $_go = 'Ajouter la tournée';
include __DIR__ . '/_close.php'; ?>
