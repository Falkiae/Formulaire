<?php
/**
 * Vue : Réglages → Facturation → Codes promo (liste).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */

use Keepnew\Coupon\CouponService;
use Keepnew\Support\Money;

$tabs = ['actifs' => 'Actifs', 'termines' => 'Terminés', 'tous' => 'Tous'];
$statusLabel = ['active' => ['Actif', 'kn-cp-ok'], 'scheduled' => ['À venir', 'kn-cp-blue'], 'ended' => ['Terminé', 'kn-cp-off'], 'inactive' => ['Désactivé', 'kn-cp-off']];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Codes promo — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>
    <main class="kn-wrap kn-jl">
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Codes promo</h1>
                <p class="kn-cl-sub">Le client tape le code au moment de réserver. Il s'ajoute à la remise sur les prestations suivantes.</p>
            </div>
            <a class="kn-btn kn-btn-primary" href="/admin/codes-promo/nouveau">+ Nouveau code</a>
        </header>

        <nav aria-label="Filtrer les codes">
            <ul class="kn-jl-tabs">
                <?php foreach ($tabs as $key => $label): ?>
                    <li><a href="/admin/codes-promo?filtre=<?= $e($key) ?>"<?= $key === $data['tab'] ? ' aria-current="page"' : '' ?>><?= $e($label) ?> <span class="kn-jl-n"><?= (int) $data['counts'][$key] ?></span></a></li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <?php if ($data['coupons'] === []): ?>
            <p class="kn-jl-empty">
                <?= $data['tab'] === 'actifs' ? 'Aucun code actif.' : 'Aucun code ici.' ?>
                <a href="/admin/codes-promo/nouveau">Créer un code</a>
            </p>
        <?php else: ?>
            <div class="kn-table-wrap kn-cp-card">
                <table class="kn-table kn-cp-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Remise</th>
                            <th>Valable pour</th>
                            <th>Période</th>
                            <th class="kn-num">Utilisations</th>
                            <th class="kn-num">CA généré</th>
                            <th>Statut</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($data['coupons'] as $c):
                            [$sl, $sc] = $statusLabel[$c['status']] ?? ['', 'kn-cp-off'];
                            $from = CouponService::localDate($c['starts_at']);
                            $to = CouponService::localDate($c['ends_at']);
                            $fmt = static fn (string $d): string => $d === '' ? '' : date('d/m/Y', (int) strtotime($d));
                            $period = match (true) {
                                $from === '' && $to === '' => 'Sans fin',
                                $from === '' => 'Jusqu\'au ' . $fmt($to),
                                $to === '' => 'Dès le ' . $fmt($from),
                                default => $fmt($from) . ' → ' . $fmt($to),
                            };
                            $max = $c['max_redemptions'] !== null ? (int) $c['max_redemptions'] : null;
                            ?>
                            <tr>
                                <td>
                                    <a class="kn-cp-code" href="/admin/codes-promo/<?= (int) $c['id'] ?>"><?= $e($c['code']) ?></a>
                                    <?php if (!empty($c['label'])): ?><div class="kn-muted kn-cp-small"><?= $e($c['label']) ?></div><?php endif; ?>
                                    <?php if ($c['winback']): ?><span class="kn-cp-pill kn-cp-pink">Relance 18 mois</span><?php endif; ?>
                                    <?php if ($c['channel'] === 'admin'): ?><span class="kn-cp-pill kn-cp-warn">Admin seulement</span><?php endif; ?>
                                </td>
                                <td>
                                    <?= $e(CouponService::discountLabel($c)) ?>
                                    <?php if ((int) $c['min_order_cents'] > 0): ?><div class="kn-muted kn-cp-small">dès <?= $e(Money::format((int) $c['min_order_cents'])) ?></div><?php endif; ?>
                                </td>
                                <td><?= $e($c['scope_label']) ?></td>
                                <td><?= $e($period) ?></td>
                                <td class="kn-num"><?= (int) $c['redeemed_count'] ?><?= $max !== null ? ' / ' . $max : '' ?></td>
                                <td class="kn-num"><?= $e(Money::format((int) $c['revenue_cents'])) ?></td>
                                <td><span class="kn-cp-pill <?= $sc ?>"><?= $e($sl) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <p class="kn-muted kn-cp-foot">« Admin seulement » : le code ne marche pas dans le formulaire en ligne ; on l'applique depuis la fiche d'une prestation (client qui réserve par téléphone, geste commercial).</p>
    </main>
</body>
</html>
