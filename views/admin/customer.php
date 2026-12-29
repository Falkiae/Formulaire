<?php
/**
 * Vue : fiche client — contact, chiffres clés, prestations, adresses, notes
 * et messages envoyés.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Review\Face;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\TechColor;

$c = $data['customer'];
$p = $data['profile'];
$eur = static function (int $v): string {
    return $v % 100 === 0 ? number_format($v / 100, 0, ',', ' ') . ' €' : number_format($v / 100, 2, ',', ' ') . ' €';
};
$name = $c['type'] === 'b2b' && $c['company_name'] ? (string) $c['company_name'] : trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));
$canEdit = !empty($data['can_edit']);
$cid = (int) $c['id'];
$now = Clock::toDisplay(Clock::nowUtc());
$todayYmd = $now->format('Y-m-d');
$local = static fn (string $utc): \DateTimeImmutable => Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC'));
// « 12 mars », « 12 mars 2025 » hors de l'année en cours.
$short = static function (\DateTimeImmutable $d) use ($now): string {
    $parts = explode(' ', DateFmt::long($d, $d->format('Y') !== $now->format('Y')));
    array_shift($parts);

    return implode(' ', $parts);
};
$months = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
$since = (new \DateTimeImmutable($c['created_at'] . ' UTC'));
$initials = mb_strtoupper(mb_substr((string) ($c['first_name'] ?: $name), 0, 1) . mb_substr((string) ($c['last_name'] ?? ''), 0, 1));
$tel = preg_replace('/[^\d+]/', '', (string) $c['phone']);

// Libellé lisible même pour un ancien type de message sans libellé en base.
$msgLabel = static function (array $m): string {
    if (!empty($m['label'])) {
        return (string) $m['label'];
    }
    $k = (string) $m['event_key'];

    return match (true) {
        str_starts_with($k, 'reminder') => 'Rappel avant le rendez-vous',
        str_contains($k, 'review') => 'Demande d\'avis',
        str_contains($k, 'cancel') => 'Annulation',
        str_contains($k, 'resched') => 'Rendez-vous déplacé',
        default => ucfirst(str_replace('_', ' ', $k)),
    };
};
$status = static function (array $j): array {
    return match ($j['status']) {
        'unscheduled' => ['À planifier', 'todo'],
        'scheduled' => ['Planifiée', 'plan'],
        'en_route' => ['En route', 'route'],
        'in_progress' => ['En cours', 'live'],
        'completed' => ['Terminée', 'done'],
        'no_show' => ['Client absent', 'off'],
        default => ['Annulée', 'off'],
    };
};
$dayLabel = static function (?string $utc) use ($local, $short, $todayYmd): string {
    if ($utc === null) {
        return 'Sans date';
    }
    $d = $local($utc);
    $diff = (int) (new \DateTimeImmutable($todayYmd))->diff(new \DateTimeImmutable($d->format('Y-m-d')))->format('%r%a');

    return match ($diff) {
        0 => 'Aujourd\'hui',
        1 => 'Demain',
        -1 => 'Hier',
        default => $short($d),
    };
};

/** Rend les champs d'une adresse (partagé entre ajout et édition). */
$addressFields = static function (array $a, callable $e): string {
    ob_start();
    ?>
    <div class="kn-grid kn-grid-2">
        <div class="kn-field"><label>Libellé</label><input type="text" name="label" value="<?= $e($a['label'] ?? '') ?>" placeholder="Domicile, seconde résidence…"></div>
        <div class="kn-field"><label>Rue</label><input type="text" name="street" value="<?= $e($a['street'] ?? '') ?>" required></div>
    </div>
    <div class="kn-grid kn-grid-2">
        <div class="kn-field"><label>Numéro</label><input type="text" name="number" value="<?= $e($a['number'] ?? '') ?>"></div>
        <div class="kn-field"><label>Boîte</label><input type="text" name="box" value="<?= $e($a['box'] ?? '') ?>"></div>
    </div>
    <div class="kn-grid kn-grid-2">
        <div class="kn-field"><label>Code postal</label><input type="text" name="postal_code" value="<?= $e($a['postal_code'] ?? '') ?>" required inputmode="numeric"></div>
        <div class="kn-field"><label>Localité</label><input type="text" name="city" value="<?= $e($a['city'] ?? '') ?>" required></div>
    </div>
    <div class="kn-field"><label>Accès</label><input type="text" name="access_notes" value="<?= $e($a['access_notes'] ?? '') ?>" placeholder="Étage, parking, digicode…"></div>
    <?php
    return (string) ob_get_clean();
};
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($name ?: (string) $c['email']) ?> — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap kn-cf">
        <p class="kn-cf-back"><a href="/admin/clients">‹ Clients</a></p>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-cf-head">
            <span class="kn-cf-avatar" aria-hidden="true"><?= $e($initials !== '' ? $initials : '?') ?></span>
            <div class="kn-cf-id">
                <h1><?= $e($name ?: (string) $c['email']) ?><?php if ($c['type'] === 'b2b'): ?> <span class="kn-cl-tag">Entreprise</span><?php endif; ?></h1>
                <p class="kn-cf-contact"><?= $e(implode(' · ', array_filter([(string) $c['phone'], (string) $c['email'], $c['vat_number'] ? 'TVA ' . \Keepnew\Customer\BillingProfile::formatVat((string) $c['vat_number']) : '']))) ?></p>
                <p class="kn-cf-since">
                    Client depuis <?= $e($months[(int) $since->format('n')] . ' ' . $since->format('Y')) ?><?php if ($p['origin'] !== null): ?> · venu par <?= $e($p['origin']) ?><?php endif; ?>
                    <?php if ($c['unsubscribed_at'] !== null): ?> · <span class="kn-cf-warn">ne reçoit plus les e-mails promotionnels</span><?php endif; ?>
                </p>
            </div>
            <div class="kn-cf-actions">
                <?php if ($tel !== ''): ?><a class="kn-btn kn-btn-ghost" href="tel:<?= $e($tel) ?>">Appeler</a><?php endif; ?>
                <?php if ((string) $c['email'] !== ''): ?><a class="kn-btn kn-btn-ghost" href="mailto:<?= $e((string) $c['email']) ?>">E-mail</a><?php endif; ?>
                <?php if ($canEdit): ?>
                    <a class="kn-btn kn-btn-primary" href="/admin/prestations/nouvelle?client=<?= $cid ?>">+ Nouvelle prestation</a>
                    <a class="kn-btn kn-btn-ghost" href="/admin/client/<?= $cid ?>/editer">Modifier</a>
                <?php endif; ?>
                <?php if (($_SESSION['user_role'] ?? '') === 'admin'): ?>
                    <details class="kn-jf-more kn-more">
                        <summary class="kn-btn kn-btn-ghost" aria-label="Plus d'actions" title="Plus d'actions">⋯</summary>
                        <div class="kn-jf-menu">
                            <a class="kn-jf-menu-item is-danger" href="/admin/supprimer/client/<?= $cid ?>" data-ask><?= \Keepnew\Tech\Ui::icon('trash', 18) ?>Supprimer le client</a>
                        </div>
                    </details>
                <?php endif; ?>
            </div>
        </header>

        <dl class="kn-cf-kpis">
            <div><dt>Prestations</dt><dd><?= (int) $p['done'] ?></dd></div>
            <div><dt>Total dépensé</dt><dd><?= $e($eur((int) $p['spent_cents'])) ?></dd></div>
            <div><dt>Dernière fois</dt><dd><?= $p['last_done'] !== null ? $e(ucfirst($months[(int) $local($p['last_done'])->format('n')]) . ' ' . $local($p['last_done'])->format('Y')) : '—' ?></dd></div>
            <div><dt>Prochain RDV</dt><dd<?= $p['next_start'] !== null ? ' class="is-next"' : '' ?>><?= $p['next_start'] !== null ? $e($dayLabel($p['next_start'])) : '—' ?></dd></div>
        </dl>

        <div class="kn-cf-grid">
            <section class="kn-cf-card kn-cf-jobs" aria-labelledby="cf-jobs">
                <h2 id="cf-jobs">Prestations</h2>
                <?php if ($p['jobs'] === []): ?>
                    <p class="kn-muted">Aucune prestation pour l'instant.</p>
                <?php else: ?>
                    <div class="kn-cf-table" role="table" aria-label="Prestations du client">
                        <div class="kn-cf-row kn-jl-th" role="row">
                            <span role="columnheader">Date</span>
                            <span role="columnheader">Prestation</span>
                            <span role="columnheader">Statut</span>
                            <span role="columnheader" class="kn-jl-num">Montant</span>
                        </div>
                        <?php foreach ($p['jobs'] as $j): ?>
                            <?php
                            [$stLabel, $stKind] = $status($j);
                            $services = array_map(static function (string $s): string {
                                $parts = explode(' — ', $s, 2);

                                return $parts[1] ?? $parts[0];
                            }, array_filter(explode(' + ', (string) $j['services'])));
                            $sub = [];
                            if ($j['scheduled_start'] !== null) {
                                $sub[] = $local($j['scheduled_start'])->format('G:i');
                            }
                            if ($j['tech_first'] !== null) {
                                $sub[] = TechColor::shortName((string) $j['tech_first'], (string) $j['tech_last']);
                            } elseif ($j['mode'] === 'workshop') {
                                $sub[] = 'Atelier';
                            }
                            // Le montant est celui de la commande ; partagé si elle a plusieurs passages.
                            $amount = (int) $j['jobs_in_booking'] > 1 ? null : (int) $j['total_cents'];
                            $off = in_array($j['status'], ['cancelled', 'no_show'], true);
                            ?>
                            <a class="kn-cf-row<?= $off ? ' is-off' : '' ?>" role="row" href="/admin/job/<?= (int) $j['id'] ?>">
                                <span role="cell"><b><?= $e($dayLabel($j['scheduled_start'])) ?></b><small><?= $e(implode(' · ', $sub) ?: (string) $j['reference']) ?></small></span>
                                <span role="cell"><b><?= $e($services !== [] ? implode(' + ', $services) : '—') ?></b><small><?= $j['mode'] === 'workshop' ? 'À l\'atelier' : 'À domicile' ?></small></span>
                                <span role="cell"><span class="kn-st kn-st-<?= $e($stKind) ?>"><?= $e($stLabel) ?></span></span>
                                <span role="cell" class="kn-jl-num"><?= $off ? '—' : ($amount === null ? '<small>commande</small> ' . $e($eur((int) $j['total_cents'])) : ($amount > 0 ? $e($eur($amount)) : '—')) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <div class="kn-cf-side">
                <?php if (!empty($data['series'])): ?>
                    <section class="kn-cf-card" aria-labelledby="cf-series">
                        <div class="kn-cf-card-head"><h2 id="cf-series">Rendez-vous récurrents</h2></div>
                        <ul class="kn-ab-ledger">
                            <?php foreach ($data['series'] as $sr): ?>
                                <li>
                                    <span><a href="/admin/serie/<?= (int) $sr['id'] ?>"><b><?= $e(\Keepnew\Booking\SeriesService::ucfirst(\Keepnew\Booking\SeriesService::every($sr))) ?></b></a><small><?= $e((string) $sr['label']) ?></small></span>
                                    <span class="kn-muted"><?= $e($sr['sum']['state_label']) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endif; ?>
                <?php if (!empty($data['subscriptions']) || $canEdit): ?>
                    <section class="kn-cf-card" aria-labelledby="cf-subs">
                        <div class="kn-cf-card-head">
                            <h2 id="cf-subs">Abonnements</h2>
                            <?php if ($canEdit): ?><a href="/admin/abonnements/nouveau?client=<?= $cid ?>" class="kn-cf-link">+ Nouveau</a><?php endif; ?>
                        </div>
                        <?php if (empty($data['subscriptions'])): ?>
                            <p class="kn-muted">Aucun abonnement.</p>
                        <?php else: ?>
                            <ul class="kn-ab-ledger">
                                <?php foreach ($data['subscriptions'] as $sb): ?>
                                    <li>
                                        <span><a href="/admin/abonnement/<?= (int) $sb['id'] ?>"><b><?= (int) $sb['total_cleanings'] ?> nettoyages</b></a><small><?= $e((string) $sb['label']) ?></small></span>
                                        <span class="kn-muted"><?= $sb['status'] === 'active' ? (int) $sb['balance'] . ' restant' . ((int) $sb['balance'] > 1 ? 's' : '') : ($sb['status'] === 'finished' ? 'Terminé' : 'Arrêté') ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
                <section class="kn-cf-card" aria-labelledby="cf-addr">
                    <div class="kn-cf-card-head">
                        <h2 id="cf-addr">Adresses</h2>
                        <?php if ($canEdit): ?><a href="#cf-addr-new" class="kn-cf-link" data-kn-open="cf-addr-new">+ Ajouter</a><?php endif; ?>
                    </div>
                    <?php foreach ($data['addresses'] as $i => $a): ?>
                        <div class="kn-cf-addr">
                            <b><?= $e(($a['label'] ?? '') !== '' ? (string) $a['label'] : ($i === 0 ? 'Principale' : 'Adresse ' . ($i + 1))) ?></b>
                            <p><?= $e(trim(($a['street'] ?? '') . ' ' . ($a['number'] ?? '') . (($a['box'] ?? '') !== '' ? '/' . $a['box'] : '')) . ', ' . trim(($a['postal_code'] ?? '') . ' ' . ($a['city'] ?? ''))) ?></p>
                            <?php if (($a['access_notes'] ?? '') !== ''): ?><small><?= $e((string) $a['access_notes']) ?></small><?php endif; ?>
                            <?php if ($canEdit): ?>
                                <details class="kn-cf-edit">
                                    <summary>Modifier</summary>
                                    <form method="post" action="/admin/client/<?= $cid ?>/adresse/<?= (int) $a['id'] ?>">
                                        <?= $data['csrf'] ?>
                                        <?= $addressFields($a, $e) ?>
                                        <div class="kn-cf-edit-actions">
                                            <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Enregistrer</button>
                                            <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm kn-cf-del" formaction="/admin/client/<?= $cid ?>/adresse/<?= (int) $a['id'] ?>/supprimer" formnovalidate onclick="return confirm('Supprimer cette adresse ?');">Supprimer l'adresse</button>
                                        </div>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($data['addresses'] === []): ?><p class="kn-muted">Aucune adresse.</p><?php endif; ?>
                    <?php if ($canEdit): ?>
                        <details class="kn-cf-edit" id="cf-addr-new">
                            <summary class="kn-visually-hidden">Ajouter une adresse</summary>
                            <form method="post" action="/admin/client/<?= $cid ?>/adresse">
                                <?= $data['csrf'] ?>
                                <?= $addressFields([], $e) ?>
                                <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Ajouter l'adresse</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </section>

                <section class="kn-cf-card" aria-labelledby="cf-notes">
                    <div class="kn-cf-card-head">
                        <h2 id="cf-notes">Notes</h2>
                        <span class="kn-cf-hint">Visibles par toute l'équipe</span>
                    </div>
                    <?php if ($canEdit): ?>
                        <form method="post" action="/admin/client/<?= $cid ?>/note" class="kn-cf-noteform">
                            <?= $data['csrf'] ?>
                            <label for="note" class="kn-visually-hidden">Nouvelle note</label>
                            <textarea id="note" name="body" rows="2" placeholder="Préférences, accès, animaux…" required></textarea>
                            <button type="submit" class="kn-btn kn-btn-ghost kn-btn-sm">Ajouter la note</button>
                        </form>
                    <?php endif; ?>
                    <?php foreach ($data['notes'] as $n): ?>
                        <div class="kn-cf-note">
                            <p><?= nl2br($e((string) $n['body'])) ?></p>
                            <small><?= $e($short($local((string) $n['created_at']))) ?> · <?= $e($n['first_name'] ?? ($n['face'] !== null ? 'technicien' : 'enregistré automatiquement')) ?><?php if ($n['face'] !== null): ?> · client «&nbsp;<?= $e(Face::LABELS[$n['face']]) ?>&nbsp;» · <a href="/admin/job/<?= (int) $n['job_id'] ?>">voir la prestation</a><?php endif; ?></small>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($data['notes'] === [] && !$canEdit): ?><p class="kn-muted">Aucune note.</p><?php endif; ?>
                </section>

                <section class="kn-cf-card" aria-labelledby="cf-msg">
                    <h2 id="cf-msg">Messages envoyés</h2>
                    <?php if ($p['messages'] === []): ?>
                        <p class="kn-muted">Aucun message pour l'instant.</p>
                    <?php else: ?>
                        <ul class="kn-cf-msgs">
                            <?php foreach ($p['messages'] as $m): ?>
                                <?php $failed = $m['status'] === 'failed' || in_array($m['delivery_status'], ['bounced', 'blocked', 'hard_bounce', 'invalid'], true); ?>
                                <li<?= $failed ? ' class="is-failed"' : '' ?>>
                                    <span class="kn-chan kn-chan-<?= $e((string) $m['channel']) ?>"><?= $m['channel'] === 'sms' ? 'SMS' : 'E-mail' ?></span>
                                    <span class="kn-cf-msg-l"><?= $e($msgLabel($m)) ?><?= $failed ? ' · non remis' : '' ?></span>
                                    <time><?= $e($short($local((string) $m['at']))) ?></time>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </main>
    <script>
        document.querySelectorAll("[data-kn-open]").forEach(function (a) {
            a.addEventListener("click", function (ev) {
                var d = document.getElementById(a.getAttribute("data-kn-open"));
                if (!d) return;
                ev.preventDefault();
                d.open = !d.open;
                if (d.open) { var f = d.querySelector("input:not([type=hidden])"); if (f) f.focus(); }
            });
        });
    </script>
</body>
</html>
