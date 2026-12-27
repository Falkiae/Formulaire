<?php
/**
 * Mesurer, photographier : un bloc par tapis à emporter, et un tapis en plus.
 * Le prix se met à jour pendant la saisie (tech.js, [data-rug]).
 *
 * @var list<array<string,mixed>> $toCollect
 * @var \Keepnew\Rug\RugPricing $pricing
 * @var callable $e
 */
use Keepnew\Tech\Ui;

$rugMaterials = ['Laine', 'Soie', 'Coton', 'Synthétique', 'Jute / sisal', 'Viscose', 'Cuir / peau'];
$rugRates = json_encode(['tiers' => $pricing->tiers(), 'min' => $pricing->minRugCents()], JSON_THROW_ON_ERROR);
$rugBlock = static function (string $name, string $photo, ?array $r) use ($e): void { ?>
    <div class="tk-rug-dims">
        <label class="tk-field"><span>Longueur (cm)</span><input type="number" inputmode="numeric" min="20" max="2000" name="<?= $name ?>[length]" value="<?= $r !== null ? (int) $r['announced_length_cm'] : '' ?>" data-dim></label>
        <label class="tk-field"><span>Largeur (cm)</span><input type="number" inputmode="numeric" min="20" max="2000" name="<?= $name ?>[width]" value="<?= $r !== null ? (int) $r['announced_width_cm'] : '' ?>" data-dim></label>
    </div>
    <p class="tk-rug-price" data-price aria-live="polite" hidden></p>
    <?php if ($r !== null): ?><small class="tk-muted">Annoncé <?= (int) $r['announced_length_cm'] ?> × <?= (int) $r['announced_width_cm'] ?> cm. Prix différent : le client est prévenu par e-mail.</small><?php endif; ?>
    <label class="tk-addphoto is-wide"><?= Ui::icon('camera', 20) ?><span>Photo du tapis</span><input type="file" name="<?= $photo ?>" accept="image/*" capture="environment"></label>
    <div class="tk-fields is-two">
        <label class="tk-field"><span>Matière</span><input name="<?= $name ?>[material]" list="kn-materials" maxlength="60" autocomplete="off"></label>
        <label class="tk-field"><span>Défauts</span><input name="<?= $name ?>[defects]" maxlength="500" placeholder="Trou, franges…" autocomplete="off"></label>
    </div>
<?php };
?>
<div class="tk-stack" data-rugs="<?= $e($rugRates) ?>">
    <?php foreach ($toCollect as $r): ?>
        <section class="tk-card" data-rug aria-labelledby="h-rug<?= (int) $r['id'] ?>">
            <h2 id="h-rug<?= (int) $r['id'] ?>">Tapis <?= (int) $r['position'] ?></h2>
            <?php if (trim((string) ($r['client_note'] ?? '')) !== ''): ?><span class="tk-note">Client : <?= $e($r['client_note']) ?></span><?php endif; ?>
            <div class="tk-stack" data-rug-body><?php $rugBlock('rug[' . (int) $r['id'] . ']', 'photo_' . (int) $r['id'], $r); ?></div>
            <label class="tk-check"><input type="checkbox" name="rug[<?= (int) $r['id'] ?>][absent]" value="1" data-rug-skip><span>Le client ne confie pas ce tapis</span></label>
        </section>
    <?php endforeach; ?>
    <details class="tk-card tk-more" data-rug>
        <summary>+ Le client donne un tapis en plus</summary>
        <div class="tk-stack" data-rug-body><?php $rugBlock('extra[0]', 'photo_new0', null); ?></div>
    </details>
    <datalist id="kn-materials"><?php foreach ($rugMaterials as $m): ?><option value="<?= $e($m) ?>"><?php endforeach; ?></datalist>
</div>
