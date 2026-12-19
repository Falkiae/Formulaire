<?php
/**
 * Vue : Tapis → Réglages (tournées, créneaux atelier, fermetures, prix,
 * partenaire, capacité).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\Money;

$_rugTitle = 'Réglages tapis';
$_rugMain = 'kn-ab kn-rq';
include __DIR__ . '/_top.php';
$s = $data['s'];
$isAdmin = !empty($data['is_admin']);
$days = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 0 => 'Dimanche'];
$eur = static fn (int $c): string => number_format($c / 100, $c % 100 ? 2 : 0, ',', '');
$daySelect = static function (string $name, ?int $value) use ($days, $e): string {
    $h = '<select name="' . $name . '[]"><option value="">—</option>';
    foreach ($days as $k => $l) {
        $h .= '<option value="' . $k . '"' . ($value === $k ? ' selected' : '') . '>' . $e($l) . '</option>';
    }

    return $h . '</select>';
};
$tourRules = $data['tour_rules'];
$tourRules[] = ['day' => null, 'from' => '', 'to' => '', 'technician_id' => null];
$atelierRules = $data['atelier_rules'];
$atelierRules[] = ['day' => null, 'kind' => 'dropoff', 'from' => '', 'to' => ''];
$tiers = $data['tiers'];
$tiers[] = ['to' => null, 'rate' => 0];
$closedText = '';
foreach ($data['closed'] as $d => $label) {
    $closedText .= (new \DateTimeImmutable($d))->format('d/m/Y') . ($label !== '' ? ' ' . $label : '') . "\n";
}
$partnerNet = $s->partnerNetPerM2Cents();
?>
        <p class="kn-cf-back"><a href="/admin/tapis">← Tapis</a></p>
        <header class="kn-ab-head">
            <div>
                <h1>Réglages tapis</h1>
                <p class="kn-cl-sub">Les tournées et créneaux sont créés à partir de ces règles, <?= (int) $s->int('rug.weeks_ahead', 4) ?> semaines à l'avance. Une ligne vide est ignorée ; pour supprimer une ligne, videz son jour.</p>
            </div>
        </header>
        <?php if (!$isAdmin): ?><p class="kn-alert kn-alert-warning">Seul un administrateur peut modifier ces réglages.</p><?php endif; ?>
        <?php include __DIR__ . '/_site_status.php'; ?>

        <form method="post" action="/admin/tapis/reglages" class="kn-rug-settings">
            <?= $data['csrf'] ?>
            <fieldset<?= $isAdmin ? '' : ' disabled' ?>>
            <section class="kn-cf-card">
                <h2>Tournées (enlèvements et retours à domicile)</h2>
                <p class="kn-muted">Départ et retour à l'atelier. La plage est bloquée dans le planning du technicien.</p>
                <table class="kn-rug-rules">
                    <thead><tr><th>Jour</th><th>De</th><th>À</th><th>Technicien</th></tr></thead>
                    <tbody>
                        <?php foreach ($tourRules as $r): ?>
                            <tr>
                                <td><?= $daySelect('tour_day', $r['day']) ?></td>
                                <td><input type="time" name="tour_from[]" value="<?= $e($r['from']) ?>"></td>
                                <td><input type="time" name="tour_to[]" value="<?= $e($r['to']) ?>"></td>
                                <td><select name="tour_tech[]"><option value="">À choisir</option>
                                    <?php foreach ($data['technicians'] as $t): ?><option value="<?= (int) $t['id'] ?>"<?= (int) ($r['technician_id'] ?? 0) === (int) $t['id'] ? ' selected' : '' ?>><?= $e($t['name']) ?></option><?php endforeach; ?>
                                </select></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="kn-ab-grid2">
                    <label class="kn-field"><span>Fermer à la réservation en ligne (jours avant)</span><input type="number" name="close_days" min="0" max="14" value="<?= (int) $s->int('rug.close_days', 2) ?>"></label>
                    <label class="kn-field"><span>Temps par arrêt (minutes)</span><input type="number" name="stop_minutes" min="0" max="60" value="<?= (int) $s->int('rug.stop_minutes', 10) ?>"></label>
                    <label class="kn-field"><span>Créer les tournées (semaines à l'avance)</span><input type="number" name="weeks_ahead" min="1" max="12" value="<?= (int) $s->int('rug.weeks_ahead', 4) ?>"></label>
                    <label class="kn-field"><span>Zone desservie (codes postaux)</span><input type="text" name="zone" value="<?= $e($s->string('rug.zone')) ?>" placeholder="4000-4999, 6900"><small class="kn-muted">Vide = partout.</small></label>
                    <label class="kn-field"><span>Camionnette : tapis au plus (facultatif)</span><input type="number" name="van_max_rugs" min="0" value="<?= $e($s->string('rug.van_max_rugs')) ?>" placeholder="Pas de limite"></label>
                    <label class="kn-field"><span>Camionnette : m² au plus (facultatif)</span><input type="text" name="van_max_m2" inputmode="decimal" value="<?= $e($s->string('rug.van_max_m2')) ?>" placeholder="Pas de limite"></label>
                </div>
            </section>

            <section class="kn-cf-card">
                <h2>Créneaux à l'atelier</h2>
                <p class="kn-muted">Un créneau n'est proposé que si un technicien a un horaire « atelier » qui le couvre en entier.</p>
                <table class="kn-rug-rules">
                    <thead><tr><th>Jour</th><th>Pour</th><th>De</th><th>À</th></tr></thead>
                    <tbody>
                        <?php foreach ($atelierRules as $r): ?>
                            <tr>
                                <td><?= $daySelect('atelier_day', $r['day']) ?></td>
                                <td><select name="atelier_kind[]"><option value="dropoff"<?= $r['kind'] === 'dropoff' ? ' selected' : '' ?>>Dépôts</option><option value="pickup"<?= $r['kind'] === 'pickup' ? ' selected' : '' ?>>Retraits</option></select></td>
                                <td><input type="time" name="atelier_from[]" value="<?= $e($r['from']) ?>"></td>
                                <td><input type="time" name="atelier_to[]" value="<?= $e($r['to']) ?>"></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <label class="kn-field"><span>Jours de fermeture (une date par ligne, ex. « 24/12/2026 Noël »)</span>
                    <textarea name="closed_dates" rows="4"><?= $e($closedText) ?></textarea></label>
                <p class="kn-muted">Ces jours-là, ni tournée ni créneau atelier.</p>
            </section>

            <section class="kn-cf-card">
                <h2>Prix clients (TVAC)</h2>
                <p class="kn-muted">Prix au m² par tranche, arrondi à l'euro par tapis. Mêmes règles que le simulateur du site.</p>
                <table class="kn-rug-rules">
                    <thead><tr><th>Jusqu'à (m²)</th><th>Prix au m² (€)</th></tr></thead>
                    <tbody>
                        <?php foreach ($tiers as $t): ?>
                            <tr>
                                <td><input type="text" name="tier_to[]" inputmode="decimal" value="<?= $t['to'] !== null ? $e(str_replace('.', ',', (string) $t['to'])) : '' ?>" placeholder="au-delà"></td>
                                <td><input type="text" name="tier_rate[]" inputmode="decimal" value="<?= $t['rate'] > 0 ? $e($eur((int) $t['rate'])) : '' ?>"></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="kn-ab-grid2">
                    <label class="kn-field"><span>Prix minimum par tapis (€)</span><input type="text" name="min_rug" inputmode="decimal" value="<?= $e($eur($s->int('rug.min_rug_cents', 3900))) ?>"></label>
                    <label class="kn-field"><span>Minimum de commande (€)</span><input type="text" name="min_order" inputmode="decimal" value="<?= $e($eur($s->int('rug.min_order_cents', 8900))) ?>"></label>
                    <label class="kn-field"><span>Remise dépôt et retrait à l'atelier (€)</span><input type="text" name="atelier_discount" inputmode="decimal" value="<?= $e($eur($s->int('rug.atelier_discount_cents', 2000))) ?>"></label>
                    <label class="kn-field"><span>Frais de déplacement si absent (€)</span><input type="text" name="absent_fee" inputmode="decimal" value="<?= $e($eur($s->int('rug.absent_fee_cents', 2500))) ?>"><small class="kn-muted">Jamais automatique : vous décidez au cas par cas.</small></label>
                    <label class="kn-field"><span>Relancer le choix du retour après (jours)</span><input type="number" name="return_reminder_days" min="1" max="30" value="<?= (int) $s->int('rug.return_reminder_days', 3) ?>"></label>
                </div>
            </section>

            <section class="kn-cf-card">
                <h2>Partenaire</h2>
                <div class="kn-ab-grid2">
                    <label class="kn-field"><span>Prix au m² (€ TVAC, avant remise)</span><input type="text" name="partner_price" inputmode="decimal" value="<?= $e($eur($s->int('rug.partner_price_cents', 1999))) ?>"></label>
                    <label class="kn-field"><span>Remise (%)</span><input type="number" name="partner_discount_pct" min="0" max="100" value="<?= (int) $s->int('rug.partner_discount_pct', 35) ?>"></label>
                    <label class="kn-field"><span>Jour de passage</span>
                        <select name="partner_day"><?php foreach ($days as $k => $l): ?><option value="<?= $k ?>"<?= $s->int('rug.partner_day', 1) === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></label>
                    <label class="kn-field"><span>Délai de retour (jours)</span><input type="number" name="partner_days" min="1" max="60" value="<?= (int) $s->int('rug.partner_days', 7) ?>"></label>
                </div>
                <p class="kn-muted">Soit <?= $e(Money::format($s->partnerTvacPerM2Cents())) ?> TVAC ou <?= $e(Money::format($partnerNet)) ?> HTVA le m² : sert à estimer le coût et la marge de chaque lot.</p>
            </section>

            <?php if ($isAdmin): ?>
                <p><button type="submit" class="kn-btn kn-btn-primary">Enregistrer les réglages</button></p>
            <?php endif; ?>
            </fieldset>
        </form>

        <?php if ($isAdmin && ($data['site_key'] ?? '') !== ''): ?>
            <section class="kn-cf-card">
                <h2>Liaison avec le site keepnew.be</h2>
                <p class="kn-muted">Le site envoie ici les demandes de tapis, de terrasse, de devis et de rappel. Ces deux valeurs vont dans la configuration du site ; ne les communiquez à personne d'autre.</p>
                <div class="kn-ab-grid2">
                    <label class="kn-field"><span>Adresse de l'API</span><input type="text" readonly value="<?= $e((string) $data['api_base']) ?>" onclick="this.select()"></label>
                    <label class="kn-field"><span>Clé partagée</span><input type="password" readonly value="<?= $e((string) $data['site_key']) ?>" onfocus="this.type='text';this.select()" onblur="this.type='password'"></label>
                </div>
                <form method="post" action="/admin/tapis/reglages/cle" onsubmit="return confirm('Créer une nouvelle clé ? Le site devra utiliser la nouvelle, sinon ses demandes seront refusées.');">
                    <?= $data['csrf'] ?>
                    <button type="submit" class="kn-btn kn-btn-ghost">Créer une nouvelle clé</button>
                </form>
            </section>
        <?php endif; ?>
<?php include __DIR__ . '/_bottom.php'; ?>
