<?php
/**
 * Vue : nouvelle demande tapis (reçue par téléphone ou au comptoir).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugTourService as RT;
use Keepnew\Support\Money;

$old = $data['old'];
$errors = $data['errors'];
$c = $data['customer'] ?? null;
$p = $data['pricing'];
$v = static fn (string $k, string $d = ''): string => isset($old[$k]) && is_scalar($old[$k]) ? (string) $old[$k] : $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<small class="kn-field-error">' . htmlspecialchars((string) $errors[$k], ENT_QUOTES) . '</small>' : '';
$lengths = isset($old['length']) && is_array($old['length']) ? array_values($old['length']) : [''];
$widths = isset($old['width']) && is_array($old['width']) ? array_values($old['width']) : [''];
$notes = isset($old['note']) && is_array($old['note']) ? array_values($old['note']) : [''];
$mode = $v('mode', 'home');
$priceJson = json_encode([
    'tiers' => $p->tiers(),
    'minRug' => $p->minRugCents(),
    'minOrder' => $p->minOrderCents(),
    'discount' => $p->atelierDiscountCents(),
]);
$_rugTitle = 'Nouvelle demande tapis';
$_rugMain = 'kn-ab kn-rq';
include __DIR__ . '/_top.php';
?>
        <p class="kn-cf-back"><a href="/admin/tapis">← Tapis</a></p>
        <header class="kn-ab-head">
            <div>
                <h1>Nouvelle demande tapis</h1>
                <p class="kn-cl-sub">Reçue par téléphone ou au comptoir. Si le client existe déjà (même e-mail ou téléphone), la commande est ajoutée à sa fiche.</p>
            </div>
        </header>
        <?php if ($errors !== []): ?>
            <div class="kn-alert kn-alert-error"><p>Vérifiez ces points :</p><ul><?php foreach ($errors as $m): ?><li><?= $e($m) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>

        <form method="post" action="/admin/tapis" class="kn-cf-grid" id="kn-rug-new" data-pricing="<?= $e($priceJson) ?>">
            <?= $data['csrf'] ?>
            <div class="kn-cf-side">
                <section class="kn-cf-card">
                    <h2>Les tapis</h2>
                    <p class="kn-muted">Dimensions annoncées par le client. Elles seront mesurées à l'enlèvement.</p>
                    <div id="kn-rug-rows">
                        <?php foreach ($lengths as $i => $l): ?>
                            <div class="kn-rug-row kn-rug-line">
                                <label class="kn-field"><span>Longueur (cm)</span><input type="number" name="length[]" min="20" max="2000" value="<?= $e((string) $l) ?>" inputmode="numeric"></label>
                                <label class="kn-field"><span>Largeur (cm)</span><input type="number" name="width[]" min="20" max="2000" value="<?= $e((string) ($widths[$i] ?? '')) ?>" inputmode="numeric"></label>
                                <label class="kn-field kn-rug-grow"><span>Remarque</span><input type="text" name="note[]" maxlength="500" value="<?= $e((string) ($notes[$i] ?? '')) ?>" placeholder="Laine, tache de vin…"></label>
                                <output class="kn-rug-line-price" aria-live="polite"></output>
                                <button type="button" class="kn-btn kn-btn-sm kn-btn-ghost kn-rug-del" aria-label="Retirer ce tapis">×</button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?= $err('rugs') ?>
                    <button type="button" class="kn-btn kn-btn-sm kn-btn-ghost" id="kn-rug-add">+ Ajouter un tapis</button>

                    <fieldset class="kn-rq-kinds">
                        <legend>Enlèvement et retour</legend>
                        <label><input type="radio" name="mode" value="home"<?= $mode === 'home' ? ' checked' : '' ?>> À domicile (tournée)</label>
                        <label><input type="radio" name="mode" value="atelier"<?= $mode === 'atelier' ? ' checked' : '' ?>> Dépôt et retrait à l'atelier (−<?= $e(Money::format($p->atelierDiscountCents())) ?>)</label>
                    </fieldset>

                    <div data-mode="home"<?= $mode === 'atelier' ? ' hidden' : '' ?>>
                        <label class="kn-field"><span>Tournée d'enlèvement</span>
                            <select name="tour_id">
                                <option value="">Plus tard (à rappeler)</option>
                                <?php foreach ($data['tours'] as $t): ?>
                                    <option value="<?= (int) $t['id'] ?>"<?= $v('tour_id') === (string) $t['id'] ? ' selected' : '' ?>><?= $e(RT::whenLabel((string) $t['tour_date'], substr((string) $t['window_from'], 0, 5), substr((string) $t['window_to'], 0, 5))) ?> · <?= (int) $t['pickups'] + (int) $t['returns'] ?> arrêt<?= ((int) $t['pickups'] + (int) $t['returns']) > 1 ? 's' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="kn-check"><input type="checkbox" name="force" value="1"<?= $v('force') === '1' ? ' checked' : '' ?>> Passer outre (tournée complète ou adresse hors zone)</label>
                    </div>
                    <div data-mode="atelier"<?= $mode === 'home' ? ' hidden' : '' ?>>
                        <label class="kn-field"><span>Créneau de dépôt</span>
                            <select name="dropoff">
                                <option value="">À convenir</option>
                                <?php foreach ($data['dropoffs'] as $s): $val = $s['date'] . '|' . $s['from'] . '|' . $s['to']; ?>
                                    <option value="<?= $e($val) ?>"<?= $v('dropoff') === $val ? ' selected' : '' ?>><?= $e($s['label']) ?><?= $s['covered'] ? '' : ' — personne à l\'atelier' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <?= $err('slot') ?>
                    </div>

                    <div class="kn-rug-total" aria-live="polite">
                        <span>Prix annoncé</span><b id="kn-rug-total">—</b>
                        <small class="kn-muted" id="kn-rug-total-detail"></small>
                    </div>
                </section>
            </div>

            <aside class="kn-cf-side">
                <section class="kn-cf-card">
                    <h2>Client</h2>
                    <?php if ($c !== null): ?>
                        <input type="hidden" name="customer_id" value="<?= (int) $c['id'] ?>">
                        <p><b><?= $e(trim(($c['company_name'] ?: '') . ' ' . $c['first_name'] . ' ' . $c['last_name'])) ?></b><br>
                            <small class="kn-muted"><?= $e(trim($c['phone'] . ' ' . $c['email'])) ?></small></p>
                    <?php else: ?>
                        <div class="kn-ab-grid2">
                            <label class="kn-field"><span>Prénom</span><input type="text" name="first_name" value="<?= $e($v('first_name')) ?>" autocomplete="off"></label>
                            <label class="kn-field"><span>Nom</span><input type="text" name="last_name" value="<?= $e($v('last_name')) ?>" autocomplete="off"><?= $err('customer.last_name') ?></label>
                        </div>
                        <label class="kn-field"><span>Téléphone</span><input type="tel" name="phone" value="<?= $e($v('phone')) ?>" autocomplete="off"><?= $err('customer.phone') ?></label>
                        <label class="kn-field"><span>E-mail</span><input type="email" name="email" value="<?= $e($v('email')) ?>" autocomplete="off"><?= $err('customer.email') ?>
                            <small class="kn-muted">Pour le récapitulatif et le lien de suivi.</small></label>
                        <details class="kn-rq-more"<?= $v('company_name') !== '' ? ' open' : '' ?>>
                            <summary>Entreprise</summary>
                            <label class="kn-field"><span>Nom de l'entreprise</span><input type="text" name="company_name" value="<?= $e($v('company_name')) ?>"></label>
                        </details>
                    <?php endif; ?>
                </section>
                <section class="kn-cf-card" data-mode="home"<?= $mode === 'atelier' ? ' hidden' : '' ?>>
                    <h2>Adresse d'enlèvement</h2>
                    <div class="kn-rq-addr">
                        <label class="kn-field"><span>Rue</span><input type="text" name="street" value="<?= $e($v('street')) ?>"><?= $err('address.street') ?></label>
                        <label class="kn-field"><span>N°</span><input type="text" name="number" value="<?= $e($v('number')) ?>"><?= $err('address.number') ?></label>
                    </div>
                    <div class="kn-rq-addr">
                        <label class="kn-field"><span>Code postal</span><input type="text" name="postal_code" value="<?= $e($v('postal_code')) ?>" inputmode="numeric"><?= $err('address.postal_code') ?></label>
                        <label class="kn-field"><span>Localité</span><input type="text" name="city" value="<?= $e($v('city')) ?>"><?= $err('address.city') ?></label>
                    </div>
                </section>
                <section class="kn-cf-card">
                    <label class="kn-field"><span>Note interne (facultatif)</span><textarea name="notes" rows="2" maxlength="2000"><?= $e($v('notes')) ?></textarea></label>
                    <p class="kn-muted">Le client reçoit le récapitulatif par e-mail avec son lien de suivi.</p>
                    <button type="submit" class="kn-btn kn-btn-primary kn-mt-sm">Enregistrer la demande</button>
                </section>
            </aside>
        </form>
        <script src="/assets/admin-rug.js" defer></script>
<?php include __DIR__ . '/_bottom.php'; ?>
