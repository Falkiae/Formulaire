<?php
/**
 * Vue : demande reçue par téléphone (devis, terrasse, rappel).
 * Le client est retrouvé par e-mail ou téléphone s'il existe déjà.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Request\RequestService as RS;

$old = $data['old'];
$errors = $data['errors'];
$c = $data['customer'];
$v = static fn (string $k, string $d = ''): string => isset($old[$k]) && is_scalar($old[$k]) ? (string) $old[$k] : $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<small class="kn-field-error">' . htmlspecialchars((string) $errors[$k], ENT_QUOTES) . '</small>' : '';
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Demande par téléphone — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/_nav.php'; ?>

    <main class="kn-wrap kn-ab kn-rq">
        <p class="kn-cf-back"><a href="/admin/demandes">← Demandes</a></p>
        <header class="kn-ab-head">
            <div>
                <h1>Demande reçue par téléphone</h1>
                <p class="kn-cl-sub">Si le client existe déjà (même e-mail ou même téléphone), la demande est ajoutée à sa fiche.</p>
            </div>
        </header>
        <?php if ($errors !== []): ?><p class="kn-alert kn-alert-error">Vérifiez les champs signalés.</p><?php endif; ?>

        <form method="post" action="/admin/demandes" enctype="multipart/form-data" class="kn-cf-grid">
            <?= $data['csrf'] ?>
            <div class="kn-cf-side">
                <section class="kn-cf-card">
                    <h2>La demande</h2>
                    <fieldset class="kn-rq-kinds">
                        <legend class="kn-visually-hidden">Type de demande</legend>
                        <?php foreach (RS::KINDS as $k => $label): ?>
                            <label><input type="radio" name="kind" value="<?= $e($k) ?>"<?= $v('kind', 'quote') === $k ? ' checked' : '' ?>> <?= $e($label) ?></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <div class="kn-ab-grid2">
                        <label class="kn-field"><span>Service</span>
                            <select name="service_id">
                                <option value="">—</option>
                                <?php foreach ($data['services'] as $s): ?>
                                    <option value="<?= (int) $s['id'] ?>"<?= $v('service_id') === (string) $s['id'] ? ' selected' : '' ?>><?= $e((string) $s['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="kn-field"><span>Intitulé</span>
                            <input type="text" name="title" value="<?= $e($v('title')) ?>" maxlength="190" placeholder="ex. Polissage d'une caravane">
                        </label>
                    </div>
                    <label class="kn-field"><span>Ce que le client a expliqué</span>
                        <textarea name="message" rows="5" maxlength="5000"><?= $e($v('message')) ?></textarea>
                    </label>
                    <label class="kn-field"><span>Prix annoncé ou estimé (TVAC, facultatif)</span>
                        <input type="text" name="estimate" value="<?= $e($v('estimate')) ?>" inputmode="decimal" placeholder="0,00">
                    </label>
                    <div class="kn-rq-files">
                        <span>Photos (facultatif, 5 au plus)</span>
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                            <input type="file" name="photo<?= $i ?>" accept="image/jpeg,image/png,image/webp" aria-label="Photo <?= $i ?>">
                        <?php endfor; ?>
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
                            <small class="kn-muted">Nécessaire pour envoyer un devis.</small></label>
                        <details class="kn-rq-more"<?= $v('company_name') !== '' ? ' open' : '' ?>>
                            <summary>Entreprise</summary>
                            <label class="kn-field"><span>Nom de l'entreprise</span><input type="text" name="company_name" value="<?= $e($v('company_name')) ?>"></label>
                            <label class="kn-field"><span>N° de TVA</span><input type="text" name="vat_number" value="<?= $e($v('vat_number')) ?>" placeholder="BE0123456789"><?= $err('customer.vat_number') ?></label>
                        </details>
                    <?php endif; ?>
                </section>
                <section class="kn-cf-card">
                    <h2>Lieu</h2>
                    <div class="kn-rq-addr">
                        <label class="kn-field"><span>Rue</span><input type="text" name="street" value="<?= $e($v('street')) ?>"></label>
                        <label class="kn-field"><span>N°</span><input type="text" name="number" value="<?= $e($v('number')) ?>"></label>
                    </div>
                    <div class="kn-rq-addr">
                        <label class="kn-field"><span>Code postal</span><input type="text" name="postal_code" value="<?= $e($v('postal_code')) ?>" inputmode="numeric"><?= $err('address.postal_code') ?></label>
                        <label class="kn-field"><span>Localité</span><input type="text" name="city" value="<?= $e($v('city')) ?>"></label>
                    </div>
                    <p class="kn-muted">La localité seule suffit si l'adresse n'est pas encore connue.</p>
                </section>
                <section class="kn-cf-card">
                    <label class="kn-check"><input type="checkbox" name="notify" value="1"<?= $v('notify') === '1' ? ' checked' : '' ?>> Envoyer au client l'e-mail « Demande bien reçue »</label>
                    <button type="submit" class="kn-btn kn-btn-primary kn-mt-sm">Enregistrer la demande</button>
                </section>
            </aside>
        </form>
    </main>
</body>
</html>
