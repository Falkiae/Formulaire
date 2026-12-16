<?php
/**
 * Vue : doublons possibles (même e-mail ou même téléphone) et fusion.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;

$eur = static function (int $c): string {
    return $c % 100 === 0 ? number_format($c / 100, 0, ',', ' ') . ' €' : number_format($c / 100, 2, ',', ' ') . ' €';
};
$canEdit = !empty($data['can_edit']);
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Doublons — Clients — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>

    <main class="kn-wrap kn-jl kn-dup">
        <p class="kn-cf-back"><a href="/admin/clients">‹ Clients</a></p>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error"><?= $e($data['error']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <h1>Doublons possibles</h1>
                <p class="kn-cl-sub">Fiches qui partagent le même e-mail ou le même téléphone.</p>
            </div>
        </header>

        <?php if ($data['groups'] === []): ?>
            <div class="kn-jl-empty"><p>Aucun doublon : chaque e-mail et chaque téléphone n'apparaît que sur une fiche.</p></div>
        <?php else: ?>
            <p class="kn-dup-how">
                Choisissez la fiche à <b>garder</b>. Les autres fiches cochées y sont fusionnées : leurs prestations, adresses, notes et factures passent sur la fiche gardée, ses champs vides sont complétés, puis les doublons sont supprimés. <b>La fusion ne peut pas être annulée.</b>
            </p>

            <?php foreach ($data['groups'] as $g => $group): ?>
                <form method="post" action="/admin/clients/fusionner" class="kn-dup-group" onsubmit="return confirm('Fusionner ces fiches ? Cette action ne peut pas être annulée.');">
                    <?= $data['csrf'] ?>
                    <h2><?= count($group['customers']) ?> fiches · <?= $e($group['reason']) ?></h2>
                    <div class="kn-dup-list">
                        <?php foreach ($group['customers'] as $i => $c): ?>
                            <?php $name = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')) ?: (string) $c['company_name']; ?>
                            <div class="kn-dup-item">
                                <label class="kn-dup-keep" title="Garder cette fiche">
                                    <input type="radio" name="garder" value="<?= (int) $c['id'] ?>"<?= $i === 0 ? ' checked' : '' ?><?= $canEdit ? '' : ' disabled' ?>>
                                    <span>Garder</span>
                                </label>
                                <div class="kn-dup-who">
                                    <a href="/admin/client/<?= (int) $c['id'] ?>"><b><?= $e($name !== '' ? $name : '(sans nom)') ?></b></a>
                                    <small><?= $e(implode(' · ', array_filter([(string) $c['phone'], (string) $c['email']]))) ?></small>
                                    <small>Créée le <?= $e(DateFmt::eu($c['created_at'])) ?> · <?= (int) $c['bookings'] === 0 ? 'aucune commande' : (int) $c['bookings'] . ' commande' . ($c['bookings'] > 1 ? 's' : '') ?><?= (int) $c['spent_cents'] > 0 ? ' · ' . $e($eur((int) $c['spent_cents'])) : '' ?></small>
                                </div>
                                <label class="kn-dup-pick">
                                    <input type="checkbox" name="fiches[]" value="<?= (int) $c['id'] ?>" checked<?= $canEdit ? '' : ' disabled' ?>>
                                    <span>Inclure</span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($canEdit): ?>
                        <div class="kn-dup-actions">
                            <button type="submit" class="kn-btn kn-btn-primary">Fusionner les fiches cochées</button>
                            <span class="kn-cf-hint">Décochez « Inclure » si deux personnes différentes partagent ce contact.</span>
                        </div>
                    <?php endif; ?>
                </form>
            <?php endforeach; ?>
        <?php endif; ?>
    </main>
</body>
</html>
