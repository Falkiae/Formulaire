<?php
/** « Silence la nuit ». @var array<string,mixed> $data @var callable $e */
?>
<label class="kp-row">
    <span><b>Silence la nuit</b><small>De 21 h à 7 h. Ce qui arrive entre-temps est annoncé à 7 h.</small></span>
    <input type="checkbox" role="switch" class="kp-sw" data-push-quiet<?= $data['choices']['quiet'] ? ' checked' : '' ?>>
</label>
