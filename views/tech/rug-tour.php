<?php
/**
 * Vue : app technicien, tournée tapis (enlèvements et retours dans l'ordre).
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Rug\RugTourService;

$tour = $data['tour'];
$stops = $data['stops'];
$eur = static fn (int $c): string => str_replace(',00', '', number_format($c / 100, 2, ',', ' ')) . ' €';
$tel = static fn (?string $p): string => 'tel:' . preg_replace('/[^\d+]/', '', (string) $p);
$todo = array_values(array_filter($stops, static fn (array $s): bool => $s['status'] === 'planned'));
$done = array_values(array_filter($stops, static fn (array $s): bool => $s['status'] !== 'planned'));
$pickups = count(array_filter($stops, static fn (array $s): bool => $s['kind'] === 'pickup'));
$returns = count($stops) - $pickups;
$stLabel = ['done' => 'Fait', 'absent' => 'Absent', 'cancelled' => 'Annulé'];

$title = 'Tournée tapis';
include __DIR__ . '/_head.php';
?>
<body>
    <header class="tk-bar">
        <a class="tk-back" href="/tech?date=<?= $e((string) $tour['tour_date']) ?>" aria-label="Retour à ma journée">‹</a>
        <span class="tk-bar-title">
            <b>Tournée tapis</b>
            <span><?= $e(ucfirst(RugTourService::whenLabel((string) $tour['tour_date'], (string) $tour['window_from'], (string) $tour['window_to']))) ?></span>
        </span>
        <span class="tk-st <?= $tour['status'] === 'done' ? 'completed' : 'scheduled' ?>"><?= count($done) ?>/<?= count($stops) ?></span>
    </header>

    <main class="tk-main">
        <?php if (!empty($data['flash'])): ?><p class="tk-flash" role="status"><?= $e($data['flash']) ?></p><?php endif; ?>
        <?php if (!empty($data['flash_error'])): ?><p class="tk-flash is-error" role="alert"><?= $e($data['flash_error']) ?></p><?php endif; ?>

        <p class="tk-muted" style="margin:0;">Départ et retour à l'atelier · <?= $pickups ?> enlèvement<?= $pickups > 1 ? 's' : '' ?> · <?= $returns ?> retour<?= $returns > 1 ? 's' : '' ?></p>
        <?php $locked = $data['locked'] ?? null; ?>
        <?php if ($locked !== null): ?>
            <p class="tk-flash is-error" role="status"><?= $e($locked) ?></p>
        <?php endif; ?>

        <?php $taken = $data['rugs_taken'] ?? []; ?>
        <?php if ($taken !== []): ?>
            <section class="tk-card tk-rugvan" aria-labelledby="h-van">
                <h2 id="h-van"><?= count($taken) ?> tapis dans la camionnette</h2>
                <span class="tk-muted">À déposer à l'atelier en rentrant</span>
                <details<?= $todo === [] ? ' open' : '' ?>>
                    <summary class="tk-btn">J'ai déposé…</summary>
                    <form method="post" action="/tech/tapis/deposer">
                        <?= $data['csrf'] ?>
                        <input type="hidden" name="back" value="/tech/tapis/<?= (int) $tour['id'] ?>">
                        <p class="tk-label" style="margin:8px 0 4px;">Cochez les tapis que vous déposez maintenant</p>
                        <?php foreach ($taken as $r): ?>
                            <label class="tk-rug-skip"><input type="checkbox" name="rug_ids[]" value="<?= (int) $r['id'] ?>" checked> <b><?= $e((string) $r['number']) ?></b> · <?= (int) $r['length_cm'] ?> × <?= (int) $r['width_cm'] ?> cm · <?= $e(trim(($r['company_name'] ?: '') !== '' ? (string) $r['company_name'] : $r['first_name'] . ' ' . $r['last_name'])) ?></label>
                        <?php endforeach; ?>
                        <button class="tk-cta" type="submit">J'ai déposé les tapis cochés</button>
                    </form>
                </details>
            </section>
        <?php endif; ?>

        <?php if ($stops === []): ?>
            <p class="tk-empty">Aucun arrêt dans cette tournée.</p>
        <?php endif; ?>

        <?php if ($todo !== []): ?>
            <h2 class="tk-label">À faire</h2>
            <?php foreach ($todo as $i => $s): ?>
                <?php
                $name = trim(($s['company_name'] ?: '') !== '' ? (string) $s['company_name'] : $s['first_name'] . ' ' . $s['last_name']);
                $slot = $s['notified_slot'] ?: ($s['eta'] !== null ? RugTourService::halfHour((string) $s['eta']) : null);
                $due = (int) $s['total_cents'] + (int) $s['fee_cents'];
                ?>
                <div class="tk-card tk-rug-stop<?= $i === 0 ? ' tk-now' : '' ?>">
                    <a class="tk-now-link" href="/tech/tapis/arret/<?= (int) $s['id'] ?>">
                        <span class="tk-rug-kind is-<?= $e($s['kind']) ?>"><?= $s['kind'] === 'pickup' ? '↑ Enlèvement' : '↓ Retour' ?></span>
                        <span class="tk-big"><?= $slot !== null ? $e(RugTourService::halfHourLabel((string) $slot)) . ' · ' : '' ?><?= $e($name) ?></span>
                        <span><?= $e(trim(($s['street'] ?? '') . ' ' . ($s['number'] ?? '') . ', ' . ($s['postal_code'] ?? '') . ' ' . ($s['city'] ?? ''), ' ,')) ?></span>
                        <span><?= (int) $s['rugs'] ?> tapis<?= $s['kind'] === 'return' ? ' · à encaisser ' . $e($eur($due)) : '' ?></span>
                    </a>
                    <div class="tk-btns">
                        <a class="tk-btn" href="https://www.google.com/maps/dir/?api=1&amp;destination=<?= $e(urlencode(($s['lat'] && $s['lng']) ? $s['lat'] . ',' . $s['lng'] : trim(($s['street'] ?? '') . ' ' . ($s['number'] ?? '') . ' ' . ($s['postal_code'] ?? '') . ' ' . ($s['city'] ?? '')))) ?>" target="_blank" rel="noopener">Itinéraire</a>
                        <?php if (!empty($s['phone'])): ?><a class="tk-btn" href="<?= $e($tel($s['phone'])) ?>">Appeler</a><?php endif; ?>
                    </div>
                    <?php if ($i === 0 && $locked === null): ?>
                        <a class="tk-cta" href="/tech/tapis/arret/<?= (int) $s['id'] ?>"><?= $s['kind'] === 'pickup' ? 'Je suis arrivé : prendre les tapis' : 'Je suis arrivé : rendre les tapis' ?></a>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($done !== []): ?>
            <h2 class="tk-label">Terminés</h2>
            <?php foreach ($done as $s): ?>
                <a class="tk-row is-done" href="/tech/tapis/arret/<?= (int) $s['id'] ?>">
                    <b><?= $s['kind'] === 'pickup' ? '↑' : '↓' ?></b>
                    <span class="tk-row-body">
                        <b><?= $e(trim($s['first_name'] . ' ' . $s['last_name'])) ?></b>
                        <span><?= $e((string) ($s['city'] ?? '')) ?> · <?= (int) $s['rugs'] ?> tapis</span>
                    </span>
                    <span class="tk-st <?= $s['status'] === 'done' ? 'completed' : 'no_show' ?>"><?= $e($stLabel[$s['status']] ?? $s['status']) ?></span>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>
    </main>
</body>
</html>
