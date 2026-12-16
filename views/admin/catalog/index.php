<?php
/**
 * Vue : catalogue des services — un onglet par catégorie, une carte par
 * service (photo, tailles, lieux, prix « dès », En ligne / Masqué), dans
 * l'ordre affiché sur le formulaire client.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Money;

$vat = (int) $data['vat_rate_bp'];
$eur = static function (int $htCents) use ($vat): string {
    $c = Money::addVat($htCents, $vat);
    // Arrondi à l'euro pour l'affichage « dès » : 109,99 € s'affiche 110 €.
    $r = (int) round($c / 100);

    return abs($c - $r * 100) <= 1 ? $r . ' €' : number_format($c / 100, 2, ',', ' ') . ' €';
};
$dur = static function (int $min): string {
    if ($min <= 0) {
        return '';
    }
    $h = intdiv($min, 60);
    $m = $min % 60;

    return $h > 0 ? ($m > 0 ? $h . ' h ' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : $h . ' h') : $m . ' min';
};
$catById = [];
foreach ($data['categories'] as $c) {
    $catById[(int) $c['id']] = $c;
}
$current = $catById[(int) $data['current']] ?? null;
$services = $data['services'];
$online = count(array_filter($services, static fn (array $s): bool => (int) $s['is_active'] === 1));
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Services — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-svc">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Services</h1>
                <p class="kn-cl-sub">Ce que vos clients peuvent réserver en ligne, dans l'ordre affiché sur le formulaire.</p>
            </div>
            <div class="kn-svc-head-actions">
                <a class="kn-btn kn-btn-ghost" href="/admin/extras">Options et extras</a>
                <button type="button" class="kn-btn kn-btn-primary" data-kn-open="svc-new">+ Nouveau service</button>
            </div>
        </header>

        <dialog class="kn-svc-dialog" id="svc-new" aria-labelledby="svc-new-t">
            <form method="post" action="/admin/catalogue/service">
                <?= $data['csrf'] ?>
                <h2 id="svc-new-t">Nouveau service</h2>
                <div class="kn-field">
                    <label for="svc_name">Nom affiché au client</label>
                    <input type="text" id="svc_name" name="name" required placeholder="Ex. Nettoyage de tapis">
                </div>
                <div class="kn-field">
                    <label for="svc_cat">Catégorie</label>
                    <select id="svc_cat" name="category_id" required>
                        <?php foreach ($data['categories'] as $c): ?>
                            <option value="<?= (int) $c['id'] ?>"<?= (int) $c['id'] === (int) $data['current'] ? ' selected' : '' ?>><?= $e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="kn-grid kn-grid-2">
                    <div class="kn-field">
                        <label for="svc_price">Prix de départ (€ TVAC)</label>
                        <input type="text" id="svc_price" name="base_price" inputmode="decimal" placeholder="0">
                    </div>
                    <div class="kn-field">
                        <label for="svc_dur">Durée (min)</label>
                        <input type="number" id="svc_dur" name="base_duration" min="0" step="15" value="60">
                    </div>
                </div>
                <p class="kn-cf-hint">Le service reste masqué tant que vous ne l'avez pas mis en ligne. Vous complétez ensuite tailles, options et photo.</p>
                <div class="kn-svc-dialog-actions">
                    <button type="button" class="kn-btn kn-btn-ghost" data-kn-close>Annuler</button>
                    <button type="submit" class="kn-btn kn-btn-primary">Créer et configurer</button>
                </div>
            </form>
        </dialog>

        <nav aria-label="Catégories">
            <ul class="kn-jl-tabs kn-svc-tabs">
                <?php foreach ($data['tabs'] as $t): ?>
                    <li><a href="/admin/catalogue?categorie=<?= (int) $t['id'] ?>"<?= (int) $t['id'] === (int) $data['current'] ? ' aria-current="page"' : '' ?><?= (int) ($t['is_visible'] ?? 1) !== 1 ? ' class="is-hidden" title="Catégorie masquée du formulaire"' : '' ?>>
                        <?= $e($t['name']) ?> <span class="kn-jl-n"><?= (int) ($data['counts'][(int) $t['id']] ?? 0) ?></span>
                    </a></li>
                <?php endforeach; ?>
                <li><a href="#cat-new" class="kn-svc-tab-add" data-kn-open="cat-new">+ Catégorie</a></li>
            </ul>
        </nav>

        <dialog class="kn-svc-dialog" id="cat-new" aria-labelledby="cat-new-t">
            <form method="post" action="/admin/catalogue/categorie" enctype="multipart/form-data">
                <?= $data['csrf'] ?>
                <h2 id="cat-new-t">Nouvelle catégorie</h2>
                <div class="kn-field">
                    <label for="cat_name">Nom</label>
                    <input type="text" id="cat_name" name="name" required placeholder="Ex. Tapis et moquettes">
                </div>
                <input type="hidden" name="parent_id" value="0">
                <div class="kn-field">
                    <label for="cat_image">Photo (facultatif)</label>
                    <input type="file" id="cat_image" name="image" accept="image/jpeg,image/png,image/webp">
                </div>
                <label class="kn-check"><input type="checkbox" name="is_visible" value="1" checked> Visible sur le formulaire</label>
                <div class="kn-svc-dialog-actions">
                    <button type="button" class="kn-btn kn-btn-ghost" data-kn-close>Annuler</button>
                    <button type="submit" class="kn-btn kn-btn-primary">Créer la catégorie</button>
                </div>
            </form>
        </dialog>

        <?php if ($current !== null): ?>
            <div class="kn-svc-cathead">
                <p>
                    <b><?= $e($current['name']) ?></b>
                    · <?= count($services) ?> service<?= count($services) > 1 ? 's' : '' ?><?= $online !== count($services) ? ', ' . $online . ' en ligne' : '' ?>
                    <?php if ((int) ($current['is_visible'] ?? 1) !== 1): ?> · <span class="kn-cf-warn">catégorie masquée du formulaire</span><?php endif; ?>
                </p>
                <a href="/admin/catalogue/categorie/<?= (int) $current['id'] ?>" class="kn-cf-link">Modifier la catégorie</a>
            </div>
        <?php endif; ?>

        <?php if ($services === []): ?>
            <div class="kn-jl-empty">
                <p>Aucun service dans cette catégorie.</p>
                <p><button type="button" class="kn-btn kn-btn-primary kn-btn-sm" data-kn-open="svc-new">+ Nouveau service</button></p>
            </div>
        <?php else: ?>
            <p class="kn-svc-hint">Glissez une carte par sa poignée, ou utilisez les flèches, pour changer l'ordre.</p>
            <ol class="kn-svc-list" data-reorder="/admin/catalogue/services/ordre" data-reorder-item="li" data-reorder-label="service">
                <?php foreach ($services as $s): ?>
                    <?php
                    $sid = (int) $s['id'];
                    $sum = $data['summary'][$sid] ?? ['variants' => 0, 'min_delta' => 0, 'max_delta' => 0, 'min_dur' => 0, 'max_dur' => 0, 'modes' => [], 'extras' => 0];
                    $modes = $sum['modes'];
                    $quote = $s['booking_mode'] === 'request';
                    // Prix « dès » : le moins cher des lieux, plus la plus petite taille.
                    $starts = [];
                    $durs = [];
                    foreach ($modes as $m) {
                        $starts[] = $m['price_cents'] !== null ? (int) $m['price_cents'] : (int) $s['base_price_cents'];
                        $durs[] = $m['active_duration_min'] !== null ? (int) $m['active_duration_min'] : (int) $s['base_duration_min'];
                    }
                    $from = ($starts !== [] ? min($starts) : (int) $s['base_price_cents']) + ($sum['variants'] > 0 ? $sum['min_delta'] : 0);
                    $fromDur = ($durs !== [] ? min($durs) : (int) $s['base_duration_min']) + ($sum['variants'] > 0 ? $sum['min_dur'] : 0);
                    $fixed = $sum['variants'] === 0 || $sum['min_delta'] === $sum['max_delta'];
                    $bits = [];
                    if ($sum['variants'] > 0) {
                        $bits[] = $sum['variants'] . ' taille' . ($sum['variants'] > 1 ? 's' : '');
                    }
                    if ($sum['extras'] > 0) {
                        $bits[] = $sum['extras'] . ' option' . ($sum['extras'] > 1 ? 's' : '');
                    }
                    if ($fromDur > 0) {
                        $bits[] = ($sum['variants'] > 0 && $sum['min_dur'] !== $sum['max_dur'] ? 'dès ' : '') . $dur($fromDur);
                    }
                    if ($quote) {
                        $bits[] = 'sur devis';
                    }
                    $on = (int) $s['is_active'] === 1;
                    ?>
                    <li class="kn-svc-card<?= $on ? '' : ' is-off' ?>" id="svc-<?= $sid ?>" data-id="<?= $sid ?>" data-reorder-name="<?= $e($s['name']) ?>" draggable="true">
                        <span class="kn-svc-grip" aria-hidden="true" title="Glisser pour déplacer">⠿</span>
                        <a class="kn-svc-thumb" href="/admin/catalogue/service/<?= $sid ?>" tabindex="-1" aria-hidden="true">
                            <?php if (($s['image_path'] ?? '') !== ''): ?>
                                <img src="/uploads/<?= $e($s['image_path']) ?>" alt="" loading="lazy">
                            <?php else: ?>
                                <span><?= $e(mb_strtoupper(mb_substr((string) $s['name'], 0, 1))) ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="kn-svc-main">
                            <a class="kn-svc-name" href="/admin/catalogue/service/<?= $sid ?>"><?= $e($s['name']) ?></a>
                            <?php if (($s['badge_label'] ?? '') !== ''): ?><span class="kn-cl-tag"><?= $e($s['badge_label']) ?></span><?php endif; ?>
                            <small><?= $e(implode(' · ', $bits)) ?></small>
                        </div>
                        <div class="kn-svc-where">
                            <?php if (isset($modes['onsite'])): ?><span class="kn-svc-place">À domicile</span><?php endif; ?>
                            <?php if (isset($modes['workshop'])): ?><span class="kn-svc-place is-shop">Atelier</span><?php endif; ?>
                        </div>
                        <div class="kn-svc-price">
                            <?php if ($quote && $from <= 0): ?>
                                <b>Sur devis</b>
                            <?php else: ?>
                                <?php if (!$fixed || count(array_unique($starts)) > 1): ?><small>dès</small><?php endif; ?>
                                <b><?= $e($eur($from)) ?></b>
                            <?php endif; ?>
                        </div>
                        <form method="post" action="/admin/catalogue/service/<?= $sid ?>/visibilite" class="kn-svc-toggle">
                            <?= $data['csrf'] ?>
                            <button type="submit" role="switch" aria-checked="<?= $on ? 'true' : 'false' ?>" aria-label="<?= $e(($on ? 'Masquer ' : 'Mettre en ligne ') . $s['name']) ?>">
                                <span class="kn-svc-switch" aria-hidden="true"></span>
                                <span><?= $on ? 'En ligne' : 'Masqué' ?></span>
                            </button>
                        </form>
                        <details class="kn-svc-menu">
                            <summary aria-label="Autres actions pour <?= $e($s['name']) ?>">⋯</summary>
                            <div class="kn-svc-menu-pop">
                                <a href="/admin/catalogue/service/<?= $sid ?>">Modifier</a>
                                <form method="post" action="/admin/catalogue/service/<?= $sid ?>/dupliquer">
                                    <?= $data['csrf'] ?>
                                    <button type="submit">Dupliquer</button>
                                </form>
                                <form method="post" action="/admin/catalogue/service/<?= $sid ?>/supprimer" onsubmit="return confirm('Supprimer « <?= $e(addslashes((string) $s['name'])) ?> » ? S\'il a déjà été commandé, il sera seulement masqué.');">
                                    <?= $data['csrf'] ?>
                                    <button type="submit" class="is-danger">Supprimer</button>
                                </form>
                            </div>
                        </details>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>

        <p class="kn-svc-foot"><a href="/admin/catalogue/importer">Importer la grille tarifaire Keepnew</a> · <a href="/admin/simulateur">Simulateur de prix</a></p>
    </main>

    <script src="/assets/admin-reorder.js" defer></script>
    <script>
        document.querySelectorAll("[data-kn-open]").forEach(function (b) {
            b.addEventListener("click", function (ev) {
                var d = document.getElementById(b.getAttribute("data-kn-open"));
                if (!d || typeof d.showModal !== "function") return;
                ev.preventDefault();
                d.showModal();
                var f = d.querySelector("input:not([type=hidden])");
                if (f) f.focus();
            });
        });
        document.querySelectorAll("[data-kn-close]").forEach(function (b) {
            b.addEventListener("click", function () { b.closest("dialog").close(); });
        });
        // Un seul menu « ⋯ » ouvert à la fois, fermé par un clic ailleurs.
        document.addEventListener("click", function (ev) {
            document.querySelectorAll(".kn-svc-menu[open]").forEach(function (m) {
                if (!m.contains(ev.target)) m.removeAttribute("open");
            });
        });
    </script>
</body>
</html>
