<?php
/**
 * Vue : app technicien, tapis à emporter pendant un rendez-vous à domicile.
 * Mesurer, photographier, numéroter : les tapis passent « Emporté ».
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService;

$j = $data['job'];
$o = $data['order'];
$toCollect = array_values(array_filter($data['rugs'], static fn (array $r): bool => $r['status'] === 'to_collect'));
$name = trim(($j['company_name'] ?: '') !== '' ? (string) $j['company_name'] : $j['first_name'] . ' ' . $j['last_name']);
$materials = ['Laine', 'Soie', 'Coton', 'Synthétique', 'Jute / sisal', 'Viscose', 'Cuir / peau'];

$title = 'Tapis à emporter';
include __DIR__ . '/_head.php';
?>
<body>
    <header class="tk-bar">
        <a class="tk-back" href="/tech/job/<?= (int) $j['id'] ?>" aria-label="Retour au rendez-vous">‹</a>
        <span class="tk-bar-title">
            <b><?= $e($name) ?></b>
            <span>Tapis à emporter</span>
        </span>
    </header>

    <main class="tk-main<?= $toCollect !== [] ? ' has-foot' : '' ?>">
        <?php if (!empty($data['flash_error'])): ?><p class="tk-flash is-error" role="alert"><?= $e($data['flash_error']) ?></p><?php endif; ?>
        <?php if ($toCollect === []): ?>
            <section class="tk-card"><p style="margin:0;">Les tapis de ce rendez-vous sont déjà emportés.</p><a class="tk-cta" href="/tech/job/<?= (int) $j['id'] ?>">Retour au rendez-vous</a></section>
        <?php else: ?>
            <form id="kn-collect" method="post" action="/tech/tapis/rdv/<?= (int) $j['id'] ?>/emporter" enctype="multipart/form-data" class="tk-rug-form">
                <?= $data['csrf'] ?>
                <h2 class="tk-label">Mesurer chaque tapis</h2>
                <p class="tk-muted" style="margin:0;">Mesures annoncées par le client déjà remplies : corrigez si besoin. Le prix est recalculé et envoyé au client. Les tapis se paient au retour.</p>
                <?php foreach ($toCollect as $r): ?>
                    <?php $rid = (int) $r['id']; ?>
                    <fieldset class="tk-card tk-rug-item">
                        <legend>Tapis <?= (int) $r['position'] ?> <small>annoncé <?= (int) $r['announced_length_cm'] ?> × <?= (int) $r['announced_width_cm'] ?> cm</small></legend>
                        <div class="tk-rug-dims">
                            <label class="tk-field">Longueur (cm)<input type="number" inputmode="numeric" min="20" max="2000" name="rug[<?= $rid ?>][length]" value="<?= (int) $r['announced_length_cm'] ?>"></label>
                            <label class="tk-field">Largeur (cm)<input type="number" inputmode="numeric" min="20" max="2000" name="rug[<?= $rid ?>][width]" value="<?= (int) $r['announced_width_cm'] ?>"></label>
                        </div>
                        <label class="tk-field">Matière<input name="rug[<?= $rid ?>][material]" list="kn-materials" maxlength="60" autocomplete="off"></label>
                        <label class="tk-field">Défauts déjà présents<input name="rug[<?= $rid ?>][defects]" maxlength="500" placeholder="Franges abîmées, trou, décoloration…"></label>
                        <label class="tk-addphoto">📷&nbsp; Photo du tapis<input type="file" name="photo_<?= $rid ?>" accept="image/*" capture="environment"></label>
                        <label class="tk-rug-skip"><input type="checkbox" name="rug[<?= $rid ?>][absent]" value="1"> Le client ne confie pas ce tapis</label>
                    </fieldset>
                <?php endforeach; ?>
                <details class="tk-card tk-rug-extra">
                    <summary>+ Le client donne un tapis en plus</summary>
                    <div class="tk-rug-dims">
                        <label class="tk-field">Longueur (cm)<input type="number" inputmode="numeric" min="20" max="2000" name="extra[0][length]"></label>
                        <label class="tk-field">Largeur (cm)<input type="number" inputmode="numeric" min="20" max="2000" name="extra[0][width]"></label>
                    </div>
                    <label class="tk-field">Matière<input name="extra[0][material]" list="kn-materials" maxlength="60" autocomplete="off"></label>
                    <label class="tk-field">Défauts déjà présents<input name="extra[0][defects]" maxlength="500"></label>
                    <label class="tk-addphoto">📷&nbsp; Photo du tapis<input type="file" name="photo_new0" accept="image/*" capture="environment"></label>
                </details>
                <datalist id="kn-materials"><?php foreach ($materials as $m): ?><option value="<?= $e($m) ?>"><?php endforeach; ?></datalist>
            </form>
        <?php endif; ?>
    </main>

    <?php if ($toCollect !== []): ?>
        <div class="tk-foot">
            <button class="tk-cta" type="submit" form="kn-collect">Tapis emportés : enregistrer</button>
            <span class="tk-foot-hint">Ensuite : écrire les numéros sur les étiquettes</span>
        </div>
    <?php endif; ?>
    <script>
    document.querySelectorAll('.tk-addphoto input[type=file]').forEach(function (i) {
        i.addEventListener('change', function () {
            var l = i.closest('.tk-addphoto');
            if (i.files && i.files.length) { l.classList.add('is-set'); l.firstChild.nodeValue = '✓ Photo prise '; }
        });
    });
    </script>
</body>
</html>
