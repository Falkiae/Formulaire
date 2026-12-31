<?php
/**
 * Fiche d'une prestation : l'eau et l'électricité du client.
 * « Oui » : une ligne discrète. Il en manque : deux choix, l'atelier ou
 * l'annulation. L'affichage de l'un ou l'autre se fait dans
 * admin-reschedule.js, rien ne s'enregistre avant un vrai choix.
 *
 * @var array<string, mixed> $data
 * @var array<string, mixed> $j
 * @var callable $e
 */
use Keepnew\Support\Money;
use Keepnew\Tech\Ui;

$ut = $data['utilities'] ?? ['needed' => false];
$utActive = !empty($ut['needed']) && $j['mode'] === 'onsite'
    && (in_array($j['status'], ['scheduled', 'en_route'], true)
        || ($j['status'] === 'unscheduled' && ($ut['status'] !== 'unknown' || !empty($data['utilities_open'])))
        || ($j['status'] === 'no_show' && $ut['status'] === 'missing'));
if (!$utActive) {
    return;
}
$utOffer = $ut['offer'] ?? ['possible' => false, 'reason' => ''];
$utOpen = $ut['status'] === 'missing' || !empty($data['utilities_open']);
$utPrice = (int) ($utOffer['then_cents'] ?? 0) === (int) ($utOffer['now_cents'] ?? 0)
    ? 'Même prix.'
    : Money::format((int) $utOffer['then_cents']) . ' au lieu de ' . Money::format((int) $utOffer['now_cents']) . '.';
?>
<div data-util-block>
    <?php if ($ut['status'] !== 'missing'): ?>
        <div class="kn-util-row" data-util-row <?= $utOpen ? 'hidden' : '' ?>>
            <?php if ($ut['status'] === 'yes'): ?>
                <span class="kn-util-ok"><?= Ui::icon('check', 20) ?></span>
                <p><b>Eau et électricité sur place</b> <small>· <?= $e($ut['detail']) ?></small></p>
                <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-util-open>Il en manque finalement</button>
            <?php else: ?>
                <span class="kn-util-icos"><?= Ui::icon('drop', 18) ?><?= Ui::icon('plug', 18) ?></span>
                <p><b>Le client peut-il fournir l'eau et l'électricité ?</b> <small><?= $j['status'] === 'unscheduled' ? 'À demander avant de fixer la date.' : 'Rendez-vous pris avant la nouvelle règle, à vérifier une fois.' ?></small></p>
                <button type="button" class="kn-btn kn-btn-ghost kn-btn-sm" data-util-open>Non</button>
                <form method="post" action="/admin/job/<?= (int) $j['id'] ?>/eau">
                    <?= $data['csrf'] ?>
                    <button type="submit" class="kn-btn kn-btn-primary kn-btn-sm">Oui, sur place</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <section class="kn-util-stop" data-util-stop <?= $utOpen ? '' : 'hidden' ?>>
        <h3>Pas d'eau ou pas d'électricité : que fait-on ?</h3>
        <p>Le rendez-vous ne peut pas rester à domicile.</p>
        <div class="kn-util-picks">
            <?php if ($utOffer['possible']): ?>
                <button type="button" class="kn-util-pick is-main" data-util-workshop>
                    <span><?= Ui::icon('pin', 22) ?></span>
                    <span><b>Passer à l'atelier</b><small><?= $e($utPrice) ?> Vous choisissez l'heure, puis <?= !empty($data['muted']) ? 'vous prévenez le client vous-même' : 'le client reçoit la nouvelle adresse' ?>.</small></span>
                </button>
            <?php else: ?>
                <div class="kn-util-pick is-off">
                    <span><?= Ui::icon('pin', 22) ?></span>
                    <span><b>L'atelier n'est pas possible tel quel</b><small><?= $e($utOffer['reason']) ?><?= !empty($utOffer['blocked']) ? ' Retirez le véhicule de cette prestation, puis créez-lui un rendez-vous à l\'atelier.' : '' ?></small></span>
                </div>
            <?php endif; ?>
            <a class="kn-util-pick is-danger" href="/admin/annuler/prestation/<?= (int) $j['id'] ?>" data-ask>
                <span><?= Ui::icon('x', 22) ?></span>
                <span><b>Annuler la prestation</b><small><?= !empty($data['muted']) ? 'Le client n\'est pas prévenu.' : 'Vous choisissez de prévenir le client ou non.' ?></small></span>
            </a>
        </div>
        <?php if ($ut['status'] !== 'missing'): ?>
            <button type="button" class="kn-util-back" data-util-back>Revenir en arrière</button>
        <?php else: ?>
            <form method="post" action="/admin/job/<?= (int) $j['id'] ?>/eau">
                <?= $data['csrf'] ?>
                <button type="submit" class="kn-util-back">Finalement, le client a l'eau et l'électricité</button>
            </form>
        <?php endif; ?>
    </section>
</div>
