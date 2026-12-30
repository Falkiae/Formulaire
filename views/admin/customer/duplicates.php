<?php
/**
 * Vue : doublons possibles (même e-mail ou même téléphone) : fusionner ou
 * laisser séparées. « ?vue=separees » liste les fiches laissées séparées.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Support\DateFmt;

$eur = static function (int $c): string {
    return $c % 100 === 0 ? number_format($c / 100, 0, ',', ' ') . ' €' : number_format($c / 100, 2, ',', ' ') . ' €';
};
$canEdit = !empty($data['can_edit']);
$showKept = !empty($data['show_kept']);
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
        <p class="kn-cf-back"><a href="<?= $showKept ? '/admin/clients/doublons">‹ Doublons' : '/admin/clients">‹ Clients' ?></a></p>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error"><?= $e($data['error']) ?></p><?php endif; ?>

        <header class="kn-jl-head">
            <div>
                <?php if ($showKept): ?>
                    <h1>Fiches laissées séparées</h1>
                    <p class="kn-cl-sub">Elles partagent un e-mail ou un téléphone, mais vous avez choisi de ne pas les fusionner.</p>
                <?php else: ?>
                    <h1>Doublons possibles</h1>
                    <p class="kn-cl-sub">Fiches qui partagent le même e-mail ou le même téléphone.</p>
                <?php endif; ?>
            </div>
            <?php if (!$showKept && $data['kept_count'] > 0): ?>
                <a class="kn-btn kn-btn-ghost" href="/admin/clients/doublons?vue=separees">Fiches laissées séparées (<?= (int) $data['kept_count'] ?>)</a>
            <?php endif; ?>
        </header>

        <?php if ($data['groups'] === []): ?>
            <div class="kn-jl-empty"><p><?= $showKept ? 'Aucune fiche laissée séparée.' : ($data['kept_count'] > 0 ? 'Aucun doublon à vérifier.' : 'Aucun doublon : chaque e-mail et chaque téléphone n\'apparaît que sur une fiche.') ?></p></div>
        <?php elseif (!$showKept): ?>
            <div class="kn-dup-how">
                <p><b>La même personne ?</b> Choisissez la fiche à garder, puis fusionnez : prestations, adresses, notes et factures des autres fiches cochées passent dessus, et ces fiches sont supprimées. La fusion ne peut pas être annulée.</p>
                <?php if ($data['can_keep']): ?><p><b>Deux clients différents ?</b> Laissez les fiches séparées : elles ne changent pas et ne sont plus signalées. Vous pourrez revenir en arrière.</p><?php endif; ?>
            </div>
        <?php endif; ?>

        <?php foreach ($data['groups'] as $group): ?>
            <?php
            $names = [];
            foreach ($group['customers'] as $c) {
                $names[(int) $c['id']] = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')) ?: ((string) $c['company_name'] ?: '(sans nom)');
            }
            // Cochées d'office, sauf deux fiches déjà laissées séparées l'une de l'autre.
            $picked = [];
            foreach ($group['customers'] as $c) {
                if (array_intersect($c['apart'], $picked) === []) {
                    $picked[] = (int) $c['id'];
                }
            }
            ?>
            <form method="post" action="/admin/clients/<?= $showKept ? 'signaler' : 'fusionner' ?>" class="kn-dup-group">
                <?= $data['csrf'] ?>
                <?php foreach (array_keys($names) as $id): ?><input type="hidden" name="groupe[]" value="<?= $id ?>"><?php endforeach; ?>
                <h2><?= count($group['customers']) ?> fiches · <?= $e($group['reason']) ?></h2>
                <div class="kn-dup-list">
                    <?php foreach ($group['customers'] as $i => $c): ?>
                        <?php $id = (int) $c['id']; ?>
                        <div class="kn-dup-item<?= $showKept ? ' is-plain' : '' ?>">
                            <?php if (!$showKept): ?>
                                <label class="kn-dup-keep" title="Garder cette fiche">
                                    <input type="radio" name="garder" value="<?= $id ?>"<?= $i === 0 ? ' checked' : '' ?><?= $canEdit ? '' : ' disabled' ?>>
                                    <span>Garder</span>
                                </label>
                            <?php endif; ?>
                            <div class="kn-dup-who">
                                <a href="/admin/client/<?= $id ?>"><b><?= $e($names[$id]) ?></b></a>
                                <small><?= $e(implode(' · ', array_filter([(string) $c['phone'], (string) $c['email']]))) ?></small>
                                <small>Créée le <?= $e(DateFmt::eu($c['created_at'])) ?> · <?= (int) $c['bookings'] === 0 ? 'aucune commande' : (int) $c['bookings'] . ' commande' . ($c['bookings'] > 1 ? 's' : '') ?><?= (int) $c['spent_cents'] > 0 ? ' · ' . $e($eur((int) $c['spent_cents'])) : '' ?></small>
                                <?php if (!$showKept && $c['apart'] !== []): ?>
                                    <small class="kn-dup-apart">Déjà laissée séparée de <?= $e(implode(' et ', array_map(static fn (int $o): string => $names[$o], $c['apart']))) ?></small>
                                <?php endif; ?>
                            </div>
                            <?php if (!$showKept): ?>
                                <label class="kn-dup-pick">
                                    <input type="checkbox" name="fiches[]" value="<?= $id ?>"<?= in_array($id, $picked, true) ? ' checked' : '' ?><?= $canEdit ? '' : ' disabled' ?>>
                                    <span>Inclure</span>
                                </label>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($canEdit && $showKept): ?>
                    <div class="kn-dup-actions">
                        <button type="submit" class="kn-btn kn-btn-ghost">Signaler à nouveau</button>
                    </div>
                <?php elseif ($canEdit): ?>
                    <div class="kn-dup-actions">
                        <button type="submit" class="kn-btn kn-btn-primary" onclick="return confirm('Fusionner ces fiches ? Cette action ne peut pas être annulée.');">Fusionner les fiches cochées</button>
                        <?php if ($data['can_keep']): ?><button type="submit" class="kn-btn kn-btn-ghost" formaction="/admin/clients/separer">Laisser séparées</button><?php endif; ?>
                        <?php if (count($group['customers']) > 2): ?><span class="kn-cf-hint">Une fiche en trop dans la fusion ? Décochez « Inclure ».</span><?php endif; ?>
                    </div>
                <?php endif; ?>
            </form>
        <?php endforeach; ?>
    </main>
</body>
</html>
