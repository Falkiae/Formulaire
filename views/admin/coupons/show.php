<?php
/**
 * Vue : fiche d'un code promo (suivi d'utilisation).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */

use Keepnew\Coupon\CouponService;
use Keepnew\Support\Money;

$c = $data['coupon'];
$s = $data['stats'];
$statusLabel = ['active' => ['Actif', 'kn-cp-ok'], 'scheduled' => ['À venir', 'kn-cp-blue'], 'ended' => ['Terminé', 'kn-cp-off'], 'inactive' => ['Désactivé', 'kn-cp-off']];
[$sl, $sc] = $statusLabel[$c['status']] ?? ['', 'kn-cp-off'];
$fmt = static fn (string $d): string => $d === '' ? '' : date('d/m/Y', (int) strtotime($d));
$from = CouponService::localDate($c['starts_at']);
$to = CouponService::localDate($c['ends_at']);
$period = match (true) {
    $from === '' && $to === '' => 'sans date de fin',
    $from === '' => 'jusqu\'au ' . $fmt($to),
    $to === '' => 'dès le ' . $fmt($from),
    default => 'du ' . $fmt($from) . ' au ' . $fmt($to),
};
$max = $c['max_redemptions'] !== null ? (int) $c['max_redemptions'] : null;
$pc = $c['per_customer_limit'] !== null ? (int) $c['per_customer_limit'] : null;
$share = $s['revenue'] > 0 ? (int) round($s['discounts'] * 100 / ($s['revenue'] + $s['discounts'])) : null;
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($c['code']) ?> — Codes promo — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>
    <main class="kn-wrap kn-jl">
        <p class="kn-cp-back"><a href="/admin/codes-promo">← Codes promo</a></p>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1 class="kn-cp-title"><span class="kn-cp-mono"><?= $e($c['code']) ?></span> <span class="kn-cp-pill <?= $sc ?>"><?= $e($sl) ?></span>
                    <?php if (!empty($c['winback'])): ?><span class="kn-cp-pill kn-cp-pink">Relance 18 mois</span><?php endif; ?>
                    <?php if ($c['channel'] === 'admin'): ?><span class="kn-cp-pill kn-cp-warn">Admin seulement</span><?php endif; ?>
                </h1>
                <p class="kn-cl-sub">
                    <?php if (!empty($c['label'])): ?><?= $e($c['label']) ?> · <?php endif; ?>
                    <?= $e(CouponService::discountLabel($c)) ?> sur <?= $e(mb_strtolower((string) $c['scope_label'])) ?>
                    <?php if ((int) $c['min_order_cents'] > 0): ?> · dès <?= $e(Money::format((int) $c['min_order_cents'])) ?><?php endif; ?>
                    · <?= $e($period) ?>
                    · <?= $pc === null ? 'sans limite par client' : ($pc === 1 ? 'une fois par client' : $pc . ' fois par client') ?>
                </p>
            </div>
            <div class="kn-cp-head-actions">
                <a class="kn-btn kn-btn-ghost" href="/admin/codes-promo/<?= (int) $c['id'] ?>/modifier">Modifier</a>
                <form method="post" action="/admin/codes-promo/<?= (int) $c['id'] ?>/activer"<?= (int) $c['is_active'] === 1 ? ' onsubmit="return confirm(\'Désactiver ce code ? Il ne marchera plus, ni dans le formulaire ni dans l\\\'admin.\');"' : '' ?>>
                    <?= $data['csrf'] ?>
                    <button type="submit" class="kn-btn kn-btn-ghost"><?= (int) $c['is_active'] === 1 ? 'Désactiver' : 'Réactiver' ?></button>
                </form>
            </div>
        </header>

        <div class="kn-kpis kn-cp-kpis">
            <div class="kn-kpi"><div class="v"><?= (int) $s['uses'] ?><?= $max !== null ? ' <small>/ ' . $max . '</small>' : '' ?></div><div class="l">Utilisations</div></div>
            <div class="kn-kpi"><div class="v"><?= $e(Money::format($s['revenue'])) ?></div><div class="l">CA généré</div></div>
            <div class="kn-kpi"><div class="v"><?= $e(Money::format($s['discounts'])) ?></div><div class="l">Remises accordées<?= $share !== null ? ' (' . $share . ' % du CA)' : '' ?></div></div>
            <div class="kn-kpi"><div class="v"><?= (int) $s['new_customers'] ?></div><div class="l">Nouveaux clients</div></div>
        </div>

        <section class="kn-cp-card kn-cp-uses">
            <header class="kn-cf-card-head">
                <h2 class="kn-cp-h2">Rendez-vous avec ce code</h2>
                <?php if ($data['uses'] !== []): ?><a class="kn-btn kn-btn-ghost kn-btn-sm" href="/admin/codes-promo/<?= (int) $c['id'] ?>/export">Exporter en CSV</a><?php endif; ?>
            </header>
            <?php if ($data['uses'] === []): ?>
                <p class="kn-jl-empty">Pas encore utilisé.</p>
            <?php else: ?>
                <div class="kn-table-wrap">
                    <table class="kn-table kn-cp-table">
                        <thead>
                            <tr><th>Réservé le</th><th>Client</th><th>Prestations</th><th class="kn-num">Payé</th><th class="kn-num">Remise du code</th><th>Origine</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($data['uses'] as $u):
                                $who = trim((string) ($u['company_name'] ?? '')) !== '' ? (string) $u['company_name'] : (string) $u['customer'];
                                $origin = $u['source'] === 'admin' ? 'Admin' . (!empty($u['user_name']) ? ' (' . $u['user_name'] . ')' : '') : 'Formulaire';
                                if ((int) $u['forced'] === 1) {
                                    $origin .= ' · forcé';
                                }
                                if ($u['rug_id'] !== null && ($u['rug_status'] ?? '') !== 'returned' && ($u['rug_status'] ?? '') !== 'cancelled') {
                                    $origin .= ' · tapis pas encore rendus';
                                }
                                $link = $u['reference'] !== null
                                    ? '/admin/prestations?vue=toutes&q=' . rawurlencode((string) $u['reference'])
                                    : ($u['rug_id'] !== null ? '/admin/tapis/commande/' . (int) $u['rug_id'] : null);
                                ?>
                                <tr>
                                    <td><?= $e(date('d/m/Y', (int) strtotime((string) $u['created_at'] . ' UTC'))) ?></td>
                                    <td><?= $e($who !== '' ? $who : '—') ?></td>
                                    <td><?php if ($link !== null): ?><a href="<?= $e($link) ?>"><?= $e($u['label']) ?></a><?php else: ?><?= $e($u['label']) ?><?php endif; ?>
                                        <?php if ($u['reference'] !== null): ?><div class="kn-muted kn-cp-small"><?= $e($u['reference']) ?></div><?php endif; ?></td>
                                    <td class="kn-num"><?= $u['pending'] ? '<span class="kn-muted">pas encore</span>' : $e(Money::format((int) $u['paid_cents'])) ?></td>
                                    <td class="kn-num">−<?= $e(Money::format((int) $u['discount_cents'])) ?></td>
                                    <td><?= $e($origin) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <p class="kn-muted kn-cp-foot">Une utilisation compte quand le rendez-vous est confirmé ; elle est rendue si le rendez-vous est annulé. Le CA compte quand la prestation est payée (pour les tapis : au retour).</p>
    </main>
</body>
</html>
