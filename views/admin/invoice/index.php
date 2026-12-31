<?php
/**
 * Vue : Finances → Factures.
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Admin\FinanceService;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

$eur = static function (int $c): string {
    return number_format($c / 100, $c % 100 === 0 ? 0 : 2, ',', ' ') . ' €';
};
$k = $data['kpis'];
$counts = $data['counts'];
$total = (int) $data['total'];
$url = static function (array $set) use ($data): string {
    $p = array_filter([
        'q' => $data['q'],
        'filtre' => $data['filter'] !== 'toutes' ? $data['filter'] : null,
        'type' => $data['type'] !== '' ? $data['type'] : null,
        'page' => null,
    ], static fn ($v) => $v !== null && $v !== '');
    foreach ($set as $key => $v) {
        if ($v === null || $v === '' || ($key === 'filtre' && $v === 'toutes')) {
            unset($p[$key]);
        } else {
            $p[$key] = $v;
        }
    }

    return '/admin/factures' . ($p !== [] ? '?' . http_build_query($p) : '');
};
$back = $url(['page' => $data['page'] > 1 ? $data['page'] : null]);
$monthNames = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
$monthName = static function (string $ym) use ($monthNames): string {
    [$y, $m] = explode('-', $ym);

    return $monthNames[(int) $m - 1] . ' ' . $y;
};
$now = Clock::nowUtc();
$toInvoice = $data['to_invoice'];
$drafts = $data['drafts'];
$nDrafts = count($drafts);
$nPrepare = count($toInvoice);
$nTodo = $nDrafts + $nPrepare;
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n > 1 ? $many : $one);
$todoSub = $nTodo === 0 ? 'Tout est émis' : implode(', ', array_filter([
    $nDrafts > 0 ? $plural($nDrafts, 'brouillon à relire', 'brouillons à relire') : '',
    $nPrepare > 0 ? $nPrepare . ' à préparer' : '',
]));
$from = ($data['page'] - 1) * (int) $data['per_page'] + 1;
$to = min($total, $from + count($data['invoices']) - 1);
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Factures — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-fi">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error"><?= $e($data['error']) ?></p><?php endif; ?>
        <?php if (!empty($data['address_missing'])): ?>
            <p class="kn-alert kn-alert-warning">L'adresse du siège doit figurer sur chaque facture et elle n'est pas encore remplie. <a href="/admin/reglages">La saisir dans Réglages → Coordonnées et paiement</a></p>
        <?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Factures</h1>
                <p class="kn-cl-sub">Montants TVA comprise.</p>
            </div>
            <details class="kn-fi-export">
                <summary class="kn-btn kn-btn-ghost">Exporter pour le comptable
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
                </summary>
                <div class="kn-fi-export-pop">
                <form method="get" action="/admin/factures/pdf-du-mois" class="kn-fi-export-form">
                    <label>
                        <span>PDF des factures du mois de</span>
                        <select name="mois">
                            <?php foreach ($data['export_months'] as $i => $ym): ?>
                                <option value="<?= $e($ym) ?>"<?= $i === 1 ? ' selected' : '' ?>><?= $e($monthName($ym)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>
                        <span>Lesquelles</span>
                        <select name="serie">
                            <option value="">Toutes</option>
                            <option value="F">Factures complètes</option>
                            <option value="T">Tickets TVA</option>
                            <option value="NC">Notes de crédit</option>
                        </select>
                    </label>
                    <small>Un fichier ZIP avec chaque PDF tel que le client l'a reçu, rangés par type. Peut prendre quelques secondes.</small>
                    <button type="submit" class="kn-btn kn-btn-primary">Télécharger les PDF</button>
                </form>
                <form method="get" action="/admin/factures/journal" class="kn-fi-export-form kn-fi-recap">
                    <label>
                        <span>Liste des factures et tickets du mois de</span>
                        <select name="mois">
                            <?php foreach ($data['export_months'] as $i => $ym): ?>
                                <option value="<?= $e($ym) ?>"<?= $i === 1 ? ' selected' : '' ?>><?= $e($monthName($ym)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>
                        <span>Série</span>
                        <select name="serie">
                            <option value="">Toutes</option>
                            <option value="F">Factures complètes</option>
                            <option value="T">Tickets TVA</option>
                            <option value="NC">Notes de crédit</option>
                        </select>
                    </label>
                    <small>Fichier Excel (CSV) : chaque facture avec HTVA, TVA et TVAC. Les notes de crédit en négatif.</small>
                    <button type="submit" class="kn-btn kn-btn-ghost">Télécharger la liste</button>
                </form>
                <?php if ($data['recap_months'] !== []): ?>
                <form method="get" action="/admin/factures/recap-tickets" class="kn-fi-export-form kn-fi-recap" target="_blank">
                    <label>
                        <span>Récap des tickets du mois de</span>
                        <select name="mois">
                            <?php foreach ($data['recap_months'] as $ym): ?>
                                <option value="<?= $e($ym) ?>"<?= $ym === ($data['export_months'][1] ?? '') ? ' selected' : '' ?>><?= $e($monthName($ym)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <small>À ajouter à la main dans Accountable : totaux et liste des tickets du mois.<?php if ($data['receipts_start'] !== null): ?> Pour les tickets émis à partir du <?= $e(\Keepnew\Support\DateFmt::eu($data['receipts_start'])) ?>, voyez <a href="/admin/recettes">Recettes</a>.<?php endif; ?></small>
                    <div class="kn-fi-recap-btns">
                        <button type="submit" name="format" value="pdf" class="kn-btn kn-btn-primary">PDF</button>
                        <button type="submit" name="format" value="csv" class="kn-btn kn-btn-ghost">Excel (CSV)</button>
                    </div>
                </form>
                <?php else: ?>
                    <p class="kn-fi-recap kn-fi-recap-gone">Les tickets, jour par jour, sont dans <a href="/admin/recettes">Recettes</a>.</p>
                <?php endif; ?>
                </div>
            </details>
        </header>

        <div class="kn-fi-kpis">
            <?php if ($nTodo > 0): ?>
                <a class="kn-fi-kpi is-todo" href="#a-emettre">
                    <span>À émettre</span>
                    <b><?= $nTodo ?></b>
                    <small><?= $e($todoSub) ?></small>
                </a>
            <?php else: ?>
                <div class="kn-fi-kpi">
                    <span>À émettre</span>
                    <b>0</b>
                    <small><?= $e($todoSub) ?></small>
                </div>
            <?php endif; ?>
            <a class="kn-fi-kpi" href="<?= $e($url(['filtre' => 'a-encaisser', 'q' => null, 'type' => null])) ?>">
                <span>À encaisser</span>
                <b><?= $e($eur((int) $k['pending'])) ?></b>
                <small><?= (int) $k['pending_count'] === 0
                    ? 'Rien en attente'
                    : $e($plural((int) $k['pending_count'], 'facture', 'factures') . ' · la plus ancienne : ' . ((int) $k['pending_oldest_days'] === 0 ? 'aujourd\'hui' : $plural((int) $k['pending_oldest_days'], 'jour', 'jours'))) ?></small>
            </a>
            <div class="kn-fi-kpi">
                <span>Encaissé en <?= $e($k['month_label']) ?></span>
                <b><?= $e($eur((int) $k['collected'])) ?></b>
                <small><?= (int) $k['collected_count'] === 0 ? 'Aucun paiement' : $e($plural((int) $k['collected_count'], 'paiement', 'paiements')) ?></small>
            </div>
        </div>

        <?php if ($nTodo > 0): ?>
            <section class="kn-fi-card" id="a-emettre" aria-labelledby="h-todo">
                <div class="kn-fi-card-head">
                    <h2 id="h-todo">À émettre</h2>
                    <p class="kn-fi-hint">Rien ne part au client avant que vous cliquiez sur « Émettre ».</p>
                </div>
                <div class="kn-fi-table" role="table" aria-label="Factures à relire et prestations à facturer">
                    <div class="kn-fi-todo kn-jl-th" role="row">
                        <span role="columnheader">Client</span>
                        <span role="columnheader">Prestation</span>
                        <span role="columnheader">Terminée</span>
                        <span role="columnheader" class="kn-jl-num">Montant</span>
                        <span role="columnheader"><span class="kn-visually-hidden">Action</span></span>
                    </div>
                    <?php foreach ($drafts as $d): ?>
                        <?php $services = (string) ($d['services'] ?? ''); ?>
                        <div class="kn-fi-todo" role="row">
                            <span role="cell" class="kn-fi-who"><b><?= $e((string) $d['customer']) ?></b>
                                <?php if ($d['credit_number'] !== null): ?>
                                    <small class="kn-fi-tag is-warn">Facture corrigée · après <?= $e((string) $d['credit_number']) ?></small>
                                <?php else: ?>
                                    <small class="kn-fi-tag"><?= $d['edited_at'] !== null ? 'Brouillon modifié' : 'Brouillon' ?></small>
                                <?php endif; ?>
                            </span>
                            <span role="cell" class="kn-fi-what">
                                <?php if ($d['job_id'] !== null): ?>
                                    <a href="/admin/job/<?= (int) $d['job_id'] ?>"><?= $e($services !== '' ? $services : 'Prestation') ?></a>
                                <?php else: ?>
                                    <?= $e($services !== '' ? $services : 'Prestation') ?>
                                <?php endif; ?>
                            </span>
                            <span role="cell" class="kn-fi-date"><?= $e(DateFmt::long($d['created_at'], false)) ?></span>
                            <span role="cell" class="kn-jl-num"><?= $e($eur((int) $d['total_cents'])) ?></span>
                            <span role="cell" class="kn-fi-act">
                                <a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/factures/<?= (int) $d['id'] ?>/brouillon">Relire et émettre</a>
                            </span>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ($toInvoice as $b): ?>
                        <?php $services = (string) ($b['services'] ?? ''); ?>
                        <div class="kn-fi-todo" role="row">
                            <span role="cell" class="kn-fi-who"><b><?= $e((string) $b['customer']) ?></b>
                                <?php if ($b['credit_number'] !== null): ?>
                                    <small class="kn-fi-tag is-warn">Annulée par <?= $e((string) $b['credit_number']) ?> : à refacturer</small>
                                <?php else: ?>
                                    <small class="kn-fi-tag is-plain">Pas encore de facture</small>
                                <?php endif; ?>
                            </span>
                            <span role="cell" class="kn-fi-what">
                                <?php if ($b['job_id'] !== null): ?>
                                    <a href="/admin/job/<?= (int) $b['job_id'] ?>"><?= $e($services !== '' ? $services : (string) $b['reference']) ?></a>
                                <?php else: ?>
                                    <?= $e($services !== '' ? $services : (string) $b['reference']) ?>
                                <?php endif; ?>
                            </span>
                            <span role="cell" class="kn-fi-date"><?= $b['done_at'] !== null ? $e(DateFmt::long($b['done_at'], false)) : '—' ?></span>
                            <span role="cell" class="kn-jl-num"><?= $e($eur((int) $b['total_cents'])) ?></span>
                            <span role="cell" class="kn-fi-act">
                                <form method="post" action="/admin/factures/commande/<?= (int) $b['id'] ?>">
                                    <?= $data['csrf'] ?>
                                    <button class="kn-btn kn-btn-ghost kn-btn-sm">Préparer la facture</button>
                                </form>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="kn-fi-card" aria-labelledby="h-sent">
            <div class="kn-fi-card-head">
                <h2 id="h-sent">Factures émises</h2>
            </div>

            <form method="get" action="/admin/factures" class="kn-jl-tools" role="search">
                <?php if ($data['filter'] !== 'toutes'): ?><input type="hidden" name="filtre" value="<?= $e($data['filter']) ?>"><?php endif; ?>
                <label class="kn-jl-search">
                    <span class="kn-visually-hidden">Rechercher une facture</span>
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                    <input type="search" name="q" value="<?= $e($data['q']) ?>" placeholder="Numéro, client, e-mail…" autocomplete="off">
                </label>
                <label class="kn-jl-select">
                    <span>Type</span>
                    <select name="type" onchange="this.form.submit()">
                        <option value="">Tous</option>
                        <?php foreach (FinanceService::TYPES as $key => [, $label]): ?>
                            <option value="<?= $e($key) ?>"<?= $key === $data['type'] ? ' selected' : '' ?>><?= $e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit" class="kn-btn kn-btn-ghost">Rechercher</button>
                <?php if ($data['q'] !== '' || $data['type'] !== ''): ?>
                    <a class="kn-jl-clear" href="<?= $e($url(['q' => null, 'type' => null])) ?>">Effacer</a>
                <?php endif; ?>
            </form>

            <nav aria-label="Filtrer les factures">
                <ul class="kn-jl-tabs">
                    <?php foreach (FinanceService::FILTERS as $key => $label): ?>
                        <li><a href="<?= $e($url(['filtre' => $key])) ?>"<?= $key === $data['filter'] ? ' aria-current="page"' : '' ?><?= $key === 'a-encaisser' && ($counts[$key] ?? 0) > 0 ? ' class="is-hot"' : '' ?>>
                            <?= $e($label) ?> <span class="kn-jl-n"><?= (int) ($counts[$key] ?? 0) ?></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            </nav>

            <?php if ($data['q'] !== ''): ?>
                <p class="kn-jl-found"><?= $total ?> facture<?= $total > 1 ? 's' : '' ?> pour « <?= $e($data['q']) ?> »</p>
            <?php endif; ?>

            <?php if ($data['invoices'] === []): ?>
                <div class="kn-jl-empty">
                    <p><?= $e($data['q'] !== ''
                        ? 'Aucune facture ne correspond à « ' . $data['q'] . ' ».'
                        : match ($data['filter']) {
                            'a-encaisser' => 'Rien à encaisser : tout est payé.',
                            'payees' => 'Aucune facture payée pour l\'instant.',
                            'annulees' => 'Aucune facture annulée.',
                            default => 'Aucune facture pour l\'instant.',
                        }) ?></p>
                </div>
            <?php else: ?>
                <div class="kn-fi-table" role="table" aria-label="Factures émises">
                    <div class="kn-fi-row kn-jl-th" role="row">
                        <span role="columnheader">Numéro</span>
                        <span role="columnheader">Client</span>
                        <span role="columnheader">Date</span>
                        <span role="columnheader" class="kn-jl-num">Montant</span>
                        <span role="columnheader">Paiement</span>
                        <span role="columnheader"><span class="kn-visually-hidden">Actions</span></span>
                    </div>
                    <?php $curMonth = null; ?>
                    <?php foreach ($data['invoices'] as $i): ?>
                        <?php
                        $ym = Clock::toDisplay(new \DateTimeImmutable($i['issued_at'] . ' UTC'))->format('Y-m');
                        if ($ym !== $curMonth):
                            $curMonth = $ym;
                            $m = $data['months'][$ym] ?? ['n' => 0, 'total' => 0];
                        ?>
                            <div class="kn-fi-month" role="row">
                                <span role="cell"><b><?= $e(ucfirst($monthName($ym))) ?></b>
                                    <small><?= $e($plural((int) $m['n'], 'facture', 'factures')) ?> · <?= $e(($m['total'] < 0 ? '− ' : '') . $eur(abs((int) $m['total']))) ?></small></span>
                            </div>
                        <?php endif; ?>
                        <?php
                        $state = (string) $i['pay_state'];
                        $days = $i['issued_at'] !== null ? (int) floor(($now->getTimestamp() - (new \DateTimeImmutable($i['issued_at'] . ' UTC'))->getTimestamp()) / 86400) : 0;
                        $paidLabel = FinanceService::METHODS[(string) $i['paid_method']] ?? null;
                        $pendingLabel = FinanceService::METHODS[(string) $i['pending_method']] ?? null;
                        $default = $i['pending_method'] === 'qr' || $i['pending_method'] === 'cash' ? (string) $i['pending_method'] : 'transfer';
                        $hasEmail = trim((string) $i['customer_email']) !== '';
                        // Une seule ligne d'état sous le nom : la plus utile.
                        if ((int) $i['to_accountable'] === 1 && $i['accountable_error'] !== null && $i['accountable_sent_at'] === null) {
                            [$meta, $warn] = ['Accountable : envoi en échec', true];
                        } elseif ((int) $i['client_via_accountable'] === 1) {
                            [$meta, $warn] = [InvoiceService::needsPeppol($i) ? 'Au client par Peppol, depuis Accountable' : 'Envoyée au client par Accountable', false];
                        } elseif ($i['emailed_at'] !== null) {
                            [$meta, $warn] = ['Envoyée par e-mail le ' . DateFmt::eu($i['emailed_at']), false];
                        } elseif ((int) $i['alone'] === 1) {
                            [$meta, $warn] = [$i['customer_id'] === null ? 'Client supprimé' : 'Prestation supprimée', false];
                        } elseif (!$hasEmail && $state !== 'credit') {
                            [$meta, $warn] = ['Pas d\'e-mail : à remettre en main propre', true];
                        } elseif ($state === 'credit' && trim((string) $i['note']) !== '') {
                            [$meta, $warn] = [(string) $i['note'], false];
                        } else {
                            [$meta, $warn] = ['Pas encore envoyée', false];
                        }
                        ?>
                        <div class="kn-fi-row" role="row">
                            <span role="cell" class="kn-fi-num">
                                <a href="/admin/factures/<?= (int) $i['id'] ?>" target="_blank" rel="noopener"><?= $e((string) $i['number']) ?></a>
                                <small><?= match ($i['invoice_type']) {
                                    'simplified' => 'Ticket',
                                    'credit_note' => 'Note de crédit',
                                    default => 'Facture complète',
                                } ?></small>
                            </span>
                            <span role="cell" class="kn-fi-who">
                                <?php if ($i['customer_id'] !== null): ?><a href="/admin/client/<?= (int) $i['customer_id'] ?>"><?= $e((string) $i['customer']) ?></a><?php else: ?><b><?= $e((string) $i['customer'] !== '' ? (string) $i['customer'] : 'Client supprimé') ?></b><?php endif; ?>
                                <small<?= $warn ? ' class="is-warn"' : '' ?> title="<?= $e($meta) ?>"><?= $e($meta) ?></small>
                            </span>
                            <span role="cell" class="kn-fi-date"><?= $e(DateFmt::eu($i['issued_at'], false)) ?></span>
                            <span role="cell" class="kn-jl-num<?= $state === 'credited' ? ' is-struck' : '' ?>"><?= $e(($state === 'credit' ? '− ' : '') . $eur((int) $i['total_cents'])) ?></span>
                            <span role="cell" class="kn-fi-pay-cell">
                                <?php if ($state === 'credit'): ?>
                                    <span class="kn-fi-pay is-none">Annule <?= $e((string) $i['credits_number']) ?></span>
                                <?php elseif ($state === 'credited'): ?>
                                    <span class="kn-fi-pay is-none">Annulée · <?= $e((string) $i['credited_by']) ?></span>
                                <?php elseif ($state === 'paid'): ?>
                                    <span class="kn-fi-pay is-paid">Payée<?= $paidLabel !== null ? ' · ' . $e($paidLabel) : '' ?></span>
                                <?php elseif ($state === 'pending'): ?>
                                    <span class="kn-fi-pay is-wait" title="<?= $e($pendingLabel ?? '') ?>">À encaisser · <?= $days <= 0 ? 'aujourd\'hui' : $days . ' j' ?></span>
                                <?php else: ?>
                                    <span class="kn-fi-pay is-wait">À encaisser</span>
                                <?php endif; ?>
                            </span>
                            <span role="cell" class="kn-fi-act">
                                <?php if (!in_array($state, ['paid', 'credit', 'credited'], true)): ?>
                                    <details class="kn-fi-mark">
                                        <summary class="kn-btn kn-btn-ghost kn-btn-sm">Payée</summary>
                                        <form method="post" action="/admin/factures/<?= (int) $i['id'] ?>/payee" class="kn-fi-mark-pop">
                                            <?= $data['csrf'] ?>
                                            <input type="hidden" name="back" value="<?= $e($back) ?>">
                                            <fieldset>
                                                <legend><?= $e($eur((int) $i['total_cents'])) ?> reçus par</legend>
                                                <?php foreach (FinanceService::MARK_METHODS as $mk => $label): ?>
                                                    <label><input type="radio" name="method" value="<?= $e($mk) ?>"<?= $mk === $default ? ' checked' : '' ?>> <?= $e($label) ?></label>
                                                <?php endforeach; ?>
                                            </fieldset>
                                            <?php $_cash = ['choices' => $data['cash_holders'] ?? [], 'selected' => null]; include dirname(__DIR__) . '/_cash_holder.php'; ?>
                                            <button class="kn-btn kn-btn-primary kn-btn-sm">Confirmer le paiement</button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                                <details class="kn-svc-menu">
                                    <summary aria-label="Plus d'actions pour la facture <?= $e((string) $i['number']) ?>">⋯</summary>
                                    <div class="kn-svc-menu-pop">
                                        <a href="/admin/factures/<?= (int) $i['id'] ?>" target="_blank" rel="noopener">Voir le PDF</a>
                                        <?php if (trim((string) $i['customer_email']) !== '' && $i['booking_id'] !== null && $state !== 'credited' && (int) $i['client_via_accountable'] !== 1): ?>
                                            <form method="post" action="/admin/factures/<?= (int) $i['id'] ?>/envoyer">
                                                <?= $data['csrf'] ?>
                                                <input type="hidden" name="back" value="<?= $e($back) ?>">
                                                <button type="submit"><?= $i['emailed_at'] !== null ? 'Renvoyer par e-mail' : 'Envoyer par e-mail' ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($i['invoice_type'] !== 'simplified' && ($data['accountable_on'] || (int) $i['to_accountable'] === 1)): ?>
                                            <form method="post" action="/admin/factures/<?= (int) $i['id'] ?>/accountable">
                                                <?= $data['csrf'] ?>
                                                <input type="hidden" name="back" value="<?= $e($back) ?>">
                                                <button type="submit"><?= $i['accountable_sent_at'] !== null ? 'Renvoyer à Accountable' : 'Envoyer à Accountable' ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($i['peppol_status'] !== 'not_applicable'): ?>
                                            <a href="/admin/factures/<?= (int) $i['id'] ?>/ubl">Fichier Peppol (UBL)</a>
                                        <?php endif; ?>
                                        <?php if (in_array($state, ['paid', 'pending'], true)): ?>
                                            <button type="button" data-payfix-open="/admin/factures/<?= (int) $i['id'] ?>/paiement?back=<?= $e(rawurlencode($back)) ?>">Corriger le paiement…</button>
                                        <?php endif; ?>
                                        <?php if (!in_array($state, ['credit', 'credited'], true) && $i['job_id'] !== null): ?>
                                            <a href="/admin/job/<?= (int) $i['job_id'] ?>#paiement">Corriger la facture…</a>
                                        <?php endif; ?>
                                        <?php if ((int) $i['alone'] === 1 && !in_array($state, ['credit', 'credited'], true)): ?>
                                            <form method="post" action="/admin/factures/<?= (int) $i['id'] ?>/note-de-credit" onsubmit="return confirm('Annuler <?= $e((string) $i['number']) ?> par une note de crédit ?<?= $state === 'paid' ? ' Elle est notée payée : si l\'argent n\'a pas été reçu, corrigez d\'abord le paiement.' : '' ?>');">
                                                <?= $data['csrf'] ?>
                                                <input type="hidden" name="back" value="<?= $e($back) ?>">
                                                <button type="submit">Annuler par une note de crédit…</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($i['customer_id'] !== null): ?><a href="/admin/client/<?= (int) $i['customer_id'] ?>">Fiche client</a><?php endif; ?>
                                    </div>
                                </details>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($total > 0): ?>
                <nav class="kn-jl-pages kn-fi-pages" aria-label="Pages">
                    <span><?= $from ?> à <?= $to ?> sur <?= $total ?></span>
                    <?php if ($data['page'] > 1): ?>
                        <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] - 1])) ?>" rel="prev">‹ Plus récentes</a>
                    <?php endif; ?>
                    <?php if ($data['page'] < $data['pages']): ?>
                        <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] + 1])) ?>" rel="next">Plus anciennes ›</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    </main>
    <script src="/assets/payment-fix.js" defer></script>
    <script>
        // Un seul petit menu ouvert à la fois ; un clic ailleurs le referme.
        document.addEventListener("click", function (ev) {
            document.querySelectorAll(".kn-fi details[open]").forEach(function (d) {
                if (!d.contains(ev.target)) { d.removeAttribute("open"); }
            });
        });
    </script>
</body>
</html>
