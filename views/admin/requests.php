<?php
/**
 * Vue : Demandes (devis, terrasses, rappels) — onglets par étape.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Request\RequestService as RS;
use Keepnew\Support\Clock;
use Keepnew\Support\Money;

$counts = $data['counts'];
$tabs = [
    'todo' => 'À traiter',
    'sent' => 'Devis envoyés',
    'scheduled' => 'Planifiées',
    'closed' => 'Classées',
];
$url = static function (array $over) use ($data): string {
    $p = array_merge(['onglet' => $data['tab'], 'type' => $data['kind'], 'q' => $data['q']], $over);
    if ($p['onglet'] === 'todo') {
        $p['onglet'] = null;
    }
    $qs = http_build_query(array_filter($p, static fn ($v): bool => $v !== null && $v !== ''));

    return '/admin/demandes' . ($qs !== '' ? '?' . $qs : '');
};
$short = static fn (?string $utc): string => $utc === null ? '' : Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC'))->format('j/m');
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Demandes — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl">
        <?php if (!empty($data['missing'])): ?>
            <h1>Demandes</h1>
            <p class="kn-alert kn-alert-warning">Importez d'abord la migration <b>023_tapis_demandes.sql</b> dans phpMyAdmin pour activer les demandes.</p>
        <?php else: ?>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Demandes</h1>
                <p class="kn-cl-sub">Messages, devis, terrasses et demandes de rappel venus du site ou du téléphone.</p>
            </div>
            <?php if (!empty($data['can_edit'])): ?>
                <a class="kn-btn kn-btn-primary" href="/admin/demandes/nouvelle">+ Demande reçue par téléphone</a>
            <?php endif; ?>
        </header>

        <form method="get" action="/admin/demandes" class="kn-jl-tools" role="search">
            <?php if ($data['tab'] !== 'todo'): ?><input type="hidden" name="onglet" value="<?= $e($data['tab']) ?>"><?php endif; ?>
            <label class="kn-jl-search">
                <span class="kn-visually-hidden">Rechercher une demande</span>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <input type="search" name="q" value="<?= $e($data['q']) ?>" placeholder="Client, téléphone, demande…" autocomplete="off">
            </label>
            <label class="kn-rq-kind">
                <span class="kn-visually-hidden">Type de demande</span>
                <select name="type" onchange="this.form.submit()">
                    <option value="">Tous les types</option>
                    <?php foreach (RS::KINDS as $k => $label): ?>
                        <option value="<?= $e($k) ?>"<?= $data['kind'] === $k ? ' selected' : '' ?>><?= $e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit" class="kn-btn kn-btn-ghost">Rechercher</button>
            <?php if ($data['q'] !== '' || $data['kind'] !== ''): ?><a class="kn-jl-clear" href="<?= $e($url(['q' => null, 'type' => null])) ?>">Effacer</a><?php endif; ?>
        </form>

        <nav aria-label="Étapes des demandes">
            <ul class="kn-jl-tabs">
                <?php foreach ($tabs as $key => $label): ?>
                    <li><a href="<?= $e($url(['onglet' => $key])) ?>"<?= $key === $data['tab'] ? ' aria-current="page"' : '' ?>><?= $e($label) ?> <span class="kn-jl-n"><?= (int) ($counts[$key] ?? 0) ?></span></a></li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <?php if ($data['rows'] === []): ?>
            <div class="kn-jl-empty">
                <p><?= $e($data['q'] !== '' ? 'Aucune demande ne correspond à « ' . $data['q'] . ' ».' : ($data['tab'] === 'todo' ? 'Rien à traiter : toutes les demandes sont à jour.' : 'Aucune demande ici pour l\'instant.')) ?></p>
            </div>
        <?php else: ?>
            <div class="kn-jl-table" role="table" aria-label="Demandes">
                <div class="kn-rq-row kn-jl-th" role="row">
                    <span role="columnheader">Reçue</span>
                    <span role="columnheader">Demande</span>
                    <span role="columnheader">Client</span>
                    <span role="columnheader">Montant</span>
                    <span role="columnheader">Où en est-on</span>
                    <span role="columnheader">À faire</span>
                </div>
                <?php foreach ($data['rows'] as $r): ?>
                    <?php
                    $status = (string) $r['status'];
                    $question = $r['question_at'] !== null && $r['quote_status'] === 'sent';
                    $amount = $r['quote_total'] !== null && $r['quote_status'] !== 'draft'
                        ? (int) $r['quote_total']
                        : ($r['estimate_cents'] !== null ? (int) $r['estimate_cents'] : null);
                    $isMsg = $r['kind'] === 'message';
                    [$where, $pill] = match (true) {
                        $isMsg && $status === 'new' => ['Nouveau message · ' . RS::ago($r['created_at']), 'kn-st-todo'],
                        $status === 'handled' => ['Traité', 'kn-st-done'],
                        $status === 'archived' => ['Archivé', 'kn-st-off'],
                        $question => ['Question du client le ' . $short($r['question_at']), 'kn-st-late'],
                        $status === 'new' && $r['quote_status'] === 'draft' => ['Devis en préparation', 'kn-st-todo'],
                        $status === 'new' => ['Nouvelle · ' . RS::ago($r['created_at']), 'kn-st-todo'],
                        $status === 'quote_sent' => [
                            'Envoyé le ' . $short($r['sent_at'])
                                . ($r['viewed_at'] !== null ? ' · ouvert' . ((int) $r['views'] > 1 ? ' ' . (int) $r['views'] . ' fois' : '') : ' · pas encore ouvert')
                                . ($r['reminded2_at'] !== null ? ' · relancé 2 fois' : ($r['reminded1_at'] !== null ? ' · relancé' : '')),
                            'kn-st-wait',
                        ],
                        $status === 'accepted' => ['Devis accepté le ' . $short($r['updated_at']) . ' · à appeler', 'kn-st-live'],
                        $status === 'to_schedule' => ['Date à fixer', 'kn-st-live'],
                        $status === 'scheduled' => ['Prestation créée', 'kn-st-done'],
                        $status === 'refused' => ['Refusé par le client', 'kn-st-off'],
                        $status === 'no_answer' => ['Sans réponse', 'kn-st-off'],
                        default => ['Classée' . ($r['closed_reason'] ? ' · ' . $r['closed_reason'] : ''), 'kn-st-off'],
                    };
                    $todo = match (true) {
                        $question, $isMsg && $status === 'new' => 'Répondre',
                        $status === 'new' && $r['kind'] === 'quote' => 'Faire le devis',
                        $status === 'new' && $r['kind'] === 'callback' => 'Rappeler',
                        in_array($status, ['new', 'accepted', 'to_schedule'], true) => 'Appeler · Planifier',
                        default => 'Voir',
                    };
                    $gone = (bool) $r['customer_gone'];
                    if ($gone) {
                        $todo = 'Supprimer';
                    }
                    $place = trim((string) ($r['address_city'] ?? $r['city'] ?? ''));
                    ?>
                    <a class="kn-rq-row" role="row" href="<?= $gone ? '/admin/supprimer/demande/' . (int) $r['id'] . '" data-ask="' : '/admin/demande/' . (int) $r['id'] ?>">
                        <span role="cell"><b><?= $e($short($r['created_at'])) ?></b><small><?= $e($r['source'] === 'phone' ? 'Téléphone' : 'Site') ?></small></span>
                        <span role="cell">
                            <b><?= $e((string) $r['title']) ?></b>
                            <small><?= $e(RS::KINDS[$r['kind']] ?? '') ?><?= $place !== '' ? ' · ' . $e($place) : '' ?></small>
                        </span>
                        <span role="cell">
                            <b><?= $e($gone ? 'Fiche client supprimée' : RS::customerName($r)) ?></b>
                            <small><?= $e((string) ($r['phone'] ?: $r['email'])) ?></small>
                        </span>
                        <span role="cell"><?= $amount !== null ? '<b>' . $e(Money::format($amount)) . '</b>' . ($r['quote_number'] !== null && $r['quote_status'] !== 'draft' ? '<small>' . $e((string) $r['quote_number']) . '</small>' : '<small>estimation</small>') : '<span class="kn-jl-none">—</span>' ?></span>
                        <span role="cell"><span class="kn-st <?= $pill ?>"><?= $e($where) ?></span></span>
                        <span role="cell"><span class="kn-rq-todo<?= $todo === 'Voir' ? ' is-quiet' : '' ?>"><?= $e($todo) ?></span></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>
</body>
</html>
