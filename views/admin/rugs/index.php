<?php
/**
 * Vue : Tapis → Suivi (alertes + tableau par étape).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugService as RS;
use Keepnew\Rug\RugTourService as RT;
use Keepnew\Support\Money;

$_rugTitle = 'Tapis';
include __DIR__ . '/_top.php';
$name = static fn (array $r): string => RS::customerName($r);
$local = static fn (string $utc, string $fmt): string => \Keepnew\Support\Clock::format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')), $fmt);
?>
<?php if (!empty($data['missing'])): ?>
    <h1><?= $e($data['title'] ?? 'Tapis') ?></h1>
    <p class="kn-alert kn-alert-warning">Importez d'abord la migration <b>023_tapis_demandes.sql</b> dans phpMyAdmin pour activer les tapis.</p>
<?php else: ?>
    <?php $a = $data['alerts']; $board = $data['board']; ?>
    <header class="kn-jl-head">
        <div>
            <h1>Tapis</h1>
            <p class="kn-cl-sub">Chaque tapis, de l'enlèvement au retour. Cliquez sur une carte pour ouvrir la commande.</p>
        </div>
        <?php if (!empty($data['can_edit'])): ?>
            <a class="kn-btn kn-btn-primary" href="/admin/tapis/nouvelle">+ Demande tapis</a>
        <?php endif; ?>
    </header>

    <?php
    $alerts = [];
    foreach ($a['tours'] as $t) {
        $alerts[] = ['warn', 'Tournée du ' . RT::dayLabel((string) $t['tour_date']) . ' à valider : ' . (int) $t['stops'] . ' client' . ((int) $t['stops'] > 1 ? 's' : '') . ' attendent leur heure par SMS.', '/admin/tapis/tournee/' . (int) $t['id'], 'Voir la tournée'];
    }
    foreach ($a['absent'] as $o) {
        $alerts[] = ['absent', $o, '/admin/tapis/commande/' . (int) $o['id'], ''];
    }
    foreach ($a['anomalies'] as $r) {
        $alerts[] = ['warn', 'Anomalie sur ' . ($r['number'] ?: 'un tapis') . ' (' . ($r['customer'] ?: $r['company_name']) . ') : ' . $r['anomaly'], '/admin/tapis/commande/' . (int) $r['order_id'], 'Ouvrir'];
    }
    foreach ($a['to_call'] as $o) {
        $alerts[] = ['info', ($o['customer'] ?: $o['company_name']) . ($o['reason'] === 'return' ? ' n\'a pas choisi son retour malgré la relance' : ' n\'a pas de date d\'enlèvement') . ' : à appeler' . ($o['phone'] ? ' au ' . $o['phone'] : '') . '.', '/admin/tapis/commande/' . (int) $o['id'], 'Ouvrir'];
    }
    foreach ($a['taken_late'] ?? [] as $t) {
        $alerts[] = ['warn', (int) $t['count'] . ' tapis emporté' . ((int) $t['count'] > 1 ? 's' : '') . ' depuis plus de ' . (int) ($data['taken_alert_hours'] ?? 24) . ' h' . ($t['technician'] ? ' par ' . $t['technician'] : '') . ' (' . $t['numbers'] . ') : pas encore déposé' . ((int) $t['count'] > 1 ? 's' : '') . ' à l\'atelier.', '/admin/tapis#col-taken', 'Voir'];
    }
    foreach ($a['not_taken'] ?? [] as $o) {
        $alerts[] = ['warn', ($o['customer'] ?: $o['company_name']) . ' : ' . (int) $o['count'] . ' tapis pas emporté' . ((int) $o['count'] > 1 ? 's' : '') . ' lors du RDV' . ($o['not_taken_reason'] ? ' · « ' . $o['not_taken_reason'] . ' »' : ' (rien noté par le technicien)') . ' · à placer dans une tournée.', '/admin/tapis/commande/' . (int) $o['id'], 'Ouvrir'];
    }
    foreach ($a['presence'] as $p) {
        $alerts[] = ['warn', 'Personne à l\'atelier ' . $p['label'] . ' alors que ' . (int) $p['expected'] . ' client' . ((int) $p['expected'] > 1 ? 's sont attendus' : ' est attendu') . '.', '/admin/tapis/tournees#atelier', 'Voir la présence'];
    }
    ?>
    <?php if ($alerts !== []): ?>
        <section class="kn-rug-alerts" aria-label="À traiter">
            <?php foreach ($alerts as [$kind, $text, $href, $label]): ?>
                <?php if ($kind === 'absent'): ?>
                    <div class="kn-rug-alert is-warn">
                        <p><b><?= $e($text['customer'] ?: $text['company_name']) ?></b> était absent. Facturer les frais de déplacement ?</p>
                        <?php if (!empty($data['can_edit'])): ?>
                        <form method="post" action="/admin/tapis/commande/<?= (int) $text['id'] ?>/absence" class="kn-rug-alert-actions">
                            <?= $data['csrf'] ?>
                            <button class="kn-btn kn-btn-sm kn-btn-primary" name="decision" value="bill">Facturer</button>
                            <button class="kn-btn kn-btn-sm kn-btn-ghost" name="decision" value="waive">Ne pas facturer</button>
                        </form>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="kn-rug-alert is-<?= $e($kind) ?>">
                        <p><?= $e($text) ?></p>
                        <a class="kn-btn kn-btn-sm kn-btn-ghost" href="<?= $e($href) ?>"><?= $e($label) ?></a>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <form method="get" action="/admin/tapis" class="kn-jl-tools" role="search">
        <label class="kn-jl-search">
            <span class="kn-visually-hidden">Rechercher un tapis</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
            <input type="search" name="q" value="<?= $e($data['q']) ?>" placeholder="Numéro T-…, client, téléphone, localité…" autocomplete="off">
        </label>
        <button type="submit" class="kn-btn kn-btn-ghost">Rechercher</button>
        <?php if ($data['q'] !== ''): ?><a class="kn-jl-clear" href="/admin/tapis">Effacer</a><?php endif; ?>
    </form>

    <?php
    $cols = [
        'to_collect' => ['À collecter', 'Commandes en attente d\'enlèvement ou de dépôt'],
        'taken' => ['Emporté', 'Dans la camionnette, à déposer à l\'atelier'],
        'atelier' => ['À l\'atelier', 'Collectés, prêts à partir chez le partenaire'],
        'partner' => ['Chez le partenaire', 'En nettoyage'],
        'control' => ['Contrôle', 'Revenus : à vérifier'],
        'ready' => ['Prêts à rendre', 'Le client choisit son retour'],
        'returned' => ['Rendus', '14 derniers jours'],
    ];
    ?>
    <div class="kn-rug-board">
        <?php foreach ($cols as $key => [$title, $hint]): ?>
            <section class="kn-rug-col" aria-labelledby="col-<?= $e($key) ?>">
                <header>
                    <h2 id="col-<?= $e($key) ?>"><?= $e($title) ?> <span class="kn-jl-n"><?= count($board[$key] ?? []) ?></span></h2>
                    <p><?= $e($hint) ?></p>
                </header>
                <?php if (($board[$key] ?? []) === []): ?>
                    <p class="kn-rug-empty">—</p>
                <?php endif; ?>
                <?php foreach ($board[$key] ?? [] as $r): ?>
                    <a class="kn-rug-card<?= trim((string) $r['anomaly']) !== '' ? ' has-anomaly' : '' ?>" href="/admin/tapis/commande/<?= (int) $r['order_id'] ?>">
                        <?php if ($key === 'to_collect'): ?>
                            <b><?= $e($name($r)) ?></b>
                            <span><?= (int) $r['count'] ?> tapis · <?= $e($r['mode'] === 'atelier' ? 'dépôt atelier' : ($r['city'] ?? '')) ?><?= !empty($r['visit_booking_id']) ? ' · avec le RDV' : '' ?></span>
                            <?php if (!empty($r['visit_booking_id']) && $r['dropoff_on'] === null && empty($r['not_taken_at']) && ($r['visit_status'] ?? '') !== 'completed'): ?>
                                <span class="kn-rug-when"><?= $r['visit_start'] !== null ? 'RDV ' . $e(RT::dayLabel($local((string) $r['visit_start'], 'Y-m-d'), true)) . ($r['visit_tech'] ? ' · ' . $e($r['visit_tech']) : '') : 'RDV à planifier' ?></span>
                            <?php elseif (!empty($r['not_taken_at'])): ?>
                                <span class="kn-rug-when"><em>Pas emporté · <?= $e((string) $r['not_taken_reason']) ?></em></span>
                            <?php else: ?>
                            <span class="kn-rug-when"><?= $r['dropoff_on'] !== null ? $e(RT::dayLabel((string) $r['dropoff_on'], true) . ' · ' . substr((string) $r['dropoff_from'], 0, 5)) : '<em>Date à fixer</em>' ?></span>
                            <?php endif; ?>
                        <?php else: ?>
                            <b class="kn-rug-num"><?= $e($r['number'] ?: '—') ?></b>
                            <span><?= $e($name($r)) ?></span>
                            <span class="kn-rug-size"><?= $e(RS::size($r)) ?></span>
                            <?php if ($key === 'taken'): ?>
                                <?php $late = $r['taken_at'] !== null && strtotime((string) $r['taken_at'] . ' UTC') < time() - 3600 * (int) ($data['taken_alert_hours'] ?? 24); ?>
                                <span class="kn-rug-when">Emporté<?= $r['taken_by_name'] ? ' par ' . $e($r['taken_by_name']) : '' ?> · <?= $e($local((string) $r['taken_at'], 'd/m H:i')) ?></span>
                                <span class="kn-st <?= $late ? 'kn-st-late' : 'kn-st-route' ?>"><?= $late ? 'Plus de ' . (int) ($data['taken_alert_hours'] ?? 24) . ' h' : (!empty($r['visit_booking_id']) ? 'Pendant le RDV' : 'Tournée') ?></span>
                            <?php elseif ($key === 'partner' && $r['expected_return'] !== null): ?>
                                <span class="kn-rug-when">Retour prévu <?= $e(RT::dayLabel((string) $r['expected_return'], true)) ?></span>
                            <?php elseif ($key === 'ready'): ?>
                                <span class="kn-rug-when"><?= $r['return_on'] !== null ? 'Retour ' . $e(RT::dayLabel((string) $r['return_on'], true)) : ($r['ready_notified_at'] !== null ? 'Client prévenu · retour à choisir' : 'Autres tapis pas encore prêts') ?></span>
                            <?php endif; ?>
                            <?php if (trim((string) $r['anomaly']) !== ''): ?><span class="kn-st kn-st-late">Anomalie</span><?php endif; ?>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php include __DIR__ . '/_bottom.php'; ?>
