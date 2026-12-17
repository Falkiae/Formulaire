<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;

/**
 * Journal des recettes (obligation TVA belge) : export CSV des factures et
 * notes de crédit émises sur une période, avec base HTVA, TVA et total TVAC.
 * Une facture annulée reste dans le journal : c'est sa note de crédit, en
 * négatif, qui l'annule.
 */
final class JournalExporter
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Génère le CSV du journal des recettes entre deux dates (incluses).
     */
    public function csv(string $fromDate, string $toDate, string $series = ''): string
    {
        $params = ['from' => $fromDate, 'to' => $toDate];
        $where = '';
        if ($series !== '') {
            $where = ' AND i.series = :s';
            $params['s'] = $series;
        }
        // Trié par série puis numéro : chaque série se lit d'un bloc, sans trou.
        $rows = $this->db->select(
            "SELECT i.number, i.series, i.issued_at, i.invoice_type, i.subtotal_cents, i.vat_cents, i.total_cents, i.bill_vat,
                    (SELECT o.number FROM invoices o WHERE o.id = i.credits_invoice_id) AS credits_number,
                    c.type AS customer_type,
                    COALESCE(NULLIF(i.bill_name, ''), NULLIF(c.company_name, ''), CONCAT(c.first_name,' ',c.last_name)) AS customer
             FROM invoices i JOIN customers c ON c.id = i.customer_id
             WHERE i.status <> 'cancelled' AND DATE(i.issued_at) BETWEEN :from AND :to{$where}
             ORDER BY i.series, i.number",
            $params,
        );

        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Série', 'Numéro', 'Date', 'Type', 'Client', 'N° TVA client', 'B2B/B2C', 'HTVA (€)', 'TVA (€)', 'TVAC (€)'], ';');
        $totHt = 0;
        $totVat = 0;
        $totTvac = 0;
        foreach ($rows as $r) {
            // Note de crédit : montants en négatif, pour que les totaux du
            // journal donnent le chiffre réel de la période.
            $sign = $r['invoice_type'] === 'credit_note' ? -1 : 1;
            foreach (['subtotal_cents', 'vat_cents', 'total_cents'] as $k) {
                $r[$k] = $sign * (int) $r[$k];
            }
            fputcsv($out, [
                $r['series'] !== '' ? $r['series'] : '-',
                $r['number'],
                substr((string) $r['issued_at'], 0, 10),
                match ($r['invoice_type']) {
                    'simplified' => 'Ticket simplifié',
                    'credit_note' => 'Note de crédit' . ($r['credits_number'] !== null ? ' (annule ' . $r['credits_number'] . ')' : ''),
                    default => 'Facture',
                },
                $r['customer'],
                (string) ($r['bill_vat'] ?? ''),
                $r['bill_vat'] !== null || $r['invoice_type'] !== 'simplified' && $r['customer_type'] === 'b2b' ? 'B2B' : strtoupper((string) $r['customer_type']),
                number_format(((int) $r['subtotal_cents']) / 100, 2, ',', ''),
                number_format(((int) $r['vat_cents']) / 100, 2, ',', ''),
                number_format(((int) $r['total_cents']) / 100, 2, ',', ''),
            ], ';');
            $totHt += (int) $r['subtotal_cents'];
            $totVat += (int) $r['vat_cents'];
            $totTvac += (int) $r['total_cents'];
        }
        fputcsv($out, ['', '', '', '', '', '', 'TOTAUX', number_format($totHt / 100, 2, ',', ''), number_format($totVat / 100, 2, ',', ''), number_format($totTvac / 100, 2, ',', '')], ';');

        rewind($out);

        return (string) stream_get_contents($out);
    }
}
