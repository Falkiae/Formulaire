<?php
/**
 * Vue : fiche technicien (création ou édition). Une seule page, un seul
 * bouton Enregistrer : horaires habituels, coordonnées, compétences, zones
 * et accès. Les congés s'ajoutent et se retirent à part, immédiatement.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;

$tech = $data['tech'];
$isNew = $tech === null;
$techId = $isNew ? 0 : (int) $tech['id'];
$skillIds = $data['tech_skill_ids'];
$zoneIds = $data['tech_zone_ids'];
$weekly = $data['weekly'];
$weekdays = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 0 => 'Dimanche'];
$name = $isNew ? 'Nouveau technicien' : trim($tech['first_name'] . ' ' . $tech['last_name']);
$color = TechColor::of($isNew ? null : $techId);
$hasAccount = !$isNew && $tech['user_id'] !== null;
$active = $isNew || (int) $tech['is_active'] === 1;
$utc = new DateTimeZone('UTC');
$offLabel = static function (array $o) use ($utc): string {
    $a = Clock::toDisplay(new DateTimeImmutable((string) $o['starts_at'], $utc));
    $b = Clock::toDisplay(new DateTimeImmutable((string) $o['ends_at'], $utc));
    $allDay = $a->format('H:i') === '00:00' && $b->format('H:i') === '00:00';
    if ($allDay) {
        $b = $b->modify('-1 day');
        $from = DateFmt::long($a->format('Y-m-d'), false);
        $to = DateFmt::long($b->format('Y-m-d'), false);

        return $from === $to ? $from : $from . ' – ' . $to;
    }

    return DateFmt::eu($a->format('Y-m-d H:i'), true) . ' – ' . DateFmt::eu($b->format('Y-m-d H:i'), true);
};
$action = $isNew ? '/admin/techniciens' : '/admin/techniciens/' . $techId;
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($name) ?> — Équipe — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-tf">
        <p class="kn-cf-back"><a href="/admin/techniciens">‹ Équipe</a></p>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error"><?= $e($data['error']) ?></p><?php endif; ?>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['warn'])): ?><p class="kn-alert kn-alert-warning"><?= $e($data['warn']) ?> <a href="/admin/prestations?tech=<?= $techId ?>">Voir ses prestations</a></p><?php endif; ?>

        <header class="kn-cf-head">
            <span class="kn-cf-avatar" style="background:<?= $color['bg'] ?>;color:<?= $color['fg'] ?>"><?= $isNew ? '+' : $e(TechColor::initials((string) $tech['first_name'], (string) $tech['last_name'])) ?></span>
            <div class="kn-cf-id">
                <h1><?= $e($name) ?></h1>
                <p class="kn-cf-since">
                    <?php if ($isNew): ?>
                        Ses horaires, ses compétences et ses zones décident des créneaux proposés aux clients.
                    <?php elseif (!$active): ?>
                        <span class="kn-cf-warn">Désactivé : il n'apparaît plus dans le planning.</span>
                    <?php elseif ($hasAccount): ?>
                        Technicien · accès à l'application terrain actif
                    <?php else: ?>
                        Technicien · <span class="kn-cf-warn">pas d'accès à l'application terrain</span>
                    <?php endif; ?>
                </p>
            </div>
            <?php if (!$isNew): ?>
                <details class="kn-svc-menu kn-tf-menu">
                    <summary aria-label="Plus d'actions">⋯</summary>
                    <div class="kn-svc-menu-pop">
                        <a href="/admin/calendrier/semaine?tech=<?= $techId ?>">Voir sa semaine au planning</a>
                        <a href="/admin/prestations?tech=<?= $techId ?>">Voir ses prestations</a>
                        <button type="submit" form="tf-delete" class="is-danger">Supprimer…</button>
                    </div>
                </details>
            <?php endif; ?>
        </header>

        <div class="kn-tf-grid">
            <form method="post" action="<?= $action ?>" id="tf-form" class="kn-tf-form">
                <?= $data['csrf'] ?>

                <section class="kn-cf-card kn-tf-hours" aria-labelledby="t-hours">
                    <div class="kn-cf-card-head">
                        <h2 id="t-hours">Horaires habituels</h2>
                        <button type="button" class="kn-sv-mini" id="tf-copy">Copier lundi sur les autres jours travaillés</button>
                    </div>
                    <ul class="kn-tf-days">
                        <?php foreach ($weekdays as $w => $label):
                            $ranges = $weekly[$w] ?? [];
                            $on = $ranges !== [];
                            $r1 = $ranges[0] ?? ['08:00', '17:00'];
                            $r2 = $ranges[1] ?? null;
                            ?>
                            <li class="kn-tf-day<?= $on ? ' is-on' : '' ?>" data-day="<?= $w ?>">
                                <label class="kn-tf-dayname">
                                    <input type="checkbox" name="days[<?= $w ?>][on]" value="1"<?= $on ? ' checked' : '' ?> data-tf-on>
                                    <?= $e($label) ?>
                                </label>
                                <span class="kn-tf-rest">Repos</span>
                                <span class="kn-tf-ranges">
                                    <span class="kn-tf-range">
                                        <input type="time" name="days[<?= $w ?>][start][]" value="<?= $e($r1[0]) ?>" step="900" aria-label="<?= $e($label) ?> : début">
                                        <span>à</span>
                                        <input type="time" name="days[<?= $w ?>][end][]" value="<?= $e($r1[1]) ?>" step="900" aria-label="<?= $e($label) ?> : fin">
                                    </span>
                                    <span class="kn-tf-range is-second"<?= $r2 === null ? ' hidden' : '' ?>>
                                        <span>puis</span>
                                        <input type="time" name="days[<?= $w ?>][start][]" value="<?= $e($r2[0] ?? '') ?>" step="900" aria-label="<?= $e($label) ?> : reprise"<?= $r2 === null ? ' disabled' : '' ?>>
                                        <span>à</span>
                                        <input type="time" name="days[<?= $w ?>][end][]" value="<?= $e($r2[1] ?? '') ?>" step="900" aria-label="<?= $e($label) ?> : fin de journée"<?= $r2 === null ? ' disabled' : '' ?>>
                                        <button type="button" class="kn-sv-mini is-danger" data-tf-unsplit aria-label="Retirer la pause du <?= $e(mb_strtolower($label)) ?>">✕</button>
                                    </span>
                                    <button type="button" class="kn-sv-mini" data-tf-split<?= $r2 !== null ? ' hidden' : '' ?>>+ pause</button>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>

                    <?php if ($data['locations'] !== []): ?>
                        <div class="kn-field kn-tf-where">
                            <label for="work_location">Où il travaille ces jours-là</label>
                            <select id="work_location" name="work_location">
                                <option value="0">Sur la route, chez les clients</option>
                                <?php foreach ($data['locations'] as $loc): ?>
                                    <option value="<?= (int) $loc['id'] ?>"<?= (int) $data['work_location'] === (int) $loc['id'] ? ' selected' : '' ?>>À l'atelier : <?= $e($loc['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($data['mixed_locations']): ?>
                                <span class="kn-cf-hint kn-cf-warn">Ses horaires mélangeaient route et atelier : à l'enregistrement, tous suivront ce choix.</span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <p class="kn-cf-hint">Les clients ne voient des créneaux que pendant ces heures, en heure belge.</p>
                </section>

                <aside class="kn-tf-side">
                    <section class="kn-cf-card" aria-labelledby="t-contact">
                        <h2 id="t-contact">Coordonnées</h2>
                        <div class="kn-grid kn-grid-2">
                            <div class="kn-field"><label for="first_name">Prénom</label><input type="text" id="first_name" name="first_name" value="<?= $e($tech['first_name'] ?? '') ?>" required autocomplete="off"></div>
                            <div class="kn-field"><label for="last_name">Nom</label><input type="text" id="last_name" name="last_name" value="<?= $e($tech['last_name'] ?? '') ?>" required autocomplete="off"></div>
                        </div>
                        <div class="kn-field"><label for="phone">Téléphone</label><input type="tel" id="phone" name="phone" value="<?= $e($tech['phone'] ?? '') ?>" inputmode="tel"></div>
                        <div class="kn-field"><label for="email">E-mail</label><input type="email" id="email" name="email" value="<?= $e($tech['email'] ?? '') ?>"></div>
                        <div class="kn-field">
                            <label for="home_postal">Point de départ le matin (code postal)</label>
                            <input type="text" id="home_postal" name="home_postal" value="<?= $e($tech['home_postal'] ?? '') ?>" inputmode="numeric" maxlength="4" pattern="\d{4}" placeholder="4000">
                            <span class="kn-cf-hint">Sert à calculer ses trajets<?= !empty($data['locality']) ? ' · ' . $e($data['locality']) : '' ?>.</span>
                        </div>
                        <div class="kn-field">
                            <label for="max_jobs_per_day">Rendez-vous maximum par jour</label>
                            <input type="number" id="max_jobs_per_day" name="max_jobs_per_day" min="1" max="20" value="<?= (int) ($tech['max_jobs_per_day'] ?? 6) ?>" class="kn-tf-num">
                        </div>
                        <p class="kn-tf-color"><span style="background:<?= $color['bg'] ?>;border-color:<?= $color['fg'] ?>"></span> Sa couleur dans le planning<?= $isNew ? ' sera attribuée à la création' : '' ?>.</p>
                        <details class="kn-tf-adv">
                            <summary>Coordonnées GPS exactes (facultatif)</summary>
                            <p class="kn-cf-hint">Remplies automatiquement d'après le code postal. À corriger seulement si le point de départ est loin du centre de la localité.</p>
                            <div class="kn-grid kn-grid-2">
                                <div class="kn-field"><label for="home_lat">Latitude</label><input type="text" id="home_lat" name="home_lat" value="<?= $e($tech['home_lat'] ?? '') ?>" inputmode="decimal"></div>
                                <div class="kn-field"><label for="home_lng">Longitude</label><input type="text" id="home_lng" name="home_lng" value="<?= $e($tech['home_lng'] ?? '') ?>" inputmode="decimal"></div>
                            </div>
                        </details>
                    </section>

                    <section class="kn-cf-card" aria-labelledby="t-skills">
                        <h2 id="t-skills">Ce qu'il sait faire</h2>
                        <?php if ($data['skills'] === []): ?>
                            <p class="kn-muted">Aucune compétence définie. <a href="/admin/competences">En créer</a>.</p>
                        <?php else: ?>
                            <div class="kn-sv-skills">
                                <?php foreach ($data['skills'] as $s): ?>
                                    <label class="kn-sv-chip"><input type="checkbox" name="skills[]" value="<?= (int) $s['id'] ?>"<?= in_array((int) $s['id'], $skillIds, true) ? ' checked' : '' ?>> <?= $e($s['label']) ?></label>
                                <?php endforeach; ?>
                            </div>
                            <p class="kn-cf-hint">Un service qui demande une compétence n'est confié qu'aux techniciens qui l'ont.</p>
                        <?php endif; ?>
                    </section>

                    <section class="kn-cf-card" aria-labelledby="t-zones">
                        <h2 id="t-zones">Où il intervient</h2>
                        <?php if ($data['zones'] === []): ?>
                            <p class="kn-muted">Aucune zone active. <a href="/admin/zones">Définir les zones</a>.</p>
                        <?php else: ?>
                            <div class="kn-sv-skills">
                                <?php foreach ($data['zones'] as $z): ?>
                                    <label class="kn-sv-chip is-wide"><input type="checkbox" name="zones[]" value="<?= (int) $z['id'] ?>"<?= in_array((int) $z['id'], $zoneIds, true) ? ' checked' : '' ?>> <?= $e($z['name']) ?></label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="kn-cf-card" aria-labelledby="t-access">
                        <h2 id="t-access">Application terrain</h2>
                        <div class="kn-field">
                            <label for="user_id">Compte de connexion</label>
                            <select id="user_id" name="user_id">
                                <option value="0">Aucun : pas d'accès à l'application</option>
                                <?php foreach ($data['linkable_users'] as $u): ?>
                                    <option value="<?= (int) $u['id'] ?>"<?= (int) ($tech['user_id'] ?? 0) === (int) $u['id'] ? ' selected' : '' ?>><?= $e(trim($u['first_name'] . ' ' . $u['last_name'])) ?> · <?= $e($u['email']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span class="kn-cf-hint">Seuls les comptes « technicien » libres apparaissent. <a href="/admin/utilisateurs">Créer un compte</a>.</span>
                        </div>
                        <?php if (!$isNew): ?>
                            <label class="kn-tf-active">
                                <input type="checkbox" name="is_active" value="1"<?= $active ? ' checked' : '' ?>>
                                <span><b>Actif</b><small>Décochez s'il quitte l'équipe : son historique est gardé, il n'est plus proposé.</small></span>
                            </label>
                        <?php endif; ?>
                    </section>
                </aside>

                <div class="kn-set-save kn-sv-save kn-tf-save">
                    <span class="kn-sv-dirty" id="tf-dirty" hidden>● Modifications non enregistrées</span>
                    <a class="kn-btn kn-btn-ghost" href="<?= $isNew ? '/admin/techniciens' : '/admin/techniciens/' . $techId ?>" id="tf-cancel"<?= $isNew ? '' : ' hidden' ?>>Annuler</a>
                    <button type="submit" class="kn-btn kn-btn-primary"><?= $isNew ? 'Ajouter le technicien' : 'Enregistrer' ?></button>
                </div>
            </form>

            <?php if (!$isNew): ?>
                <section class="kn-cf-card kn-tf-off" id="conges" aria-labelledby="t-off">
                    <div class="kn-cf-card-head">
                        <h2 id="t-off">Congés et absences</h2>
                        <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-toggle="tf-off-new" aria-expanded="false">+ Ajouter</button>
                    </div>
                    <form method="post" action="/admin/techniciens/<?= $techId ?>/absence" class="kn-tf-off-new" id="tf-off-new" hidden>
                        <?= $data['csrf'] ?>
                        <div class="kn-field"><label for="off_from">Du</label><input type="date" id="off_from" name="off_from" required min="<?= $e(Clock::toDisplay(Clock::nowUtc())->format('Y-m-d')) ?>"></div>
                        <div class="kn-field"><label for="off_to">Au (inclus)</label><input type="date" id="off_to" name="off_to"></div>
                        <div class="kn-field kn-tf-off-reason"><label for="reason">Motif</label><input type="text" id="reason" name="reason" placeholder="Vacances, formation, maladie…" maxlength="190"></div>
                        <button type="submit" class="kn-btn kn-btn-primary">Enregistrer le congé</button>
                    </form>
                    <?php if ($data['time_off'] === []): ?>
                        <p class="kn-muted kn-tf-off-empty">Aucun congé prévu.</p>
                    <?php else: ?>
                        <ul class="kn-tf-off-list">
                            <?php foreach ($data['time_off'] as $o): ?>
                                <li>
                                    <span><b><?= $e(ucfirst($offLabel($o))) ?></b><?= ($o['reason'] ?? '') !== '' ? ' · ' . $e($o['reason']) : '' ?></span>
                                    <form method="post" action="/admin/techniciens/<?= $techId ?>/absence/<?= (int) $o['id'] ?>/supprimer" onsubmit="return confirm('Retirer ce congé ? Des créneaux seront de nouveau proposés sur ces dates.');">
                                        <?= $data['csrf'] ?>
                                        <button type="submit" class="kn-sv-mini is-danger">Retirer</button>
                                    </form>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <p class="kn-cf-hint">Aucun rendez-vous ne lui est proposé pendant ces dates.</p>
                    <?php if ($data['past_time_off'] !== []): ?>
                        <details class="kn-tf-adv">
                            <summary>Congés passés (<?= count($data['past_time_off']) ?>)</summary>
                            <ul class="kn-tf-off-list is-past">
                                <?php foreach (array_slice($data['past_time_off'], 0, 20) as $o): ?>
                                    <li><span><?= $e(ucfirst($offLabel($o))) ?><?= ($o['reason'] ?? '') !== '' ? ' · ' . $e($o['reason']) : '' ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>

                    <?php if ($data['temporary'] !== []): ?>
                        <h3 class="kn-tf-h3">Horaires temporaires</h3>
                        <ul class="kn-tf-off-list">
                            <?php foreach ($data['temporary'] as $a): ?>
                                <li>
                                    <span><b><?= $e($weekdays[(int) $a['weekday']] ?? '') ?> <?= $e(substr((string) $a['start_time'], 0, 5)) ?>–<?= $e(substr((string) $a['end_time'], 0, 5)) ?></b>
                                        · <?= $a['valid_from'] !== null ? 'à partir du ' . $e(DateFmt::eu($a['valid_from'])) : '' ?><?= $a['valid_until'] !== null ? ' jusqu\'au ' . $e(DateFmt::eu($a['valid_until'])) : '' ?></span>
                                    <form method="post" action="/admin/techniciens/<?= $techId ?>/disponibilite/<?= (int) $a['id'] ?>/supprimer" onsubmit="return confirm('Retirer cette plage temporaire ?');">
                                        <?= $data['csrf'] ?>
                                        <button type="submit" class="kn-sv-mini is-danger">Retirer</button>
                                    </form>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>

                <form method="post" action="/admin/techniciens/<?= $techId ?>/supprimer" id="tf-delete" hidden
                      onsubmit="return confirm('Supprimer ce technicien ? S\'il a déjà eu des rendez-vous, il sera désactivé à la place, pour garder l\'historique.');">
                    <?= $data['csrf'] ?>
                </form>
            <?php endif; ?>
        </div>
    </main>

    <script>
    (function () {
        var form = document.getElementById("tf-form");
        if (!form) return;
        var dirty = false;
        var badge = document.getElementById("tf-dirty");
        var cancel = document.getElementById("tf-cancel");
        function markDirty() {
            if (dirty) return;
            dirty = true;
            badge.hidden = false;
            cancel.hidden = false;
        }
        form.addEventListener("input", markDirty);
        form.addEventListener("change", markDirty);
        form.addEventListener("submit", function () { dirty = false; });
        window.addEventListener("beforeunload", function (ev) {
            if (dirty) { ev.preventDefault(); ev.returnValue = ""; }
        });

        function setSecond(li, show) {
            var second = li.querySelector(".is-second");
            second.hidden = !show;
            second.querySelectorAll("input").forEach(function (i) { i.disabled = !show; });
            li.querySelector("[data-tf-split]").hidden = show;
            if (show && !second.querySelector("input").value) {
                var ins = second.querySelectorAll("input");
                var firstEnd = li.querySelector(".kn-tf-range input[name$='[end][]']");
                ins[0].value = "13:00";
                ins[1].value = firstEnd.value || "17:00";
                firstEnd.value = "12:00";
            }
        }
        form.querySelectorAll(".kn-tf-day").forEach(function (li) {
            li.querySelector("[data-tf-on]").addEventListener("change", function () {
                li.classList.toggle("is-on", this.checked);
            });
            li.querySelector("[data-tf-split]").addEventListener("click", function () { setSecond(li, true); markDirty(); });
            li.querySelector("[data-tf-unsplit]").addEventListener("click", function () {
                var second = li.querySelectorAll(".is-second input");
                li.querySelector(".kn-tf-range input[name$='[end][]']").value = second[1].value || "17:00";
                second.forEach(function (i) { i.value = ""; });
                setSecond(li, false);
                markDirty();
            });
        });

        document.getElementById("tf-copy").addEventListener("click", function () {
            var monday = form.querySelector('.kn-tf-day[data-day="1"]');
            var src = Array.prototype.map.call(monday.querySelectorAll("input[type=time]"), function (i) { return i.value; });
            var split = !monday.querySelector(".is-second").hidden;
            form.querySelectorAll(".kn-tf-day").forEach(function (li) {
                if (li === monday || !li.querySelector("[data-tf-on]").checked) return;
                setSecond(li, split);
                li.querySelectorAll("input[type=time]").forEach(function (inp, k) { inp.value = src[k] || ""; });
            });
            markDirty();
        });

        document.querySelectorAll("[data-kn-toggle]").forEach(function (btn) {
            btn.addEventListener("click", function () {
                var el = document.getElementById(btn.getAttribute("data-kn-toggle"));
                el.hidden = !el.hidden;
                btn.setAttribute("aria-expanded", String(!el.hidden));
                if (!el.hidden) { var f = el.querySelector("input[type=date]"); if (f) f.focus(); }
            });
        });
        var from = document.getElementById("off_from");
        var to = document.getElementById("off_to");
        if (from && to) {
            from.addEventListener("change", function () {
                to.min = from.value;
                if (!to.value || to.value < from.value) to.value = from.value;
            });
        }
    })();
    </script>
</body>
</html>
