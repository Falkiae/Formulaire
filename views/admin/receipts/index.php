<?php
/**
 * Vue : Finances → Recettes. À gauche, le prochain jour à recopier dans
 * Accountable ; à droite, le mois.
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Cash\CashService;
use Keepnew\Receipts\ReceiptJournal;
use Keepnew\Tech\Ui;

$j = $data['j'];
$eur = CashService::eur(...);
$plain = static fn (int $c): string => number_format($c / 100, 2, ',', '');
$nTickets = static fn (int $n): string => $n . ' ticket' . ($n > 1 ? 's' : '');
$pct = static fn (int $bp): string => rtrim(rtrim(number_format($bp / 100, 2, ',', ''), '0'), ',') . ' %';
$rates = static fn (array $r): string => count($r) === 1
    ? $pct((int) array_key_first($r))
    : implode(', ', array_map(static fn (int $bp, int $c): string => $eur($c) . ' à ' . $pct($bp), array_keys($r), $r));
$ready = $j !== null && $j['started'];
$month = $ready ? (string) $j['month'] : '';
$hidden = $data['csrf'] . '<input type="hidden" name="mois" value="' . $e($month) . '">';
$states = ['open' => ['En cours', ''], 'todo' => ['À reporter', ' is-wait'], 'fix' => ['À corriger', ' is-wait'], 'done' => ['Reporté', ' is-ok']];
$copy = static fn (string $text, string $what): string => '<button type="button" class="kn-rj-copy" data-copy="' . htmlspecialchars($text, ENT_QUOTES) . '" aria-label="Copier ' . $what . '">'
    . Ui::icon('copy', 16) . '<span>Copier</span></button>';
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recettes — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-cash kn-rj">
        <header class="kn-cash-head">
            <div>
                <h1>Recettes</h1>
                <p class="kn-muted">Un montant par jour, à recopier dans le journal officiel des recettes, dans Accountable.</p>
            </div>
            <?php if ($ready): ?>
                <div class="kn-cash-month">
                    <?php if ($j['prev'] !== null): ?><a href="/admin/recettes?mois=<?= $e($j['prev']) ?>" aria-label="Mois précédent">‹</a><?php else: ?><span>‹</span><?php endif; ?>
                    <b><?= $e($j['label']) ?></b>
                    <?php if ($j['next'] !== null): ?><a href="/admin/recettes?mois=<?= $e($j['next']) ?>" aria-label="Mois suivant">›</a><?php else: ?><span>›</span><?php endif; ?>
                </div>
            <?php endif; ?>
        </header>

        <?php if (!empty($data['flash'])): ?>
            <div class="kn-alert kn-alert-ok kn-rj-flash" role="status">
                <span><?= $e($data['flash']) ?></span>
                <?php if ($data['can_undo'] && $ready): ?><form method="post" action="/admin/recettes/annuler"><?= $hidden ?><button type="submit" class="kn-cash-link">Annuler</button></form><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <?php if ($j === null): ?>
            <p class="kn-alert kn-alert-warning">Importez la migration <b>037_recettes_du_jour.sql</b> dans phpMyAdmin, dans la base de la plateforme, pour activer les recettes du jour.</p>

        <?php elseif (!$ready): ?>
            <section class="kn-cash-card kn-rj-start">
                <?php if ($j['start'] === null): ?>
                    <h2>Indiquez la date de départ</h2>
                    <p>Choisissez le premier jour tenu dans le journal d'Accountable, dans les réglages.</p>
                <?php else: ?>
                    <h2>Le journal commence le <?= $e(ReceiptJournal::label($j['start'])) ?> <?= $e(substr($j['start'], 0, 4)) ?></h2>
                    <p>Ce jour-là, activez-le dans Accountable, sur ordinateur : Paramètres, « Journal des recettes ». Dès le premier soir, le montant à recopier s'affiche ici.</p>
                    <p class="kn-muted">Les tickets émis avant cette date restent dans le récap mensuel : <a href="/admin/factures">Factures</a>, « Exporter pour le comptable ».</p>
                <?php endif; ?>
                <?php if (($_SESSION['user_role'] ?? '') === 'admin'): ?><a class="kn-cash-link" href="/admin/reglages/prix"><?= $j['start'] === null ? 'Ouvrir les réglages' : 'Changer la date' ?></a><?php endif; ?>
            </section>

        <?php else:
            $g = $j['todo'][0] ?? null;
            $left = $j['todo_days'];
            ?>
            <div class="kn-rj-cols">
                <div class="kn-rj-side">
                    <?php if ($g !== null):
                        $sales = $g['kind'] === 'sales';
                        $count = $left > $g['days'] ? ($g['days'] > 1 ? 'Jours 1 à ' . $g['days'] : 'Jour 1') . ' sur ' . $left : ($g['days'] > 1 ? $g['days'] . ' jours' : ($sales ? $nTickets($g['tickets']) : ''));
                        ?>
                        <section class="kn-cash-card kn-rj-day">
                            <div class="kn-rj-top"><h2><?= $e(ReceiptJournal::span($g['from'], $g['to'])) ?></h2><span><?= $e($count) ?></span></div>
                            <p class="kn-rj-how">Dans Accountable, sur ordinateur : Revenus, « Journal des recettes », <?= $g['days'] > 1 ? 'ces jours' : 'ce jour' ?>, « <?= $e(ReceiptJournal::KINDS[$g['kind']]) ?> ».</p>
                            <p class="kn-rj-lead">À recopier dans Accountable</p>
                            <dl>
                                <div><dt>À choisir</dt><dd><?= $e(ReceiptJournal::KINDS[$g['kind']]) ?></dd></div>
                                <?php if ($sales): ?>
                                    <div class="is-amount"><dt>Montant</dt><dd><b><?= $e($eur($g['amount'])) ?></b><small>TVA comprise</small></dd><?= $copy($plain($g['amount']), 'le montant') ?></div>
                                    <div><dt>TVA</dt><dd><?= $e($rates($g['rates'])) ?></dd></div>
                                    <div><dt>Description</dt><dd><?= $e($nTickets($g['tickets'])) ?> TVA</dd><?= $copy($nTickets($g['tickets']) . ' TVA', 'la description') ?></div>
                                <?php endif; ?>
                            </dl>
                            <?php if ($g['kind'] === 'none'): ?><p><?= $e($j['why']) ?></p>
                            <?php elseif ($g['kind'] === 'closed'): ?><p>Aucun rendez-vous <?= $g['days'] > 1 ? 'ces jours-là' : 'ce jour-là' ?>.</p><?php endif; ?>
                            <form method="post" action="/admin/recettes/reporter">
                                <?= $hidden ?>
                                <input type="hidden" name="du" value="<?= $e($g['from']) ?>"><input type="hidden" name="au" value="<?= $e($g['to']) ?>"><input type="hidden" name="vu" value="<?= $e($g['seen']) ?>">
                                <button type="submit" class="kn-btn kn-btn-primary"><?= Ui::icon('check', 18) ?> C'est reporté</button>
                            </form>
                            <?php if ($sales): ?><a class="kn-cash-link" href="/admin/recettes?mois=<?= $e(substr($g['from'], 0, 7)) ?>#jour-<?= $e($g['from']) ?>" data-day="jour-<?= $e($g['from']) ?>"><?= $g['tickets'] > 1 ? 'Voir les ' . $g['tickets'] . ' tickets' : 'Voir le ticket' ?></a><?php endif; ?>
                        </section>
                    <?php else: ?>
                        <section class="kn-cash-card kn-rj-ok">
                            <div><i><?= Ui::icon('check', 22, 2.4) ?></i><span><b role="heading" aria-level="2"><?= $j['fixes'] === [] ? 'Journal à jour' : 'Aucun nouveau jour à reporter' ?></b><span><?= $j['ready'] ? 'Aujourd\'hui est reporté.' : 'Le montant d\'aujourd\'hui sera prêt à ' . (int) $j['hour'] . ' h.' ?></span></span></div>
                            <?php if ($j['last'] !== null): ?><form method="post" action="/admin/recettes/annuler"><?= $hidden ?><button type="submit" class="kn-cash-link">Annuler le dernier</button></form><?php endif; ?>
                        </section>
                    <?php endif; ?>

                    <?php foreach ($j['fixes'] as $f): ?>
                        <section class="kn-rj-fix">
                            <h2><?= $e(ReceiptJournal::span($f['day'], $f['day'])) ?> a changé</h2>
                            <p><?= $e(implode(' ', $f['lines'])) ?> Dans Accountable, ouvrez ce jour, « Modifier », et
                                <?php if ($f['was'] === 0): ?>choisissez « Recettes journalières » avec <b><?= $e($eur($f['amount'])) ?></b>.
                                <?php elseif ($f['amount'] === 0): ?>remplacez <b><?= $e($eur($f['was'])) ?></b> par « <?= $e(ReceiptJournal::KINDS[$f['kind']]) ?> ».
                                <?php else: ?>remplacez <b><?= $e($eur($f['was'])) ?></b> par <b><?= $e($eur($f['amount'])) ?></b>.
                                <?php endif; ?> Motif : <?= $e($f['reason']) ?>.</p>
                            <form method="post" action="/admin/recettes/corriger">
                                <?= $hidden ?>
                                <input type="hidden" name="jour" value="<?= $e($f['day']) ?>"><input type="hidden" name="montant" value="<?= (int) $f['amount'] ?>">
                                <button type="submit" class="kn-btn kn-btn-ghost">C'est corrigé</button>
                            </form>
                        </section>
                    <?php endforeach; ?>

                    <?php if ($j['waiting']['count'] > 0): $n = $j['waiting']['count']; ?>
                        <section class="kn-cash-card kn-rj-wait">
                            <div class="kn-rj-top"><h2>Tickets pas encore payés</h2><b><?= $e($eur($j['waiting']['cents'])) ?></b></div>
                            <p><?= $n > 1 ? $n . ' tickets. Ils s\'ajoutent' : '1 ticket. Il s\'ajoute' ?> au jour où l'argent arrive.</p>
                        </section>
                    <?php endif; ?>
                </div>

                <section class="kn-rj-list" aria-label="<?= $e($j['label']) ?>">
                    <?php $toFix = count($j['fixes']); ?>
                    <div class="kn-rj-listhead">
                        <h2><?= $e($eur($j['total'])) ?> de tickets payés</h2>
                        <span><?= $left > 0 ? $left . ' jour' . ($left > 1 ? 's' : '') . ' à reporter' : ($toFix > 0 ? $toFix . ' jour' . ($toFix > 1 ? 's' : '') . ' à corriger' : 'Tout est reporté') ?></span>
                    </div>
                    <?php foreach ($j['rows'] as $r):
                        $isToday = $r['day'] === $j['today'];
                        $label = ReceiptJournal::label($r['day'], false);
                        $label = $isToday ? mb_substr($label, 0, 3) . '.' . mb_strstr($label, ' ') . ' · aujourd\'hui' : $label;
                        $what = $r['paid'] !== [] ? $nTickets(count($r['paid'])) : ($r['state'] === 'open' ? 'Pas encore de ticket payé' : ReceiptJournal::KINDS[$r['kind']]);
                        [$chip, $chipClass] = $states[$r['state']];
                        ob_start(); ?>
                        <b><?= $e(ucfirst($label)) ?></b><span class="m"><?= $e($what) ?></span><span class="n"><?= $r['paid'] !== [] ? $e($eur($r['amount'])) : '–' ?></span><span><i class="kn-rj-chip<?= $chipClass ?>"><?= $chip ?></i></span>
                        <?php $cells = (string) ob_get_clean(); ?>
                        <?php if ($r['lines'] === []): ?>
                            <div class="kn-rj-row"><?= $cells ?></div>
                        <?php else: ?>
                            <details class="kn-rj-more" id="jour-<?= $e($r['day']) ?>">
                                <summary class="kn-rj-row"><?= $cells ?><?= Ui::icon('down', 18) ?></summary>
                                <ul>
                                    <?php foreach ($r['lines'] as $t): ?>
                                        <li><a href="/admin/factures/<?= (int) $t['id'] ?>" target="_blank" rel="noopener"><?= $e($t['number']) ?></a><span><?= $e($t['who'] . ($t['what'] !== '' ? ' · ' . $t['what'] : '')) ?></span><span><?= $e($t['method']) ?></span><b<?= $t['cents'] === null ? ' class="is-wait"' : '' ?>><?= $t['cents'] === null ? 'attendu' : $e($eur($t['cents'])) ?></b></li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php foreach ($j['old_credits'] as $c): ?>
                        <p class="kn-rj-note">La note de crédit <?= $e($c['number']) ?> annule le ticket <?= $e($c['ticket']) ?> (<?= $e($eur($c['cents'])) ?>), déjà compté dans le récap de <?= $e($c['month']) ?>. Elle ne va pas dans ce journal : signalez-la à votre comptable.</p>
                    <?php endforeach; ?>
                </section>
            </div>
            <script src="/assets/admin-recettes.js" defer></script>
        <?php endif; ?>
    </main>
</body>
</html>
