<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;
use Keepnew\Customer\BillingProfile;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Pdf;

/**
 * Le PDF d'une facture, en deux présentations :
 *  - facture complète (A4) : clients professionnels, ou montant à partir du
 *    seuil de la facture simplifiée ;
 *  - facture simplifiée en forme de ticket de caisse (80 mm) : particuliers,
 *    sous le seuil (250 € TVAC par défaut).
 *
 * Mentions d'une facture simplifiée (TVA belge) : date, numéro, identité et
 * numéro de TVA du prestataire, nature du service, montant de la TVA (ou de
 * quoi la calculer) et total.
 */
final class InvoicePdf
{
    public const METHODS = [
        'qr' => 'QR code',
        'transfer' => 'virement',
        'cash' => 'cash',
        'invoice' => 'virement',
        'bancontact' => 'Bancontact',
        'card' => 'carte',
    ];

    private const INK = [27, 42, 74];
    private const MUTED = [92, 100, 121];
    private const LINE = [228, 222, 207];
    private const PAPER = [247, 244, 236];
    private const GREEN = [30, 107, 60];
    private const GREEN_BG = [234, 245, 238];
    private const RED = [176, 40, 40];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{name: string, content: string}|null
     */
    public function render(int $invoiceId): ?array
    {
        $d = $this->data($invoiceId);
        if ($d === null) {
            return null;
        }
        $type = $d['invoice']['invoice_type'];
        $content = $type === 'simplified' ? $this->ticket($d) : $this->full($d);
        $prefix = $type === 'credit_note' ? 'Note-de-credit-' : 'Facture-';

        return ['name' => $prefix . InvoiceService::fileSafe((string) $d['invoice']['number']) . '.pdf', 'content' => $content];
    }

    /**
     * Tout ce qu'il faut pour composer une facture.
     *
     * @return array<string, mixed>|null
     */
    public function data(int $invoiceId): ?array
    {
        $invoice = $this->db->selectOne('SELECT * FROM invoices WHERE id = :id', ['id' => $invoiceId]);
        if ($invoice === null) {
            return null;
        }
        // Brouillon : aperçu de ce qui sera émis (type selon « Facturé à » et
        // le montant), sans numéro, daté du jour.
        $draft = $invoice['status'] === 'draft';
        if ($draft) {
            $invoice['invoice_type'] = InvoiceService::kindFor($this->db, $invoice)['type'];
            $invoice['number'] = 'BROUILLON';
            $invoice['issued_at'] = Clock::nowUtc()->format('Y-m-d H:i:s');
        }
        $customer = $this->db->selectOne('SELECT * FROM customers WHERE id = :id', ['id' => (int) $invoice['customer_id']]) ?? [];
        $address = null;
        $serviceDate = null;
        $paid = null;
        $reference = '';
        if ($invoice['booking_id'] !== null) {
            $b = (int) $invoice['booking_id'];
            $reference = (string) ($this->db->scalar('SELECT reference FROM bookings WHERE id = :b', ['b' => $b]) ?? '');
            $address = $this->db->selectOne('SELECT a.* FROM bookings bk JOIN addresses a ON a.id = bk.address_id WHERE bk.id = :b', ['b' => $b])
                ?? $this->db->selectOne('SELECT a.* FROM jobs j JOIN addresses a ON a.id = j.address_id WHERE j.booking_id = :b ORDER BY j.id LIMIT 1', ['b' => $b]);
            $serviceDate = $this->db->scalar('SELECT MIN(scheduled_start) FROM jobs WHERE booking_id = :b', ['b' => $b]);
            $paid = $this->db->selectOne("SELECT method, paid_at FROM payments WHERE booking_id = :b AND status = 'paid' ORDER BY id DESC LIMIT 1", ['b' => $b]);
        } else {
            // Prestation supprimée (ou facture sans rendez-vous) : le document
            // porte lui-même sa date et sa référence, le paiement le suit.
            $reference = (string) ($invoice['work_ref'] ?? '');
            $serviceDate = $invoice['service_on'] ?? null;
            $paid = $this->db->selectOne("SELECT method, paid_at FROM payments WHERE booking_id IS NULL AND invoice_id = :i AND status = 'paid' ORDER BY id DESC LIMIT 1", ['i' => $invoiceId]);
        }
        $company = [];
        foreach ($this->db->select("SELECT `key`, `value` FROM settings WHERE `key` LIKE 'company.%'") as $s) {
            $company[substr((string) $s['key'], 8)] = trim((string) $s['value']);
        }

        $lines = $this->db->select('SELECT * FROM invoice_lines WHERE invoice_id = :id ORDER BY sort_order, id', ['id' => $invoiceId]);
        $linesHt = array_sum(array_map(static fn (array $l): int => (int) $l['line_total_cents'], $lines));

        $name = trim((string) ($customer['company_name'] ?? '')) !== ''
            ? (string) $customer['company_name']
            : trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? ''));
        $contact = trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? ''));
        $addressLines = $this->addressLines($address);
        $vat = trim((string) ($customer['vat_number'] ?? ''));
        // Facture émise avec sa copie « Facturé à » : c'est elle qui fait foi.
        if ($invoice['bill_name'] !== null && $invoice['bill_name'] !== '') {
            $name = (string) $invoice['bill_name'];
            $contact = (string) ($invoice['bill_contact'] ?? '');
            $vat = (string) ($invoice['bill_vat'] ?? '');
            $addressLines = array_values(array_filter(preg_split('/\R/u', (string) ($invoice['bill_address'] ?? '')) ?: [], static fn (string $l): bool => trim($l) !== ''));
        }

        // Note de crédit : la facture qu'elle annule.
        $credited = $invoice['invoice_type'] === 'credit_note' && $invoice['credits_invoice_id'] !== null
            ? $this->db->selectOne('SELECT id, number, issued_at FROM invoices WHERE id = :id', ['id' => (int) $invoice['credits_invoice_id']])
            : null;

        return [
            'invoice' => $invoice,
            'draft' => $draft,
            'credited' => $credited,
            'lines' => $lines,
            'lines_ht' => $linesHt,
            'customer' => $customer,
            'customer_name' => $name,
            'customer_contact' => $contact !== $name ? $contact : '',
            'address' => $address,
            'address_lines' => $addressLines,
            'vat' => $vat !== '' ? BillingProfile::formatVat($vat) : '',
            'service_date' => $serviceDate,
            'company' => $company,
            'paid' => $paid,
            // Référence de la prestation : c'est la communication du QR code.
            'reference' => $reference,
            'iban' => trim(chunk_split(str_replace(' ', '', $company['iban'] ?? ''), 4, ' ')),
        ];
    }

    // =====================================================================
    // Facture complète (A4)
    // =====================================================================

    /**
     * @param array<string, mixed> $d
     */
    private function full(array $d): string
    {
        $inv = $d['invoice'];
        $co = $d['company'];
        $pdf = new Pdf();
        $pdf->addPage();
        $L = 50.0;
        $R = 545.0;

        // Prestataire
        $pdf->text($L, 70, $co['name'] ?? 'Keepnew SRL', 'helv-b', 18, self::INK);
        $y = 88.0;
        foreach ($this->companyLines($co) as $line) {
            $pdf->text($L, $y, $line, 'helv', 9.5, self::MUTED);
            $y += 13;
        }

        if ($d['draft']) {
            $pdf->text($L, 40, 'BROUILLON — PAS ENCORE ÉMISE, NE PAS TRANSMETTRE', 'helv-b', 9, self::RED);
        }

        // Titre et références
        $isCredit = $inv['invoice_type'] === 'credit_note';
        $pdf->text($R, 72, $isCredit ? 'NOTE DE CRÉDIT' : 'FACTURE', 'helv-b', 20, self::INK, 'R');
        $meta = [['Numéro', (string) $inv['number']], ['Date', DateFmt::eu($inv['issued_at'])]];
        if ($isCredit && $d['credited'] !== null) {
            $meta[] = ['Facture annulée', (string) $d['credited']['number']];
            $meta[] = ['Émise le', DateFmt::eu($d['credited']['issued_at'])];
        }
        if ($d['service_date'] !== null) {
            $meta[] = ['Prestation du', DateFmt::eu($d['service_date'])];
        }
        if ($d['reference'] !== '') {
            $meta[] = ['Référence', $d['reference']];
        }
        $my = 94.0;
        foreach ($meta as [$k, $v]) {
            $pdf->text($R - 90, $my, $k, 'helv', 9.5, self::MUTED, 'R');
            $pdf->text($R, $my, $v, 'helv-b', 9.5, self::INK, 'R');
            $my += 14;
        }

        // Client
        $to = array_values(array_filter([
            $d['customer_contact'],
            ...$d['address_lines'],
            $d['vat'] !== '' ? 'TVA ' . $d['vat'] : '',
        ], static fn (string $v): bool => $v !== ''));
        $boxY = max($y, $my) + 22;
        $boxH = 40 + 13 * count($to);
        $pdf->rect($L, $boxY, 250, $boxH, null, self::LINE, 8);
        $pdf->text($L + 14, $boxY + 18, 'FACTURÉ À', 'helv', 8, self::MUTED);
        $pdf->text($L + 14, $boxY + 33, $d['customer_name'], 'helv-b', 10.5, self::INK);
        $ty = $boxY + 47;
        foreach ($to as $line) {
            $pdf->text($L + 14, $ty, $line, 'helv', 9.5, self::INK);
            $ty += 13;
        }

        // Lignes
        $y = $boxY + $boxH + 34;
        $header = function (float $y) use ($pdf, $L, $R): float {
            $pdf->text($L, $y, 'DESCRIPTION', 'helv-b', 8, self::MUTED);
            $pdf->text(350, $y, 'QTÉ', 'helv-b', 8, self::MUTED, 'R');
            $pdf->text(450, $y, 'PRIX UNIT. HTVA', 'helv-b', 8, self::MUTED, 'R');
            $pdf->text($R, $y, 'TOTAL HTVA', 'helv-b', 8, self::MUTED, 'R');
            $pdf->line($L, $y + 7, $R, $y + 7, 1.5, self::INK);

            return $y + 24;
        };
        $y = $header($y);
        $rows = [];
        foreach ($d['lines'] as $l) {
            $rows[] = [(string) $l['description'], $this->qty($l['quantity']), $this->eur((int) $l['unit_price_cents']), $this->eur((int) $l['line_total_cents'])];
        }
        $adjust = (int) $inv['subtotal_cents'] - (int) $d['lines_ht'];
        if ($adjust !== 0) {
            $rows[] = [$adjust < 0 ? 'Remise' : 'Déplacement et ajustements', '', '', ($adjust < 0 ? '- ' : '') . $this->eur(abs($adjust))];
        }
        foreach ($rows as [$desc, $qty, $unit, $total]) {
            $wrapped = $pdf->wrap($desc, 260, 'helv', 10);
            if ($y + 14 * count($wrapped) > 700) {
                $pdf->addPage();
                $y = $header(70);
            }
            $pdf->text(350, $y, $qty, 'helv', 10, self::INK, 'R');
            $pdf->text(450, $y, $unit, 'helv', 10, self::INK, 'R');
            $pdf->text($R, $y, $total, 'helv', 10, self::INK, 'R');
            foreach ($wrapped as $i => $w) {
                $pdf->text($L, $y + 14 * $i, $w, 'helv', 10, self::INK);
            }
            $y += 14 * count($wrapped) - 14 + 10;
            $pdf->line($L, $y, $R, $y, 0.5, self::LINE);
            $y += 18;
        }

        // Totaux
        if ($y > 660) {
            $pdf->addPage();
            $y = 70;
        }
        $vatPct = rtrim(rtrim(number_format(((int) $inv['vat_rate_bp']) / 100, 2, ',', ''), '0'), ',');
        $tx = 345.0;
        $y += 4;
        $pdf->text($tx, $y, 'Total HTVA', 'helv', 10, self::INK);
        $pdf->text($R, $y, $this->eur((int) $inv['subtotal_cents']), 'helv', 10, self::INK, 'R');
        $y += 17;
        $pdf->text($tx, $y, 'TVA ' . $vatPct . ' %', 'helv', 10, self::INK);
        $pdf->text($R, $y, $this->eur((int) $inv['vat_cents']), 'helv', 10, self::INK, 'R');
        $y += 10;
        $pdf->line($tx, $y, $R, $y, 1.5, self::INK);
        $y += 20;
        $pdf->text($tx, $y, $isCredit ? 'Total crédité TVAC' : 'Total TVAC', 'helv-b', 13, self::INK);
        $pdf->text($R, $y, $this->eur((int) $inv['total_cents']), 'helv-b', 13, self::INK, 'R');

        // Paiement (note de crédit : ce qu'elle annule, et pourquoi)
        $y += 30;
        $pay = $isCredit ? $this->creditSentence($d) : $this->paymentSentence($d);
        if ($pay !== '') {
            $paid = !$isCredit && $d['paid'] !== null;
            $wrapped = $pdf->wrap($pay, $R - $L - 28, 'helv', 10);
            $h = 22 + 14 * count($wrapped);
            $pdf->rect($L, $y, $R - $L, $h, $paid ? self::GREEN_BG : self::PAPER, null, 8);
            foreach ($wrapped as $i => $w) {
                $pdf->text($L + 14, $y + 18 + 14 * $i, $w, $i === 0 && $paid ? 'helv-b' : 'helv', 10, $paid ? self::GREEN : self::INK);
            }
            $y += $h;
        }
        // Mention libre de la facture (référence de commande du client…).
        $note = trim((string) ($inv['note'] ?? ''));
        if (!$isCredit && $note !== '') {
            $y += 18;
            foreach ($pdf->wrap('Remarque : ' . $note, $R - $L, 'helv', 9.5) as $w) {
                $pdf->text($L, $y, $w, 'helv', 9.5, self::INK);
                $y += 13;
            }
        }

        // Pied de page
        $foot = implode(' · ', array_filter([$co['name'] ?? '', !empty($co['vat']) ? 'TVA ' . $co['vat'] : '', $d['iban'] !== '' ? 'IBAN ' . $d['iban'] : '']));
        $pdf->line($L, 790, $R, 790, 0.5, self::LINE);
        $pdf->text(($L + $R) / 2, 805, $foot, 'helv', 8, self::MUTED, 'C');

        return $pdf->output(($isCredit ? 'Note de crédit ' : 'Facture ') . $inv['number']);
    }

    /**
     * Note de crédit : « Cette note de crédit annule intégralement la facture
     * F2026-00003 du 12/12/2026. Motif : … »
     *
     * @param array<string, mixed> $d
     */
    private function creditSentence(array $d): string
    {
        $inv = $d['invoice'];
        $text = $d['credited'] !== null
            ? 'Cette note de crédit annule intégralement la facture ' . $d['credited']['number'] . ' du ' . DateFmt::eu($d['credited']['issued_at']) . '.'
            : 'Note de crédit.';
        $note = trim((string) ($inv['note'] ?? ''));
        if ($note !== '') {
            $text .= ' Motif : ' . rtrim($note, '.') . '.';
        }

        return $text . ' Aucun paiement n\'est demandé.';
    }

    // =====================================================================
    // Facture simplifiée (ticket 80 mm)
    // =====================================================================

    /**
     * @param array<string, mixed> $d
     */
    private function ticket(array $d): string
    {
        $inv = $d['invoice'];
        $co = $d['company'];
        $pdf = new Pdf();
        $W = 80 * Pdf::MM;
        $pdf->addPage($W, 2000);
        $m = 14.0;
        $right = $W - $m;
        $mid = $W / 2;
        $size = 8.0;
        $lh = 10.5;
        $y = 26.0;

        $center = function (string $text, string $font = 'mono', float $s = 8.0) use ($pdf, &$y, $mid, $W, $m, $lh): void {
            foreach ($pdf->wrap($text, $W - 2 * $m, $font, $s) as $line) {
                $pdf->text($mid, $y, $line, $font, $s, self::INK, 'C');
                $y += $lh + ($s - 8);
            }
        };
        $pair = function (string $left, string $value, string $font = 'mono') use ($pdf, &$y, $m, $right, $size, $lh): void {
            $pdf->text($m, $y, $left, $font, $size, self::INK);
            $pdf->text($right, $y, $value, $font, $size, self::INK, 'R');
            $y += $lh;
        };
        $rule = function () use ($pdf, &$y, $m, $right): void {
            $y += 2;
            $pdf->line($m, $y, $right, $y, 0.6, self::MUTED, true);
            $y += 12;
        };

        if ($d['draft']) {
            $center('*** BROUILLON - NON ÉMIS ***', 'mono-b', 8);
            $y += 4;
        }
        $center(mb_strtoupper($co['name'] ?? 'Keepnew'), 'mono-b', 11);
        foreach ($this->companyLines($co) as $line) {
            $center($line);
        }
        $rule();
        $y += 2;
        $center('TICKET', 'mono-b', 11);
        $y += 2;
        $pair('N°', (string) $inv['number']);
        $pair('Date', DateFmt::eu($inv['issued_at'], true));
        if ($d['service_date'] !== null) {
            $pair('Prestation du', DateFmt::eu($d['service_date']));
        }
        if ($d['reference'] !== '') {
            $pair('Référence', $d['reference']);
        }
        if ($d['customer_name'] !== '') {
            $pair('Client', $d['customer_name']);
        }
        $rule();

        $rate = (int) $inv['vat_rate_bp'];
        $sumTtc = 0;
        // Ticket émis avant que les remises rondes ne le restent (9,99 € pour
        // 10 €) : ses lignes continuent de tomber sur son total.
        $plain = array_sum(array_map(
            static fn (array $l): int => $l['description'] === InvoiceService::ROUNDING_LABEL ? 0 : \Keepnew\Support\Money::addVat((int) $l['line_total_cents'], $rate),
            $d['lines'],
        ));
        $tvac = $plain === (int) $inv['total_cents'] ? \Keepnew\Support\Money::addVat(...) : \Keepnew\Support\Money::lineTvac(...);
        foreach ($d['lines'] as $l) {
            // L'arrondi HTVA ne se lit pas sur un ticket TVAC : les prix TVAC
            // des lignes tombent déjà sur le total.
            if ($l['description'] === InvoiceService::ROUNDING_LABEL) {
                continue;
            }
            $ttc = $tvac((int) $l['line_total_cents'], $rate);
            $sumTtc += $ttc;
            foreach ($pdf->wrap((string) $l['description'], $right - $m, 'mono', $size) as $w) {
                $pdf->text($m, $y, $w, 'mono', $size, self::INK);
                $y += $lh;
            }
            $qty = $this->qty($l['quantity']);
            $unitTtc = $tvac((int) $l['unit_price_cents'], $rate);
            $pair('  ' . $qty . ' x ' . $this->num($unitTtc), $this->eur($ttc));
            $y += 2;
        }
        $adjust = (int) $inv['total_cents'] - $sumTtc;
        if (abs($adjust) >= 2) {
            $pair($adjust < 0 ? 'Remise' : 'Déplacement / ajust.', ($adjust < 0 ? '-' : '') . $this->eur(abs($adjust)));
        }
        $rule();

        $pdf->text($m, $y + 3, 'TOTAL TVAC', 'mono-b', 11, self::INK);
        $pdf->text($right, $y + 3, $this->eur((int) $inv['total_cents']), 'mono-b', 11, self::INK, 'R');
        $y += 18;
        $vatPct = rtrim(rtrim(number_format($rate / 100, 2, ',', ''), '0'), ',');
        $pair('Base HTVA', $this->eur((int) $inv['subtotal_cents']));
        $pair('TVA ' . $vatPct . ' %', $this->eur((int) $inv['vat_cents']));
        $rule();

        $pay = $this->paymentSentence($d, true);
        if ($pay !== '') {
            foreach ($pdf->wrap($pay, $right - $m, 'mono', $size) as $w) {
                $pdf->text($m, $y, $w, 'mono', $size, self::INK);
                $y += $lh;
            }
            $y += 6;
        }
        $note = trim((string) ($inv['note'] ?? ''));
        if ($note !== '') {
            foreach ($pdf->wrap('Remarque : ' . $note, $right - $m, 'mono', $size) as $w) {
                $pdf->text($m, $y, $w, 'mono', $size, self::INK);
                $y += $lh;
            }
            $y += 6;
        }
        $center('Merci pour votre confiance !', 'mono-b', 8);

        $pdf->setPageHeight($y + 18);

        return $pdf->output('Facture ' . $inv['number']);
    }

    // =====================================================================

    /**
     * @param array<string, string> $co
     * @return list<string>
     */
    private function companyLines(array $co): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $co['address'] ?? '') ?: [] as $l) {
            if (trim($l) !== '') {
                $lines[] = trim($l);
            }
        }
        if (!empty($co['vat'])) {
            $lines[] = 'TVA ' . $co['vat'];
        }
        $contact = implode(' · ', array_filter([$co['phone'] ?? '', $co['email'] ?? '']));
        if ($contact !== '') {
            $lines[] = $contact;
        }

        return $lines;
    }

    /**
     * @param array<string, mixed>|null $a
     * @return list<string>
     */
    private function addressLines(?array $a): array
    {
        if ($a === null) {
            return [];
        }

        return [
            trim($a['street'] . ' ' . ($a['number'] ?? '') . (!empty($a['box']) ? ' bte ' . $a['box'] : '')),
            trim($a['postal_code'] . ' ' . $a['city']),
        ];
    }

    /**
     * @param array<string, mixed> $d
     */
    public function paymentSentence(array $d, bool $short = false): string
    {
        if ($d['paid'] !== null) {
            $how = self::METHODS[(string) $d['paid']['method']] ?? '';

            return ($short ? 'Payé' : 'Payée') . ' le ' . DateFmt::eu($d['paid']['paid_at']) . ($how !== '' ? ' par ' . $how : '') . '.';
        }
        // Ticket : la communication est la référence de la prestation, comme
        // sur le QR code montré par le technicien. Facture : son numéro.
        $ref = $d['invoice']['invoice_type'] === 'simplified' && ($d['reference'] ?? '') !== ''
            ? (string) $d['reference']
            : 'Facture ' . $d['invoice']['number'];
        $open = $short ? 'Pas encore payé.' : 'Pas encore payée.';
        if ($d['iban'] === '') {
            return $open;
        }
        $bic = !empty($d['company']['bic']) ? ' (BIC ' . $d['company']['bic'] . ')' : '';

        return $open . ($short
            ? ' À régler par virement : ' . $d['iban'] . $bic . ' - communication : ' . $ref
            : ' À régler par virement sur le compte ' . $d['iban'] . $bic . ', avec la communication : ' . $ref . '.');
    }

    private function eur(int $cents): string
    {
        return $this->num($cents) . ' €';
    }

    private function num(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ');
    }

    private function qty(mixed $q): string
    {
        $f = (float) $q;

        return floor($f) === $f ? (string) (int) $f : number_format($f, 2, ',', '');
    }
}
