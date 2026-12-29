<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;

/**
 * Liste des factures et tickets (CSV) : export des factures et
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
     * Génère le CSV des factures et tickets entre deux dates (incluses).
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
                    o.number AS credits_number,
                    c.type AS customer_type,
                    (SELECT p.method FROM payments p WHERE (p.booking_id = COALESCE(i.booking_id, o.booking_id) OR (p.booking_id IS NULL AND p.invoice_id IN (i.id, o.id))) AND p.status = 'paid' ORDER BY p.id DESC LIMIT 1) AS paid_method,
                    (SELECT p.method FROM payments p WHERE (p.booking_id = COALESCE(i.booking_id, o.booking_id) OR (p.booking_id IS NULL AND p.invoice_id IN (i.id, o.id))) ORDER BY p.id DESC LIMIT 1) AS any_method,
                    (SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT(COALESCE(t.first_name,''), ' ', COALESCE(t.last_name,''))) ORDER BY t.first_name SEPARATOR ', ')
                       FROM jobs j JOIN technicians t ON t.id = j.technician_id
                      WHERE j.booking_id = COALESCE(i.booking_id, o.booking_id) AND j.status <> 'cancelled') AS technicians,
                    COALESCE(NULLIF(i.bill_name, ''), NULLIF(c.company_name, ''), CONCAT(c.first_name,' ',c.last_name)) AS customer
             FROM invoices i JOIN customers c ON c.id = i.customer_id
             LEFT JOIN invoices o ON o.id = i.credits_invoice_id
             WHERE i.status <> 'cancelled' AND DATE(i.issued_at) BETWEEN :from AND :to{$where}
             ORDER BY i.series, i.number",
            $params,
        );

        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Série', 'Numéro', 'Date', 'Type', 'Client', 'N° TVA client', 'B2B/B2C', 'HTVA (€)', 'TVA (€)', 'TVAC (€)', 'Moyen de paiement', 'Technicien'], ';');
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
                    'simplified' => 'Ticket',
                    'credit_note' => 'Note de crédit' . ($r['credits_number'] !== null ? ' (annule ' . $r['credits_number'] . ')' : ''),
                    default => 'Facture',
                },
                $r['customer'],
                (string) ($r['bill_vat'] ?? ''),
                $r['bill_vat'] !== null || $r['invoice_type'] !== 'simplified' && $r['customer_type'] === 'b2b' ? 'B2B' : strtoupper((string) $r['customer_type']),
                number_format(((int) $r['subtotal_cents']) / 100, 2, ',', ''),
                number_format(((int) $r['vat_cents']) / 100, 2, ',', ''),
                number_format(((int) $r['total_cents']) / 100, 2, ',', ''),
                self::method($r),
                (string) ($r['technicians'] ?? ''),
            ], ';');
            $totHt += (int) $r['subtotal_cents'];
            $totVat += (int) $r['vat_cents'];
            $totTvac += (int) $r['total_cents'];
        }
        fputcsv($out, ['', '', '', '', '', '', 'TOTAUX', number_format($totHt / 100, 2, ',', ''), number_format($totVat / 100, 2, ',', ''), number_format($totTvac / 100, 2, ',', ''), '', ''], ';');

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * Moyen de paiement : le dernier paiement encaissé de la réservation, à
     * défaut le dernier enregistré (ex. « Sur facture » pas encore réglé).
     *
     * @param array<string,mixed> $r
     */
    private static function method(array $r): string
    {
        $m = (string) ($r['paid_method'] ?? $r['any_method'] ?? '');

        return TicketRecap::METHODS[$m] ?? ($m !== '' ? ucfirst($m) : TicketRecap::METHODS['']);
    }
}
