<?php
/**
 * Vue : une tournée tapis — ordre des arrêts (glisser-déposer ou meilleur
 * ordre), charge, technicien, validation et SMS.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService as RS;
use Keepnew\Rug\RugTourService as RT;
use Keepnew\Support\Money;

$t = $data['tour'];
$tid = (int) $t['id'];
$csrf = $data['csrf'];
$canEdit = !empty($data['can_edit']);
$s = $data['summary'];
$stops = $data['stops'];
$planned = array_values(array_filter($stops, static fn (array $x): bool => $x['status'] === 'planned'));
$status = (string) $t['status'];
$hm = static fn (?string $v): string => $v === null ? '' : str_replace(':', 'h', substr($v, 0, 5));
$pct = $s['window'] > 0 ? min(100, (int) round($s['minutes'] / $s['window'] * 100)) : 0;
$over = $s['minutes'] > $s['window'];
[$stLabel, $stClass] = match ($status) {
    'open' => ['Ouverte à la réservation', 'kn-st-plan'],
    'closed' => [$planned !== [] ? 'À valider' : 'Fermée', $planned !== [] ? 'kn-st-todo' : 'kn-st-off'],
    'validated' => ['Validée', 'kn-st-live'],
    default => ['Terminée', 'kn-st-done'],
};
$smsMoney = static fn (int $c): string => number_format($c / 100, $c % 100 ? 2 : 0, ',', ' ') . ' €';
// Technicien de la tournée en congé ce jour-là.
$techOff = array_values(array_filter($data['technicians'], static fn (array $te): bool => (int) $te['id'] === (int) $t['technician_id']))[0]['off'] ?? null;
$_rugTitle = 'Tournée du ' . RT::dayLabel((string) $t['tour_date']);
$_rugMain = 'kn-ab kn-rq';
include __DIR__ . '/_top.php';
?>
        <p class="kn-cf-back"><a href="/admin/tapis/tournees">← Tournées</a></p>
        <header class="kn-ab-head">
            <div>
                <span class="kn-st <?= $stClass ?>"><?= $e($stLabel) ?></span>
                <h1>Tournée du <?= $e(RT::dayLabel((string) $t['tour_date'])) ?></h1>
                <?php if (!empty($data['off_rules'])): ?><p class="kn-rug-off">Cette tournée ne correspond plus aux réglages : retirez ou déplacez ses clients, puis supprimez-la.</p><?php endif; ?>
                <p class="kn-cl-sub"><?= $e($hm((string) $t['window_from']) . ' – ' . $hm((string) $t['window_to'])) ?> · départ et retour à l'atelier · <?= (int) $data['stop_minutes'] ?> min par arrêt<?= (int) $t['is_extra'] ? ' · exceptionnelle' : '' ?></p>
            </div>
            <?php if ($canEdit && ($status !== 'done' || $data['delete_blocker'] === null)): ?>
                <div class="kn-ab-actions">
                    <?php if ($data['delete_blocker'] === null):
                        $nPl = count($planned);
                        $conf = 'Supprimer cette tournée ?';
                        if ($nPl > 0) {
                            $conf .= "\n\n" . $nPl . ($nPl > 1 ? ' clients passeront' : ' client passera') . ' dans « à rappeler » : il faudra leur proposer un autre passage.';
                            if ($status === 'validated') {
                                $conf .= "\nIls ont déjà reçu leur heure de passage par SMS.";
                            }
                        }
                    ?>
                        <form method="post" action="/admin/tapis/tournee/<?= $tid ?>/supprimer" onsubmit="return confirm(<?= $e(json_encode($conf, JSON_UNESCAPED_UNICODE)) ?>);"><?= $csrf ?>
                            <button type="submit" class="kn-btn kn-btn-danger">Supprimer la tournée</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($status === 'open' || $status === 'closed'): ?>
                        <form method="post" action="/admin/tapis/tournee/<?= $tid ?>/<?= $status === 'open' ? 'fermer' : 'ouvrir' ?>"><?= $csrf ?>
                            <button type="submit" class="kn-btn kn-btn-ghost"><?= $status === 'open' ? 'Fermer à la réservation' : 'Rouvrir à la réservation' ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if (count($planned) > 1): ?>
                        <form method="post" action="/admin/tapis/tournee/<?= $tid ?>/optimiser"><?= $csrf ?>
                            <button type="submit" class="kn-btn kn-btn-ghost">Calculer le meilleur ordre</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </header>

        <div class="kn-cf-grid">
            <div class="kn-cf-side">
                <section class="kn-cf-card">
                    <h2>Arrêts dans l'ordre</h2>
                    <?php if ($stops === []): ?>
                        <p class="kn-jl-empty">Aucun client sur cette tournée pour l'instant.</p>
                    <?php else: ?>
                        <?php if ($canEdit && in_array($status, ['open', 'closed', 'validated'], true)): ?>
                            <p class="kn-muted">Glissez les arrêts pour changer l'ordre (ou utilisez les flèches). Les heures sont recalculées à l'enregistrement.</p>
                        <?php endif; ?>
                        <ol class="kn-rug-stops" id="kn-rug-stops">
                            <li class="kn-rug-stop is-base"><span class="kn-rug-stop-n">⌂</span><div><b>Départ de l'atelier</b> · <?= $e($hm((string) $t['window_from'])) ?></div></li>
                            <?php foreach ($stops as $i => $x):
                                $sid = (int) $x['id'];
                                $isChanged = in_array($sid, $data['changed'], true);
                                $due = (int) ($data['detail'][$sid]['due'] ?? 0);
                                $draggable = $canEdit && $x['status'] === 'planned' && $status !== 'done';
                            ?>
                                <li class="kn-rug-stop is-<?= $e($x['kind']) ?><?= $x['status'] !== 'planned' ? ' is-' . $e($x['status']) : '' ?>" data-stop="<?= $sid ?>"<?= $draggable ? ' draggable="true"' : '' ?>>
                                    <span class="kn-rug-stop-n"><?= $i + 1 ?></span>
                                    <div class="kn-rug-stop-body">
                                        <p><b><?= $x['kind'] === 'pickup' ? 'Enlèvement' : 'Retour' ?></b> · <a href="/admin/tapis/commande/<?= (int) $x['order_id'] ?>"><?= $e(RS::customerName($x)) ?></a> · <?= (int) $x['rugs'] ?> tapis (<?= $e(str_replace('.', ',', (string) round((float) $x['m2'], 1))) ?> m²)</p>
                                        <p class="kn-muted"><?= $e(RS::place($x)) ?><?= $x['phone'] ? ' · ' . $e($x['phone']) : '' ?></p>
                                        <p class="kn-rug-stop-time">
                                            <?php if ($x['status'] === 'done'): ?>✓ Fait
                                            <?php elseif ($x['status'] === 'absent'): ?>Client absent
                                            <?php else: ?>
                                                Arrivée vers <b><?= $e($hm($x['eta'])) ?></b>
                                                <?php if ($x['notified_slot'] !== null): ?> · SMS : <?= $e(RT::halfHourLabel((string) $x['notified_slot'])) ?><?php endif; ?>
                                                <?php if ($isChanged): ?> <span class="kn-st kn-st-late">Nouvelle heure : <?= $e(RT::halfHourLabel(RT::halfHour((string) $x['eta']))) ?></span><?php endif; ?>
                                            <?php endif; ?>
                                            <?php if ($x['kind'] === 'return' && $due > 0): ?> · à encaisser <?= $e(Money::format($due)) ?><?php endif; ?>
                                        </p>
                                    </div>
                                    <?php if ($draggable): ?>
                                        <div class="kn-rug-stop-tools">
                                            <button type="button" class="kn-btn kn-btn-sm kn-btn-ghost" data-move="up" aria-label="Monter">↑</button>
                                            <button type="button" class="kn-btn kn-btn-sm kn-btn-ghost" data-move="down" aria-label="Descendre">↓</button>
                                            <form method="post" action="/admin/tapis/tournee/<?= $tid ?>/retirer" onsubmit="return confirm('Retirer ce client de la tournée ? Il faudra le rappeler.');">
                                                <?= $csrf ?><input type="hidden" name="stop_id" value="<?= $sid ?>">
                                                <button type="submit" class="kn-btn kn-btn-sm kn-btn-ghost" aria-label="Retirer de la tournée">Retirer</button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                        <p class="kn-rug-stop is-base kn-rug-stop-end"><span class="kn-rug-stop-n">⌂</span>Retour à l'atelier vers <b><?= $e(str_replace(':', 'h', $s['end'])) ?></b></p>
                        <form method="post" action="/admin/tapis/tournee/<?= $tid ?>/ordre" id="kn-rug-order-form" hidden>
                            <?= $csrf ?><input type="hidden" name="order" value="">
                            <button type="submit" class="kn-btn kn-btn-primary">Enregistrer l'ordre</button>
                        </form>
                    <?php endif; ?>
                    <?php foreach ($data['early'] ?? [] as $x): ?>
                        <p class="kn-muted">Déjà <?= $x['kind'] === 'return' ? 'rendu' : 'pris' ?> en avance, le <?= $e(\Keepnew\Support\Clock::format(new DateTimeImmutable((string) $x['done_at'], new DateTimeZone('UTC')), 'd/m')) ?> : <a href="/admin/tapis/commande/<?= (int) $x['order_id'] ?>"><?= $e(RS::customerName($x)) ?></a> · <?= (int) $x['rugs'] ?> tapis</p>
                    <?php endforeach; ?>
                </section>
            </div>

            <aside class="kn-cf-side">
                <section class="kn-cf-card">
                    <h2>Charge</h2>
                    <span class="kn-rug-bar<?= $over ? ' is-full' : '' ?>" aria-hidden="true"><i style="width: <?= $pct ?>%"></i></span>
                    <dl class="kn-rq-dl">
                        <dt>Durée</dt><dd><b><?= (int) $s['minutes'] ?> min</b> sur <?= (int) $s['window'] ?><?= $over ? ' — <b>dépasse la plage</b>' : '' ?></dd>
                        <dt>Route</dt><dd><?= (int) $s['drive_min'] ?> min · <?= $e(str_replace('.', ',', (string) $s['km'])) ?> km (dont retour <?= (int) $s['back_min'] ?> min)</dd>
                        <dt>Arrêts</dt><dd><?= (int) $s['stop_min'] ?> min</dd>
                        <dt>Tapis</dt><dd><?= (int) $s['rugs_out'] ?> à rapporter · <?= (int) $s['rugs_in'] ?> à collecter</dd>
                    </dl>
                </section>

                <section class="kn-cf-card">
                    <h2>Technicien</h2>
                    <?php if ($techOff !== null && $status !== 'done'): ?><p class="kn-alert kn-alert-error"><?= $e(\Keepnew\Technician\Leave::sentence($techOff)) ?>. Confiez cette tournée à quelqu'un d'autre.</p><?php endif; ?>
                    <?php if ($canEdit && $status !== 'done'): ?>
                        <form method="post" action="/admin/tapis/tournee/<?= $tid ?>/technicien" class="kn-rug-inline">
                            <?= $csrf ?>
                            <label class="kn-field"><span class="kn-visually-hidden">Technicien</span>
                                <select name="technician_id">
                                    <option value="">À choisir</option>
                                    <?php foreach ($data['technicians'] as $te): ?><option value="<?= (int) $te['id'] ?>"<?= $te['off'] !== null ? ' disabled' : ((int) $t['technician_id'] === (int) $te['id'] ? ' selected' : '') ?>><?= $e($te['name'] . ($te['off'] !== null ? ' (en congé)' : '')) ?></option><?php endforeach; ?>
                                </select>
                            </label>
                            <button type="submit" class="kn-btn kn-btn-sm kn-btn-ghost">Enregistrer</button>
                        </form>
                        <p class="kn-muted">La plage est bloquée dans son planning ; la tournée apparaît dans son app une fois validée.</p>
                    <?php else: ?>
                        <p><?= $t['tech_name'] ? $e(trim((string) $t['tech_name'])) : '—' ?></p>
                    <?php endif; ?>
                </section>

                <?php if ($canEdit && $planned !== []): ?>
                    <section class="kn-cf-card">
                        <h2>SMS aux clients</h2>
                        <?php if ($status !== 'validated'): ?>
                            <p>Valider envoie à chaque client sa demi-heure de passage :</p>
                            <?php $x = $planned[0]; $slot = RT::halfHourLabel(RT::halfHour((string) $x['eta'])); ?>
                            <p class="kn-rug-sms">Keepnew : <?= $x['kind'] === 'pickup' ? 'passage pour vos tapis' : 'retour de vos tapis' ?> <?= $e(RT::dayLabel((string) $t['tour_date'], true)) ?> <?= $e($slot) ?>.<?= $x['kind'] === 'return' && ($data['detail'][(int) $x['id']]['due'] ?? 0) > 0 ? ' ' . $e($smsMoney((int) $data['detail'][(int) $x['id']]['due'])) . ' a regler sur place.' : '' ?> Un imprévu ? keepnew.be/…</p>
                            <?php if ($t['technician_id'] === null || $techOff !== null): ?><p class="kn-alert kn-alert-warning">Choisissez d'abord <?= $techOff !== null ? 'quelqu\'un de présent' : 'le technicien' ?>.</p><?php endif; ?>
                            <form method="post" action="/admin/tapis/tournee/<?= $tid ?>/valider" onsubmit="return confirm('Valider la tournée et envoyer <?= count($planned) ?> SMS ?');">
                                <?= $csrf ?>
                                <button type="submit" class="kn-btn kn-btn-primary"<?= $t['technician_id'] === null || $techOff !== null ? ' disabled' : '' ?>>Valider et envoyer <?= count($planned) ?> SMS</button>
                            </form>
                        <?php elseif ($data['to_notify'] > 0): ?>
                            <p><?= (int) $data['to_notify'] ?> client<?= $data['to_notify'] > 1 ? 's ont' : ' a' ?> une nouvelle demi-heure depuis la validation.</p>
                            <form method="post" action="/admin/tapis/tournee/<?= $tid ?>/prevenir"><?= $csrf ?>
                                <button type="submit" class="kn-btn kn-btn-primary">Prévenir <?= (int) $data['to_notify'] ?> client<?= $data['to_notify'] > 1 ? 's' : '' ?> par SMS</button>
                            </form>
                        <?php else: ?>
                            <p>✓ Tous les clients connaissent leur heure.</p>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </aside>
        </div>
        <script src="/assets/admin-rug.js" defer></script>
<?php include __DIR__ . '/_bottom.php'; ?>
