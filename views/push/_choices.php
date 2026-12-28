<?php
/**
 * Interrupteurs d'une famille de notifications.
 *
 * @var list<string> $list
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Push\Kinds;
?>
<?php foreach ($list as $kind): ?>
    <?php [, $kindLabel, $kindHint] = Kinds::ALL[$kind]; ?>
    <label class="kp-row">
        <span><b><?= $e($kindLabel) ?></b><small><?= $e($kindHint) ?></small></span>
        <input type="checkbox" role="switch" class="kp-sw" data-push-kind="<?= $e($kind) ?>"<?= in_array($kind, $data['choices']['muted'], true) ? '' : ' checked' ?>>
    </label>
<?php endforeach; ?>
