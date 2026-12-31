<?php
/**
 * Vue : Réglages → Lancement. Trois étapes, une seule fois chacune.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$fmt = static fn (int $n): string => number_format($n, 0, ',', ' ');
$s = static fn (int $n, string $one, string $many): string => $n > 1 ? $many : $one;
$day = static fn (?string $d): string => $d === null ? '' : \Keepnew\Launch\Welcome::day(new \DateTimeImmutable($d));
$check = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.500 4.500L19 7.500"/></svg>';
$num = static fn (int $n, bool $done): string => '<span class="kn-la-n' . ($done ? ' is-done' : '') . '">' . ($done ? $check . '<span class="kn-visually-hidden">Fait</span>' : $n) . '</span>';

$b = $data['brevo'];
$step1 = !$data['paused'];
$count = $data['count'];
$people = $data['people'];
$welcomed = $data['welcome_at'] !== null;
$step2 = $welcomed && $count['new'] + $count['queued'] + $count['failed'] === 0;
$r = $data['relaunch'];
$planned = $r['per_day'] > 0;
$total = $r['sent'] + $r['left'];
$listed = array_values(array_filter($people, static fn (array $p): bool => true));
$can = !$data['test_mode'];

$out = array_filter([
    $b['never'] > 0 ? $fmt($b['never']) . $s($b['never'], ' contact jamais venu', ' contacts jamais venus') : '',
    $b['no_email'] > 0 ? $fmt($b['no_email']) . $s($b['no_email'], ' fiche sans e-mail', ' fiches sans e-mail') : '',
]);
$offer = trim(preg_replace('/\s+sur votre prochain nettoyage$/u', '', $data['offer']['text']) . ($data['offer']['code'] !== '' ? ' avec le code ' . $data['offer']['code'] : ''));
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lancement — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <link rel="stylesheet" href="/assets/admin-launch.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>
    <main class="kn-wrap kn-la" data-csrf="<?= $e($data['csrf_token']) ?>">
        <h1>Lancement</h1>
        <p class="kn-muted kn-la-sub">Trois étapes, une seule fois, pour passer de Zenbooker à la nouvelle plateforme.</p>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>
        <?php if (!$can && empty($data['error'])): ?>
            <p class="kn-alert kn-alert-warning">Le mode test est actif : rien ne part vers les clients. <a href="/admin/notifications#mode-test">Le désactiver</a></p>
        <?php endif; ?>

        <section class="kn-la-card" id="etape-1">
            <?= $num(1, $step1) ?>
            <div>
                <div>
                    <h2>Rappels et Brevo</h2>
                    <?php if (!$step1): ?>
                        <p>Les rappels avant rendez-vous sont en pause. En les activant, <?= $b['enabled'] ? $fmt($b['clients']) . $s($b['clients'], ' client part', ' clients partent') . ' aussi dans Brevo.' : 'ils partent normalement.' ?></p>
                    <?php elseif (!$b['enabled']): ?>
                        <p>Les rappels partent normalement.</p>
                    <?php elseif ($b['waiting'] > 0): ?>
                        <p>Les rappels partent normalement. <?= $fmt($b['clients']) ?> clients partent dans Brevo, encore <?= $fmt($b['waiting']) ?> à transmettre.</p>
                    <?php else: ?>
                        <p>Les rappels partent normalement. <?= $fmt(max(0, $b['clients'] - $b['refused'])) . $s($b['clients'], ' client est', ' clients sont') ?> dans Brevo.</p>
                    <?php endif; ?>
                    <?php if (!$b['enabled']): ?>
                        <p class="kn-la-m">Brevo n'est pas encore branché. <a href="/admin/brevo">Le brancher</a></p>
                    <?php else: ?>
                        <?php if ($out !== []): ?><p class="kn-la-m">Restent hors de Brevo : <?= $e(implode(' et ', $out)) ?>.</p><?php endif; ?>
                        <?php if ($step1 && $b['refused'] > 0): ?><p class="kn-la-m">Brevo a refusé <?= $fmt($b['refused']) . $s($b['refused'], ' fiche', ' fiches') ?>. <a href="/admin/brevo">Voir pourquoi</a></p><?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php if (!$step1): ?>
                    <form method="post" action="/admin/lancement/activer" class="kn-la-row"><?= $data['csrf'] ?><button type="submit" class="kn-btn kn-btn-primary"<?= $can ? '' : ' disabled' ?>>Activer</button></form>
                <?php else: ?>
                    <p class="kn-la-ok"><?= $check ?><?= $data['since'] !== null ? 'Actif depuis le ' . $e($data['since']) : 'Actif' ?></p>
                <?php endif; ?>
            </div>
        </section>

        <section class="kn-la-card" id="etape-2">
            <?= $num(2, $step2) ?>
            <div>
                <div>
                    <h2>E-mail de bienvenue</h2>
                    <p>Aux clients qui ont un rendez-vous ou un abonnement à venir. Un seul e-mail chacun, avec leur lien.</p>
                </div>
                <?php if ($welcomed): ?>
                    <?php if ($count['sent'] > 0 || $count['queued'] > 0): ?>
                        <div class="kn-la-row">
                            <p class="kn-la-ok"><?= $check ?>Envoyé à <?= $fmt($count['sent']) . $s($count['sent'], ' client', ' clients') ?> le <?= $e($data['welcome_at']) ?></p>
                            <button type="button" class="kn-la-link" data-open="liste">Voir la liste</button>
                        </div>
                    <?php endif; ?>
                    <?php if ($count['queued'] > 0): ?><p class="kn-la-m">Encore <?= $fmt($count['queued']) ?> à envoyer : ils partent dans les prochaines minutes.</p><?php endif; ?>
                    <?php if ($count['failed'] > 0): ?>
                        <form method="post" action="/admin/lancement/bienvenue" class="kn-la-row">
                            <?= $data['csrf'] ?><input type="hidden" name="reessayer" value="1">
                            <span class="kn-la-bad"><?= $fmt($count['failed']) . $s($count['failed'], ' e-mail n\'est pas parti', ' e-mails ne sont pas partis') ?>.</span>
                            <button type="submit" class="kn-btn kn-btn-ghost"<?= $can ? '' : ' disabled' ?>>Réessayer</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (!$welcomed || $count['new'] > 0): ?>
                    <?php if ($welcomed): ?><p class="kn-la-m">Depuis cet envoi, <?= $fmt($count['new']) . $s($count['new'], ' autre client a', ' autres clients ont') ?> un rendez-vous sans avoir reçu de lien.</p><?php endif; ?>
                    <?php if ($listed === []): ?>
                        <p class="kn-la-m">Aucun client concerné pour l'instant : ils apparaîtront ici une fois vos rendez-vous importés.</p>
                    <?php else: ?>
                        <div class="kn-la-row">
                            <button type="button" class="kn-btn kn-btn-primary" data-open="confirmer" data-send<?= $can && $count['new'] > 0 ? '' : ' disabled' ?>><span>Envoyer à <span data-nb><?= $fmt($count['new']) ?></span> <span data-word><?= $s($count['new'], 'client', 'clients') ?></span></span></button>
                            <button type="button" class="kn-btn kn-btn-ghost" data-test>M'envoyer un test</button>
                            <?php if (!$welcomed): ?><button type="button" class="kn-la-link" data-open="liste">Voir la liste</button><?php endif; ?>
                            <p class="kn-la-ok" data-tested role="status" hidden></p>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>

        <section class="kn-la-card" id="etape-3">
            <?= $num(3, $r['done']) ?>
            <div>
                <div>
                    <h2>Relance des anciens clients</h2>
                    <p>Un seul e-mail par client, du lundi au samedi, entre 9 h et 19 h.</p>
                </div>
                <?php if ($r['done']): ?>
                    <p class="kn-la-ok"><?= $check ?><?= $fmt($r['sent']) . $s($r['sent'], ' client relancé', ' clients relancés') ?>, terminé le <?= $e((string) $data['relaunch_done_at']) ?></p>
                <?php elseif ($total === 0): ?>
                    <p class="kn-la-m">Aucun ancien client à relancer pour l'instant : ils apparaîtront ici une fois votre historique importé.</p>
                <?php else: ?>
                    <ul class="kn-la-groups">
                        <?php foreach ([
                            ['maintenance', 'dont l\'entretien conseillé est dépassé', ''],
                            ['winback', 'pas revenus depuis plus de ' . $data['months'] . ' mois', $offer],
                        ] as [$kind, $label, $extra]): $m = $data['messages'][$kind]; ?>
                            <li>
                                <b><?= $fmt($r[$kind]) ?></b>
                                <span><?= $e($label) ?><small><?= $m['active']
                                    ? 'Message « ' . $e($m['label']) . ' »' . ($extra !== '' ? ', ' . $e($extra) : '')
                                    : 'Message désactivé : ces clients ne sont pas relancés' ?></small></span>
                                <a class="kn-la-link" href="<?= $m['active'] ? '/admin/notifications/apercu/' . (int) $m['template_id'] : '/admin/notifications/' . (int) $m['event_id'] ?>"<?= $m['active'] ? ' target="_blank" rel="noopener"' : '' ?>><?= $m['active'] ? 'Aperçu' : 'L\'activer' ?><span class="kn-visually-hidden"> : <?= $e($m['label']) ?></span></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($planned): ?>
                        <?php $begun = $r['sent'] > 0 || $data['today'] > $r['from']; $pct = $total > 0 ? (int) round($r['sent'] * 100 / $total) : 0; ?>
                        <div class="kn-la-bar" role="img" aria-label="<?= $pct ?> % des clients relancés"><i style="width:<?= $pct ?>%"></i></div>
                        <form method="post" action="/admin/lancement/relance/arreter" class="kn-la-row" onsubmit="return confirm('Arrêter la relance ? Les clients pas encore relancés ne recevront rien. Vous pourrez la reprogrammer.');">
                            <?= $data['csrf'] ?>
                            <span class="kn-la-prog"><b><?= $begun ? $fmt($r['sent']) . $s($r['sent'], ' client relancé', ' clients relancés') . ' sur ' . $fmt($total) : 'Programmé, premier envoi le ' . $e($day($r['start'])) ?></b>
                                <small><?= $data['paused'] ? 'Les envois sont en pause : la relance attend.' : ($r['end'] !== null ? 'Les ' . $fmt($r['left']) . ($begun ? ' clients restants' : ' clients') . ' seront relancés d\'ici au ' . $e($day($r['end'])) . '.' : '') ?></small></span>
                            <button type="submit" class="kn-btn kn-btn-ghost">Arrêter</button>
                        </form>
                    <?php elseif ($r['left'] > 0): ?>
                        <?php if ($r['sent'] > 0): ?><p class="kn-la-m">Relance arrêtée : <?= $fmt($r['sent']) . $s($r['sent'], ' client relancé', ' clients relancés') ?>, <?= $fmt($r['left']) ?> pas encore.</p><?php endif; ?>
                        <form method="post" action="/admin/lancement/relance" class="kn-la-form" data-relance data-clients="<?= (int) $r['left'] ?>">
                            <?= $data['csrf'] ?>
                            <label><span>Premier envoi</span><input type="date" name="depuis" value="<?= $e($data['from']) ?>" min="<?= $e($data['today']) ?>" required></label>
                            <label><span>E-mails par jour</span><input type="number" name="par_jour" value="<?= (int) $data['per_day'] ?>" min="<?= \Keepnew\Notification\SendingPause::CATCHUP_MIN ?>" max="<?= \Keepnew\Notification\SendingPause::CATCHUP_MAX ?>" inputmode="numeric" required></label>
                            <button type="submit" class="kn-btn kn-btn-primary"<?= $can && $step1 ? '' : ' disabled' ?>>Programmer</button>
                            <p class="kn-la-m" data-end role="status"><?= $step1 ? '' : 'Activez d\'abord les rappels (étape 1).' ?></p>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <?php if ($listed !== []): ?>
    <dialog class="kn-la-drawer" id="liste" aria-labelledby="liste-t">
        <header>
            <div>
                <h2 id="liste-t"><?php if ($welcomed && $count['new'] === 0): ?><?= $fmt($count['sent']) . $s($count['sent'], ' client', ' clients') ?><?php else: ?><span data-nb><?= $fmt($count['new']) ?></span> <span data-word><?= $s($count['new'], 'client', 'clients') ?></span><?php endif; ?></h2>
                <?php if ($count['new'] + $count['skipped'] > 0): ?><p>Décochez un client pour ne pas lui écrire.</p><?php endif; ?>
            </div>
            <button type="button" class="kn-la-x" data-close aria-label="Fermer"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        </header>
        <div class="kn-la-people">
            <?php foreach ($listed as $p): $open = in_array($p['status'], ['new', 'skipped'], true); ?>
                <?php if ($open): ?>
                    <label class="kn-la-person">
                        <input type="checkbox" value="<?= (int) $p['id'] ?>"<?= $p['status'] === 'new' ? ' checked' : '' ?>>
                        <span><b><?= $e($p['name']) ?></b><small><?= $e($p['detail']) ?></small></span>
                    </label>
                <?php else: ?>
                    <div class="kn-la-person">
                        <span><b><?= $e($p['name']) ?></b><small><?= $e($p['detail']) ?></small></span>
                        <?php if ($p['status'] === 'sent'): ?><span class="kn-la-ok"><?= $check ?>Envoyé</span>
                        <?php elseif ($p['status'] === 'failed'): ?><span class="kn-la-bad">Pas parti<?= $p['error'] !== '' ? ' : ' . $e($p['error']) : '' ?></span>
                        <?php else: ?><span class="kn-la-m">En cours d'envoi</span><?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <footer><button type="button" class="kn-btn kn-btn-ghost" data-close>Fermer</button></footer>
    </dialog>

    <dialog class="kn-la-confirm" id="confirmer" aria-labelledby="confirmer-t">
        <form method="post" action="/admin/lancement/bienvenue" data-sending>
            <?= $data['csrf'] ?>
            <h2 id="confirmer-t">Envoyer l'e-mail de bienvenue à <span data-nb><?= $fmt($count['new']) ?></span> <span data-word><?= $s($count['new'], 'client', 'clients') ?></span>&nbsp;?</h2>
            <p>L'envoi part tout de suite et ne peut pas être repris. Personne ne le recevra deux fois.</p>
            <div class="kn-la-row">
                <button type="button" class="kn-btn kn-btn-ghost" data-close>Annuler</button>
                <button type="submit" class="kn-btn kn-btn-primary">Envoyer</button>
            </div>
        </form>
    </dialog>
    <?php endif; ?>
    <script src="/assets/admin-launch.js" defer></script>
</body>
</html>
