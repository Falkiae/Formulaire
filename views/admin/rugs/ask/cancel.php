<?php
/**
 * Fenêtre : annuler une demande tapis.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$o = $data['o'];
$held = (int) $data['held'];
if ($held > 0) {
    $data['title'] = 'Nous avons encore ' . $held . ' de ses tapis';
    $data['sub'] = 'Rendez-les au client avant d\'annuler.';
    include __DIR__ . '/over.php';

    return;
}
$_ask = ['title' => 'Annuler la demande de ' . $o['name'] . ' ?', 'sub' => 'Aucun message ne part au client : prévenez-le vous-même si besoin.', 'action' => '/admin/tapis/commande/' . $o['id'] . '/annuler'];
include __DIR__ . '/_open.php';
?>
            <label class="kn-field"><span>Raison (facultatif)</span><input type="text" name="reason" maxlength="200"></label>
<?php $_go = 'Annuler la demande';
$_danger = true;
$_keep = 'Garder';
include __DIR__ . '/_close.php'; ?>
