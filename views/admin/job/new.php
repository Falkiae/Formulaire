<?php
/**
 * Vue : nouvelle prestation préparée par l'équipe (client, lieu, prestations),
 * puis planifiée par l'équipe ou envoyée au client pour qu'il choisisse sa date.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$old = $data['old'] ?? [];
$errors = $data['errors'] ?? [];
$customer = $data['customer'] ?? null;
$oc = $old['customer'] ?? [];
$oa = $old['address'] ?? [];
$mode = $old['mode'] ?? 'onsite';
$action = $old['action'] ?? (!empty($data['repeat']) ? 'repeat' : 'link');
$canRepeat = !empty($data['series_enabled']);
$channels = $old['channels'] ?? ['email'];
$err = static fn (string $k): ?string => $errors[$k] ?? null;
$init = [
    'customer' => $customer,
    'newCustomer' => ($old !== [] && empty($old['customer_id'])),
    'addressId' => (int) ($old['address_id'] ?? 0),
    'addressNew' => $old !== [] && (int) ($old['address_id'] ?? 0) === 0,
    'lines' => json_decode((string) ($old['lines_json'] ?? '[]'), true) ?: [],
];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Nouvelle prestation — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <style>
        .kn-new { max-width: 820px; }
        .kn-new.is-repeat { max-width: 1240px; }
        .kn-new:not(.is-repeat) .kn-two-side, .kn-new:not(.is-repeat) [data-new-repeat] { display: none; }
        .kn-new:not(.is-repeat) .kn-two-col { display: block; }
        .kn-new.is-repeat .kn-actions { display: none; }
        .kn-new .kn-two-side .kn-card h2 { margin: 0; font-size: 1.1rem; }
        .kn-new .kn-two-col { margin-top: 0; }
        .kn-new [data-new-repeat] { margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--kn-line); }
        .kn-new .kn-card { margin-top: var(--kn-space-4); }
        .kn-new h2 { font-size: 1.15rem; margin: 0 0 var(--kn-space-3); }
        .kn-new .kn-step-n { display: inline-grid; place-items: center; width: 26px; height: 26px; margin-right: 8px; border-radius: 50%; background: var(--kn-navy); color: #fff; font-size: .85rem; font-weight: 600; vertical-align: 2px; }
        .kn-new .kn-two { display: grid; gap: 0 var(--kn-space-4); grid-template-columns: 1fr; }
        @media (min-width: 640px) { .kn-new .kn-two { grid-template-columns: 1fr 1fr; } .kn-new .kn-street { grid-template-columns: 3fr 1fr; } .kn-new .kn-city { grid-template-columns: 1fr 2fr; } }
        .kn-new .kn-field input, .kn-new .kn-field select, .kn-new .kn-field textarea { width: 100%; }
        .kn-new .kn-field-error { color: var(--kn-alert); font-size: var(--kn-fs-small); margin: 4px 0 0; }
        .kn-new .kn-results { list-style: none; margin: 6px 0 0; padding: 0; border: 1px solid var(--kn-line); border-radius: 8px; overflow: hidden; }
        .kn-new .kn-results:empty { display: none; }
        .kn-new .kn-results button { display: block; width: 100%; padding: 10px 12px; border: 0; border-bottom: 1px solid var(--kn-line); background: var(--kn-surface); text-align: left; font: inherit; cursor: pointer; }
        .kn-new .kn-results li:last-child button { border-bottom: 0; }
        .kn-new .kn-results button:hover, .kn-new .kn-results button:focus-visible { background: var(--kn-cream, #F7F4EC); outline: none; }
        .kn-new .kn-results small { display: block; color: var(--kn-muted); }
        .kn-new [hidden] { display: none !important; }
        .kn-new .kn-chosen { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 12px 14px; border: 1px solid var(--kn-navy); border-radius: 8px; background: var(--kn-cream, #F7F4EC); }
        .kn-new .kn-chosen small { display: block; color: var(--kn-muted); }
        .kn-new .kn-choice { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border: 1px solid var(--kn-line); border-radius: 8px; margin-bottom: 8px; cursor: pointer; }
        .kn-new .kn-choice:has(> input[type=radio]:checked) { border-color: var(--kn-navy); background: var(--kn-cream, #F7F4EC); }
        .kn-new .kn-choice input { margin-top: 3px; }
        .kn-new .kn-choice small { display: block; color: var(--kn-muted); }
        .kn-new .kn-lines { width: 100%; border-collapse: collapse; margin-bottom: var(--kn-space-3); }
        .kn-new .kn-lines td { padding: 8px 6px; border-bottom: 1px solid var(--kn-line); vertical-align: top; }
        .kn-new .kn-lines td.kn-num { text-align: right; white-space: nowrap; }
        .kn-new .kn-lines small { display: block; color: var(--kn-muted); }
        .kn-new .kn-adder { padding: 12px 14px; border: 1px dashed var(--kn-line-strong); border-radius: 8px; }
        .kn-new .kn-extras label { display: flex; gap: 8px; align-items: center; margin: 4px 0; }
        .kn-new .kn-total { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; font-size: 1.1rem; }
        .kn-new .kn-total strong { font-size: 1.35rem; }
        .kn-new .kn-actions { position: sticky; bottom: 0; display: flex; justify-content: flex-end; gap: 12px; padding: 12px 0; background: var(--kn-bg, #fff); }
    </style>
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap kn-new<?= $action === 'repeat' ? ' is-repeat' : '' ?>" id="kn-new-page">
        <p><a href="/admin/prestations">← Prestations</a></p>
        <h1>Nouvelle prestation</h1>
        <p class="kn-muted">Pour une commande prise au téléphone ou après un devis. Ensuite, vous fixez la date vous-même, ou vous envoyez au client un lien pour qu'il la choisisse.</p>

        <?php if ($errors !== []): ?>
            <div class="kn-alert kn-alert-error" role="alert" style="display:block;">
                <strong>La prestation n'a pas été créée :</strong>
                <ul style="margin:6px 0 0;padding-left:20px;">
                    <?php foreach (array_unique(array_values($errors)) as $msg): ?><li><?= $e($msg) ?></li><?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="post" action="/admin/prestations/nouvelle" id="kn-new-form" class="kn-two-col" data-init="<?= $e(json_encode($init, JSON_UNESCAPED_UNICODE)) ?>" novalidate>
            <?= $data['csrf'] ?>
            <input type="hidden" name="customer_id" id="kn-customer-id" value="<?= (int) ($customer['id'] ?? 0) ?>">
            <input type="hidden" name="lines_json" id="kn-lines-json" value="<?= $e((string) ($old['lines_json'] ?? '[]')) ?>">

            <div>
            <section class="kn-card">
                <h2><span class="kn-step-n">1</span>Client</h2>
                <div id="kn-chosen" class="kn-chosen" hidden>
                    <div><strong id="kn-chosen-name"></strong><small id="kn-chosen-contact"></small></div>
                    <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" id="kn-change-customer">Changer</button>
                </div>
                <div id="kn-search-block">
                    <div class="kn-field" style="margin-bottom:6px;">
                        <label for="kn-customer-search">Rechercher un client existant</label>
                        <input type="search" id="kn-customer-search" placeholder="Nom, e-mail ou téléphone" autocomplete="off">
                    </div>
                    <ul class="kn-results" id="kn-results" role="listbox" aria-label="Clients trouvés"></ul>
                    <p class="kn-muted" id="kn-search-empty" hidden style="margin:6px 0 0;">Aucun client ne correspond.</p>
                    <p style="margin:12px 0 0;"><button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" id="kn-new-customer-btn">+ Nouveau client</button></p>
                </div>
                <div id="kn-new-customer" hidden style="margin-top:12px;">
                    <div class="kn-two">
                        <div class="kn-field"><label for="c_first">Prénom</label><input type="text" id="c_first" name="customer_first_name" value="<?= $e($oc['first_name'] ?? '') ?>" autocomplete="off"></div>
                        <div class="kn-field"><label for="c_last">Nom</label><input type="text" id="c_last" name="customer_last_name" value="<?= $e($oc['last_name'] ?? '') ?>" autocomplete="off">
                            <?php if ($m = $err('customer.last_name')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?></div>
                        <div class="kn-field"><label for="c_email">E-mail</label><input id="c_email" type="email" name="customer_email" value="<?= $e($oc['email'] ?? '') ?>" autocomplete="off">
                            <?php if ($m = $err('customer.email')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?></div>
                        <div class="kn-field"><label for="c_phone">Téléphone (pour le SMS)</label><input id="c_phone" type="tel" name="customer_phone" value="<?= $e($oc['phone'] ?? '') ?>" autocomplete="off"></div>
                        <div class="kn-field"><label for="c_company">Société (facultatif)</label><input type="text" id="c_company" name="customer_company" value="<?= $e($oc['company_name'] ?? '') ?>" autocomplete="off"></div>
                        <div class="kn-field"><label for="c_vat">N° de TVA (facultatif)</label><input type="text" id="c_vat" name="customer_vat" value="<?= $e($oc['vat_number'] ?? '') ?>" placeholder="BE 0417.497.106" maxlength="20" autocomplete="off" autocapitalize="characters">
                            <?php if ($m = $err('customer.vat_number')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?></div>
                    </div>
                </div>
                <?php if ($m = $err('customer')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?>
            </section>

            <section class="kn-card">
                <h2><span class="kn-step-n">2</span>Lieu de l'intervention</h2>
                <label class="kn-choice"><input type="radio" name="mode" value="onsite" <?= $mode === 'onsite' ? 'checked' : '' ?>><span><strong>Chez le client</strong><small>Le technicien se déplace.</small></span></label>
                <label class="kn-choice"><input type="radio" name="mode" value="workshop" <?= $mode === 'workshop' ? 'checked' : '' ?>><span><strong>À l'atelier de Visé</strong><small>Le client dépose le véhicule ou l'objet.</small></span></label>

                <div id="kn-onsite-block" style="margin-top:12px;">
                    <div id="kn-address-choices"></div>
                    <input type="hidden" name="address_id" id="kn-address-id" value="<?= (int) ($old['address_id'] ?? 0) ?>">
                    <div id="kn-new-address">
                        <div class="kn-two kn-street">
                            <div class="kn-field"><label for="a_street">Rue</label><input type="text" id="a_street" name="address_street" value="<?= $e($oa['street'] ?? '') ?>" autocomplete="off">
                                <?php if ($m = $err('address.street')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?></div>
                            <div class="kn-field"><label for="a_number">Numéro</label><input type="text" id="a_number" name="address_number" value="<?= $e($oa['number'] ?? '') ?>" autocomplete="off"></div>
                        </div>
                        <div class="kn-two kn-city">
                            <div class="kn-field"><label for="a_postal">Code postal</label><input type="text" id="a_postal" name="address_postal_code" inputmode="numeric" maxlength="4" value="<?= $e($oa['postal_code'] ?? '') ?>" autocomplete="off">
                                <?php if ($m = $err('address.postal_code')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?></div>
                            <div class="kn-field"><label for="a_city">Localité</label><input type="text" id="a_city" name="address_city" list="kn-localities" value="<?= $e($oa['city'] ?? '') ?>" autocomplete="off">
                                <datalist id="kn-localities"></datalist>
                                <?php if ($m = $err('address.city')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?></div>
                        </div>
                        <p class="kn-muted" id="kn-zone-note" hidden style="margin:-6px 0 12px;"></p>
                        <div class="kn-field"><label for="a_notes">Accès (étage, parking, code…) — facultatif</label><input type="text" id="a_notes" name="address_access_notes" value="<?= $e($oa['access_notes'] ?? '') ?>" autocomplete="off"></div>
                    </div>
                    <?php if ($m = $err('address')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?>
                </div>
            </section>

            <section class="kn-card">
                <h2><span class="kn-step-n">3</span>Prestations</h2>
                <table class="kn-lines" id="kn-lines" hidden><tbody></tbody></table>
                <p class="kn-muted" id="kn-lines-empty" style="margin:0 0 12px;">Aucune prestation pour l'instant.</p>

                <div class="kn-adder" id="kn-adder">
                    <div class="kn-field"><label for="kn-service">Ajouter une prestation</label>
                        <select id="kn-service"><option value="">Chargement du catalogue…</option></select></div>
                    <div class="kn-field" id="kn-variant-field" hidden><label for="kn-variant">Taille / formule</label><select id="kn-variant"></select></div>
                    <div class="kn-extras kn-field" id="kn-extras" hidden></div>
                    <div class="kn-row" style="align-items:flex-end;gap:12px;">
                        <div class="kn-field" style="margin:0;width:110px;"><label for="kn-qty">Quantité</label><input type="number" id="kn-qty" min="1" max="99" value="1"></div>
                        <button type="button" class="kn-btn kn-btn-ghost" id="kn-add-line" disabled>+ Ajouter</button>
                        <span class="kn-muted" id="kn-line-price"></span>
                    </div>
                </div>

                <div class="kn-total" style="margin-top:16px;">
                    <span>Total TVA comprise <small class="kn-muted" id="kn-total-detail"></small></span>
                    <strong id="kn-total">—</strong>
                </div>
                <?php if ($m = $err('lines')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?>
                <p class="kn-muted" style="font-size:.85rem;margin:8px 0 0;">Besoin d'un prix sur mesure ou d'une remise ? Ajustez-les sur la fiche du rendez-vous, juste après la création.</p>
            </section>

            <section class="kn-card">
                <h2><span class="kn-step-n">4</span>Note interne <span class="kn-muted" style="font-weight:400;font-size:.9rem;">(facultatif, jamais visible du client)</span></h2>
                <textarea name="note" rows="2" aria-label="Note interne" style="width:100%;padding:8px;border:1px solid var(--kn-line);border-radius:4px;font:inherit;"><?= $e($old['note'] ?? '') ?></textarea>
            </section>

            <section class="kn-card">
                <h2><span class="kn-step-n">5</span>La date</h2>
                <div class="kn-choice"><input type="radio" name="action" value="link" id="kn-act-link" <?= $action === 'link' ? 'checked' : '' ?>>
                    <div><label for="kn-act-link" style="cursor:pointer;"><strong>Le client choisit sa date</strong><small>Il reçoit un lien qui ouvre le formulaire directement sur le calendrier, avec ses prestations déjà prêtes. Relance automatique par e-mail s'il n'a pas choisi.</small></label>
                        <div class="kn-row" style="gap:16px;margin-top:8px;">
                            <label class="kn-check" style="margin:0;"><input type="checkbox" name="channels[]" value="email" id="kn-ch-email" <?= in_array('email', $channels, true) ? 'checked' : '' ?>> Par e-mail</label>
                            <label class="kn-check" style="margin:0;"><input type="checkbox" name="channels[]" value="sms" id="kn-ch-sms" <?= in_array('sms', $channels, true) ? 'checked' : '' ?>> Par SMS</label>
                        </div>
                        <?php if ($m = $err('channels')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?>
                        <p class="kn-util-info" data-new-util-link hidden><span class="kn-util-icos"><?= \Keepnew\Tech\Ui::icon('drop', 18) ?><?= \Keepnew\Tech\Ui::icon('plug', 18) ?></span><span>Le client devra d'abord répondre « Oui » à l'eau et l'électricité. Sinon, le lien lui propose l'atelier.</span></p>
                    </div>
                </div>
                <div class="kn-choice"><input type="radio" name="action" value="plan" id="kn-act-plan" <?= $action === 'plan' ? 'checked' : '' ?>>
                    <div style="flex:1;min-width:0;"><label for="kn-act-plan" style="cursor:pointer;"><strong>Je fixe la date moi-même</strong><small>Le choix du créneau s'ouvre sur la fiche, juste après. Le client reçoit sa confirmation.</small></label>
                        <div data-new-util-slot="plan"></div>
                    </div>
                </div>
                <?php if ($canRepeat): ?>
                    <div class="kn-choice"><input type="radio" name="action" value="repeat" id="kn-act-repeat" <?= $action === 'repeat' ? 'checked' : '' ?>>
                        <div style="flex:1;min-width:0;"><label for="kn-act-repeat" style="cursor:pointer;"><strong>Le rendez-vous se répète</strong><small>Vous fixez le rythme, les dates se calculent toutes seules.<span data-new-util-repeat hidden> L'eau et l'électricité se demandent une seule fois pour toute la série.</span></small></label>
                            <div data-new-util-slot="repeat"></div>
                            <div data-new-repeat>
                                <?php
                                $tomorrow = new \DateTimeImmutable('tomorrow', new \DateTimeZone('Europe/Brussels'));
                                $sr = $old['series'] ?? ['first_date' => $tomorrow->modify($tomorrow->format('w') === '0' ? '+1 day' : '+0 day')->format('Y-m-d')];
                                $srErrors = $errors;
                                $srTechs = $data['technicians'];
                                include dirname(__DIR__) . '/series/_rhythm.php';
                                include dirname(__DIR__) . '/series/_warn.php';
                                ?>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
                <div data-new-util hidden>
                    <?php $uaName = 'utilities'; $uaTitle = null; $uaValue = $old['utilities'] ?? null; include dirname(__DIR__) . '/_utilities_ask.php'; ?>
                    <?php if ($m = $err('utilities')): ?><p class="kn-field-error"><?= $e($m) ?></p><?php endif; ?>
                </div>
                <p class="kn-util-info" data-new-util-done hidden></p>
            </section>

            <?php if (!empty($data['can_mute'])): ?>
            <section class="kn-card">
                <h2><span class="kn-step-n">6</span>Prévenir le client</h2>
                <?php
                $nfOn = ($old['notify'] ?? true) !== false;
                $nfTextOn = 'Confirmation, rappels, changement de date, technicien en route.';
                $nfTextOff = 'Ni confirmation, ni rappel, ni changement de date pour ce rendez-vous. Vous prévenez le client vous-même.';
                include dirname(__DIR__) . '/_notify_field.php';
                ?>
                <p class="kn-muted kn-ntf-foot">Seul le ticket TVA ou la facture part toujours par e-mail, après la prestation.</p>
            </section>
            <?php endif; ?>

            <div class="kn-actions">
                <p class="kn-muted" data-new-hint style="margin:0 auto 0 0;align-self:center;"></p>
                <a class="kn-btn kn-btn-ghost" href="/admin/prestations">Annuler</a>
                <button type="submit" class="kn-btn kn-btn-primary" id="kn-submit">Créer et envoyer le lien</button>
            </div>
            </div>
            <?php if ($canRepeat): ?>
                <aside class="kn-two-side">
                    <?php
                    $spKind = 'create';
                    $spSeries = 0;
                    $spRows = (string) ($old['rows_json'] ?? '');
                    $spEmail = 'Envoyer au client <b>un seul e-mail</b> avec toutes les dates';
                    $spTechs = $data['technicians'];
                    include dirname(__DIR__) . '/series/_preview.php';
                    ?>
                </aside>
            <?php endif; ?>
        </form>
    </main>

    <script src="/assets/admin-notify.js"></script>
    <script src="/assets/admin-job-new.js"></script>
    <script src="/assets/admin-series.js"></script>
</body>
</html>
