<?php
/**
 * Vue : app technicien, un arrêt de tournée tapis.
 * Enlèvement : mesurer, photographier, numéroter. Retour : encaisser et rendre.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugTourService;

$s = $data['stop'];
$o = $data['order'];
$rugs = $data['rugs'];
$detail = $data['detail'];
$isPickup = $s['kind'] === 'pickup';
$locked = $data['locked'] ?? null;
// Actions possibles : arrêt prévu, dans une tournée validée du jour.
$open = $s['status'] === 'planned' && $locked === null;
$eur = static fn (int $c): string => str_replace(',00', '', number_format($c / 100, 2, ',', ' ')) . ' €';
$tel = 'tel:' . preg_replace('/[^\d+]/', '', (string) ($s['phone'] ?? ''));
$name = trim(($s['company_name'] ?: '') !== '' ? (string) $s['company_name'] : $s['first_name'] . ' ' . $s['last_name']);
$address = trim(($s['street'] ?? '') . ' ' . ($s['number'] ?? '') . ', ' . ($s['postal_code'] ?? '') . ' ' . ($s['city'] ?? ''), ' ,');
$toCollect = array_values(array_filter($rugs, static fn (array $r): bool => $r['status'] === 'to_collect'));
$collected = array_values(array_filter($rugs, static fn (array $r): bool => !in_array($r['status'], ['to_collect', 'cancelled'], true) && (string) $r['number'] !== ''));
$materials = ['Laine', 'Soie', 'Coton', 'Synthétique', 'Jute / sisal', 'Viscose', 'Cuir / peau'];

$title = $isPickup ? 'Enlèvement' : 'Retour';
include __DIR__ . '/_head.php';
?>
<body>
    <header class="tk-bar">
        <a class="tk-back" href="/tech/tapis/<?= (int) $s['tour_id'] ?>" aria-label="Retour à la tournée">‹</a>
        <span class="tk-bar-title">
            <b><?= $e($name) ?></b>
            <span><?= $isPickup ? 'Enlèvement' : 'Retour' ?> · <?= $e((string) ($s['city'] ?? '')) ?></span>
        </span>
        <?php if ($s['status'] !== 'planned'): ?><span class="tk-st <?= $s['status'] === 'done' ? 'completed' : 'no_show' ?>"><?= $s['status'] === 'done' ? 'Fait' : ($s['status'] === 'absent' ? 'Absent' : 'Annulé') ?></span><?php endif; ?>
    </header>

    <main class="tk-main<?= $open ? ' has-foot' : '' ?>">
        <?php if (!empty($data['flash'])): ?><p class="tk-flash" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['flash_error'])): ?><p class="tk-flash is-error" role="alert"><?= $e($data['flash_error']) ?></p><?php endif; ?>
        <?php if ($locked !== null && empty($data['flash_error'])): ?><p class="tk-flash is-error" role="status"><?= $e($locked) ?></p><?php endif; ?>
        <?php if ($s['status'] === 'cancelled'): ?><p class="tk-flash is-error" role="status">Ce client a été retiré de la tournée : ne passez pas chez lui.</p><?php endif; ?>

        <section class="tk-card">
            <span><?= $e($address) ?></span>
            <?php if (trim((string) ($s['access_notes'] ?? '')) !== ''): ?><span class="tk-note">Accès : <?= $e($s['access_notes']) ?></span><?php endif; ?>
            <?php if (trim((string) ($o['notes'] ?? '')) !== ''): ?><span class="tk-note">Note : <?= $e($o['notes']) ?></span><?php endif; ?>
            <div class="tk-btns">
                <a class="tk-btn" href="https://www.google.com/maps/dir/?api=1&amp;destination=<?= $e(urlencode(($s['lat'] && $s['lng']) ? $s['lat'] . ',' . $s['lng'] : $address)) ?>" target="_blank" rel="noopener">Itinéraire</a>
                <?php if (!empty($s['phone'])): ?><a class="tk-btn" href="<?= $e($tel) ?>">Appeler</a><?php endif; ?>
            </div>
        </section>

        <?php if ($isPickup && $collected !== []): ?>
            <section class="tk-card tk-rug-numbers" aria-labelledby="h-num">
                <h2 id="h-num">Numéros à écrire sur les étiquettes</h2>
                <?php foreach ($collected as $r): ?>
                    <p class="tk-rug-num"><b><?= $e((string) $r['number']) ?></b> <span><?= $e(RugService::size($r)) ?><?= $r['material'] ? ' · ' . $e($r['material']) : '' ?></span></p>
                <?php endforeach; ?>
                <p class="tk-muted" style="margin:0;">Total revu : <?= $e($eur((int) $detail['due'])) ?></p>
                <a class="tk-cta" href="/tech/tapis/<?= (int) $s['tour_id'] ?>">Arrêt suivant</a>
            </section>
        <?php endif; ?>

        <?php if ($isPickup && $open && $toCollect !== []): ?>
            <form id="kn-collect" method="post" action="/tech/tapis/arret/<?= (int) $s['id'] ?>/collecter" enctype="multipart/form-data" class="tk-rug-form">
                <?= $data['csrf'] ?>
                <h2 class="tk-label">Mesurer chaque tapis</h2>
                <p class="tk-muted" style="margin:0;">Mesures annoncées par le client déjà remplies : corrigez si besoin. Un prix différent est recalculé et envoyé au client.</p>
                <?php foreach ($toCollect as $r): ?>
                    <?php $rid = (int) $r['id']; ?>
                    <fieldset class="tk-card tk-rug-item">
                        <legend>Tapis <?= (int) $r['position'] ?> <small>annoncé <?= (int) $r['announced_length_cm'] ?> × <?= (int) $r['announced_width_cm'] ?> cm</small></legend>
                        <?php if (trim((string) ($r['client_note'] ?? '')) !== ''): ?><span class="tk-note">Client : <?= $e($r['client_note']) ?></span><?php endif; ?>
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

        <?php if (!$isPickup): ?>
            <section class="tk-card" aria-labelledby="h-rugs">
                <h2 id="h-rugs">Tapis à rendre</h2>
                <?php foreach ($rugs as $r): if ($r['status'] === 'cancelled') { continue; } ?>
                    <div class="tk-line"><span><b><?= $e((string) $r['number']) ?></b> · <?= $e(RugService::size($r)) ?></span><span class="tk-line-price"><?= $e($eur((int) $r['price_cents'])) ?></span></div>
                <?php endforeach; ?>
                <?php if ((int) $detail['minimum'] > 0): ?><div class="tk-line"><span>Minimum de commande</span><span class="tk-line-price">+ <?= $e($eur((int) $detail['minimum'])) ?></span></div><?php endif; ?>
                <?php if ((int) $detail['fee'] > 0): ?><div class="tk-line"><span>Frais de déplacement</span><span class="tk-line-price">+ <?= $e($eur((int) $detail['fee'])) ?></span></div><?php endif; ?>
                <div class="tk-total"><b>À encaisser</b><b><?= $e($eur((int) $detail['due'])) ?></b></div>
            </section>
            <?php if ($open): ?>
                <form id="kn-giveback" method="post" action="/tech/tapis/arret/<?= (int) $s['id'] ?>/rendre">
                    <?= $data['csrf'] ?>
                    <fieldset class="tk-pay">
                        <legend>Comment le client paie ?</legend>
                        <div class="tk-pay-grid">
                            <?php foreach ($data['methods'] as $k => $label): ?>
                                <label class="tk-choice"><input type="radio" name="method" value="<?= $e($k) ?>" required> <?= $e($label) ?></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                </form>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($open): ?>
            <form method="post" action="/tech/tapis/arret/<?= (int) $s['id'] ?>/absent" onsubmit="return confirm('Personne sur place ? Le bureau rappellera le client.');" style="text-align:center;">
                <?= $data['csrf'] ?>
                <button class="tk-link tk-danger-link" type="submit">Client absent</button>
            </form>
        <?php endif; ?>
    </main>

    <?php if ($open && ($isPickup ? $toCollect !== [] : true)): ?>
        <div class="tk-foot">
            <button class="tk-cta" type="submit" form="<?= $isPickup ? 'kn-collect' : 'kn-giveback' ?>"><?= $isPickup ? 'Tapis pris : enregistrer' : 'Tapis rendus et payés' ?></button>
            <span class="tk-foot-hint"><?= $isPickup ? 'Les numéros à écrire s\'affichent ensuite' : 'Le brouillon de facture part au bureau' ?></span>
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
