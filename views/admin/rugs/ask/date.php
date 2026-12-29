<?php
/**
 * Fenêtre : choisir une date avec le client (tournée ou créneau à l'atelier).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugWords;
use Keepnew\Tech\Ui;

$o = $data['o'];
$n = (int) $data['count'];
$in = $data['kind'] === 'pickup';
$city = trim((string) $o['city']);
$choices = $data['choices'];
$first = array_slice($choices, 0, 3);
$rest = array_slice($choices, 3);
$what = $o['home']
    ? ($in ? 'On va chercher ' . $n . ' tapis chez ' . $o['name'] : 'On rapporte ' . $n . ' tapis chez ' . $o['name']) . ($city !== '' ? ', à ' . $city : '')
    : $o['name'] . ($in ? ' apporte ' . $n . ' tapis à l\'atelier' : ' vient chercher ' . $n . ' tapis à l\'atelier');
$_ask = ['title' => ($in ? ($o['pickup'] ?? $o['dropoff_on']) : ($o['return'] ?? $o['return_on'])) !== null ? 'Changer la date' : 'Choisir une date', 'sub' => $what, 'action' => '/admin/tapis/commande/' . $o['id'] . '/planifier', 'attr' => ' data-rug-date'];
include __DIR__ . '/_open.php';
$opt = static function (array $c, bool $on) use ($e, $o, $data): string {
    $when = RugWords::day($c['date'], $data['today'], true) . ', ' . RugWords::span($c['from'], $c['to']);
    $info = $o['home']
        ? ($c['clients'] > 0
            ? implode(' · ', array_filter([$c['who'] !== '' ? $c['who'] : 'technicien à choisir', RugWords::count((int) $c['clients'], 'client'), $c['full'] ? '' : 'il reste ' . RugWords::minutes(max(0, (int) $c['left']))]))
            : 'Encore vide · ' . ($c['who'] !== '' ? $c['who'] : 'technicien à choisir'))
        : '';
    $warn = $c['full'] ? ($c['clients'] > 0 ? 'Complet : la tournée dépasserait son horaire' : 'Trop loin pour cette tournée') : ($c['nobody'] ? 'Personne n\'est prévu à l\'atelier' : '');

    return '<label class="kn-ask-opt"><input type="radio" name="' . ($o['home'] ? 'tour_id' : 'slot') . '" value="' . $e($c['value']) . '" data-label="' . $e(RugWords::date($c['date'], $data['today'])) . '"' . ($c['sms'] ? ' data-sms' : '') . ($on ? ' checked' : '') . ' required><span><b>' . $e($when) . '</b>'
        . $e($info) . ($warn !== '' ? '<i class="kn-tp-warn">' . $e($warn) . '</i>' : '') . '</span></label>';
};
?>
            <input type="hidden" name="kind" value="<?= $in ? 'pickup' : 'return' ?>">
            <?php if ($o['phone'] !== ''): ?>
                <div class="kn-tp-box"><div><p>À appeler au</p><b><?= $e($o['phone']) ?></b></div><a class="kn-btn kn-btn-ghost" href="tel:<?= $e(preg_replace('/[^\d+]/', '', $o['phone'])) ?>"><?= Ui::icon('phone', 18) ?>Appeler</a></div>
            <?php endif; ?>
            <?php if ($choices === []): ?>
                <p><?= $o['home'] ? 'Aucune tournée à venir. Ajoutez une tournée exceptionnelle dans «&nbsp;Tournées et atelier&nbsp;».' : 'Aucun créneau à l\'atelier dans les réglages des tapis.' ?></p>
            <?php else: ?>
                <fieldset>
                    <legend class="kn-visually-hidden">Dates</legend>
                    <?php foreach ($first as $i => $c) { echo $opt($c, $i === 0 && !$c['full'] && !$c['nobody']); } ?>
                    <?php if ($rest !== []): ?>
                        <details class="kn-tp-later"><summary>Dates suivantes</summary><div><?php foreach ($rest as $c) { echo $opt($c, false); } ?></div></details>
                    <?php endif; ?>
                </fieldset>
                <?php if ($o['home']): ?><p class="kn-tp-hint" data-rug-sms>L'heure exacte part par SMS quand la tournée est validée.</p><p class="kn-tp-hint" data-rug-sms-now hidden>Cette tournée est déjà validée : le client reçoit son heure par SMS tout de suite.</p><?php endif; ?>
            <?php endif; ?>
<?php if ($choices === []): ?>
        </div>
        <footer><a class="kn-btn kn-btn-ghost" href="<?= $e($data['page']) ?>" data-ask-close>Fermer</a></footer>
    </form>
</<?= $_tag ?>>
<?php else:
    $_go = '<span data-rug-date-go>Enregistrer la date</span>';
    include __DIR__ . '/_close.php';
endif; ?>
