<?php
/**
 * Vue : une tournée. L'ordre de passage à gauche ; à droite, qui la fait et
 * l'envoi des heures par SMS.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugTourService as RT;
use Keepnew\Rug\RugWords;
use Keepnew\Support\Clock;
use Keepnew\Technician\Leave;
use Keepnew\Tech\Ui;

$t = $data['tour'];
$tid = (int) $t['id'];
$today = $data['today'];
$csrf = $data['csrf'];
$canEdit = !empty($data['can_edit']);
$s = $data['summary'];
$stops = $data['stops'];
$planned = array_values(array_filter($stops, static fn (array $x): bool => $x['status'] === 'planned'));
$n = count($planned);
$status = (string) $t['status'];
$date = (string) $t['tour_date'];
$near = [$today => 'd\'aujourd\'hui, ', (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d') => 'de demain, '][$date] ?? 'du ';
$title = 'Tournée ' . $near . RugWords::date($date, $today, true);
$over = $s['minutes'] > $s['window'];
$self = '/admin/tapis/tournee/' . $tid;
$movable = $canEdit && $status !== 'done';
$tech = array_values(array_filter($data['technicians'], static fn (array $x): bool => (int) $x['id'] === (int) $t['technician_id']))[0] ?? null;
$off = $tech['off'] ?? null;
$first = trim((string) ($t['tech_name'] ?? '')) !== '' ? explode(' ', trim((string) $t['tech_name']))[0] : '';
$ready = $t['technician_id'] !== null && $off === null;
$load = implode(', ', array_filter([$s['rugs_in'] > 0 ? $s['rugs_in'] . ' tapis à prendre' : '', $s['rugs_out'] > 0 ? $s['rugs_out'] . ($s['rugs_in'] > 0 ? ' à rapporter' : ' tapis à rapporter') : '']));
$late = $date < $today && $planned !== [];
$sms = static fn (array $x): string => 'Keepnew : ' . ($x['kind'] === 'pickup' ? 'passage pour vos tapis' : 'retour de vos tapis') . ' ' . RT::dayLabel($date, true) . ' ' . RT::halfHourLabel(RT::halfHour((string) $x['eta'])) . '.'
    . ($x['kind'] === 'return' && ($data['detail'][(int) $x['id']]['due'] ?? 0) > 0 ? ' ' . Ui::eur((int) $data['detail'][(int) $x['id']]['due']) . ' a regler sur place.' : '') . ' Un imprévu ? keepnew.be/…';
$_rugTitle = $title;
include __DIR__ . '/_top.php';
?>
    <p class="kn-cf-back"><a href="/admin/tapis/tournees">← Tournées et atelier</a></p>
    <header class="kn-tp-head">
        <div>
            <h1><?= $e($title) ?></h1>
            <p class="kn-tp-sub"><?= $e(RugWords::span((string) $t['window_from'], (string) $t['window_to'])) ?><?php if ($stops !== []): ?> · <?= $e(RugWords::minutes((int) $s['minutes'])) ?> de travail sur <?= $e(RugWords::minutes((int) $s['window'])) ?><?= $load !== '' ? ' · ' . $e($load) : '' ?><?php endif; ?><?= (int) $t['is_extra'] ? ' · exceptionnelle' : '' ?></p>
        </div>
        <?php if ($canEdit && ($status !== 'done' || $data['delete_blocker'] === null)): ?>
            <details class="kn-jf-more kn-more">
                <summary class="kn-btn kn-btn-ghost kn-tp-sq" aria-label="Autres actions"><?= Ui::icon('more', 20) ?></summary>
                <div class="kn-jf-menu">
                    <?php if ($status === 'open' || $status === 'closed'): ?>
                        <form method="post" action="<?= $self ?>/<?= $status === 'open' ? 'fermer' : 'ouvrir' ?>"><?= $csrf ?><button type="submit" class="kn-jf-menu-item"><?= $status === 'open' ? 'Fermer aux réservations en ligne' : 'Rouvrir aux réservations en ligne' ?></button></form>
                    <?php endif; ?>
                    <?php if ($data['delete_blocker'] === null):
                        $conf = 'Supprimer cette tournée ?';
                        if ($n > 0) {
                            $conf .= "\n\n" . ($n > 1 ? $n . ' clients seront à rappeler' : 'Le client sera à rappeler') . ' pour une autre date.' . ($status === 'validated' ? "\nAttention : l'heure de passage est déjà partie par SMS." : '');
                        }
                    ?>
                        <form method="post" action="<?= $self ?>/supprimer" onsubmit="return confirm(<?= $e(json_encode($conf, JSON_UNESCAPED_UNICODE)) ?>);"><?= $csrf ?><button type="submit" class="kn-jf-menu-item is-danger"><?= Ui::icon('trash', 18) ?>Supprimer la tournée</button></form>
                    <?php endif; ?>
                </div>
            </details>
        <?php endif; ?>
    </header>
    <?php if ($over && $status !== 'done'): ?><p class="kn-alert kn-alert-warning">Cette tournée dépasse son horaire de <?= $e(RugWords::minutes($s['minutes'] - $s['window'])) ?>. Retirez un client, ou prévenez la personne qui la fait.</p><?php endif; ?>
    <?php if (!empty($data['off_rules'])): ?><p class="kn-alert kn-alert-warning">Ce jour n'est plus dans vos réglages : <?= $n > 0 ? 'déplacez ses clients, puis supprimez cette tournée' : 'vous pouvez supprimer cette tournée' ?>.</p><?php endif; ?>

    <div class="kn-tp-tour">
        <section class="kn-tp-side" aria-labelledby="kn-tp-order">
            <header><div><h2 id="kn-tp-order">Ordre de passage</h2></div>
                <?php if ($movable && $n > 1): ?><form method="post" action="<?= $self ?>/optimiser"><?= $csrf ?><button type="submit" class="kn-btn kn-btn-ghost">Trouver le meilleur ordre</button></form><?php endif; ?></header>
            <?php if ($stops === []): ?><p class="kn-tp-none">Aucun client sur cette tournée pour l'instant.</p><?php else: ?>
                <p class="kn-tp-base">Départ de l'atelier à <?= $e(RugWords::clock((string) $t['window_from'])) ?></p>
                <ol class="kn-tp-stops" id="kn-rug-stops">
                    <?php foreach ($stops as $x):
                        $sid = (int) $x['id'];
                        $in = $x['kind'] === 'pickup';
                        $due = (int) ($data['detail'][$sid]['due'] ?? 0);
                        $drag = $movable && $x['status'] === 'planned';
                        $new = in_array($sid, $data['changed'], true) && $x['notified_slot'] !== null;
                        $where = trim(trim((string) $x['street'] . ' ' . (string) $x['number']) . ', ' . trim((string) $x['city']), ', ');
                    ?>
                        <li class="kn-tp-stop<?= $x['status'] !== 'planned' ? ' is-over' : '' ?>" data-stop="<?= $sid ?>"<?= $drag && $n > 1 ? ' draggable="true"' : '' ?>>
                            <?php if ($drag && $n > 1): ?><span class="kn-tp-grip" aria-hidden="true"><?= Ui::icon('grip', 20) ?></span><?php endif; ?>
                            <span class="kn-tp-eta"><?= $x['status'] === 'done' ? '✓' : $e($x['eta'] !== null ? RugWords::clock((string) $x['eta']) : '') ?></span>
                            <div class="kn-tp-what">
                                <p class="kn-tp-stopname"><a class="kn-tp-title" href="?fiche=<?= (int) $x['order_id'] ?>" data-rug-sheet="<?= (int) $x['order_id'] ?>"><?= $e(RugService::customerName($x)) ?></a>
                                    <?php if ($x['status'] === 'done'): ?><i class="kn-st kn-st-done"><?= $in ? 'Pris' : 'Rendu' ?></i><?php elseif ($x['status'] === 'absent'): ?><i class="kn-st kn-st-late">Absent</i><?php else: ?><i class="kn-st <?= $in ? 'kn-st-plan">À prendre' : 'kn-st-route">À rapporter' ?></i><?php endif; ?></p>
                                <p><?= (int) $x['rugs'] ?> tapis<?= $where !== '' ? ' · ' . $e($where) : '' ?><?php if (!$in && $due > 0 && $x['status'] === 'planned'): ?> · à encaisser <?= $e(Ui::eur($due)) ?><?php endif; ?></p>
                                <?php if ($new): ?><p class="kn-tp-flag">Son SMS disait <?= $e(RT::halfHourLabel((string) $x['notified_slot'])) ?></p><?php endif; ?>
                                <?php if ($late && $x['status'] === 'planned' && $canEdit): ?><a class="kn-btn kn-btn-sm kn-btn-ghost" href="/admin/tapis/commande/<?= (int) $x['order_id'] ?>/<?= $in ? 'arrivee' : 'rendre' ?>?back=<?= $self ?>" data-ask><?= $in ? 'Encoder les tapis pris' : 'Rendre et encaisser' ?></a> <a class="kn-btn kn-btn-sm kn-btn-ghost" href="/admin/tapis/commande/<?= (int) $x['order_id'] ?>/date?back=<?= $self ?>" data-ask>Autre date</a><?php endif; ?>
                            </div>
                            <?php if ($drag): ?>
                                <details class="kn-jf-more kn-more">
                                    <summary class="kn-btn kn-btn-ghost kn-tp-sq is-sm" aria-label="Actions pour <?= $e(RugService::customerName($x)) ?>"><?= Ui::icon('more', 18) ?></summary>
                                    <div class="kn-jf-menu">
                                        <?php if ($n > 1): ?><button type="button" class="kn-jf-menu-item" data-move="up">Passer plus tôt</button><button type="button" class="kn-jf-menu-item" data-move="down">Passer plus tard</button><?php endif; ?>
                                        <a class="kn-jf-menu-item" href="/admin/tapis/commande/<?= (int) $x['order_id'] ?>/date?back=<?= $self ?>" data-ask>Changer sa date</a>
                                        <form method="post" action="<?= $self ?>/retirer" onsubmit="return confirm('Retirer ce client de la tournée ? Il faudra le rappeler pour une autre date.');"><?= $csrf ?><input type="hidden" name="stop_id" value="<?= $sid ?>"><button type="submit" class="kn-jf-menu-item">Retirer de la tournée</button></form>
                                    </div>
                                </details>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <p class="kn-tp-base">Retour à l'atelier vers <?= $e(RugWords::clock((string) $s['end'])) ?></p>
                <form method="post" action="<?= $self ?>/ordre" id="kn-rug-order-form" class="kn-tp-neworder" hidden><?= $csrf ?><input type="hidden" name="order" value=""><p>Les heures seront recalculées.</p><button type="submit" class="kn-btn kn-btn-primary">Enregistrer cet ordre</button></form>
            <?php endif; ?>
            <?php foreach ($data['early'] as $x): ?>
                <p class="kn-tp-hint">Déjà <?= $x['kind'] === 'return' ? 'rendu' : 'pris' ?> en avance, <?= $e(RugWords::soonPast(RugWords::dayOf((string) $x['done_at']), $today)) ?> : <a href="?fiche=<?= (int) $x['order_id'] ?>" data-rug-sheet="<?= (int) $x['order_id'] ?>"><?= $e(RugService::customerName($x)) ?></a>, <?= (int) $x['rugs'] ?> tapis</p>
            <?php endforeach; ?>
        </section>

        <aside class="kn-tp-side<?= $status === 'closed' && $n > 0 ? ' is-act' : '' ?>" aria-labelledby="kn-tp-valid">
            <h2 id="kn-tp-valid"><?= $status === 'validated' ? ($data['to_notify'] > 0 ? 'Nouvelles heures à envoyer' : 'Tournée validée') : ($status === 'done' ? 'Tournée terminée' : 'Valider la tournée') ?></h2>
            <?php if ($movable): ?>
                <form method="post" action="<?= $self ?>/technicien" class="kn-tp-choose is-wide"><?= $csrf ?>
                    <label class="kn-field"><span>Qui la fait ?</span><select name="technician_id" data-rug-autosubmit><option value="">À choisir</option><?php foreach ($data['technicians'] as $x): ?><option value="<?= (int) $x['id'] ?>"<?= $x['off'] !== null ? ' disabled' : '' ?><?= (int) $t['technician_id'] === (int) $x['id'] ? ' selected' : '' ?>><?= $e($x['name'] . ($x['off'] !== null ? ' (en congé)' : '')) ?></option><?php endforeach; ?></select></label>
                    <noscript><button type="submit" class="kn-btn kn-btn-sm kn-btn-ghost">Enregistrer</button></noscript>
                </form>
                <?php if ($off !== null): ?><p class="kn-alert kn-alert-error"><?= $e(Leave::sentence($off)) ?>. Confiez cette tournée à quelqu'un d'autre.</p><?php endif; ?>
            <?php elseif ($first !== ''): ?><p>Faite par <?= $e(trim((string) $t['tech_name'])) ?>.</p><?php endif; ?>
            <?php if ($planned !== [] && $status !== 'done'): ?>
                <?php if ($status !== 'validated'): ?>
                    <p class="kn-tp-b">Chaque client reçoit son heure par SMS</p>
                    <ul class="kn-tp-hours"><?php foreach ($planned as $x): ?><li><span><?= $e(RugService::customerName($x)) ?></span><span><?= $e(RT::halfHourLabel(RT::halfHour((string) $x['eta']))) ?></span></li><?php endforeach; ?></ul>
                    <details class="kn-tp-later"><summary>Lire le SMS</summary><p class="kn-rug-sms"><?= $e($sms($planned[0])) ?></p></details>
                    <?php if ($canEdit): ?>
                        <form method="post" action="<?= $self ?>/valider"><?= $csrf ?><button type="submit" class="kn-btn kn-btn-primary kn-btn-full"<?= $ready ? '' : ' disabled' ?>>Valider et envoyer <?= $n ?> SMS</button></form>
                        <p class="kn-tp-hint"><?= $ready ? 'La tournée apparaît ensuite dans l\'app de ' . $e($first) . '.' : 'Choisissez d\'abord qui fait la tournée.' ?></p>
                    <?php endif; ?>
                <?php elseif ($data['to_notify'] > 0): ?>
                    <p>L'ordre a changé depuis la validation.</p>
                    <ul class="kn-tp-hours"><?php foreach ($planned as $x): if (in_array((int) $x['id'], $data['changed'], true)): ?><li><span><?= $e(RugService::customerName($x)) ?></span><span><?= $e(RT::halfHourLabel(RT::halfHour((string) $x['eta']))) ?></span></li><?php endif; endforeach; ?></ul>
                    <?php if ($canEdit): ?><form method="post" action="<?= $self ?>/prevenir"><?= $csrf ?><button type="submit" class="kn-btn kn-btn-primary kn-btn-full">Envoyer <?= (int) $data['to_notify'] ?> SMS</button></form><?php endif; ?>
                <?php else: ?>
                    <p class="kn-tp-okline"><?= Ui::icon('check', 18) ?>Tous les clients connaissent leur heure.</p>
                    <ul class="kn-tp-hours"><?php foreach ($planned as $x): ?><li><span><?= $e(RugService::customerName($x)) ?></span><span><?= $e($x['notified_slot'] !== null ? RT::halfHourLabel((string) $x['notified_slot']) : '') ?></span></li><?php endforeach; ?></ul>
                <?php endif; ?>
            <?php elseif ($status !== 'done'): ?>
                <p>Rien à valider : cette tournée est vide.<?= $status === 'open' ? ' Les clients peuvent la choisir en ligne.' : '' ?></p>
            <?php endif; ?>
        </aside>
    </div>
<?php include __DIR__ . '/_bottom.php'; ?>
