<?php
/**
 * Vue : Équipe → Pointages — semaine de chaque technicien, journées à
 * vérifier et correction d'une journée (tracée).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\TimeClock\WorkDayCalculator;

$hm = static fn (int $m, bool $signed = false): string => WorkDayCalculator::hm($m, $signed);
$time = static fn (?int $ts): string => $ts === null ? '' : Clock::format(new DateTimeImmutable('@' . $ts), 'G:i');
$input = static fn (?int $ts): string => $ts === null ? '' : Clock::format(new DateTimeImmutable('@' . $ts), 'H:i');
$days = ['', 'Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.', 'Dim.'];
$dayLabel = static fn (string $d): string => $days[(int) (new DateTimeImmutable($d))->format('N')] . ' ' . (int) substr($d, 8, 2);
$shortName = static fn (array $t): string => trim($t['first_name'] . ' ' . ($t['last_name'] !== '' ? mb_substr((string) $t['last_name'], 0, 1) . '.' : ''));
$chips = [
    'ok' => ['OK', 'is-ok'],
    'break_completed' => ['Pause complétée', 'is-break'],
    'review' => ['À vérifier', 'is-review'],
    'no_clock' => ['Pas pointé', 'is-review'],
    'corrected' => ['Corrigé', 'is-corrected'],
    'open' => ['En cours', 'is-open'],
];
$plain = ['off' => 'Congé', 'holiday' => 'Jour férié', 'none' => '—'];

$monday = new DateTimeImmutable($data['monday']);
$sunday = new DateTimeImmutable($data['sunday']);
$months = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
$weekLabel = 'Semaine du ' . (int) $monday->format('j')
    . ($monday->format('n') !== $sunday->format('n') ? ' ' . $months[(int) $monday->format('n') - 1] : '')
    . ' au ' . (int) $sunday->format('j') . ' ' . $months[(int) $sunday->format('n') - 1] . ' ' . $sunday->format('Y');
$prev = $monday->modify('-7 days')->format('Y-m-d');
$next = $monday->modify('+7 days')->format('Y-m-d');
$isCurrent = $data['monday'] <= $data['today'] && $data['today'] <= $data['sunday'];

$review = $data['review'];
$panel = $data['panel'];
$old = is_array($data['old']) ? $data['old'] : null;
$sel = $panel !== null ? [(int) $panel['tech']['id'], (string) $panel['day']['date']] : [0, ''];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pointages — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-tc">
        <header class="kn-jl-head">
            <div>
                <h1>Pointages</h1>
                <p class="kn-cl-sub">Arrivée sur le premier chantier, pauses et départ du dernier, pointés dans l'app technicien.</p>
            </div>
            <div class="kn-tc-week">
                <a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/pointages?semaine=<?= $e($prev) ?>" aria-label="Semaine précédente">‹</a>
                <span class="kn-tc-week-label"><?= $e($weekLabel) ?></span>
                <a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/pointages?semaine=<?= $e($next) ?>" aria-label="Semaine suivante">›</a>
                <?php if (!$isCurrent): ?><a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/pointages">Cette semaine</a><?php endif; ?>
                <a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/pointages/export?du=<?= $e($data['monday']) ?>&amp;au=<?= $e($data['sunday']) ?>">Exporter (CSV)</a>
            </div>
        </header>

        <?php if ($data['flash']): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if ($data['error']): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <?php if ($review !== []): ?>
            <?php $r0 = $review[0]; ?>
            <section class="kn-tc-alert" role="alert">
                <span>
                    <b><?= count($review) ?> journée<?= count($review) > 1 ? 's' : '' ?> à vérifier</b> ·
                    <?= $e($r0['first_name']) ?> <?= $r0['status'] === 'review' ? "n'a pas dépointé" : "n'a pas pointé sa journée" ?>
                    <?= $e(DateFmt::long($r0['date'], false)) ?><?= count($review) > 1 ? ', et ' . (count($review) - 1) . ' autre' . (count($review) > 2 ? 's' : '') : '' ?>.
                </span>
                <a href="/admin/pointages?jour=<?= $e($r0['date']) ?>&amp;tech=<?= (int) $r0['technician_id'] ?>">Vérifier</a>
            </section>
        <?php endif; ?>

        <div class="kn-tc-layout">
            <div class="kn-tc-weeks">
                <?php if ($data['weeks'] === []): ?>
                    <p class="kn-set-card">Aucun technicien actif.</p>
                <?php endif; ?>
                <?php foreach ($data['weeks'] as $w): ?>
                    <?php
                    $t = $w['tech'];
                    $c = $w['contract'];
                    $diffClass = $c['due'] > 0 ? ($c['diff'] > 0 ? 'is-over' : ($c['diff'] < 0 ? 'is-under' : '')) : '';
                    ?>
                    <section class="kn-set-card kn-tc-card">
                        <div class="kn-tc-card-head">
                            <h2><?= $e($shortName($t)) ?></h2>
                            <span>Total semaine : <b><?= $e($hm((int) $c['worked'])) ?></b>
                                <?php if ($c['due'] > 0): ?> / <?= $e($hm((int) $c['due'])) ?><?php if ($w['off_days'] > 0): ?> (<?= (int) $w['off_days'] ?> jour<?= $w['off_days'] > 1 ? 's' : '' ?> de congé)<?php endif; ?>
                                    · <b class="kn-tc-diff <?= $diffClass ?>"><?= $e($c['diff'] === 0 ? 'pile' : $hm((int) $c['diff'], true)) ?></b><?php endif; ?>
                                <?php if ($c['review'] > 0): ?> · <span class="kn-tc-warn"><?= (int) $c['review'] ?> à vérifier</span><?php endif; ?>
                            </span>
                        </div>
                        <?php
                        $active = array_filter($w['days'], static fn (array $d): bool => !in_array($d['status'], ['none', 'off', 'holiday'], true));
                        ?>
                        <?php if ($active === []): ?>
                            <p class="kn-tc-muted kn-tc-empty">Aucun pointage cette semaine<?= $w['off_days'] > 0 ? ' (' . (int) $w['off_days'] . ' jour' . ($w['off_days'] > 1 ? 's' : '') . ' de congé)' : '' ?>.</p>
                        <?php else: ?>
                        <div class="kn-tc-scroll">
                            <table class="kn-tc-table">
                                <thead><tr><th scope="col">Jour</th><th scope="col">Début</th><th scope="col">Fin</th><th scope="col">Pause prise / retenue</th><th scope="col">Heures</th><th scope="col">Statut</th></tr></thead>
                                <tbody>
                                <?php foreach ($w['days'] as $d): ?>
                                    <?php
                                    $st = (string) $d['status'];
                                    $href = '/admin/pointages?jour=' . $d['date'] . '&tech=' . (int) $t['id'];
                                    $isSel = $sel === [(int) $t['id'], (string) $d['date']];
                                    $future = $d['date'] > $data['today'];
                                    $hasTimes = $d['start'] !== null;
                                    ?>
                                    <tr class="<?= $isSel ? 'is-sel' : '' ?><?= $future ? ' is-future' : '' ?>">
                                        <th scope="row"><?php if ($future): ?><?= $e($dayLabel($d['date'])) ?><?php else: ?><a href="<?= $e($href) ?>"><?= $e($dayLabel($d['date'])) ?></a><?php endif; ?></th>
                                        <?php if ($hasTimes): ?>
                                            <td><?= $e($time($d['start'])) ?></td>
                                            <td><?php if ($d['end'] !== null): ?><?= $e($time($d['end'])) ?><?php elseif ($st === 'open'): ?><span class="kn-tc-muted">en cours</span><?php else: ?><span class="kn-tc-warn">non pointé</span><?php endif; ?></td>
                                            <td><?= $e($hm((int) $d['pause_taken_min'])) ?> / <?= $e($st === 'review' ? '—' : $hm((int) $d['pause_retained_min'])) ?></td>
                                            <td class="kn-tc-num"><b><?= $st === 'review' ? '?' : $e($hm((int) $d['worked_min'])) ?></b></td>
                                        <?php else: ?>
                                            <td>—</td><td>—</td><td>—</td><td class="kn-tc-num"><b>—</b></td>
                                        <?php endif; ?>
                                        <td>
                                            <?php if (isset($chips[$st])): ?>
                                                <a class="kn-tc-chip <?= $chips[$st][1] ?>" href="<?= $e($href) ?>"><?= $e($chips[$st][0]) ?></a>
                                            <?php elseif (!$future): ?>
                                                <span class="kn-tc-muted"><?= $e($plain[$st] ?? '—') ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            </div>

            <aside class="kn-set-card kn-tc-panel<?= $panel !== null ? ' has-day' : '' ?>" id="jour" aria-labelledby="tc-day">
                <?php if ($panel === null): ?>
                    <h2 id="tc-day">Détail d'une journée</h2>
                    <p class="kn-tc-muted">Cliquez sur un jour pour voir le détail, le corriger et son historique.</p>
                <?php else: ?>
                    <?php
                    $d = $panel['day'];
                    $pt = $panel['tech'];
                    $st = (string) $d['status'];
                    $dt = new DateTimeImmutable($d['date']);
                    // Pauses avec les lignes d'origine, pour les corriger une à une.
                    $pairs = [];
                    $open = null;
                    foreach ($d['events'] as $ev) {
                        if ($ev['event_type'] === 'pause_start' && $open === null) {
                            $open = $ev;
                        } elseif ($ev['event_type'] === 'pause_end' && $open !== null) {
                            $pairs[] = [$open, $ev];
                            $open = null;
                        }
                    }
                    if ($open !== null) {
                        $pairs[] = [$open, null];
                    }
                    $proposedStart = $d['start'] ?? $d['proposed_start'];
                    $proposedEnd = $d['end'] ?? $d['proposed_end'];
                    $fStart = $old['start'] ?? $input($proposedStart);
                    $fEnd = $old['end'] ?? $input($proposedEnd);
                    $segTotal = 0;
                    foreach ($d['segments'] as $s) {
                        $segTotal += max(0, $s['to'] - $s['from']);
                    }
                    $segNames = ['job' => 'chantier', 'route' => 'route', 'wait' => 'attente', 'pause' => 'pause'];
                    $jobsN = count($d['jobs']);
                    $onSite = array_sum(array_map(static fn (array $j): int => (int) $j['real_min'], $d['jobs']));
                    ?>
                    <div>
                        <span class="kn-tc-muted"><?= $e(trim($pt['first_name'] . ' ' . $pt['last_name'])) ?></span>
                        <h2 id="tc-day"><?= $e(ucfirst(DateFmt::long($d['date'], $dt->format('Y') !== substr($data['today'], 0, 4)))) ?></h2>
                    </div>

                    <?php if ($segTotal > 0): ?>
                        <div class="kn-tc-bar-wrap">
                            <div class="kn-tc-bar" role="img" aria-label="De <?= $e($time($d['start'])) ?> à <?= $e($time($d['end'])) ?> : chantiers, route, attente et pause">
                                <?php foreach ($d['segments'] as $s): ?>
                                    <?php if ($s['to'] > $s['from']): ?><span class="kc-<?= $e($segNames[$s['type']] ?? 'attente') ?>" style="flex: <?= (int) ($s['to'] - $s['from']) ?> 1 0" title="<?= $e(ucfirst($segNames[$s['type']] ?? '') . ' ' . $time($s['from']) . '–' . $time($s['to'])) ?>"></span><?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                            <span class="kn-tc-bar-axis"><span><?= $e($time($d['start'])) ?></span><span><?= $e($d['end'] !== null ? $time($d['end']) : 'maintenant') ?></span></span>
                            <ul class="kn-tc-legend">
                                <li><i class="kc-chantier"></i>Chantier <?= $e($hm((int) $d['chantier_min'])) ?></li>
                                <li><i class="kc-route"></i>Route <?= $e($hm((int) $d['route_min'])) ?></li>
                                <li><i class="kc-attente"></i>Attente <?= $e($hm((int) $d['wait_min'])) ?></li>
                                <li><i class="kc-pause"></i>Pause <?= $e($hm((int) $d['pause_taken_min'])) ?></li>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <ul class="kn-tc-rows">
                        <li><span>Début de journée</span><b><?= $d['start'] !== null ? $e($time($d['start'])) . ($d['auto_start'] ? ' <small>(avec « En route »)</small>' : '') : '<span class="kn-tc-warn">pas pointé</span>' ?></b></li>
                        <?php if ($jobsN > 0): ?><li><span><?= $jobsN ?> intervention<?= $jobsN > 1 ? 's' : '' ?></span><b><?= $e($hm($onSite)) ?> sur place</b></li><?php endif; ?>
                        <?php if ($d['last_job_end'] !== null): ?><li><span>Fin du dernier chantier</span><b><?= $e($time($d['last_job_end'])) ?></b></li><?php endif; ?>
                        <?php foreach ($d['pauses'] as [$pa, $pb]): ?><li><span>Pause</span><b><?= $e($time($pa) . ' → ' . $time($pb)) ?></b></li><?php endforeach; ?>
                        <li><span>Fin de journée</span><b><?php if ($d['end'] !== null): ?><?= $e($time($d['end'])) ?><?php elseif ($st === 'open'): ?>en cours<?php else: ?><span class="kn-tc-warn">pas pointée</span><?php endif; ?></b></li>
                        <?php if ($d['state'] === 'ended'): ?>
                            <?php if ($d['pause_added_min'] > 0): ?><li><span>Pause complétée à <?= (int) $data['min_break'] ?> min</span><b>− <?= $e($hm((int) $d['pause_added_min'])) ?></b></li><?php endif; ?>
                            <li class="is-total"><span>Heures prestées</span><b><?= $e($hm((int) $d['worked_min'])) ?></b></li>
                        <?php endif; ?>
                    </ul>

                    <?php if ($jobsN > 0): ?>
                        <details class="kn-tc-jobs">
                            <summary>Interventions</summary>
                            <ul>
                                <?php foreach ($d['jobs'] as $j): ?>
                                    <li><a href="/admin/job/<?= (int) $j['id'] ?>"><?= $e($j['label']) ?></a>
                                        <span><?= $j['first_start'] !== null ? $e($time($j['first_start'])) . ' · ' : '' ?><?= $e($hm((int) $j['real_min'])) ?> sur place · prévu <?= $e($hm((int) $j['planned_min'])) ?><?= $j['running'] ? ' · en cours' : '' ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>

                    <?php if ($st !== 'open' && in_array($st, ['review', 'no_clock', 'ok', 'break_completed', 'corrected', 'none', 'off', 'holiday'], true)): ?>
                        <form method="post" action="/admin/pointages/corriger" class="kn-tc-form" <?= in_array($st, ['review', 'no_clock'], true) ? '' : 'data-collapsed' ?>>
                            <?= $data['csrf'] ?>
                            <input type="hidden" name="tech" value="<?= (int) $pt['id'] ?>">
                            <input type="hidden" name="jour" value="<?= $e($d['date']) ?>">
                            <?php if (!in_array($st, ['review', 'no_clock'], true)): ?>
                                <p class="kn-tc-form-title"><?= $d['start'] === null ? 'Encoder la journée' : 'Corriger la journée' ?></p>
                            <?php endif; ?>
                            <div class="kn-tc-form-row">
                                <label><span>Début</span><input type="text" inputmode="numeric" pattern="([01]?[0-9]|2[0-3])[:h][0-5][0-9]" placeholder="hh:mm" maxlength="5" autocomplete="off" name="start" value="<?= $e($fStart) ?>" step="60"></label>
                                <label><span>Fin</span><input type="text" inputmode="numeric" pattern="([01]?[0-9]|2[0-3])[:h][0-5][0-9]" placeholder="hh:mm" maxlength="5" autocomplete="off" name="end" value="<?= $e($fEnd) ?>" step="60" aria-describedby="tc-end-hint"></label>
                            </div>
                            <?php if ($d['end'] === null && $proposedEnd !== null): ?>
                                <small id="tc-end-hint" class="kn-tc-muted"><?= $d['last_job_end'] !== null ? 'Proposée : fin du dernier chantier.' : 'Proposée : dernier pointage de la journée.' ?></small>
                            <?php endif; ?>
                            <fieldset class="kn-tc-pauses">
                                <legend>Pauses</legend>
                                <?php
                                $rows = [];
                                foreach ($pairs as $i => [$ps, $pe]) {
                                    $rows[] = [
                                        'start' => $old['pauses'][$i]['start'] ?? $input($ps['occurred_at']),
                                        'end' => $old['pauses'][$i]['end'] ?? ($pe !== null ? $input($pe['occurred_at']) : ''),
                                        'start_id' => (int) $ps['id'], 'end_id' => $pe !== null ? (int) $pe['id'] : 0,
                                    ];
                                }
                                $rows[] = ['start' => $old['pauses'][count($pairs)]['start'] ?? '', 'end' => $old['pauses'][count($pairs)]['end'] ?? '', 'start_id' => 0, 'end_id' => 0];
                                ?>
                                <?php foreach ($rows as $i => $p): ?>
                                    <div class="kn-tc-form-row">
                                        <label><span><?= $p['start_id'] > 0 ? 'De' : 'Ajouter : de' ?></span><input type="text" inputmode="numeric" pattern="([01]?[0-9]|2[0-3])[:h][0-5][0-9]" placeholder="hh:mm" maxlength="5" autocomplete="off" name="pauses[<?= $i ?>][start]" value="<?= $e($p['start']) ?>" step="60"></label>
                                        <label><span>à</span><input type="text" inputmode="numeric" pattern="([01]?[0-9]|2[0-3])[:h][0-5][0-9]" placeholder="hh:mm" maxlength="5" autocomplete="off" name="pauses[<?= $i ?>][end]" value="<?= $e($p['end']) ?>" step="60"></label>
                                        <input type="hidden" name="pauses[<?= $i ?>][start_id]" value="<?= (int) $p['start_id'] ?>">
                                        <input type="hidden" name="pauses[<?= $i ?>][end_id]" value="<?= (int) $p['end_id'] ?>">
                                    </div>
                                <?php endforeach; ?>
                                <small class="kn-tc-muted">Videz les deux heures pour retirer une pause. Moins de <?= (int) $data['min_break'] ?> min au total : complétée automatiquement.</small>
                            </fieldset>
                            <label class="kn-tc-field"><span>Motif</span>
                                <select name="reason" required>
                                    <?php $oldReason = $old['reason'] ?? ($st === 'review' ? 'Oubli de dépointage' : ''); ?>
                                    <?php if ($oldReason === ''): ?><option value="">Choisir…</option><?php endif; ?>
                                    <?php foreach ($data['reasons'] as $r): ?><option<?= $r === $oldReason ? ' selected' : '' ?>><?= $e($r) ?></option><?php endforeach; ?>
                                </select>
                            </label>
                            <label class="kn-tc-field"><span>Précision <small>(facultatif, obligatoire pour « Autre »)</small></span>
                                <input type="text" name="reason_detail" maxlength="200" value="<?= $e($old['reason_detail'] ?? '') ?>" placeholder="Ex. resté pour charger le matériel">
                            </label>
                            <button type="submit" class="kn-btn kn-btn-primary">Valider la correction</button>
                        </form>
                    <?php endif; ?>

                    <div class="kn-tc-history">
                        <b>Historique</b>
                        <?php if ($panel['history'] === []): ?>
                            <span>Aucune correction. Le pointage d'origine est gardé ; une correction ajoute une ligne.</span>
                        <?php else: ?>
                            <?php foreach ($panel['history'] as $h): ?>
                                <span><?= $e($h['text']) ?>, par <?= $e($h['author'] !== '' ? $h['author'] : 'le bureau') ?> le <?= $e($h['at']) ?><?= $h['reason'] !== '' ? ' (« ' . $e($h['reason']) . ' »)' : '' ?>.</span>
                            <?php endforeach; ?>
                            <span>Le pointage d'origine est gardé ; une correction ajoute une ligne.</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </aside>
        </div>
    </main>
    <script>
    // Formulaire replié pour une journée sans souci : un clic l'ouvre.
    document.querySelectorAll('.kn-tc-form[data-collapsed]').forEach(function (f) {
        var t = f.querySelector('.kn-tc-form-title');
        if (!t) { return; }
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'kn-btn kn-btn-ghost kn-btn-sm';
        b.textContent = t.textContent;
        f.parentNode.insertBefore(b, f);
        f.hidden = true;
        b.addEventListener('click', function () { f.hidden = false; b.remove(); f.querySelector('input[inputmode=numeric]').focus(); });
    });
    </script>
</body>
</html>
