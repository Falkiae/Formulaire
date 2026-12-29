<?php
/**
 * Vue : une rubrique des réglages (Entreprise, Réservation en ligne, Prix et
 * facturation). Les champs sont décrits dans SettingsController::FIELDS ;
 * chaque réglage est une ligne : ce qu'il fait à gauche, sa valeur à droite.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$sections = $data['sections'];
$page = (string) $data['page'];
$action = '/admin/reglages' . ($page === 'entreprise' ? '' : '/' . $page);
$wide = ['text', 'email', 'url', 'iban', 'secret', 'numformat'];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($data['page_title']) ?> · Réglages — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include __DIR__ . '/../_nav.php'; ?>

    <main class="kn-wrap kn-set">
        <h1><?= $e($data['page_title']) ?></h1>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['error'])): ?><p class="kn-alert kn-alert-error" role="alert"><?= $e($data['error']) ?></p><?php endif; ?>

        <form method="post" action="<?= $e($action) ?>" id="kn-set-form" enctype="multipart/form-data">
            <?= $data['csrf'] ?>

            <?php foreach ($sections as $title => $fields): ?>
                <?php $sid = 'kn-set-' . substr(md5($title), 0, 6); ?>
                <section class="kn-set-card" aria-labelledby="<?= $sid ?>">
                    <h2 id="<?= $sid ?>"><?= $e($title) ?></h2>

                    <?php foreach ($fields as $f): ?>
                        <?php
                        $id = $e($f['name']);
                        $describedBy = !empty($f['help']) ? ' aria-describedby="' . $id . '-help"' : '';
                        $isWide = in_array($f['type'], $wide, true) || $f['type'] === 'textarea';
                        ?>
                        <?php if ($f['type'] === 'services'): ?>
                            <fieldset class="kn-set-services"<?= $describedBy ?>>
                                <legend><?= $e($f['label']) ?></legend>
                                <div>
                                    <?php foreach ($f['services'] as $s): ?>
                                        <input type="hidden" name="<?= $id ?>_shown[]" value="<?= (int) $s['id'] ?>">
                                        <label><input type="checkbox" name="<?= $id ?>[]" value="<?= (int) $s['id'] ?>"<?= $s['on'] ? ' checked' : '' ?>> <?= $e($s['name']) ?></label>
                                    <?php endforeach; ?>
                                </div>
                                <p id="<?= $id ?>-help"><?= $e($f['help']) ?></p>
                            </fieldset>
                            <?php continue; ?>
                        <?php endif; ?>
                        <div class="kn-set-row<?= $isWide ? ' is-wide' : '' ?>">
                            <div class="kn-set-lab">
                                <label for="<?= $id ?>"><?= $e($f['label']) ?></label>
                                <?php if (!empty($f['help'])): ?><span id="<?= $id ?>-help"><?= $e($f['help']) ?></span><?php endif; ?>
                            </div>
                            <div class="kn-set-ctl">
                                <?php if ($f['type'] === 'textarea'): ?>
                                    <?php $isCode = str_contains($f['key'], 'html'); ?>
                                    <textarea id="<?= $id ?>" name="<?= $id ?>" rows="<?= $isCode ? 5 : 2 ?>"<?= $isCode ? ' class="kn-set-code"' : '' ?><?= $describedBy ?>><?= $e($f['value']) ?></textarea>

                                <?php elseif ($f['type'] === 'image'): ?>
                                    <div class="kn-set-image">
                                        <?php if ($f['value'] !== ''): ?>
                                            <img src="/uploads/<?= $e($f['value']) ?>" alt="" style="width:120px;height:90px;object-fit:cover;border-radius:6px;display:block;margin-bottom:6px;">
                                            <label class="kn-check"><input type="checkbox" name="<?= $id ?>_remove" value="1"> Retirer la photo</label>
                                        <?php endif; ?>
                                        <input type="file" id="<?= $id ?>" name="<?= $id ?>" accept="image/jpeg,image/png,image/webp"<?= $describedBy ?>>
                                    </div>

                                <?php elseif ($f['type'] === 'secret'): ?>
                                    <div class="kn-set-image">
                                    <input type="password" id="<?= $id ?>" name="<?= $id ?>" autocomplete="off"
                                           placeholder="<?= $f['is_set'] ? '•••••••• (clé enregistrée)' : 'Aucune clé enregistrée' ?>"<?= $describedBy ?>>
                                    <?php if (!empty($f['status'])): ?>
                                        <p class="kn-setting-status" style="margin:8px 0 0;font-size:13px;line-height:1.45;color:<?= $f['status']['ok'] ? 'var(--ok, #2F6640)' : 'var(--alert, #A33A2F)' ?>"><?= $e($f['status']['text']) ?></p>
                                    <?php endif; ?>
                                    </div>

                                <?php elseif ($f['type'] === 'select'): ?>
                                    <?php
                                    $opts = $f['options'];
                                    if ($f['value'] !== '' && !isset($opts[$f['value']])) {
                                        $opts = [$f['value'] => $f['value'] . ' minutes'] + $opts; // valeur actuelle hors liste
                                    }
                                    ?>
                                    <select id="<?= $id ?>" name="<?= $id ?>"<?= $describedBy ?>>
                                        <?php if ($f['value'] === ''): ?><option value="">—</option><?php endif; ?>
                                        <?php foreach ($opts as $v => $label): ?>
                                            <option value="<?= $e((string) $v) ?>"<?= (string) $v === $f['value'] ? ' selected' : '' ?>><?= $e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>

                                <?php else: ?>
                                    <?php
                                    $type = match ($f['type']) { 'email' => 'email', 'url' => 'url', 'date' => 'date', default => 'text' };
                                    $numeric = in_array($f['type'], ['int', 'money', 'percent'], true);
                                    $inputmode = $numeric ? ($f['type'] === 'int' ? 'numeric' : 'decimal') : null;
                                    $placeholder = match ($f['type']) { 'url' => 'https://…', 'iban' => 'BE00 0000 0000 0000', default => null };
                                    $shown = $f['type'] === 'iban' && $f['value'] !== '' ? trim(chunk_split($f['value'], 4, ' ')) : $f['value'];
                                    ?>
                                    <input type="<?= $type ?>" id="<?= $id ?>" name="<?= $id ?>" value="<?= $e($shown) ?>"
                                           class="<?= $numeric ? 'is-num' : '' ?>"
                                           <?= $inputmode ? 'inputmode="' . $inputmode . '"' : '' ?>
                                           <?= $placeholder ? 'placeholder="' . $e($placeholder) . '"' : '' ?>
                                           <?= $f['type'] === 'iban' ? 'autocomplete="off" spellcheck="false"' : '' ?><?= $describedBy ?>>
                                <?php endif; ?>
                                <?php if (!empty($f['suffix'])): ?><span class="kn-set-suffix"><?= $e($f['suffix']) ?></span><?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>

            <div class="kn-set-save">
                <span><?= match ($page) { 'entreprise' => 'Repris sur les factures, les e-mails et le formulaire.', 'comptabilite' => 'S\'applique aux prochaines factures.', 'pointage' => 'S\'applique au calcul des heures, y compris des journées passées.', default => 'Les changements s\'appliquent tout de suite au formulaire.' } ?></span>
                <button type="submit" class="kn-btn kn-btn-primary">Enregistrer</button>
            </div>
        </form>
    </main>
</body>
</html>
