<?php
/**
 * Panneau d'un message : à qui, quand, bien arrivé ? Chargé par
 * admin-envois.js ; la suite de la liste ne renvoie que les lignes.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$nb = static fn (int $n): string => number_format($n, 0, ',', "\u{202F}");
$both = array_filter([
    $data['email'] > 0 ? $nb($data['email']) . ($data['email'] > 1 ? ' e-mails' : ' e-mail') : '',
    $data['sms'] > 0 ? $nb($data['sms']) . ' SMS' : '',
]);
?>
<?php if ($data['offset'] === 0): ?>
<header>
    <div>
        <h2 id="ms-titre"><?= $e($data['label']) ?></h2>
        <p><?= $e(implode(' et ', $both) . ' ' . $data['words']) ?></p>
    </div>
    <button type="button" class="kn-ms-x" data-close aria-label="Fermer"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
</header>
<div class="kn-ms-people">
<?php endif; ?>
    <?php foreach ($data['people'] as $p): ?>
        <div class="kn-ms-person">
            <span><?php if ($p['customer_id'] !== null): ?><a href="/admin/client/<?= (int) $p['customer_id'] ?>"><?= $e($p['name']) ?></a><?php else: ?><b><?= $e($p['name']) ?></b><?php endif; ?><small><?= $e($p['when']) ?></small></span>
            <small><?= $p['channel'] === 'sms' ? 'SMS' : 'E-mail' ?></small>
            <strong class="is-<?= $e($p['tone']) ?>"><?= $e($p['state']) ?></strong>
        </div>
    <?php endforeach; ?>
    <?php if ($data['next'] !== null): ?>
        <button type="button" class="kn-ms-more" data-next="<?= $e('/admin/messages-envoyes/detail?' . http_build_query(['periode' => $data['period'], 'message' => $data['key'], 'suite' => $data['next']])) ?>">Afficher les suivants</button>
    <?php endif; ?>
<?php if ($data['offset'] === 0): ?>
</div>
<?php endif; ?>
