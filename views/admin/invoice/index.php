<?php
/**
 * Vue : Finances → Factures.
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Admin\FinanceService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

$eur = static function (int $c): string {
    return number_format($c / 100, $c % 100 === 0 ? 0 : 2, ',', ' ') . ' €';
};
$k = $data['kpis'];
$counts = $data['counts'];
$total = (int) $data['total'];
$url = static function (array $set) use ($data): string {
    $p = array_filter(['q' => $data['q'], 'filtre' => $data['filter'] !== 'toutes' ? $data['filter'] : null, 'page' => null], static fn ($v) => $v !== null && $v !== '');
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
$monthName = static function (string $ym): string {
    $names = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    [$y, $m] = explode('-', $ym);

    return $names[(int) $m - 1] . ' ' . $y;
};
$now = Clock::nowUtc();
$toInvoice = $data['to_invoice'];
$drafts = $data['drafts'];
$nToInvoice = (int) $k['to_invoice'];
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
            <p class="kn-alert kn-alert-warning">L'adresse du siège doit figurer sur chaque facture et elle n'est pas encore remplie. <a href="/admin/reglages/entreprise">La saisir dans Réglages → Entreprise</a></p>
        <?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Factures</h1>
                <p class="kn-cl-sub"><?= $data['accountable_on']
                    ? 'Montants TVA comprise. Les factures complètes et notes de crédit partent vers Accountable ; « sur facture », c\'est Accountable qui les envoie au client. Les tickets partent au client par e-mail.'
                    : 'Montants TVA comprise. Chaque facture part au client par e-mail, PDF joint, quand vous l\'émettez.' ?></p>
            </div>
            <details class="kn-fi-export">
                <summary class="kn-btn kn-btn-ghost">Exporter pour le comptable</summary>
                <div class="kn-fi-export-pop">
                <form method="get" action="/admin/factures/journal" class="kn-fi-export-form">
                    <label>
                        <span>Journal des recettes du mois de</span>
                        <select name="mois">
                            <?php foreach ($data['export_months'] as $i => $ym): ?>
                                <option value="<?= $e($ym) ?>"<?= $i === 1 ? ' selected' : '' ?>><?= $e($monthName($ym)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>
                        <span>Série</span>
                        <select name="serie">
                            <option value="">Toutes (T, F et NC)</option>
                            <option value="F">F · factures complètes</option>
                            <option value="T">T · tickets simplifiés</option>
                            <option value="NC">NC · notes de crédit</option>
                        </select>
                    </label>
                    <small>Un fichier CSV (Excel) : série, numéro, date, client, n° de TVA, HTVA, TVA et TVAC de chaque facture, avec les totaux. Les notes de crédit y figurent en négatif.</small>
                    <button type="submit" class="kn-btn kn-btn-primary">Télécharger</button>
                </form>
                <form method="get" action="/admin/factures/recap-tickets" class="kn-fi-export-form kn-fi-recap" target="_blank">
                    <label>
                        <span>Récap des tickets du mois de</span>
                        <select name="mois">
                            <?php foreach ($data['export_months'] as $i => $ym): ?>
                                <option value="<?= $e($ym) ?>"<?= $i === 1 ? ' selected' : '' ?>><?= $e($monthName($ym)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <small>Tous les tickets simplifiés du mois, à ajouter à la main dans Accountable : totaux HTVA, TVA et TVAC, répartition par moyen de paiement, et la liste des tickets. Les tickets annulés y figurent en négatif.</small>
                    <div class="kn-fi-recap-btns">
                        <button type="submit" name="format" value="pdf" class="kn-btn kn-btn-primary">PDF</button>
                        <button type="submit" name="format" value="csv" class="kn-btn kn-btn-ghost">Excel (CSV)</button>
                    </div>
                </form>
                </div>
            </details>
        </header>

        <div class="kn-fi-kpis">
            <div class="kn-fi-kpi">
                <span>Encaissé en <?= $e($k['month_label']) ?></span>
                <b><?= $e($eur((int) $k['collected'])) ?></b>
            </div>
            <a class="kn-fi-kpi" href="<?= $e($url(['filtre' => 'en-attente', 'q' => null])) ?>">
                <span>Reste à encaisser</span>
                <b<?= (int) $k['pending'] > 0 ? ' class="is-warn"' : '' ?>><?= $e($eur((int) $k['pending'])) ?></b>
                <small><?= (int) $k['pending_count'] === 0 ? 'Aucun virement attendu' : ((int) $k['pending_count'] === 1 ? '1 virement ou facture en attente' : (int) $k['pending_count'] . ' virements ou factures en attente') ?></small>
            </a>
            <a class="kn-fi-kpi" href="#a-facturer">
                <span>À facturer</span>
                <b<?= $nToInvoice > 0 ? ' class="is-warn"' : '' ?>><?= $nToInvoice ?></b>
                <small><?= $nToInvoice === 0 ? 'Tout est facturé' : ($nToInvoice === 1 ? 'facture à relire ou préparer' : 'factures à relire ou préparer') ?></small>
            </a>
        </div>

        <?php if ($drafts !== [] || $toInvoice !== []): ?>
            <section class="kn-fi-card" id="a-facturer" aria-labelledby="h-todo">
                <div class="kn-fi-card-head">
                    <h2 id="h-todo">À facturer</h2>
                </div>
                <p class="kn-fi-note kn-fi-note-top">Chaque facture est d'abord un brouillon : relisez-la, modifiez-la au besoin (intitulés, prix, client, n° de TVA…), puis émettez-la. Rien ne part au client avant.</p>
                <div class="kn-fi-table" role="table" aria-label="Factures à relire et prestations à facturer">
                    <div class="kn-fi-todo kn-jl-th" role="row">
                        <span role="columnheader">Client</span>
                        <span role="columnheader">Prestation</span>
                        <span role="columnheader">Depuis le</span>
                        <span role="columnheader" class="kn-jl-num">Montant</span>
                        <span role="columnheader"><span class="kn-visually-hidden">Action</span></span>
                    </div>
                    <?php foreach ($drafts as $d): ?>
                        <?php $services = (string) ($d['services'] ?? ''); ?>
                        <div class="kn-fi-todo" role="row">
                            <span role="cell" class="kn-fi-who"><b><?= $e((string) $d['customer']) ?></b>
                                <small class="kn-fi-draft-tag">Brouillon<?= $d['edited_at'] !== null ? ' modifié' : '' ?></small>
                                <?php if ($d['credit_number'] !== null): ?><small class="is-warn">Facture corrigée (après <?= $e((string) $d['credit_number']) ?>)</small><?php endif; ?>
                            </span>
                            <span role="cell">
                                <?php if ($d['job_id'] !== null): ?>
                                    <a href="/admin/job/<?= (int) $d['job_id'] ?>"><?= $e($services !== '' ? $services : 'Prestation') ?></a>
                                <?php else: ?>
                                    <?= $e($services !== '' ? $services : 'Prestation') ?>
                                <?php endif; ?>
                            </span>
                            <span role="cell" class="kn-fi-date"><?= $e(DateFmt::long($d['created_at'], false)) ?></span>
                            <span role="cell" class="kn-jl-num"><?= $e($eur((int) $d['total_cents'])) ?></span>
                            <span role="cell" class="kn-fi-act">
                                <a class="kn-btn kn-btn-primary kn-btn-sm" href="/admin/factures/<?= (int) $d['id'] ?>/brouillon">Relire et émettre</a>
                            </span>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ($toInvoice as $b): ?>
                        <?php $services = (string) ($b['services'] ?? ''); ?>
                        <div class="kn-fi-todo" role="row">
                            <span role="cell" class="kn-fi-who"><b><?= $e((string) $b['customer']) ?></b>
                                <?php if ($b['credit_number'] !== null): ?><small class="is-warn">Annulée par <?= $e((string) $b['credit_number']) ?> : à refacturer</small><?php endif; ?>
                            </span>
                            <span role="cell">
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
                    <input type="search" name="q" value="<?= $e($data['q']) ?>" placeholder="Numéro, nom du client, e-mail…" autocomplete="off">
                </label>
                <button type="submit" class="kn-btn kn-btn-ghost">Rechercher</button>
                <?php if ($data['q'] !== ''): ?>
                    <a class="kn-jl-clear" href="<?= $e($url(['q' => null])) ?>">Effacer</a>
                <?php endif; ?>
            </form>

            <nav aria-label="Filtrer les factures">
                <ul class="kn-jl-tabs">
                    <?php foreach (FinanceService::FILTERS as $key => $label): ?>
                        <li><a href="<?= $e($url(['filtre' => $key])) ?>"<?= $key === $data['filter'] ? ' aria-current="page"' : '' ?><?= $key === 'en-attente' && ($counts[$key] ?? 0) > 0 ? ' class="is-hot"' : '' ?>>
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
                            'en-attente' => 'Aucun paiement en attente.',
                            'payees' => 'Aucune facture payée pour l\'instant.',
                            'non-pointees' => 'Toutes les factures ont un paiement enregistré.',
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
                    <?php foreach ($data['invoices'] as $i): ?>
                        <?php
                        $state = (string) $i['pay_state'];
                        $days = $i['issued_at'] !== null ? (int) floor(($now->getTimestamp() - (new \DateTimeImmutable($i['issued_at'] . ' UTC'))->getTimestamp()) / 86400) : 0;
                        $paidLabel = FinanceService::METHODS[(string) $i['paid_method']] ?? null;
                        $pendingLabel = FinanceService::METHODS[(string) $i['pending_method']] ?? null;
                        $default = $i['pending_method'] === 'qr' || $i['pending_method'] === 'cash' ? (string) $i['pending_method'] : 'transfer';
                        ?>
                        <div class="kn-fi-row" role="row">
                            <span role="cell" class="kn-fi-num">
                                <a href="/admin/factures/<?= (int) $i['id'] ?>" target="_blank" rel="noopener"><?= $e((string) $i['number']) ?></a>
                                <small><?= match ($i['invoice_type']) {
                                    'simplified' => 'ticket simplifié',
                                    'credit_note' => 'note de crédit',
                                    default => 'facture complète',
                                } ?></small>
                            </span>
                            <span role="cell" class="kn-fi-who">
                                <a href="/admin/client/<?= (int) $i['customer_id'] ?>"><?= $e((string) $i['customer']) ?></a>
                                <?php if ((int) $i['client_via_accountable'] === 1): ?>
                                    <small>Envoyée au client depuis Accountable</small>
                                <?php elseif ($i['emailed_at'] !== null): ?>
                                    <small>Envoyée par e-mail le <?= $e(DateFmt::eu($i['emailed_at'])) ?></small>
                                <?php elseif (trim((string) $i['customer_email']) === ''): ?>
                                    <small class="is-warn">Pas d'e-mail : à remettre en main propre</small>
                                <?php else: ?>
                                    <small>Pas encore envoyée par e-mail</small>
                                <?php endif; ?>
                                <?php if ((int) $i['to_accountable'] === 1): ?>
                                    <?php if ($i['accountable_sent_at'] !== null): ?>
                                        <small class="kn-fi-acc">Transmise à Accountable le <?= $e(DateFmt::eu($i['accountable_sent_at'])) ?></small>
                                    <?php elseif ($i['accountable_error'] !== null): ?>
                                        <small class="is-warn">Accountable : envoi en échec (<?= $e((string) $i['accountable_error']) ?>)</small>
                                    <?php else: ?>
                                        <small class="kn-fi-acc">En route vers Accountable</small>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </span>
                            <span role="cell" class="kn-fi-date"><?= $i['issued_at'] !== null ? $e(DateFmt::eu($i['issued_at'])) : '—' ?></span>
                            <span role="cell" class="kn-jl-num<?= $state === 'credited' ? ' is-struck' : '' ?>"><?= $e(($state === 'credit' ? '− ' : '') . $eur((int) $i['total_cents'])) ?></span>
                            <span role="cell" class="kn-fi-pay-cell">
                                <?php if ($state === 'credit'): ?>
                                    <span class="kn-fi-pay is-none">Annule <?= $e((string) $i['credits_number']) ?></span>
                                    <?php if (trim((string) $i['note']) !== ''): ?><small><?= $e((string) $i['note']) ?></small><?php endif; ?>
                                <?php elseif ($state === 'credited'): ?>
                                    <span class="kn-fi-pay is-none">Annulée · <?= $e((string) $i['credited_by']) ?></span>
                                <?php elseif ($state === 'paid'): ?>
                                    <span class="kn-fi-pay is-paid">Payée<?= $paidLabel !== null ? ' · ' . $e($paidLabel) : '' ?></span>
                                <?php elseif ($state === 'pending'): ?>
                                    <span class="kn-fi-pay is-wait">En attente · <?= $days <= 0 ? 'aujourd\'hui' : $days . ' jour' . ($days > 1 ? 's' : '') ?></span>
                                    <?php if ($pendingLabel !== null): ?><small><?= $e($pendingLabel) ?></small><?php endif; ?>
                                <?php else: ?>
                                    <span class="kn-fi-pay is-none">Non enregistré</span>
                                <?php endif; ?>
                            </span>
                            <span role="cell" class="kn-fi-act">
                                <?php if (!in_array($state, ['paid', 'credit', 'credited'], true)): ?>
                                    <details class="kn-fi-mark">
                                        <summary class="kn-btn kn-btn-ghost kn-btn-sm">Marquer payée</summary>
                                        <form method="post" action="/admin/factures/<?= (int) $i['id'] ?>/payee" class="kn-fi-mark-pop">
                                            <?= $data['csrf'] ?>
                                            <input type="hidden" name="back" value="<?= $e($back) ?>">
                                            <fieldset>
                                                <legend><?= $e($eur((int) $i['total_cents'])) ?> reçus par</legend>
                                                <?php foreach (FinanceService::MARK_METHODS as $m => $label): ?>
                                                    <label><input type="radio" name="method" value="<?= $e($m) ?>"<?= $m === $default ? ' checked' : '' ?>> <?= $e($label) ?></label>
                                                <?php endforeach; ?>
                                            </fieldset>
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
                                        <?php if (!in_array($state, ['credit', 'credited'], true) && $i['job_id'] !== null): ?>
                                            <a href="/admin/job/<?= (int) $i['job_id'] ?>#paiement">Corriger (note de crédit)…</a>
                                        <?php endif; ?>
                                        <a href="/admin/client/<?= (int) $i['customer_id'] ?>">Fiche client</a>
                                    </div>
                                </details>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($data['pages'] > 1): ?>
                <nav class="kn-jl-pages" aria-label="Pages" style="margin-top: var(--kn-space-4);">
                    <?php if ($data['page'] > 1): ?>
                        <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] - 1])) ?>" rel="prev">‹ Plus récentes</a>
                    <?php endif; ?>
                    <span>Page <?= (int) $data['page'] ?> sur <?= (int) $data['pages'] ?></span>
                    <?php if ($data['page'] < $data['pages']): ?>
                        <a class="kn-btn kn-btn-ghost kn-btn-sm" href="<?= $e($url(['page' => $data['page'] + 1])) ?>" rel="next">Plus anciennes ›</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    </main>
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
