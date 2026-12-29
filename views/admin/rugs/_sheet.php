<?php
/**
 * Fiche tapis d'un client : où il en est, la prochaine chose à faire, ses
 * tapis, ses coordonnées, la note et l'historique. Dans le panneau de droite
 * ou seule sur une page.
 *
 * @var array<string,mixed> $data  $data['sheet'] = RugController::sheetOf()
 * @var callable $e
 */
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugWords;
use Keepnew\Tech\Ui;

$s = $data['sheet'];
$o = $s['o'];
$id = (int) $o['id'];
$canEdit = !empty($data['can_edit']);
$csrf = $data['csrf'];
$name = RugService::customerName($o);
$phone = trim((string) $o['phone']);
$tel = preg_replace('/[^\d+]/', '', $phone);
$held = array_filter($s['rugs'], static fn (array $r): bool => in_array($r['status'], ['taken', 'atelier', 'partner', 'control', 'ready'], true)) !== [];
$stop = $o['pickup'] ?? $o['return'];
$back = '<input type="hidden" name="back" value="/admin/tapis/commande/' . $id . '">';
$next = $s['next'];
$now = array_search('now', array_column($s['steps'], 'state'), true);
$street = trim(trim((string) $o['street'] . ' ' . (string) $o['number']) . ', ' . trim((string) $o['postal_code'] . ' ' . (string) $o['city']), ', ');
$inPanel = ($data['here'] ?? '') !== '' || !isset($data['user_name']);
$go = static function (array $a) use ($e, $csrf, $back): string {
    $class = 'kn-btn ' . (!empty($a['primary']) ? 'kn-btn-primary' : 'kn-btn-ghost');
    if ($a['go'] !== 'post') {
        return '<a class="' . $class . '" href="' . $e($a['href']) . '"' . ($a['go'] === 'ask' ? ' data-ask' : '') . '>' . $e($a['label']) . '</a>';
    }
    $fields = '';
    foreach ($a['fields'] as $k => $v) {
        $fields .= '<input type="hidden" name="' . $e($k) . '" value="' . $e($v) . '">';
    }

    return '<form method="post" action="' . $e($a['href']) . '">' . $csrf . $back . $fields . '<button type="submit" class="' . $class . '">' . $e($a['label']) . '</button></form>';
};
?>
<div class="kn-tp-sheet" data-rug-sheet-body="<?= $id ?>">
    <?php if ($inPanel && !empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
    <?php if ($inPanel && !empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>
    <header class="kn-tp-sheet-head">
        <div>
            <h2><?= $e($name) ?></h2>
            <p><?= $e($s['summary']) ?></p>
        </div>
        <div class="kn-tp-sheet-tools">
            <?php if ($phone !== ''): ?><a class="kn-btn kn-btn-ghost kn-tp-callbtn" href="tel:<?= $e($tel) ?>"><?= Ui::icon('phone', 18) ?><span>Appeler</span></a><?php endif; ?>
            <?php if ($canEdit): ?>
                <details class="kn-jf-more kn-more">
                    <summary class="kn-btn kn-btn-ghost kn-tp-sq" aria-label="Autres actions"><?= Ui::icon('more', 20) ?></summary>
                    <div class="kn-jf-menu">
                        <?php if ($stop !== null): ?>
                            <form method="post" action="/admin/tapis/commande/<?= $id ?>/retirer-arret" onsubmit="return confirm('Retirer ce client de la tournée ? Il faudra le rappeler pour une autre date.');"><?= $csrf . $back ?><input type="hidden" name="stop_id" value="<?= (int) $stop['id'] ?>"><button type="submit" class="kn-jf-menu-item">Retirer de la tournée</button></form>
                        <?php endif; ?>
                        <?php if ($o['status'] === 'open' && $held): ?><a class="kn-jf-menu-item" href="/admin/tapis/commande/<?= $id ?>/probleme" data-ask>Signaler un problème</a><?php endif; ?>
                        <?php if ($o['status'] === 'open' && !$held): ?><a class="kn-jf-menu-item" href="/admin/tapis/commande/<?= $id ?>/annuler" data-ask>Annuler la demande</a><?php endif; ?>
                        <?php if (!empty($data['is_admin'])): ?><a class="kn-jf-menu-item is-danger" href="/admin/supprimer/tapis/<?= $id ?>" data-ask><?= Ui::icon('trash', 18) ?>Supprimer définitivement</a><?php endif; ?>
                    </div>
                </details>
            <?php endif; ?>
            <button type="button" class="kn-btn kn-btn-ghost kn-tp-sq" data-rug-close aria-label="Fermer la fiche"><?= Ui::icon('x', 20) ?></button>
        </div>
    </header>

    <ol class="kn-tp-track">
        <?php foreach ($s['steps'] as $x): ?>
            <li class="is-<?= $x['state'] ?>"<?= $x['state'] === 'now' ? ' aria-current="step"' : '' ?>><b><?= $x['state'] === 'done' ? '✓ ' : '' ?><?= $e($x['label']) ?></b><?php if ($x['sub'] !== ''): ?><small><?= $e($x['sub']) ?></small><?php endif; ?></li>
        <?php endforeach; ?>
    </ol>
    <?php if ($now !== false): ?><p class="kn-tp-track-now">Étape <?= $now + 1 ?> sur 4 : <b><?= $e(mb_strtolower($s['steps'][$now]['label'])) ?></b></p><?php endif; ?>

    <section class="kn-tp-next<?= $next['tone'] !== '' ? ' is-' . $next['tone'] : '' ?>" aria-label="Prochaine chose à faire">
        <b><?= $e($next['title']) ?></b>
        <?php if ($next['sub'] !== '' || $next['amount'] !== null): ?>
            <p><?= $e($next['sub']) ?><?php if ($next['amount'] !== null): ?><?= $next['sub'] !== '' ? ' · ' : '' ?><span class="kn-tp-nb">à encaisser <strong><?= $e(Ui::eur((int) $next['amount'])) ?></strong></span><?php endif; ?></p>
        <?php endif; ?>
        <?php if ($canEdit && $next['actions'] !== []): ?>
            <div class="kn-tp-next-go"><?php foreach ($next['actions'] as $a) { echo $go($a); } ?></div>
        <?php endif; ?>
    </section>

    <section class="kn-tp-block">
        <h3>Tapis</h3>
        <ul class="kn-tp-rugs">
            <?php foreach ($s['rugs'] as $i => $r):
                $rid = (int) $r['id'];
                $bad = trim((string) $r['anomaly']);
                $shots = $s['photos'][$rid] ?? [];
                $gone = $r['status'] === 'cancelled';
                $size = RugWords::size($r) . (trim((string) $r['material']) !== '' ? ' · ' . mb_strtolower(trim((string) $r['material'])) : '');
            ?>
                <li class="<?= $gone ? 'is-off' : '' ?>">
                    <div class="kn-tp-rug">
                        <b><?= $e($r['number'] ?: 'Tapis ' . ($i + 1)) ?></b>
                        <p><?= $e($size) ?><?php if (count($shots) > 0): ?> · <button type="button" class="kn-linkbtn" data-rug-photos aria-expanded="false"><?= $e(RugWords::count(count($shots), 'photo')) ?></button><?php endif; ?></p>
                        <?php if (count(array_unique(array_column($s['rugs'], 'status'))) > 1 || $gone): ?><p class="kn-tp-rug-at"><?= $e($gone ? 'Pas repris dans la demande' : (RugService::STATUSES[$r['status']] ?? '')) ?></p><?php endif; ?>
                        <?php if (trim((string) $r['defects']) !== ''): ?><p class="kn-tp-rug-note">Défauts à l'arrivée : <?= $e($r['defects']) ?></p><?php endif; ?>
                        <?php if (trim((string) $r['client_note']) !== ''): ?><p class="kn-tp-rug-note">Le client précise : «&nbsp;<?= $e($r['client_note']) ?>&nbsp;»</p><?php endif; ?>
                        <?php if ($r['length_cm'] !== null && ((int) $r['length_cm'] !== (int) $r['announced_length_cm'] || (int) $r['width_cm'] !== (int) $r['announced_width_cm'])): ?><p class="kn-tp-rug-note">Annoncé : <?= (int) $r['announced_length_cm'] ?> × <?= (int) $r['announced_width_cm'] ?> cm</p><?php endif; ?>
                        <?php if ($bad !== ''): ?><p class="kn-tp-rug-bad"><?= Ui::icon('alert', 16) ?><?= $e($bad) ?></p><?php endif; ?>
                    </div>
                    <span class="kn-tp-rug-price"><?= $gone ? '' : $e(Ui::eur((int) ($r['price_cents'] ?? $r['announced_cents']))) ?></span>
                    <?php if ($canEdit && !$gone && $o['status'] === 'open'): ?>
                        <details class="kn-jf-more kn-more">
                            <summary class="kn-btn kn-btn-ghost kn-tp-sq is-sm" aria-label="Actions pour <?= $e($r['number'] ?: 'le tapis ' . ($i + 1)) ?>"><?= Ui::icon('more', 18) ?></summary>
                            <div class="kn-jf-menu">
                                <?php if ($r['status'] === 'taken'): ?><form method="post" action="/admin/tapis/tapis/<?= $rid ?>/deposer"><?= $csrf . $back ?><button type="submit" class="kn-jf-menu-item">Déposé à l'atelier</button></form><?php endif; ?>
                                <?php if ($r['status'] === 'control' && $bad === ''): ?><form method="post" action="/admin/tapis/tapis/<?= $rid ?>/controle"><?= $csrf . $back ?><button type="submit" class="kn-jf-menu-item">Tapis OK, prêt à rendre</button></form><?php endif; ?>
                                <?php if ($r['status'] !== 'to_collect'): ?>
                                    <a class="kn-jf-menu-item" href="/admin/tapis/tapis/<?= $rid ?>/mesures" data-ask>Modifier les mesures, ajouter une photo</a>
                                    <?php if ($bad === ''): ?><a class="kn-jf-menu-item" href="/admin/tapis/commande/<?= $id ?>/probleme?tapis=<?= $rid ?>" data-ask>Signaler un problème</a>
                                    <?php elseif (in_array($r['status'], ['control', 'ready'], true)): ?><form method="post" action="/admin/tapis/tapis/<?= $rid ?>/regler"><?= $csrf . $back ?><button type="submit" class="kn-jf-menu-item">Problème réglé, prêt à rendre</button></form>
                                    <?php else: ?><form method="post" action="/admin/tapis/tapis/<?= $rid ?>/anomalie"><?= $csrf . $back ?><input type="hidden" name="anomaly" value=""><button type="submit" class="kn-jf-menu-item">Problème réglé</button></form><?php endif; ?>
                                <?php endif; ?>
                                <a class="kn-jf-menu-item" href="/admin/tapis/tapis/<?= $rid ?>/etape" data-ask>Corriger l'étape</a>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if ($shots !== []): ?>
                        <div class="kn-tp-shots" hidden><?php foreach ($shots as $p): ?><a href="/admin/tapis/photo/<?= (int) $p['id'] ?>" target="_blank" rel="noopener"><img src="/admin/tapis/photo/<?= (int) $p['id'] ?>" alt="Photo du tapis <?= $e($r['number']) ?>" loading="lazy"></a><?php endforeach; ?></div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <dl class="kn-tp-sum">
            <?php foreach ($s['price_lines'] as [$label, $value]): ?><div><dt><?= $e($label) ?></dt><dd><?= $e($value) ?></dd></div><?php endforeach; ?>
            <div class="is-total"><dt>Total TVA comprise</dt><dd><?= $e(Ui::eur((int) $s['detail']['due'])) ?></dd></div>
        </dl>
        <?php if ($s['invoice'] !== null): ?>
            <p class="kn-tp-doc"><a href="/admin/factures/<?= (int) $s['invoice']['id'] ?><?= $s['invoice']['number'] === null ? '/brouillon' : '' ?>"><?= $s['invoice']['number'] !== null ? 'Voir le document ' . $e($s['invoice']['number']) : 'Relire le brouillon de facture' ?></a></p>
        <?php elseif ($s['booking'] !== null && $s['booking']['job_id'] !== null): ?>
            <p class="kn-tp-doc"><a href="/admin/job/<?= (int) $s['booking']['job_id'] ?>">Voir le paiement</a></p>
        <?php endif; ?>
    </section>

    <section class="kn-tp-block">
        <h3>Client</h3>
        <?php if ($street !== ''): ?><p><a class="kn-tp-plain" href="https://www.google.com/maps/dir/?api=1&amp;destination=<?= $e(rawurlencode($street)) ?>" target="_blank" rel="noopener"><?= $e($street) ?></a></p><?php endif; ?>
        <p><?php if ($phone !== ''): ?><a class="kn-tp-plain" href="tel:<?= $e($tel) ?>"><?= $e($phone) ?></a> · <?php endif; ?><a href="/admin/client/<?= (int) $o['customer_id'] ?>">sa fiche</a> · <a href="/tapis/<?= $e($o['manage_token']) ?>" target="_blank" rel="noopener">la page du client</a></p>
        <?php if (!empty($o['visit_job']) && $o['visit_status'] !== 'cancelled'): ?><p><a href="/admin/job/<?= (int) $o['visit_job'] ?>">Son rendez-vous de nettoyage</a></p><?php endif; ?>
    </section>

    <section class="kn-tp-block">
        <h3><label for="kn-tp-note-<?= $id ?>">Note du bureau</label></h3>
        <?php if ($canEdit): ?>
            <form method="post" action="/admin/tapis/commande/<?= $id ?>/note" class="kn-tp-note"><?= $csrf . $back ?>
                <textarea id="kn-tp-note-<?= $id ?>" name="notes" rows="2" maxlength="2000" placeholder="Ajouter une note…"><?= $e($o['notes'] ?? '') ?></textarea>
                <button type="submit" class="kn-btn kn-btn-sm kn-btn-ghost">Enregistrer la note</button>
            </form>
        <?php else: ?><p><?= trim((string) $o['notes']) !== '' ? nl2br($e($o['notes'])) : '<span class="kn-muted">Aucune note.</span>' ?></p><?php endif; ?>
    </section>

    <section class="kn-tp-block">
        <h3>Historique</h3>
        <?php $line = static fn (array $h): string => '<li' . ($h['bad'] ? ' class="is-bad"' : '') . '><time>' . $e($h['day']) . '</time><span>' . $e($h['text']) . ($h['who'] !== '' ? ' · ' . $e($h['who']) : '') . '</span></li>'; ?>
        <ul class="kn-tp-story"><?php foreach (array_slice($s['history'], 0, 4) as $h) { echo $line($h); } ?></ul>
        <?php if (count($s['history']) > 4): ?>
            <details class="kn-tp-all"><summary>Voir tout (<?= count($s['history']) ?>)</summary><ul class="kn-tp-story"><?php foreach (array_slice($s['history'], 4) as $h) { echo $line($h); } ?></ul></details>
        <?php endif; ?>
    </section>
</div>
