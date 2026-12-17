<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Customer\BillingProfile;
use Keepnew\Support\Clock;

/**
 * Facturation conforme TVA belge :
 *  - deux séries numérotées SANS TROU, chacune avec son compteur verrouillé
 *    par année : T (tickets simplifiés, « T2026-00001 ») et F (factures
 *    complètes, « F2026-00001 ») ;
 *  - « Facturé à » copié sur la facture à l'émission (BillingProfile) : la
 *    facture ne change plus si la fiche client change ensuite ;
 *  - facture simplifiée (ticket) pour un particulier sans numéro de TVA
 *    dont le total TVAC est sous le seuil (250 € par défaut) ; sinon facture
 *    complète (entreprise, numéro de TVA, ou montant au-delà du seuil) ;
 *  - lignes issues des lignes de commande, TVA 21 % ;
 *  - correction par note de crédit (série NC, « NC2026-00001 ») : elle
 *    annule la facture, qui peut alors être réémise corrigée.
 *
 * Idempotent : une commande déjà facturée renvoie sa facture existante.
 */
final class InvoiceService
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Génère (ou récupère) la facture d'une commande.
     *
     * La facture renvoyée porte `just_created` = true quand elle vient d'être
     * créée : l'appelant sait alors qu'il faut l'envoyer au client.
     *
     * @return array<string, mixed>
     */
    public function createFromBooking(int $bookingId): array
    {
        // Une facture annulée par une note de crédit ne compte plus : la
        // commande peut recevoir sa facture corrigée.
        $existing = $this->db->selectOne(
            'SELECT * FROM invoices WHERE booking_id = :b AND ' . self::ACTIVE . ' ORDER BY id DESC LIMIT 1',
            ['b' => $bookingId],
        );
        if ($existing !== null) {
            return $existing;
        }

        $booking = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null) {
            throw new NotFoundException('Commande introuvable.');
        }

        $threshold = (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'finance.simplified_invoice_max_cents'") ?? 25000);

        return $this->db->transaction(function (Database $db) use ($booking, $bookingId, $threshold): array {
            $year = (int) Clock::toDisplay(Clock::nowUtc())->format('Y');

            $total = (int) $booking['total_cents'];
            $vat = (int) $booking['vat_cents'];
            $subtotal = $total - $vat; // net HTVA (base taxable après remises + déplacement)

            $bill = (new BillingProfile($db))->snapshot($bookingId);
            $isB2b = $bill['is_company'];
            $simplified = !$isB2b && $bill['bill_vat'] === null && $total < $threshold;
            $series = $simplified ? 'T' : 'F';
            unset($bill['is_company']);

            $number = $this->nextNumber($db, $simplified ? 'T' : 'F', $year);

            $invoiceId = $db->insert('invoices', $bill + [
                'booking_id' => $bookingId,
                'customer_id' => (int) $booking['customer_id'],
                'number' => $number,
                'series' => $series,
                'invoice_type' => $simplified ? 'simplified' : 'full',
                'status' => 'issued',
                'issued_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
                'subtotal_cents' => $subtotal,
                'vat_cents' => $vat,
                'total_cents' => $total,
                'vat_rate_bp' => (int) $booking['vat_rate_bp'],
                // Peppol uniquement pour le B2B (obligatoire BE depuis 2026).
                'peppol_status' => $isB2b ? 'pending' : 'not_applicable',
            ]);

            // Lignes de facture depuis les lignes de commande.
            $items = $db->select('SELECT * FROM booking_items WHERE booking_id = :b', ['b' => $bookingId]);
            $order = 0;
            foreach ($items as $item) {
                $db->insert('invoice_lines', [
                    'invoice_id' => $invoiceId,
                    'description' => $item['label_snapshot'] ?? 'Prestation',
                    'quantity' => (int) $item['quantity'],
                    'unit_price_cents' => (int) $item['unit_price_cents'],
                    'vat_rate_bp' => (int) $booking['vat_rate_bp'],
                    'line_total_cents' => (int) $item['line_total_cents'],
                    'sort_order' => $order++,
                ]);
            }

            // Facture corrigée d'une commande déjà payée : elle naît payée, et
            // le paiement pointe vers elle.
            $paidId = $db->scalar("SELECT id FROM payments WHERE booking_id = :b AND status = 'paid' ORDER BY id DESC LIMIT 1", ['b' => $bookingId]);
            if ($paidId !== null) {
                $db->run("UPDATE invoices SET status = 'paid' WHERE id = :id", ['id' => $invoiceId]);
            }
            $db->run('UPDATE payments SET invoice_id = :i WHERE booking_id = :b', ['i' => $invoiceId, 'b' => $bookingId]);

            return ($db->selectOne('SELECT * FROM invoices WHERE id = :id', ['id' => $invoiceId]) ?? []) + ['just_created' => true];
        });
    }

    /**
     * Annule une facture émise par une note de crédit (série NC) : mêmes
     * lignes, mêmes montants, même « Facturé à ». La facture passe
     * « créditée » ; la commande peut alors être corrigée et refacturée.
     *
     * @return array<string, mixed> la note de crédit
     * @throws \DomainException facture introuvable, déjà annulée, ou elle-même une note de crédit
     */
    public function creditNote(int $invoiceId, string $reason = ''): array
    {
        $reason = mb_substr(trim(preg_replace('/\s+/u', ' ', $reason) ?? ''), 0, 250);

        return $this->db->transaction(function (Database $db) use ($invoiceId, $reason): array {
            $invoice = $db->selectOne('SELECT * FROM invoices WHERE id = :id FOR UPDATE', ['id' => $invoiceId]);
            if ($invoice === null) {
                throw new \DomainException('Facture introuvable.');
            }
            if ($invoice['invoice_type'] === 'credit_note') {
                throw new \DomainException('Une note de crédit ne s\'annule pas.');
            }
            if (in_array($invoice['status'], ['credited', 'cancelled'], true)) {
                throw new \DomainException('La facture ' . $invoice['number'] . ' est déjà annulée.');
            }
            $year = (int) Clock::toDisplay(Clock::nowUtc())->format('Y');
            $number = $this->nextNumber($db, 'NC', $year);

            $creditId = $db->insert('invoices', [
                'booking_id' => $invoice['booking_id'],
                'customer_id' => (int) $invoice['customer_id'],
                'number' => $number,
                'series' => 'NC',
                'invoice_type' => 'credit_note',
                'credits_invoice_id' => $invoiceId,
                'note' => $reason !== '' ? $reason : null,
                'bill_name' => $invoice['bill_name'],
                'bill_contact' => $invoice['bill_contact'],
                'bill_vat' => $invoice['bill_vat'],
                'bill_address' => $invoice['bill_address'],
                'bill_email' => $invoice['bill_email'],
                'status' => 'issued',
                'issued_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
                'subtotal_cents' => (int) $invoice['subtotal_cents'],
                'vat_cents' => (int) $invoice['vat_cents'],
                'total_cents' => (int) $invoice['total_cents'],
                'vat_rate_bp' => (int) $invoice['vat_rate_bp'],
                'peppol_status' => $invoice['peppol_status'] === 'not_applicable' ? 'not_applicable' : 'pending',
            ]);
            $db->run(
                'INSERT INTO invoice_lines (invoice_id, description, quantity, unit_price_cents, vat_rate_bp, line_total_cents, sort_order)
                 SELECT :c, description, quantity, unit_price_cents, vat_rate_bp, line_total_cents, sort_order
                   FROM invoice_lines WHERE invoice_id = :i',
                ['c' => $creditId, 'i' => $invoiceId],
            );
            $db->run("UPDATE invoices SET status = 'credited' WHERE id = :id", ['id' => $invoiceId]);

            return $db->selectOne('SELECT * FROM invoices WHERE id = :id', ['id' => $creditId]) ?? [];
        });
    }

    /**
     * Condition SQL « facture en vigueur » (alias de table : aucun) : ni
     * annulée, ni créditée, ni elle-même une note de crédit.
     */
    public const ACTIVE = "status NOT IN ('cancelled', 'credited') AND invoice_type <> 'credit_note'";

    /** Séries de numérotation : T = tickets simplifiés, F = factures complètes, NC = notes de crédit. */
    public const SERIES = ['T' => 'Tickets simplifiés', 'F' => 'Factures complètes', 'NC' => 'Notes de crédit'];

    /**
     * Numéro séquentiel sans trou dans sa série : compteur par série et par
     * année, verrouillé (FOR UPDATE).
     */
    private function nextNumber(Database $db, string $series, int $year): string
    {
        $key = 'finance.invoice_seq_' . $series . '_' . $year;
        // Garantit l'existence du compteur.
        $db->run(
            "INSERT INTO settings (`key`, `value`, value_type, `group`, label)
             VALUES (:k, '0', 'int', 'finance', :label)
             ON DUPLICATE KEY UPDATE `key` = `key`",
            ['k' => $key, 'label' => 'Compteur ' . self::SERIES[$series] . ' ' . $year],
        );
        $current = (int) $db->scalar("SELECT `value` FROM settings WHERE `key` = :k FOR UPDATE", ['k' => $key]);
        $next = $current + 1;
        $db->run("UPDATE settings SET `value` = :v WHERE `key` = :k", ['v' => (string) $next, 'k' => $key]);

        return sprintf('%s%d-%05d', $series, $year, $next);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $invoiceId): ?array
    {
        return $this->db->selectOne('SELECT * FROM invoices WHERE id = :id', ['id' => $invoiceId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function lines(int $invoiceId): array
    {
        return $this->db->select('SELECT * FROM invoice_lines WHERE invoice_id = :id ORDER BY sort_order', ['id' => $invoiceId]);
    }
}
