<?php
/**
 * Vue : fiche tapis d'un client sur une page (lien direct, notification,
 * navigateur sans JavaScript). Même contenu que le panneau de droite.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$_rugTitle = 'Tapis de ' . \Keepnew\Rug\RugService::customerName($data['sheet']['o']);
$_rugMain = 'kn-ab';
include __DIR__ . '/_top.php';
?>
        <p class="kn-cf-back"><a href="/admin/tapis">← Tapis</a></p>
        <div class="kn-tp-page"><?php include __DIR__ . '/_sheet.php'; ?></div>
<?php include __DIR__ . '/_bottom.php'; ?>
