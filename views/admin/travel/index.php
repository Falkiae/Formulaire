<?php
/**
 * Vue : Équipe → Trajets — kilomètres du mois par technicien, les deux lignes
 * de paie, et le détail d'un jour avec la correction des kilomètres.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Money;
use Keepnew\Travel\RoadDistances;
use Keepnew\Travel\TravelRates;

$km = static fn (int $km10): string => number_format($km10 / 10, 1, ',', "\u{00A0}");
$eur = static fn (int $units): string => Money::format(TravelRates::cents($units));
$short = ['', 'Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.', 'Dim.'];
$long = ['', 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];
$months = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
$nth = static fn (string $d): string => (int) substr($d, 8, 2) === 1 ? '1er' : (string) (int) substr($d, 8, 2);
$label = static fn (string $d): string => $short[(int) (new DateTimeImmutable($d))->format('N')] . ' ' . (int) substr($d, 8, 2);
$month = $data['month'];
$tech = $data['tech'];
$day = $data['day'];
$first = new DateTimeImmutable($month . '-01');
$url = static fn (string $m, int $t = 0, string $d = ''): string => '/admin/trajets?' . http_build_query(array_filter(['mois' => $m, 'technicien' => $t ?: null, 'jour' => $d ?: null]));
$techId = $tech['id'] ?? 0;
$driver = ($tech['role'] ?? 'driver') !== 'passenger';
$line = $driver ? 'Mobilité chauffeurs' : 'Mobilité';
$icon = static fn (string $d, int $s = 16): string => '<svg width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
$warn = '<path d="M12 3.5 2.5 20h19L12 3.5zM12 10v4.500M12 17.200v.1"/>';
$any = array_filter($data['techs'], static fn (array $t): bool => $t['days'] !== []) !== [];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Trajets — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-tr">
        <header class="kn-jl-head">
            <div>
                <h1>Trajets</h1>
                <p class="kn-cl-sub">Kilomètres entre les chantiers terminés, par la route la plus courte à 4 minutes près.</p>
            </div>
            <div class="kn-tr-tools">
                <nav class="kn-tr-month" aria-label="Mois">
                    <a href="<?= $e($url($first->modify('-1 month')->format('Y-m'), $techId)) ?>" aria-label="Mois précédent">‹</a>
                    <b><?= $e($data['month_name']) ?></b>
                    <?php if ($data['is_current']): ?><span aria-hidden="true">›</span><?php else: ?><a href="<?= $e($url($first->modify('+1 month')->format('Y-m'), $techId)) ?>" aria-label="Mois suivant">›</a><?php endif; ?>
                </nav>
                <?php if ($any): ?>
                    <a class="kn-btn kn-btn-primary" href="/admin/trajets/export?mois=<?= $e($month) ?>" download><?= $icon('<path d="M12 4v11M7.500 10.500 12 15l4.500-4.500M5 19.500h14"/>', 18) ?>Exporter en Excel</a>
                <?php endif; ?>
            </div>
        </header>

        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error"><?= $e($data['error']) ?></p><?php endif; ?>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php $waiting = $data['left'] > 0 && in_array($data['problem'], [null, 'busy'], true); // le calcul avance, rien n'est en panne ?>
        <?php if ($waiting): ?>
            <p class="kn-alert kn-alert-warning"><span>Calcul en cours : il reste <?= $data['left'] === 1 ? '1 distance' : $data['left'] . ' distances' ?> à mesurer. Rouvrez cette page dans une minute, et attendez la fin avant d'exporter.</span></p>
        <?php elseif ($data['problem'] !== null): ?>
            <p class="kn-alert kn-alert-warning"><span><?= $e(RoadDistances::explain($data['problem'])) ?><?php if (in_array($data['problem'], ['no_key', 'refused'], true)): ?> <a href="/admin/reglages/trajets#cle"><?= $data['problem'] === 'no_key' ? 'Ajouter la clé' : 'Voir la clé' ?></a><?php endif; ?></span></p>
        <?php endif; ?>

        <?php if ($data['techs'] === []): ?>
            <p class="kn-tr-empty">Aucun technicien dont les trajets sont comptés.</p>
        <?php else: ?>
        <div class="kn-tr-techs">
            <?php foreach ($data['techs'] as $t): $n = count($t['days']); ?>
                <?php if (!$t['has_home']): ?>
                    <a class="kn-tr-tech" href="/admin/techniciens/<?= $t['id'] ?>#domicile">
                        <span><b><?= $e($t['short']) ?></b><small class="is-warn">Domicile à compléter</small></span>
                        <u>Compléter</u>
                    </a>
                <?php else: ?>
                    <a class="kn-tr-tech<?= $t['id'] === $techId ? ' is-on' : '' ?>" href="<?= $e($url($month, $t['id'])) ?>"<?= $t['id'] === $techId ? ' aria-current="true"' : '' ?>>
                        <span><b><?= $e($t['short']) ?></b><small><?= $n === 0 ? 'Aucun chantier' : $n . ($n > 1 ? ' jours' : ' jour') . ' · ' . $km($t['home_km'] + $t['site_km']) . ' km' ?></small></span>
                        <?php if ($n > 0): ?><strong><?= Money::format($t['home_cents'] + $t['site_cents']) ?></strong><?php endif; ?>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <?php if ($tech !== null && $tech['days'] === []): ?>
            <p class="kn-tr-empty"><?= $e($tech['short']) ?> : aucun chantier terminé en <?= $e(mb_strtolower($data['month_name'])) ?>.</p>
        <?php elseif ($tech !== null):
            $between = max(1, $tech['max_stops'] - 1); // colonnes « 1 → 2 », « 2 → 3 »…
            $missing = array_keys(array_filter($tech['days'], static fn (array $d): bool => $d['missing'] > 0));
            ?>
        <?php if ($tech['missing'] > 0 && !$waiting): ?>
            <p class="kn-alert kn-alert-warning"><span><?= $tech['missing'] === 1 ? '1 trajet à compléter' : $tech['missing'] . ' trajets à compléter' ?> :
                <?php foreach (array_slice($missing, 0, 8) as $i => $d): ?><?= $i > 0 ? ', ' : '' ?><a href="<?= $e($url($month, $techId, $d)) ?>"><?= $e(mb_strtolower($label($d))) ?></a><?php endforeach; ?><?= count($missing) > 8 ? '…' : '.' ?></span></p>
        <?php endif; ?>

        <div class="kn-tr-grid<?= $day !== null ? ' has-day' : '' ?>">
            <section class="kn-tr-card" aria-label="<?= $e($tech['short'] . ', ' . mb_strtolower($data['month_name'])) ?>">
                <dl class="kn-tr-sum">
                    <div class="is-pay"><dt><?= $line ?></dt><dd><b><?= Money::format($tech['home_cents']) ?></b><span><?= $km($tech['home_km']) ?> km × <?= TravelRates::text($tech['rate']) ?> €</span></dd></div>
                    <div class="is-pay"><dt>Entre chantiers</dt><dd><b><?= Money::format($tech['site_cents']) ?></b><span><?= $tech['site_n'] ?> <?= $tech['site_n'] > 1 ? 'trajets' : 'trajet' ?>, <?= $km($tech['site_km']) ?> km</span></dd></div>
                    <div><dt>Total</dt><dd><b><?= Money::format($tech['home_cents'] + $tech['site_cents']) ?></b><span><?= $km($tech['home_km'] + $tech['site_km']) ?> km au total</span></dd></div>
                </dl>
                <div class="kn-tr-scroll">
                <table class="kn-tr-table">
                    <thead><tr>
                        <th scope="col">Jour</th>
                        <th scope="col"><?= $day !== null ? 'Dom.' : 'Domicile' ?> → 1</th>
                        <?php for ($i = 1; $i <= $between; $i++): ?><th scope="col"><?= $i ?> → <?= $i + 1 ?></th><?php endfor; ?>
                        <th scope="col">→ <?= $day !== null ? 'Dom.' : 'Domicile' ?></th>
                        <th scope="col"><?= $day !== null && $driver ? 'Chauffeurs' : $line ?></th>
                        <th scope="col"><?= $day !== null ? 'Entre ch.' : 'Entre chantiers' ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($tech['days'] as $date => $d):
                        $last = count($d['legs']) - 1;
                        $on = $day !== null && $day['date'] === $date;
                        $cells = array_fill(0, $between + 2, '');
                        foreach ($d['legs'] as $i => $leg) {
                            $text = $leg['km'] === null ? '?' : $km($leg['km']);
                            $cells[$i === $last ? $between + 1 : $i] = $leg['km'] === null || $leg['check']
                                ? '<span class="kn-tr-check" title="' . ($leg['km'] === null ? 'Kilomètres à compléter' : 'Pas de numéro : distance à vérifier') . '">' . $icon($warn) . $text . '</span>'
                                : $text;
                        }
                        ?>
                        <tr<?= $on ? ' class="is-on"' : '' ?> data-href="<?= $e($url($month, $techId, $date)) ?>">
                            <th scope="row"><a href="<?= $e($url($month, $techId, $date)) ?>"<?= $on ? ' aria-current="true"' : '' ?>><?= $e($label($date)) ?></a></th>
                            <?php foreach ($cells as $c): ?><td><?= $c ?></td><?php endforeach; ?>
                            <td class="is-eur"><?= $eur($d['home_units']) ?></td>
                            <td class="is-eur"><?= $last > 1 ? $eur($d['site_units']) : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <p class="kn-tr-source">Distances : © <a href="https://openrouteservice.org" target="_blank" rel="noopener">openrouteservice.org</a> by HeiGIT, données © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors</p>
            </section>

            <?php if ($day !== null): $dt = new DateTimeImmutable($day['date']); ?>
            <section class="kn-tr-card kn-tr-day" id="jour" aria-labelledby="tr-day">
                <header>
                    <div><small><?= $e($tech['short']) ?></small><h2 id="tr-day"><?= $long[(int) $dt->format('N')] ?> <?= $nth($day['date']) ?> <?= $months[(int) $dt->format('n')] ?></h2></div>
                    <a href="<?= $e($url($month, $techId)) ?>" aria-label="Fermer" class="kn-tr-x"><?= $icon('<path d="M6 6l12 12M18 6 6 18"/>', 18) ?></a>
                </header>
                <ol>
                    <li class="kn-tr-leg"><i class="is-home"><?= $icon('<path d="M4 11.500 12 4.500l8 7V20H4z"/>', 15) ?></i><span><b>Départ du domicile</b></span></li>
                    <?php foreach ($day['legs'] as $i => $leg):
                        $stop = $day['stops'][$i] ?? null;
                        $to = $stop['label'] ?? 'Retour au domicile';
                        ?>
                        <li>
                            <div class="kn-tr-leg">
                                <i<?= $stop === null ? ' class="is-home"' : '' ?>><?= $stop === null ? $icon('<path d="M9 7 4.500 11.500 9 16M5 11.500h9.500a4 4 0 0 1 0 8H12"/>', 15) : $i + 1 ?></i>
                                <span>
                                    <b><?= $e($to) ?></b>
                                    <?php if ($stop !== null): ?><small><?= $e($stop['services']) ?></small><?php endif; ?>
                                    <?php if ($leg['fix'] !== null): ?>
                                        <small class="is-ok"><?= $leg['fix'] === 0 ? 'Non compté' : 'Corrigé' ?><?= $leg['auto'] !== null ? ', calcul : ' . $km($leg['auto']) . ' km' : '' ?></small>
                                    <?php elseif ($leg['km'] === null): ?>
                                        <small class="is-warn"><?= $stop !== null && $stop['point'] === null ? 'Adresse introuvable sur la carte : kilomètres à encoder' : 'Kilomètres à compléter' ?></small>
                                    <?php elseif ($leg['check']): ?>
                                        <small class="is-warn">Pas de numéro : distance à vérifier</small>
                                    <?php elseif (!$leg['home'] && $leg['km'] <= 10): ?>
                                        <small>Jusqu'à 1 km : rien n'est compté</small>
                                    <?php endif; ?>
                                </span>
                                <button type="button" class="kn-tr-km" data-tr-edit="tr-ed-<?= $i ?>" aria-expanded="false" aria-controls="tr-ed-<?= $i ?>" aria-label="Corriger les kilomètres vers <?= $e($to) ?>"><?= $leg['km'] === null ? '? km' : $km($leg['km']) . ' km' ?><?= $icon('<path d="M4.500 19.500 5.500 15 15.500 5a2 2 0 0 1 3 0l.5.500a2 2 0 0 1 0 3L9 18.500z"/>') ?></button>
                            </div>
                            <form method="post" action="/admin/trajets/kilometres" class="kn-tr-edit" id="tr-ed-<?= $i ?>" hidden>
                                <?= $data['csrf'] ?>
                                <input type="hidden" name="technicien" value="<?= $techId ?>">
                                <input type="hidden" name="jour" value="<?= $e($day['date']) ?>">
                                <input type="hidden" name="de" value="<?= $e($leg['from']) ?>">
                                <input type="hidden" name="vers" value="<?= $e($leg['to']) ?>">
                                <label for="tr-km-<?= $i ?>">Kilomètres réels</label>
                                <input type="text" id="tr-km-<?= $i ?>" name="km" inputmode="decimal" autocomplete="off" required value="<?= $leg['km'] !== null ? str_replace("\u{00A0}", '', $km($leg['km'])) : '' ?>">
                                <small>0 = trajet non compté.</small>
                                <div>
                                    <?php if ($leg['fix'] !== null): ?><button type="submit" name="reset" value="1" class="kn-btn kn-btn-ghost" formnovalidate>Remettre le calcul</button><?php endif; ?>
                                    <button type="submit" class="kn-btn kn-btn-primary">Enregistrer</button>
                                </div>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <dl class="kn-tr-recap">
                    <div><dt><?= $line ?> · <?= $km($day['home_km']) ?> km</dt><dd><?= $eur($day['home_units']) ?></dd></div>
                    <div><dt>Entre chantiers · <?= $km($day['site_km']) ?> km</dt><dd><?= $eur($day['site_units']) ?></dd></div>
                    <div class="is-total"><dt>Total du jour</dt><dd><?= Money::format(TravelRates::cents($day['home_units']) + TravelRates::cents($day['site_units'])) ?></dd></div>
                </dl>
            </section>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>
    <script>
    (function () {
        // « Entrée » valide la correction, jamais « Remettre le calcul ».
        document.querySelectorAll(".kn-tr-edit input[name=km]").forEach(function (i) {
            i.addEventListener("keydown", function (ev) {
                if (ev.key === "Enter") { ev.preventDefault(); i.form.requestSubmit(i.form.querySelector(".kn-btn-primary")); }
            });
        });
        document.querySelectorAll("[data-tr-edit]").forEach(function (b) {
            b.addEventListener("click", function () {
                var f = document.getElementById(b.dataset.trEdit), open = f.hidden;
                document.querySelectorAll(".kn-tr-edit").forEach(function (x) { x.hidden = true; });
                document.querySelectorAll("[data-tr-edit]").forEach(function (x) { x.setAttribute("aria-expanded", "false"); });
                f.hidden = !open;
                b.setAttribute("aria-expanded", String(open));
                if (open) { var i = f.querySelector("input[name=km]"); i.focus(); i.select(); }
            });
        });
        // Toute la ligne ouvre le jour, sans perdre la hauteur de la page.
        var KEY = "kn-trajets-y";
        document.querySelectorAll(".kn-tr-table tr[data-href]").forEach(function (r) {
            r.addEventListener("click", function (ev) {
                if (ev.metaKey || ev.ctrlKey) return;
                ev.preventDefault();
                try { sessionStorage.setItem(KEY, String(window.scrollY)); } catch (x) {}
                location.href = r.dataset.href;
            });
        });
        document.querySelectorAll(".kn-tr-day form, .kn-tr-x").forEach(function (x) {
            x.addEventListener(x.tagName === "FORM" ? "submit" : "click", function () {
                try { sessionStorage.setItem(KEY, String(window.scrollY)); } catch (y) {}
            });
        });
        try {
            var y = sessionStorage.getItem(KEY);
            sessionStorage.removeItem(KEY);
            if (y !== null) {
                var d = document.getElementById("jour");
                // Téléphone : le jour ouvert est au-dessus du tableau.
                if (d && window.matchMedia("(max-width: 1000px)").matches) d.scrollIntoView();
                else window.scrollTo(0, +y);
            }
        } catch (x) {}
    })();
    </script>
</body>
</html>
