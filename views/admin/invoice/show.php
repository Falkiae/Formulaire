<?php
/**
 * Vue : une facture, mise en page pour l'impression (ou « Enregistrer en PDF »
 * depuis la fenêtre d'impression du navigateur).
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Admin\FinanceService;
use Keepnew\Support\DateFmt;

$inv = $data['invoice'];
$co = $data['company'];
$cu = $data['customer'];
$ad = $data['address'];
$eur = static fn (int $c): string => number_format($c / 100, 2, ',', ' ') . ' €';
$qty = static function ($q): string {
    $f = (float) $q;

    return floor($f) === $f ? (string) (int) $f : number_format($f, 2, ',', '');
};
$customerName = trim((string) ($cu['company_name'] ?? '')) !== ''
    ? (string) $cu['company_name']
    : trim(($cu['first_name'] ?? '') . ' ' . ($cu['last_name'] ?? ''));
$contactName = trim(($cu['first_name'] ?? '') . ' ' . ($cu['last_name'] ?? ''));
$linesSum = 0;
foreach ($data['lines'] as $l) {
    $linesSum += (int) $l['line_total_cents'];
}
$subtotal = (int) $inv['subtotal_cents'];
$adjust = $subtotal - $linesSum;
$vatPct = rtrim(rtrim(number_format(((int) $inv['vat_rate_bp']) / 100, 2, ',', ''), '0'), ',');
$iban = trim(chunk_split(str_replace(' ', '', (string) ($co['company.iban'] ?? '')), 4, ' '));
$simplified = $inv['invoice_type'] === 'simplified';
$paid = $data['paid'];
$coLines = array_values(array_filter([
    trim((string) ($co['company.address'] ?? '')),
    !empty($co['company.vat']) ? 'TVA ' . $co['company.vat'] : '',
    implode(' · ', array_filter([(string) ($co['company.phone'] ?? ''), (string) ($co['company.email'] ?? '')])),
], static fn (string $v): bool => $v !== ''));
$toLines = array_values(array_filter([
    $customerName !== $contactName ? $contactName : '',
    $ad !== null ? trim($ad['street'] . ' ' . ($ad['number'] ?? '') . (!empty($ad['box']) ? ' bte ' . $ad['box'] : '')) : '',
    $ad !== null ? trim($ad['postal_code'] . ' ' . $ad['city']) : '',
    !empty($cu['vat_number']) ? 'TVA ' . $cu['vat_number'] : '',
], static fn (string $v): bool => $v !== ''));
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Facture <?= $e((string) $inv['number']) ?> — <?= $e($customerName) ?></title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #ECE7DA; color: #1B2A4A; font-family: var(--kn-font-body, "Jost", system-ui, sans-serif); font-size: 14px; line-height: 1.45; }
        .bar { display: flex; gap: 8px; justify-content: center; align-items: center; flex-wrap: wrap; padding: 14px 16px; }
        .bar button, .bar a { display: inline-flex; align-items: center; min-height: 40px; padding: 0 16px; border-radius: 10px; border: 1px solid #C9C2AF; background: #fff; color: #1B2A4A; font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; }
        .bar button { background: #1B2A4A; border-color: #1B2A4A; color: #fff; }
        .bar small { flex-basis: 100%; text-align: center; color: #5C6479; }
        .sheet { width: min(210mm, calc(100% - 32px)); margin: 0 auto 32px; padding: 18mm 16mm; background: #fff; box-shadow: 0 6px 24px rgba(27, 42, 74, .12); }
        header { display: flex; justify-content: space-between; gap: 24px; flex-wrap: wrap; }
        .co b, .to b { display: block; }
        .co b { font-family: var(--kn-font-display, "Playfair Display", serif); font-size: 22px; }
        .co, .meta { white-space: pre-line; }
        .meta { text-align: right; }
        .meta h1 { margin: 0 0 6px; font-family: var(--kn-font-display, "Playfair Display", serif); font-size: 26px; }
        .meta dl { margin: 0; display: grid; grid-template-columns: auto auto; gap: 2px 12px; justify-content: end; }
        .meta dt { color: #5C6479; }
        .meta dd { margin: 0; font-weight: 600; }
        .to { margin: 28px 0 22px; padding: 14px 16px; border: 1px solid #E4DECF; border-radius: 10px; max-width: 360px; white-space: pre-line; }
        .to span { display: block; font-size: 12px; text-transform: uppercase; letter-spacing: .05em; color: #5C6479; margin-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #5C6479; border-bottom: 2px solid #1B2A4A; padding: 8px 6px; }
        td { padding: 9px 6px; border-bottom: 1px solid #EFEAE0; vertical-align: top; }
        .n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .tot { margin-left: auto; margin-top: 12px; width: min(300px, 100%); }
        .tot td { border: 0; padding: 4px 6px; }
        .tot tr.grand td { border-top: 2px solid #1B2A4A; padding-top: 8px; font-size: 17px; font-weight: 700; }
        .pay { margin-top: 26px; padding: 14px 16px; border-radius: 10px; background: #F7F4EC; }
        .pay.is-paid { background: #EAF5EE; color: #1E6B3C; }
        footer { margin-top: 34px; padding-top: 10px; border-top: 1px solid #E4DECF; font-size: 12px; color: #5C6479; text-align: center; }
        .warn { margin: 0 auto 12px; width: min(210mm, calc(100% - 32px)); padding: 10px 14px; border-radius: 10px; background: #FEF3E2; color: #9A4A0B; }
        @media (max-width: 600px) { .sheet { padding: 20px 16px; } .meta { text-align: left; } .meta dl { justify-content: start; } }
        @media print {
            @page { size: A4; margin: 14mm; }
            body { background: #fff; }
            .bar, .warn { display: none; }
            .sheet { width: auto; margin: 0; padding: 0; box-shadow: none; }
        }
    </style>
</head>
<body>
    <div class="bar">
        <button type="button" onclick="window.print()">Imprimer ou enregistrer en PDF</button>
        <a href="/admin/factures">Retour aux factures</a>
        <small>Dans la fenêtre d'impression, choisissez « Enregistrer au format PDF » pour l'envoyer par e-mail.</small>
    </div>
    <?php if (trim((string) ($co['company.address'] ?? '')) === ''): ?>
        <p class="warn">L'adresse de votre siège n'apparaît pas : saisissez-la dans <a href="/admin/reglages/entreprise">Réglages → Entreprise</a>.</p>
    <?php endif; ?>

    <article class="sheet">
        <header>
            <div class="co"><b><?= $e((string) ($co['company.name'] ?? 'Keepnew SRL')) ?></b><?= $e(implode("\n", $coLines)) ?></div>
            <div class="meta">
                <h1><?= $simplified ? 'Facture simplifiée' : 'Facture' ?></h1>
                <dl>
                    <dt>Numéro</dt><dd><?= $e((string) $inv['number']) ?></dd>
                    <dt>Date</dt><dd><?= $e(DateFmt::eu($inv['issued_at'])) ?></dd>
                    <?php if ($data['service_date'] !== null): ?>
                        <dt>Prestation du</dt><dd><?= $e(DateFmt::eu($data['service_date'])) ?></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </header>

        <div class="to"><span>Facturé à</span><b><?= $e($customerName) ?></b><?= $e(implode("\n", $toLines)) ?></div>

        <table>
            <thead><tr><th>Description</th><th class="n">Qté</th><th class="n">Prix unitaire HTVA</th><th class="n">Total HTVA</th></tr></thead>
            <tbody>
                <?php foreach ($data['lines'] as $l): ?>
                    <tr>
                        <td><?= $e((string) $l['description']) ?></td>
                        <td class="n"><?= $e($qty($l['quantity'])) ?></td>
                        <td class="n"><?= $e($eur((int) $l['unit_price_cents'])) ?></td>
                        <td class="n"><?= $e($eur((int) $l['line_total_cents'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($adjust !== 0): ?>
                    <tr>
                        <td><?= $adjust < 0 ? 'Remise' : 'Déplacement et ajustements' ?></td>
                        <td class="n"></td><td class="n"></td>
                        <td class="n"><?= $adjust < 0 ? '− ' . $e($eur(-$adjust)) : $e($eur($adjust)) ?></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <table class="tot">
            <tr><td>Total HTVA</td><td class="n"><?= $e($eur($subtotal)) ?></td></tr>
            <tr><td>TVA <?= $e($vatPct) ?> %</td><td class="n"><?= $e($eur((int) $inv['vat_cents'])) ?></td></tr>
            <tr class="grand"><td>Total TVAC</td><td class="n"><?= $e($eur((int) $inv['total_cents'])) ?></td></tr>
        </table>

        <?php if ($paid !== null): ?>
            <p class="pay is-paid"><b>Payée</b> le <?= $e(DateFmt::eu($paid['paid_at'])) ?><?= isset(FinanceService::METHODS[(string) $paid['method']]) ? ' par ' . $e(FinanceService::METHODS[(string) $paid['method']]) : '' ?>. Merci !</p>
        <?php elseif ($iban !== ''): ?>
            <p class="pay">À payer par virement sur le compte <b><?= $e($iban) ?></b><?= !empty($co['company.bic']) ? ' (BIC ' . $e((string) $co['company.bic']) . ')' : '' ?>,<br>avec la communication <b>Facture <?= $e((string) $inv['number']) ?></b>.</p>
        <?php endif; ?>

        <footer><?= $e(implode(' · ', array_filter([(string) ($co['company.name'] ?? ''), !empty($co['company.vat']) ? 'TVA ' . $co['company.vat'] : '', $iban !== '' ? 'IBAN ' . $iban : '']))) ?></footer>
    </article>
</body>
</html>
