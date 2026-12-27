<?php
/** Messages en haut d'un écran. @var array<string,mixed> $data @var callable $e */
$flashOk = (string) ($data['flash'] ?? $data['ok'] ?? '');
$flashKo = (string) ($data['flash_error'] ?? $data['error'] ?? '');
?>
<?php if ($flashKo !== ''): ?><p class="tk-flash is-error" role="alert"><?= $e($flashKo) ?></p><?php endif; ?>
<?php if ($flashOk !== ''): ?><p class="tk-flash" role="status"><?= $e($flashOk) ?></p><?php endif; ?>
