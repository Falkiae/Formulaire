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
use Keepnew\Technician\WorkMode;
use Keepnew\Travel\TravelRates;
use Keepnew\Travel\TravelWorkbook;

$tech = $data['tech'];
$isNew = $tech === null;
$techId = $isNew ? 0 : (int) $tech['id'];
$travel = $data['travel']; // null tant que la migration 042 n'est pas passée
$skillIds = $data['tech_skill_ids'];
$zoneIds = $data['tech_zone_ids'];
$weekly = $data['weekly'];
$weekdays = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 0 => 'Dimanche'];
$hasWorkshop = $data['locations'] !== [];
// Une plage : début, fin, et où (Route / Atelier / Route ou atelier).
$rangeHtml = static function (int|string $w, string $label, array $r, bool $removable) use ($e, $hasWorkshop): string {
    $day = mb_strtolower($label);
    $mode = $hasWorkshop ? (string) ($r[2] ?? WorkMode::ONSITE) : WorkMode::ONSITE;
    $html = '<span class="kn-tf-range" data-tf-range>'
        . '<input type="time" name="days[' . $w . '][start][]" value="' . $e($r[0]) . '" step="900" aria-label="' . $e($label) . ' : début">'
        . '<span>à</span>'
        . '<input type="time" name="days[' . $w . '][end][]" value="' . $e($r[1]) . '" step="900" aria-label="' . $e($label) . ' : fin">';
    if ($hasWorkshop) {
        $html .= '<select name="days[' . $w . '][mode][]" class="kn-tf-kind is-' . $e($mode) . '" aria-label="' . $e($label) . ' : où" data-tf-kind>';
        foreach (WorkMode::LABELS as $value => $text) {
            $html .= '<option value="' . $value . '"' . ($value === $mode ? ' selected' : '') . '>' . $e($text) . '</option>';
        }
        $html .= '</select>';
    } else {
        $html .= '<input type="hidden" name="days[' . $w . '][mode][]" value="onsite">';
    }
    $html .= '<button type="button" class="kn-tf-x" data-tf-remove aria-label="Retirer cette plage du ' . $e($day) . '"' . ($removable ? '' : ' hidden') . '>✕</button>';

    return $html . '</span>';
};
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
                    <?php if ($hasWorkshop): ?>
                        <div class="kn-tf-legend" aria-hidden="true">
                            <span><i class="is-onsite"></i>Route : chez les clients</span>
                            <span><i class="is-workshop"></i>Atelier<?= count($data['locations']) === 1 ? ' : ' . $e($data['locations'][0]['name']) : '' ?></span>
                            <span><i class="is-both"></i>Route ou atelier : selon les réservations</span>
                        </div>
                    <?php endif; ?>
                    <ul class="kn-tf-days">
                        <?php foreach ($weekdays as $w => $label):
                            $ranges = $weekly[$w] ?? [];
                            $on = $ranges !== [];
                            if (!$on) {
                                $ranges = [['08:00', '17:00', WorkMode::ONSITE]];
                            }
                            ?>
                            <li class="kn-tf-day<?= $on ? ' is-on' : '' ?>" data-day="<?= $w ?>">
                                <label class="kn-tf-dayname">
                                    <input type="checkbox" name="days[<?= $w ?>][on]" value="1"<?= $on ? ' checked' : '' ?> data-tf-on>
                                    <?= $e($label) ?>
                                </label>
                                <span class="kn-tf-rest">Repos</span>
                                <span class="kn-tf-ranges">
                                    <?php foreach ($ranges as $i => $r): ?>
                                        <?= $rangeHtml($w, $label, $r, $i > 0) ?>
                                    <?php endforeach; ?>
                                    <button type="button" class="kn-sv-mini" data-tf-add<?= count($ranges) >= 3 ? ' hidden' : '' ?>>+ plage</button>
                                </span>
                                <span class="kn-tf-bar" aria-hidden="true"></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <template id="tf-range-tpl"><?= $rangeHtml('__W__', '__L__', ['13:00', '17:00', WorkMode::ONSITE], true) ?></template>

                    <?php if (count($data['locations']) > 1): ?>
                        <div class="kn-field kn-tf-where">
                            <label for="work_location">Atelier des plages « Atelier » et « Route ou atelier »</label>
                            <select id="work_location" name="work_location">
                                <?php foreach ($data['locations'] as $loc): ?>
                                    <option value="<?= (int) $loc['id'] ?>"<?= (int) $data['work_location'] === (int) $loc['id'] ? ' selected' : '' ?>><?= $e($loc['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <p class="kn-cf-hint">Jusqu'à 3 plages par jour, en heure belge. Les clients ne voient des créneaux que pendant ces heures.<?= $hasWorkshop ? ' En « Route ou atelier », le premier rendez-vous réservé prend la place, et le trajet entre l\'atelier et le client est compté.' : '' ?></p>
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
                        <?php if ($travel === null): ?>
                        <div class="kn-field">
                            <label for="home_postal">Point de départ le matin (code postal)</label>
                            <input type="text" id="home_postal" name="home_postal" value="<?= $e($tech['home_postal'] ?? '') ?>" inputmode="numeric" maxlength="4" pattern="\d{4}" placeholder="4000">
                            <span class="kn-cf-hint">Sert à calculer ses trajets<?= !empty($data['locality']) ? ' · ' . $e($data['locality']) : '' ?>.</span>
                        </div>
                        <?php else: $home = $travel['home']; ?>
                        <div class="kn-tr-home" id="domicile" role="group" aria-labelledby="t-home">
                            <h3 id="t-home">Adresse du domicile</h3>
                            <div class="kn-tr-home-row">
                                <div class="kn-field"><label for="home_street">Rue</label><input type="text" id="home_street" name="home_street" value="<?= $e($home['street'] ?? '') ?>" maxlength="190" autocomplete="off" data-tr-home></div>
                                <div class="kn-field"><label for="home_number">Numéro</label><input type="text" id="home_number" name="home_number" value="<?= $e($home['number'] ?? '') ?>" maxlength="20" autocomplete="off" data-tr-home></div>
                            </div>
                            <div class="kn-tr-home-row is-town">
                                <div class="kn-field"><label for="home_postal">Code postal</label><input type="text" id="home_postal" name="home_postal" value="<?= $e($home['postal_code'] ?? $tech['home_postal'] ?? '') ?>" inputmode="numeric" maxlength="4" pattern="\d{4}" autocomplete="off" data-tr-home></div>
                                <div class="kn-field"><label for="home_city">Commune</label><input type="text" id="home_city" name="home_city" value="<?= $e($home['city'] ?? $data['locality'] ?? '') ?>" maxlength="120" autocomplete="off" data-tr-home></div>
                            </div>
                            <?php if ($home === null): ?>
                                <small>Ses trajets partent d'ici et reviennent ici, dans le planning et pour ses indemnités.</small>
                            <?php elseif ($home['lat'] === null): ?>
                                <small class="is-warn" data-tr-found>Adresse introuvable sur la carte. Vérifiez la rue et le code postal, ou indiquez la position GPS plus bas.</small>
                            <?php elseif ((int) $home['is_exact'] === 0): ?>
                                <small class="is-warn" data-tr-found>Rue trouvée, mais pas le numéro : les kilomètres partent du milieu de la rue.</small>
                            <?php else: ?>
                                <small class="is-ok" data-tr-found><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.500l4.500 4.500L19 7.500"/></svg>Adresse trouvée sur la carte</small>
                            <?php endif; ?>
                            <?php if ($home !== null): ?>
                                <div class="kn-field" id="tr-since" hidden>
                                    <label for="home_since">Habite à cette adresse depuis le</label>
                                    <input type="date" id="home_since" name="home_since" max="<?= $e($travel['today']) ?>">
                                    <span class="kn-cf-hint">Laissez vide pour corriger une erreur : tous ses trajets repartent alors de cette adresse.</span>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <div class="kn-field">
                            <label for="max_jobs_per_day">Rendez-vous maximum par jour</label>
                            <input type="number" id="max_jobs_per_day" name="max_jobs_per_day" min="1" max="20" value="<?= (int) ($tech['max_jobs_per_day'] ?? 6) ?>" class="kn-tf-num">
                        </div>
                        <?php if ($tech === null || array_key_exists('weekly_hours', $tech)): ?>
                        <div class="kn-field">
                            <label for="weekly_hours">Heures de contrat par semaine</label>
                            <input type="text" id="weekly_hours" name="weekly_hours" value="<?= $e(rtrim(rtrim(number_format((float) ($tech['weekly_hours'] ?? 37), 2, ',', ''), '0'), ',')) ?>" inputmode="decimal" class="kn-tf-num">
                            <span class="kn-cf-hint">Sert aux statistiques de pointage : heures prestées par rapport aux heures dues (÷ 5 par jour ouvrable).</span>
                        </div>
                        <?php endif; ?>
                        <p class="kn-tf-color"><span style="background:<?= $color['bg'] ?>;border-color:<?= $color['fg'] ?>"></span> Sa couleur dans le planning<?= $isNew ? ' sera attribuée à la création' : '' ?>.</p>
                        <details class="kn-tf-adv">
                            <summary>Coordonnées GPS exactes (facultatif)</summary>
                            <p class="kn-cf-hint">Remplies automatiquement d'après <?= $travel === null ? 'le code postal' : 'l\'adresse' ?>. À corriger seulement si le point de départ est <?= $travel === null ? 'loin du centre de la localité' : 'mal placé sur la carte' ?>.</p>
                            <div class="kn-grid kn-grid-2">
                                <div class="kn-field"><label for="home_lat">Latitude</label><input type="text" id="home_lat" name="home_lat" value="<?= $e($tech['home_lat'] ?? '') ?>" inputmode="decimal"></div>
                                <div class="kn-field"><label for="home_lng">Longitude</label><input type="text" id="home_lng" name="home_lng" value="<?= $e($tech['home_lng'] ?? '') ?>" inputmode="decimal"></div>
                            </div>
                        </details>
                    </section>

                    <?php if ($travel !== null && $travel['admin']): $paid = $travel['setting']['paid']; $role = $travel['setting']['role']; ?>
                    <section class="kn-cf-card kn-tr-pay" aria-label="Indemnités de trajet" id="indemnites">
                        <input type="hidden" name="travel_shown" value="1">
                        <label class="kn-tf-right is-switch">
                            <span><b>Indemnités de trajet</b><small id="tr-paid-help"><?= $paid ? 'Ses trajets sont comptés chaque mois.' : 'Ses trajets ne sont pas comptés (gérant, par exemple).' ?></small></span>
                            <input type="checkbox" name="travel_paid" value="1" role="switch" id="tr-paid"<?= $paid ? ' checked' : '' ?>>
                        </label>
                        <div class="kn-tf-right" id="tr-role"<?= $paid ? '' : ' hidden' ?>>
                            <b id="tr-role-label">Entre son domicile et les chantiers</b>
                            <div class="kn-me-seg" role="radiogroup" aria-labelledby="tr-role-label">
                                <?php foreach (['driver' => 'Au volant', 'passenger' => 'Passager'] as $v => $l): ?>
                                    <label><input type="radio" name="travel_role" value="<?= $v ?>"<?= $role === $v ? ' checked' : '' ?>><span><?= $l ?></span></label>
                                <?php endforeach; ?>
                            </div>
                            <?php foreach (['driver', 'passenger'] as $v): ?>
                                <small data-tr-rate="<?= $v ?>"<?= $role === $v ? '' : ' hidden' ?>>En paie : <?= $e(TravelWorkbook::homeLabel($v)) ?>, <?= TravelRates::text($travel['rates'][$v]) ?> € par km.</small>
                            <?php endforeach; ?>
                        </div>
                        <?php if (!$isNew): ?>
                        <div class="kn-tf-right" id="tr-from" hidden>
                            <div class="kn-field">
                                <label for="travel_from">Ce changement compte</label>
                                <select id="travel_from" name="travel_from">
                                    <?php foreach ($travel['months'] as $v => $l): ?><option value="<?= $e($v) ?>"<?= $v === $travel['this_month'] ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
                                    <option value="">Pour tous les mois (correction)</option>
                                </select>
                            </div>
                        </div>
                        <?php endif; ?>
                    </section>
                    <?php endif; ?>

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
                                <?php $boss = false; ?>
                                <?php foreach ($data['linkable_users'] as $u): ?>
                                    <?php
                                    $isBoss = in_array($u['role'], ['admin', 'dispatcher'], true);
                                    $selected = (int) ($tech['user_id'] ?? 0) === (int) $u['id'];
                                    $boss = $boss || ($selected && $isBoss);
                                    ?>
                                    <option value="<?= (int) $u['id'] ?>"<?= $isBoss ? ' data-boss' : '' ?><?= $selected ? ' selected' : '' ?>><?= $e(trim($u['first_name'] . ' ' . $u['last_name'])) ?> · <?= ['admin' => 'administrateur', 'dispatcher' => 'planification'][$u['role']] ?? 'technicien' ?> · <?= $e($u['email']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span class="kn-cf-hint">Un gérant ou un planificateur qui va aussi sur la route peut choisir son propre compte : un seul mot de passe pour le bureau et l'app. <a href="/admin/utilisateurs">Créer un compte</a>.</span>
                        </div>
                        <?php if ($isNew || array_key_exists('can_move', $tech)): ?>
                            <?php $canMove = (string) ($tech['can_move'] ?? 'team'); ?>
                            <div class="kn-tf-right" id="tf-boss"<?= $boss ? '' : ' hidden' ?>>
                                <b>Voit et déplace les rendez-vous de l'équipe</b>
                                <small>Toujours oui pour un compte administrateur ou planification.</small>
                            </div>
                            <div id="tf-rights"<?= $boss ? ' hidden' : '' ?>>
                                <label class="kn-tf-right is-switch">
                                    <span><b>Voit l'agenda de l'équipe</b><small>Si vous coupez, l'agenda ne montre plus que ses propres rendez-vous.</small></span>
                                    <input type="checkbox" name="sees_team" value="1" role="switch" id="tf-sees"<?= (int) ($tech['sees_team'] ?? 1) === 1 ? ' checked' : '' ?>>
                                </label>
                                <div class="kn-tf-right">
                                    <b id="tf-move">Peut déplacer des rendez-vous</b>
                                    <div class="kn-me-seg" role="radiogroup" aria-labelledby="tf-move">
                                        <?php foreach (['none' => 'Non', 'own' => 'Les siens', 'team' => 'Toute l\'équipe'] as $v => $l): ?>
                                            <label><input type="radio" name="can_move" value="<?= $v ?>"<?= $canMove === $v ? ' checked' : '' ?>><span><?= $e($l) ?></span></label>
                                        <?php endforeach; ?>
                                    </div>
                                    <small>Sur les créneaux libres seulement. Le client est prévenu.</small>
                                    <small id="tf-blind" hidden>Sans l'agenda de l'équipe, il ne déplace que les siens.</small>
                                </div>
                            </div>
                        <?php endif; ?>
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

                    <div class="kn-cf-card-head kn-tf-tmp-head">
                        <h3 class="kn-tf-h3">Horaires temporaires</h3>
                        <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-kn-toggle="tf-tmp-new" aria-expanded="false">+ Ajouter</button>
                    </div>
                    <form method="post" action="/admin/techniciens/<?= $techId ?>/disponibilite" class="kn-tf-off-new kn-tf-tmp-new" id="tf-tmp-new" hidden>
                        <?= $data['csrf'] ?>
                        <div class="kn-field"><label for="tmp_day">Jour</label>
                            <select id="tmp_day" name="weekday">
                                <?php foreach ($weekdays as $w => $label): ?>
                                    <option value="<?= $w ?>"><?= $e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($hasWorkshop): ?>
                            <div class="kn-field"><label for="tmp_mode">Où</label>
                                <select id="tmp_mode" name="mode">
                                    <?php foreach (WorkMode::LABELS as $value => $text): ?>
                                        <option value="<?= $value ?>"><?= $e($text) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                        <div class="kn-field"><label for="tmp_start">De</label><input type="time" id="tmp_start" name="start_time" value="09:00" step="900" required></div>
                        <div class="kn-field"><label for="tmp_end">À</label><input type="time" id="tmp_end" name="end_time" value="13:00" step="900" required></div>
                        <div class="kn-field"><label for="tmp_from">Du</label><input type="date" id="tmp_from" name="valid_from" required min="<?= $e(Clock::toDisplay(Clock::nowUtc())->format('Y-m-d')) ?>"></div>
                        <div class="kn-field"><label for="tmp_until">Au (facultatif)</label><input type="date" id="tmp_until" name="valid_until"></div>
                        <button type="submit" class="kn-btn kn-btn-primary">Ajouter la plage</button>
                    </form>
                    <?php if ($data['temporary'] === []): ?>
                        <p class="kn-muted kn-tf-off-empty">Aucun horaire temporaire.</p>
                    <?php else: ?>
                        <ul class="kn-tf-off-list is-tmp">
                            <?php foreach ($data['temporary'] as $a): $mode = WorkMode::of($a); ?>
                                <li>
                                    <span><?php if ($hasWorkshop): ?><span class="kn-tf-tag is-<?= $e($mode) ?>"><?= $e(WorkMode::LABELS[$mode]) ?></span> <?php endif; ?><b><?= $e($weekdays[(int) $a['weekday']] ?? '') ?> <?= $e(substr((string) $a['start_time'], 0, 5)) ?>–<?= $e(substr((string) $a['end_time'], 0, 5)) ?></b>
                                        · <?= $a['valid_from'] !== null ? ($a['valid_until'] !== null ? 'du ' : 'à partir du ') . $e(DateFmt::eu($a['valid_from'])) : '' ?><?= $a['valid_until'] !== null ? ($a['valid_from'] !== null ? ' au ' : 'jusqu\'au ') . $e(DateFmt::eu($a['valid_until'])) : '' ?></span>
                                    <form method="post" action="/admin/techniciens/<?= $techId ?>/disponibilite/<?= (int) $a['id'] ?>/supprimer" onsubmit="return confirm('Retirer cette plage temporaire ?');">
                                        <?= $data['csrf'] ?>
                                        <button type="submit" class="kn-sv-mini is-danger">Retirer</button>
                                    </form>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <p class="kn-cf-hint">En plus des horaires habituels, pour une période : renfort à l'atelier, saison chargée…</p>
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

        // Domicile : un changement d'adresse demande sa date ; indemnités : un
        // changement demande à partir de quel mois.
        var since = document.getElementById("tr-since"), found = form.querySelector("[data-tr-found]");
        var addr = Array.prototype.slice.call(form.querySelectorAll("[data-tr-home]"));
        form.addEventListener("input", function () {
            var changed = addr.some(function (i) { return i.value.trim() !== i.defaultValue.trim(); });
            if (since) since.hidden = !changed;
            if (found) found.hidden = changed;
        });
        var paid = document.getElementById("tr-paid");
        if (paid) {
            form.addEventListener("change", function () {
                var role = form.querySelector("[name=travel_role]:checked"), from = document.getElementById("tr-from");
                document.getElementById("tr-role").hidden = !paid.checked;
                document.getElementById("tr-paid-help").textContent = paid.checked ? "Ses trajets sont comptés chaque mois." : "Ses trajets ne sont pas comptés (gérant, par exemple).";
                form.querySelectorAll("[data-tr-rate]").forEach(function (s) { s.hidden = s.dataset.trRate !== role.value; });
                if (from) from.hidden = paid.checked === paid.defaultChecked && role.defaultChecked;
            });
        }

        // Compte gérant ou planification : les droits d'équipe sont toujours là.
        var account = document.getElementById("user_id"), rights = document.getElementById("tf-rights");
        if (rights) {
            var syncRights = function () {
                var o = account.options[account.selectedIndex], boss = !!o && o.hasAttribute("data-boss");
                document.getElementById("tf-boss").hidden = !boss;
                rights.hidden = boss;
                document.getElementById("tf-blind").hidden = document.getElementById("tf-sees").checked || !form.querySelector("[name=can_move][value=team]").checked;
            };
            form.addEventListener("change", syncRights);
            syncRights();
        }

        // Plages d'un jour : + plage (3 au plus), ✕, choix Route / Atelier,
        // et la petite barre de la journée (7 h – 19 h).
        var tpl = document.getElementById("tf-range-tpl");
        var MIN = 7 * 60, MAX = 19 * 60;
        function mins(v) { var p = (v || "").split(":"); return p.length < 2 ? null : (+p[0]) * 60 + (+p[1]); }
        function hhmm(m) { m = Math.max(0, Math.min(23 * 60 + 45, m)); return String(Math.floor(m / 60)).padStart(2, "0") + ":" + String(m % 60).padStart(2, "0"); }
        function ranges(li) { return Array.prototype.slice.call(li.querySelectorAll("[data-tf-range]")); }
        function refresh(li) {
            var rs = ranges(li);
            rs.forEach(function (r, k) { r.querySelector("[data-tf-remove]").hidden = rs.length < 2 || k === 0; });
            li.querySelector("[data-tf-add]").hidden = rs.length >= 3;
            var bar = li.querySelector(".kn-tf-bar");
            bar.innerHTML = "";
            rs.forEach(function (r) {
                var a = mins(r.querySelector("input[name$='[start][]']").value);
                var b = mins(r.querySelector("input[name$='[end][]']").value);
                if (a === null || b === null || b <= a) return;
                var kind = r.querySelector("[data-tf-kind]");
                var seg = document.createElement("span");
                seg.className = "is-" + (kind ? kind.value : "onsite");
                var l = Math.max(a, MIN), h = Math.min(b, MAX);
                if (h <= l) return;
                seg.style.left = ((l - MIN) / (MAX - MIN) * 100) + "%";
                seg.style.width = ((h - l) / (MAX - MIN) * 100) + "%";
                bar.appendChild(seg);
            });
        }
        function addRange(li, values) {
            var label = li.querySelector(".kn-tf-dayname").textContent.trim();
            var html = tpl.innerHTML.split("__W__").join(li.getAttribute("data-day")).split("__L__").join(label);
            var box = document.createElement("span");
            box.innerHTML = html;
            var r = box.firstElementChild;
            li.querySelector("[data-tf-add]").before(r);
            var rs = ranges(li);
            var prev = rs[rs.length - 2];
            var ins = r.querySelectorAll("input[type=time]");
            if (values) {
                ins[0].value = values[0]; ins[1].value = values[1];
            } else if (prev) {
                // Une journée entière se coupe en deux (matin / après-midi) ;
                // sinon la nouvelle plage suit la précédente.
                var pIn = prev.querySelectorAll("input[type=time]");
                var ps = mins(pIn[0].value), pe = mins(pIn[1].value) || 12 * 60;
                if (rs.length === 2 && ps !== null && ps <= 11 * 60 && pe >= 15 * 60) {
                    ins[0].value = "13:00"; ins[1].value = hhmm(pe);
                    pIn[1].value = "12:00";
                } else {
                    ins[0].value = hhmm(pe + 60);
                    ins[1].value = hhmm(Math.min(pe + 240, 21 * 60));
                }
            }
            var kind = r.querySelector("[data-tf-kind]");
            if (kind && values && values[2]) { kind.value = values[2]; kind.className = "kn-tf-kind is-" + values[2]; }
            refresh(li);
            return r;
        }
        form.querySelectorAll(".kn-tf-day").forEach(function (li) {
            li.querySelector("[data-tf-on]").addEventListener("change", function () {
                li.classList.toggle("is-on", this.checked);
            });
            li.querySelector("[data-tf-add]").addEventListener("click", function () { addRange(li, null); markDirty(); });
            li.addEventListener("click", function (ev) {
                var x = ev.target.closest("[data-tf-remove]");
                if (!x) return;
                x.closest("[data-tf-range]").remove();
                refresh(li);
                markDirty();
            });
            li.addEventListener("change", function (ev) {
                if (ev.target.matches("[data-tf-kind]")) ev.target.className = "kn-tf-kind is-" + ev.target.value;
                refresh(li);
            });
            li.addEventListener("input", function () { refresh(li); });
            refresh(li);
        });

        document.getElementById("tf-copy").addEventListener("click", function () {
            var monday = form.querySelector('.kn-tf-day[data-day="1"]');
            var src = ranges(monday).map(function (r) {
                var kind = r.querySelector("[data-tf-kind]");
                return [r.querySelector("input[name$='[start][]']").value, r.querySelector("input[name$='[end][]']").value, kind ? kind.value : "onsite"];
            });
            form.querySelectorAll(".kn-tf-day").forEach(function (li) {
                if (li === monday || !li.querySelector("[data-tf-on]").checked) return;
                ranges(li).forEach(function (r, k) { if (k > 0) r.remove(); });
                var first = ranges(li)[0];
                var ins = first.querySelectorAll("input[type=time]");
                ins[0].value = src[0][0]; ins[1].value = src[0][1];
                var kind = first.querySelector("[data-tf-kind]");
                if (kind) { kind.value = src[0][2]; kind.className = "kn-tf-kind is-" + src[0][2]; }
                src.slice(1).forEach(function (v) { addRange(li, v); });
                refresh(li);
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
