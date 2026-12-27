<?php
/** Signature au doigt. @var bool $signOptional @var callable $e */
?>
<section class="tk-card" aria-labelledby="h-sign">
    <input type="hidden" name="signature" data-sig-data>
    <div class="tk-sighead">
        <h2 id="h-sign">Signature du client<?= !empty($signOptional) ? ' <small class="tk-muted">facultatif</small>' : '' ?></h2>
        <button type="button" class="tk-link" data-sig-clear>Effacer</button>
    </div>
    <div class="tk-sigbox"><canvas data-sig aria-label="Zone de signature"></canvas><span data-sig-hint>« Travail réalisé, je suis satisfait »</span></div>
</section>
