<?php
/**
 * Vue : Réglages → Messages envoyés. Combien d'e-mails et de SMS sont partis
 * vers les clients, lesquels, et ceux qui ne sont pas arrivés.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Notification\SentMessages;

$nb = static fn (int $n): string => number_format($n, 0, ',', "\u{202F}");
$pl = static fn (int $n, string $one, string $many): string => number_format($n, 0, ',', "\u{202F}") . ' ' . ($n > 1 ? $many : $one);
$both = static fn (int $mail, int $sms): string => implode(' et ', array_filter([$mail > 0 || $sms === 0 ? $pl($mail, 'e-mail', 'e-mails') : '', $sms > 0 ? $nb($sms) . ' SMS' : '']));
$mail = $data['email'];
$sms = $data['sms'];
$rows = $data['rows'];
$shown = 8;
$first = 10;
$chevron = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg>';

$lines = [];
if ($mail['arrived'] > 0) {
    $lines[] = $pl($mail['arrived'], 'arrivé', 'arrivés');
    $lines[] = $pl($mail['opened'], 'ouvert', 'ouverts') . ' (' . round($mail['opened'] / $mail['arrived'] * 100) . "\u{00A0}%)";
    if ($mail['unknown'] > 0) {
        $lines[] = $nb($mail['unknown']) . ' sans retour de Brevo';
    }
} elseif ($mail['unknown'] > 0) {
    $lines[] = 'Brevo n\'a pas encore confirmé leur arrivée';
}
if ($mail['not_sent'] > 0) {
    $lines[] = $nb($mail['not_sent']) . ($mail['not_sent'] > 1 ? ' ne sont pas partis' : ' n\'est pas parti');
}

// Une seule ligne de repère, au-dessus de toutes les barres : la première
// valeur ronde qui atteint le maximum.
$top = max([1, ...array_map(static fn (array $b): int => $b['email'] + $b['sms'], $data['bars'])]);
$ten = 10 ** (int) floor(log10($top));
$scale = $top;
foreach ([1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $x) {
    if ($x * $ten >= $top && floor($x * $ten) === (float) ($x * $ten)) {
        $scale = (int) ($x * $ten);
        break;
    }
}
$pct = static fn (int $v): string => $v === 0 ? '0' : max(1.5, round($v / $scale * 84, 2)) . '%';
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Messages envoyés — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
    <link rel="stylesheet" href="/assets/admin-envois.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>
    <main class="kn-wrap kn-ms">
        <h1>Messages envoyés</h1>
        <p class="kn-muted kn-ms-sub">Tout ce qui est parti vers vos clients.<?= $data['test_mode'] ? ' Vos essais en mode test ne sont pas comptés.' : '' ?></p>

        <nav class="kn-ms-periods" aria-label="Période">
            <?php foreach (SentMessages::PERIODS as $k => $label): ?>
                <a href="/admin/messages-envoyes?periode=<?= $e($k) ?>"<?= $k === $data['period'] ? ' class="is-on" aria-current="page"' : '' ?>><?= $e($label) ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="kn-ms-totals">
            <section>
                <h2><i class="is-mail"></i>E-mails</h2>
                <b><?= $nb($mail['sent']) ?></b>
                <?php if ($lines !== []): ?><p><?= implode('<br>', array_map($e, $lines)) ?></p><?php endif; ?>
            </section>
            <section>
                <h2><i class="is-sms"></i>SMS</h2>
                <b><?= $nb($sms['sent']) ?></b>
                <?php if ($sms['not_sent'] > 0): ?>
                    <p><?= $nb($sms['not_sent']) . ($sms['not_sent'] > 1 ? ' ne sont pas partis' : ' n\'est pas parti') ?></p>
                <?php elseif ($sms['sent'] > 0): ?>
                    <p>Tous partis</p>
                <?php endif; ?>
            </section>
        </div>

        <?php if ($data['problems'] !== []): $n = $data['problem_count']; ?>
            <details class="kn-ms-bad">
                <summary>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3.500 2.500 20h19L12 3.500zM12 10v4.500M12 17.200v.1"/></svg>
                    <span><?= $nb($n) . ($n > 1 ? ' messages ne sont pas arrivés' : ' message n\'est pas arrivé') ?></span>
                    <u class="is-closed">Voir</u><u class="is-open">Fermer</u>
                </summary>
                <?php foreach ($data['problems'] as $i => $p): ?>
                    <div class="kn-ms-prob"<?= $i >= $first ? ' hidden' : '' ?>>
                        <span>
                            <b><?= $e($p['name']) ?></b>
                            <small><?= $p['channel'] === 'sms' ? 'SMS' : 'E-mail' ?> · <?= $e($p['label']) ?><?= $p['count'] > 1 ? ', et ' . $pl($p['count'] - 1, 'autre', 'autres') : '' ?></small>
                            <small class="is-why"><?= $e($p['reason']) ?><?= $p['detail'] !== '' ? ' : ' . $e(mb_strimwidth($p['detail'], 0, 140, '…')) : '' ?></small>
                        </span>
                        <?php if ($p['customer_id'] !== null): ?><a href="/admin/client/<?= (int) $p['customer_id'] ?>">Voir la fiche</a><?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <?php if (count($data['problems']) > $first): ?><button type="button" class="kn-ms-more" data-all="kn-ms-prob"><?= count($data['problems']) - $first > 1 ? 'Voir les ' . $nb(count($data['problems']) - $first) . ' autres clients' : 'Voir l\'autre client' ?></button><?php endif; ?>
            </details>
        <?php endif; ?>

        <?php if ($rows === []): ?>
            <p class="kn-ms-card kn-ms-none">Aucun message n'est parti sur cette période.</p>
        <?php else: ?>
            <section class="kn-ms-card">
                <h2>Par message</h2>
                <div class="kn-ms-row is-head" aria-hidden="true"><span></span><span><i class="is-mail"></i>E-mails</span><span><i class="is-sms"></i>SMS</span><span></span></div>
                <?php foreach ($rows as $i => $r): ?>
                    <button type="button" class="kn-ms-row" data-detail="<?= $e('/admin/messages-envoyes/detail?' . http_build_query(['periode' => $data['period'], 'message' => $r['key']])) ?>"<?= $i >= $shown ? ' hidden' : '' ?>>
                        <span><?= $e($r['label']) ?></span>
                        <?php foreach (['email' => 'e-mails', 'sms' => 'SMS'] as $c => $word): ?>
                            <em<?= $r[$c] === 0 ? ' class="is-zero"' : '' ?>><?= $r[$c] === 0 ? '<span aria-hidden="true">–</span>' : $nb($r[$c]) ?><span class="kn-visually-hidden"> <?= $r[$c] === 0 ? 'aucun ' : '' ?><?= $word ?></span></em>
                        <?php endforeach; ?>
                        <?= $chevron ?>
                    </button>
                <?php endforeach; ?>
                <?php if (count($rows) > $shown): ?><button type="button" class="kn-ms-more" data-all="kn-ms-row"><?= count($rows) - $shown > 1 ? 'Voir les ' . (count($rows) - $shown) . ' autres messages' : 'Voir l\'autre message' ?></button><?php endif; ?>
            </section>

            <section class="kn-ms-card kn-ms-chart">
                <h2><?= $data['by_month'] ? 'Mois par mois' : 'Jour par jour' ?></h2>
                <p data-read aria-live="polite">Touchez une barre pour voir le détail.</p>
                <div class="kn-ms-plot">
                    <span class="kn-ms-line" style="bottom:<?= $pct($scale) ?>"><span><?= $nb($scale) ?></span></span>
                    <?php foreach ($data['bars'] as $b): ?>
                        <?php if ($b['future']): ?><span></span><?php continue; endif; ?>
                        <button type="button" aria-label="<?= $e(ucfirst($b['long']) . ' : ' . $both($b['email'], $b['sms'])) ?>">
                            <?php if ($b['sms'] > 0): ?><i class="is-sms" style="height:<?= $pct($b['sms']) ?>"></i><?php endif; ?>
                            <?php if ($b['email'] > 0): ?><i class="is-mail" style="height:<?= $pct($b['email']) ?>"></i><?php endif; ?>
                        </button>
                    <?php endforeach; ?>
                </div>
                <div class="kn-ms-days<?= $data['by_month'] ? ' is-year' : (count($data['bars']) === 7 ? ' is-week' : '') ?>" aria-hidden="true"><?php foreach ($data['bars'] as $b): ?><span<?= $data['by_month'] ? ' data-l="' . $e(mb_strtoupper(mb_substr($b['short'], 0, 1))) . '"' : '' ?>><?= $e($b['short']) ?></span><?php endforeach; ?></div>
            </section>
        <?php endif; ?>
    </main>

    <dialog class="kn-ms-drawer" id="envoi" aria-labelledby="ms-titre"></dialog>
    <script src="/assets/admin-envois.js" defer></script>
</body>
</html>
