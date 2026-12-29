<?php
/**
 * La liste de la cloche, jour par jour : la page du téléphone et le panneau
 * de l'ordinateur.
 *
 * @var array{lines: list<array{type:string, title:string, body:string, url:string, day:string, time:string, new:bool}>} $data
 * @var callable $e
 */
use Keepnew\Push\Kinds;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Tech\Ui;

$today = Clock::format(Clock::nowUtc(), 'Y-m-d');
$yesterday = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
$days = [];
foreach ($data['lines'] as $l) {
    $days[$l['day']][] = $l;
}
?>
<?php if ($days === []): ?>
    <p class="kb-empty">Rien pour l'instant. Ce qui change s'affichera ici.</p>
<?php endif; ?>
<?php foreach ($days as $day => $list): ?>
    <section class="kb-day">
        <h2><?= $day === $today ? 'Aujourd\'hui' : ($day === $yesterday ? 'Hier' : $e(ucfirst(DateFmt::long($day, false)))) ?></h2>
        <ul>
            <?php foreach ($list as $l): ?>
                <li><a class="kb-row<?= $l['new'] ? ' is-new' : '' ?><?= $l['type'] === 'callback' ? ' is-warn' : '' ?>" href="<?= $e($l['url']) ?>">
                    <span class="kb-ico"><?= Ui::icon(Kinds::ICONS[$l['type']] ?? 'bell', 20) ?></span>
                    <span class="kb-text"><b><?= $e($l['title']) ?></b><?= $e(str_replace(' €', "\u{00A0}€", $l['body'])) ?></span>
                    <span class="kb-time"><?php if ($l['new']): ?><span class="kb-hid">Nouveau, </span><?php endif; ?><?= $e($l['time']) ?></span>
                </a></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>
