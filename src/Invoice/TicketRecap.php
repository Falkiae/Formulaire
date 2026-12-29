<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;
use Keepnew\Receipts\ReceiptJournal;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Pdf;

/**
 * Récap mensuel des tickets (série T), à reporter à la main dans Accountable :
 * les tickets ne partent pas un par un. Il s'arrête à la date de départ du
 * journal des recettes : ensuite, tout est dans Finances → Recettes.
 *
 * Contient les tickets émis dans le mois (heure belge) et les notes de crédit
 * du mois qui annulent un ticket, en négatif : les totaux donnent le chiffre
 * réel. Totaux par taux de TVA et par moyen de paiement.
 */
final class TicketRecap
{
    private const INK = [27, 42, 74];
    private const MUTED = [92, 100, 121];
    private const LINE = [228, 222, 207];
    private const PAPER = [247, 244, 236];

    public const METHODS = [
        'cash' => 'Cash',
        'qr' => 'QR code',
        'transfer' => 'Virement',
        'invoice' => 'Sur facture',
        'bancontact' => 'Bancontact',
        'card' => 'Carte',
        '' => 'Non enregistré',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{month: string, label: string,
     *               rows: list<array{number: string, date: string, customer: string, method: string, ht: int, vat: int, ttc: int, rate_bp: int, credit_of: ?string}>,
     *               by_rate: array<int, array{ht: int, vat: int, ttc: int}>,
     *               by_method: array<string, array{count: int, ttc: int}>,
     *               total: array{ht: int, vat: int, ttc: int, count: int}}
     */
    public function data(string $month): array
    {
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            throw new \InvalidArgumentException('Mois invalide.');
        }
        // Le mois en heure belge, converti en bornes UTC (dates stockées en UTC).
        $from = Clock::fromDisplay($month . '-01 00:00:00');
        $to = Clock::fromDisplay((new \DateTimeImmutable($month . '-01'))->modify('first day of next month')->format('Y-m-d') . ' 00:00:00');

        $start = ReceiptJournal::startDate($this->db);
        if ($start !== null && Clock::fromDisplay($start . ' 00:00:00') < $to) {
            $to = max($from, Clock::fromDisplay($start . ' 00:00:00'));
        }

        $rows = $this->db->select(
            "SELECT i.number, i.issued_at, i.invoice_type, i.subtotal_cents, i.vat_cents, i.total_cents, i.vat_rate_bp,
                    o.number AS credit_of,
                    COALESCE(NULLIF(i.bill_name, ''), NULLIF(c.company_name, ''), TRIM(CONCAT(COALESCE(c.first_name,''), ' ', COALESCE(c.last_name,'')))) AS customer,
                    (SELECT p.method FROM payments p WHERE (p.booking_id = i.booking_id OR (i.booking_id IS NULL AND p.booking_id IS NULL AND p.invoice_id = i.id)) AND p.status = 'paid' ORDER BY p.id DESC LIMIT 1) AS paid_method,
                    (SELECT p.method FROM payments p WHERE (p.booking_id = i.booking_id OR (i.booking_id IS NULL AND p.booking_id IS NULL AND p.invoice_id = i.id)) ORDER BY p.id DESC LIMIT 1) AS any_method
               FROM invoices i
               JOIN customers c ON c.id = i.customer_id
               LEFT JOIN invoices o ON o.id = i.credits_invoice_id
              WHERE i.status <> 'cancelled'
                AND i.issued_at >= :from AND i.issued_at < :to
                AND (i.invoice_type = 'simplified' OR (i.invoice_type = 'credit_note' AND o.invoice_type = 'simplified'))
              ORDER BY i.issued_at, i.id",
            ['from' => Clock::toUtc($from)->format('Y-m-d H:i:s'), 'to' => Clock::toUtc($to)->format('Y-m-d H:i:s')],
        );

        $out = [];
        $byRate = [];
        $byMethod = [];
        $total = ['ht' => 0, 'vat' => 0, 'ttc' => 0, 'count' => 0];
        foreach ($rows as $r) {
            $sign = $r['invoice_type'] === 'credit_note' ? -1 : 1;
            $ht = $sign * (int) $r['subtotal_cents'];
            $vat = $sign * (int) $r['vat_cents'];
            $ttc = $sign * (int) $r['total_cents'];
            $rate = (int) $r['vat_rate_bp'];
            $method = (string) ($r['paid_method'] ?? $r['any_method'] ?? '');
            $method = array_key_exists($method, self::METHODS) ? $method : '';

            $out[] = [
                'number' => (string) $r['number'],
                'date' => DateFmt::eu((string) $r['issued_at']),
                'customer' => (string) $r['customer'],
                'method' => self::METHODS[$method],
                'ht' => $ht, 'vat' => $vat, 'ttc' => $ttc, 'rate_bp' => $rate,
                'credit_of' => $r['credit_of'] !== null ? (string) $r['credit_of'] : null,
            ];
            $byRate[$rate] ??= ['ht' => 0, 'vat' => 0, 'ttc' => 0];
            $byRate[$rate]['ht'] += $ht;
            $byRate[$rate]['vat'] += $vat;
            $byRate[$rate]['ttc'] += $ttc;
            $label = self::METHODS[$method];
            $byMethod[$label] ??= ['count' => 0, 'ttc' => 0];
            $byMethod[$label]['count'] += $sign;
            $byMethod[$label]['ttc'] += $ttc;
            $total['ht'] += $ht;
            $total['vat'] += $vat;
            $total['ttc'] += $ttc;
            $total['count'] += $sign > 0 ? 1 : 0;
        }
        ksort($byRate);

        return [
            'month' => $month,
            'label' => self::monthLabel($month),
            'rows' => $out,
            'by_rate' => $byRate,
            'by_method' => $byMethod,
            'total' => $total,
        ];
    }

    public function csv(string $month): string
    {
        $d = $this->data($month);
        $f = fopen('php://temp', 'r+');
        fwrite($f, "\xEF\xBB\xBF"); // BOM : Excel lit les accents
        $eur = static fn (int $c): string => number_format($c / 100, 2, ',', '');
        fputcsv($f, ['Numéro', 'Date', 'Client', 'Paiement', 'Taux TVA', 'HTVA (€)', 'TVA (€)', 'TVAC (€)', 'Remarque'], ';');
        foreach ($d['rows'] as $r) {
            fputcsv($f, [
                $r['number'], $r['date'], $r['customer'], $r['method'], self::rate($r['rate_bp']),
                $eur($r['ht']), $eur($r['vat']), $eur($r['ttc']),
                $r['credit_of'] !== null ? 'Note de crédit, annule ' . $r['credit_of'] : '',
            ], ';');
        }
        fputcsv($f, [], ';');
        foreach ($d['by_rate'] as $rate => $t) {
            fputcsv($f, ['TOTAL TVA ' . self::rate($rate), '', '', '', self::rate($rate), $eur($t['ht']), $eur($t['vat']), $eur($t['ttc']), ''], ';');
        }
        foreach ($d['by_method'] as $label => $t) {
            fputcsv($f, ['Dont ' . $label, '', '', $label, '', '', '', $eur($t['ttc']), ''], ';');
        }
        rewind($f);

        return (string) stream_get_contents($f);
    }

    public function pdf(string $month): string
    {
        $d = $this->data($month);
        $company = (string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'company.name'") ?? 'Keepnew');
        $eur = static fn (int $c): string => number_format($c / 100, 2, ',', ' ') . ' €';

        $pdf = new Pdf();
        $pdf->addPage();
        $L = 50.0;
        $R = 545.0;
        $pdf->text($L, 70, $company !== '' ? $company : 'Keepnew', 'helv-b', 16, self::INK);
        $pdf->text($R, 70, 'RÉCAP DES TICKETS', 'helv-b', 16, self::INK, 'R');
        $pdf->text($R, 88, ucfirst($d['label']), 'helv', 11, self::MUTED, 'R');
        $pdf->text($L, 88, 'Tickets TVA, à reporter dans la comptabilité.', 'helv', 9.5, self::MUTED);

        // Totaux
        $y = 120.0;
        $pdf->rect($L, $y, $R - $L, 26 + 16 * (count($d['by_rate']) + count($d['by_method'])) + 30, self::PAPER, null, 6);
        $y += 20;
        $pdf->text($L + 14, $y, 'Total du mois', 'helv-b', 11, self::INK);
        $pdf->text($R - 14, $y, $eur($d['total']['ttc']) . ' TVAC', 'helv-b', 11, self::INK, 'R');
        foreach ($d['by_rate'] as $rate => $t) {
            $y += 16;
            $pdf->text($L + 14, $y, 'TVA ' . self::rate($rate) . ' : HTVA ' . $eur($t['ht']) . ' · TVA ' . $eur($t['vat']), 'helv', 9.5, self::INK);
            $pdf->text($R - 14, $y, $eur($t['ttc']), 'helv', 9.5, self::INK, 'R');
        }
        $y += 22;
        $pdf->text($L + 14, $y - 6, 'Par moyen de paiement', 'helv-b', 9.5, self::MUTED);
        foreach ($d['by_method'] as $label => $t) {
            $y += 16;
            $pdf->text($L + 14, $y - 6, $label . ' (' . $t['count'] . ')', 'helv', 9.5, self::INK);
            $pdf->text($R - 14, $y - 6, $eur($t['ttc']), 'helv', 9.5, self::INK, 'R');
        }
        $y += 34;

        // Détail
        $cols = [$L, $L + 100, $L + 165, $L + 330, $R];
        $head = function (float $y) use ($pdf, $cols): void {
            $pdf->text($cols[0], $y, 'Numéro', 'helv-b', 8.5, self::MUTED);
            $pdf->text($cols[1], $y, 'Date', 'helv-b', 8.5, self::MUTED);
            $pdf->text($cols[2], $y, 'Client', 'helv-b', 8.5, self::MUTED);
            $pdf->text($cols[3], $y, 'Paiement', 'helv-b', 8.5, self::MUTED);
            $pdf->text($cols[4], $y, 'TVAC', 'helv-b', 8.5, self::MUTED, 'R');
            $pdf->line($cols[0], $y + 5, $cols[4], $y + 5, 0.5, self::LINE);
        };
        $head($y);
        $y += 18;
        if ($d['rows'] === []) {
            $pdf->text($L, $y, 'Aucun ticket ce mois-ci.', 'helv', 9.5, self::MUTED);
        }
        foreach ($d['rows'] as $r) {
            if ($y > 800) {
                $pdf->addPage();
                $y = 60.0;
                $head($y);
                $y += 18;
            }
            $customer = $r['customer'];
            if ($pdf->width($customer, 'helv', 9) > 158) {
                while (mb_strlen($customer) > 1 && $pdf->width($customer . '…', 'helv', 9) > 158) {
                    $customer = mb_substr($customer, 0, -1);
                }
                $customer .= '…';
            }
            $pdf->text($cols[0], $y, $r['number'], 'helv', 9, self::INK);
            $pdf->text($cols[1], $y, $r['date'], 'helv', 9, self::INK);
            $pdf->text($cols[2], $y, $customer, 'helv', 9, self::INK);
            $pdf->text($cols[3], $y, $r['credit_of'] !== null ? 'Annule ' . $r['credit_of'] : $r['method'], 'helv', 9, $r['credit_of'] !== null ? self::MUTED : self::INK);
            $pdf->text($cols[4], $y, $eur($r['ttc']), 'helv', 9, self::INK, 'R');
            $y += 15;
        }

        return $pdf->output('Récap des tickets ' . $d['label']);
    }

    public static function monthLabel(string $month): string
    {
        $names = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        [$y, $m] = array_map('intval', explode('-', $month));

        return $names[$m - 1] . ' ' . $y;
    }

    private static function rate(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, ',', ''), '0'), ',') . ' %';
    }
}
