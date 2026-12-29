<?php
/**
 * Fenêtre : le client est arrivé (ou les tapis sont chez nous), on mesure.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugWords;
use Keepnew\Tech\Ui;

$o = $data['o'];
$rugs = $data['rugs'];
$n = count($rugs);
$price = $data['price'];
$_ask = [
    'title' => $o['home'] ? $n . ' tapis de ' . $o['name'] : $o['name'] . ' apporte ' . $n . ' tapis',
    'sub' => $n === 1 ? 'Annoncé : ' . RugWords::size($rugs[0]) : 'Mesurez chaque tapis.',
    'action' => '/admin/tapis/commande/' . $o['id'] . '/collecter', 'files' => true,
    'attr' => ' data-rug-price="/admin/tapis/commande/' . $o['id'] . '/prix"',
];
include __DIR__ . '/_open.php';
?>
            <?php foreach ($rugs as $i => $r): $rid = (int) $r['id']; ?>
                <fieldset class="kn-tp-measure">
                    <?php if ($n > 1): ?><legend>Tapis <?= $i + 1 ?> <small>annoncé <?= $e(RugWords::size($r)) ?></small></legend><?php endif; ?>
                    <?php if (trim((string) $r['client_note']) !== ''): ?><p class="kn-muted">Le client précise : «&nbsp;<?= $e($r['client_note']) ?>&nbsp;»</p><?php endif; ?>
                    <div class="kn-tp-3">
                        <label class="kn-field"><span>Longueur (cm)</span><input type="number" name="rug[<?= $rid ?>][length]" min="20" max="2000" value="<?= (int) $r['announced_length_cm'] ?>" inputmode="numeric" required></label>
                        <label class="kn-field"><span>Largeur (cm)</span><input type="number" name="rug[<?= $rid ?>][width]" min="20" max="2000" value="<?= (int) $r['announced_width_cm'] ?>" inputmode="numeric" required></label>
                        <label class="kn-field"><span>Matière</span><input type="text" name="rug[<?= $rid ?>][material]" maxlength="60" list="kn-tp-materials" placeholder="Laine…"></label>
                    </div>
                    <div class="kn-tp-def">
                        <label class="kn-field"><span>Défauts constatés</span><input type="text" name="rug[<?= $rid ?>][defects]" maxlength="500" placeholder="Taches, franges, trous…"></label>
                        <label class="kn-btn kn-btn-ghost kn-tp-photo"><?= Ui::icon('camera', 18) ?><span data-rug-photo-name>Photo</span><input type="file" name="photo_<?= $rid ?>" accept="image/*" capture="environment"></label>
                    </div>
                    <?php if ($n > 1): ?><label class="kn-ask-check"><input type="checkbox" name="rug[<?= $rid ?>][absent]" value="1"> <span>Ce tapis n'est finalement pas là</span></label><?php endif; ?>
                </fieldset>
            <?php endforeach; ?>
            <datalist id="kn-tp-materials"><option value="Laine"><option value="Coton"><option value="Synthétique"><option value="Soie"><option value="Viscose"><option value="Jute"></datalist>
            <div class="kn-tp-box kn-tp-price" aria-live="polite">
                <div><b data-price-title>Mesures comme annoncées</b><p data-price-sub>Le prix ne change pas. Le client reçoit <?= $n > 1 ? 'les numéros' : 'le numéro' ?> et les mesures par e-mail.</p></div>
                <strong data-price-total><?= $e(Ui::eur((int) $price['total'])) ?></strong>
            </div>
            <p class="kn-tp-hint"><?= $n > 1 ? 'Les numéros s\'affichent après l\'enregistrement : écrivez-les sur les étiquettes.' : 'Le numéro s\'affiche après l\'enregistrement : écrivez-le sur l\'étiquette.' ?></p>
            <?php if ($o['status'] === 'open'): ?><p class="kn-tp-hint"><a href="/admin/tapis/commande/<?= $o['id'] ?>/date?back=<?= $e(rawurlencode($data['page'])) ?>" data-ask>Pas arrivé ? Changer la date</a></p><?php endif; ?>
<?php $_go = 'Enregistrer l\'arrivée';
include __DIR__ . '/_close.php'; ?>
