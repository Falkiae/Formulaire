<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Customer\BillingProfile;
use Keepnew\Support\Clock;
use Keepnew\Support\Money;

/**
 * Facturation conforme TVA belge :
 *  - deux séries numérotées SANS TROU, chacune avec son compteur verrouillé
 *    par année : T (tickets simplifiés, « T2026-00001 ») et F (factures
 *    complètes, « INV / 2027 / 00001 », le format d'Accountable). Format
 *    réglable par série dans Réglages → Comptabilité ;
 *  - « Facturé à » copié sur la facture à l'émission (BillingProfile) : la
 *    facture ne change plus si la fiche client change ensuite ;
 *  - facture simplifiée (ticket) pour un particulier sans numéro de TVA
 *    dont le total TVAC est sous le seuil (250 € par défaut) ; sinon facture
 *    complète (entreprise, numéro de TVA, ou montant au-delà du seuil) ;
 *  - lignes issues des lignes de commande, TVA 21 % ;
 *  - correction par note de crédit (série NC, « NC2026-00001 ») : elle
 *    annule la facture, qui peut alors être réémise corrigée.
 *
 * Une facture naît en BROUILLON (sans numéro, modifiable : intitulés,
 * quantités, prix, TVA, « Facturé à », mention), puis est ÉMISE : elle
 * reçoit alors son numéro et ne se modifie plus.
 *
 * Idempotent : une commande déjà facturée renvoie sa facture existante.
 */
final class InvoiceService
{
    /**
     * Ligne d'un ou deux centimes HTVA qui fait retomber le total TVAC sur la
     * somme des prix TVAC (voir Money::totalsFromTvacLines). Gérée par le
     * logiciel : jamais affichée dans l'écran d'édition ni sur le ticket.
     */
    /** draftFromBooking() : passage d'abonnement à 0 €, aucune facture. */
    public const NOT_NEEDED = 'not_needed';

    /**
     * Condition SQL (alias b = bookings) : la commande se facture. Exclut les
     * passages d'abonnement à 0 € (couverts par la facture de l'abonnement).
     */
    public static function billableSql(Database $db): string
    {
        // Les prestations reprises de l'ancien outil (référence ZH-…) ont déjà été
        // facturées là-bas : jamais de brouillon de facture pour elles.
        $history = "b.reference NOT LIKE '" . self::HISTORY_PREFIX . "%'";

        return \Keepnew\Support\SchemaStatus::hasColumn($db, 'bookings', 'subscription_id')
            ? '(' . $history . ' AND (b.subscription_id IS NULL OR b.total_cents > 0))'
            : $history;
    }

    public const ROUNDING_LABEL = 'Arrondi TVA';

    /** Préfixe des prestations passées importées de Zenbooker (déjà facturées). */
    public const HISTORY_PREFIX = 'ZH-';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Crée et émet tout de suite la facture d'une commande (brouillon puis
     * émission). Facture déjà émise : elle est renvoyée telle quelle.
     *
     * La facture renvoyée porte `just_created` = true quand elle vient d'être
     * émise : l'appelant sait alors qu'il faut l'envoyer.
     *
     * @return array<string, mixed>
     */
    public function createFromBooking(int $bookingId): array
    {
        $draft = $this->draftFromBooking($bookingId);

        return $draft['status'] === 'draft' ? $this->issue((int) $draft['id']) : $draft;
    }

    /**
     * Brouillon de facture d'une commande : sans numéro, modifiable, rien
     * n'est envoyé. Une commande qui a déjà sa facture (brouillon ou émise)
     * la renvoie ; `just_created` = true pour un brouillon tout neuf.
     *
     * @return array<string, mixed>
     */
    public function draftFromBooking(int $bookingId): array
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
        // Passage d'abonnement sans voiture hors abonnement : déjà payé par la
        // facture de l'abonnement, rien à facturer.
        if (!empty($booking['subscription_id']) && (int) $booking['total_cents'] === 0) {
            return ['id' => 0, 'status' => self::NOT_NEEDED, 'number' => null];
        }

        return $this->db->transaction(function (Database $db) use ($booking, $bookingId): array {
            $invoiceId = $db->insert('invoices', [
                'booking_id' => $bookingId,
                'customer_id' => (int) $booking['customer_id'],
                'number' => null,
                'series' => '',
                'invoice_type' => 'full',
                'status' => 'draft',
                'vat_rate_bp' => (int) $booking['vat_rate_bp'],
                'subtotal_cents' => 0,
                'vat_cents' => 0,
                'total_cents' => 0,
            ]);
            $this->fillFromBooking($db, $invoiceId, $booking);

            return ($db->selectOne('SELECT * FROM invoices WHERE id = :id', ['id' => $invoiceId]) ?? []) + ['just_created' => true];
        });
    }

    /**
     * Reprend dans le brouillon les lignes, les montants et « Facturer à » de
     * la commande (efface les retouches faites à la main).
     */
    public function refreshDraft(int $invoiceId): bool
    {
        return (bool) $this->db->transaction(function (Database $db) use ($invoiceId): bool {
            $invoice = $db->selectOne("SELECT id, booking_id FROM invoices WHERE id = :id AND status = 'draft' FOR UPDATE", ['id' => $invoiceId]);
            if ($invoice === null || $invoice['booking_id'] === null) {
                return false;
            }
            $booking = $db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => (int) $invoice['booking_id']]);
            if ($booking === null) {
                return false;
            }
            $db->run('UPDATE invoices SET vat_rate_bp = :r, note = NULL, edited_at = NULL WHERE id = :id', ['r' => (int) $booking['vat_rate_bp'], 'id' => $invoiceId]);
            $this->fillFromBooking($db, $invoiceId, $booking);

            return true;
        });
    }

    /**
     * La commande a changé (prestations, prix, « Facturer à ») : son brouillon
     * suit, tant qu'il n'a pas été retouché à la main.
     */
    public function syncDraft(int $bookingId): void
    {
        $id = $this->db->scalar(
            "SELECT id FROM invoices WHERE booking_id = :b AND status = 'draft' AND edited_at IS NULL ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId],
        );
        if ($id !== null) {
            $this->refreshDraft((int) $id);
        }
    }

    /**
     * Enregistre les retouches d'un brouillon. Renvoie un message d'erreur, ou
     * null si tout est enregistré.
     *
     * $in : bill_kind (particulier|entreprise), bill_name, bill_contact,
     * bill_vat, bill_address, bill_email, bill_full, note, vat_rate_bp, et
     * lines = liste de [description, quantity, unit_ttc] (texte saisi ; prix
     * unitaire TVA comprise, en euros, négatif pour une remise).
     *
     * @param array<string, mixed> $in
     */
    public function updateDraft(int $invoiceId, array $in): ?string
    {
        $str = static fn (string $k, int $max): string => mb_substr(trim((string) preg_replace('/[ \t]+/u', ' ', (string) ($in[$k] ?? ''))), 0, $max);
        $company = ($in['bill_kind'] ?? '') === 'entreprise';
        $name = $str('bill_name', 190);
        if ($name === '') {
            return 'Indiquez le nom ' . ($company ? 'de l\'entreprise.' : 'du client.');
        }
        $vat = null;
        // Particulier : le n° de TVA et le contact (champs masqués) ne comptent pas.
        $rawVat = $company ? $str('bill_vat', 30) : '';
        if ($rawVat !== '') {
            $vat = BillingProfile::normalizeVat($rawVat);
            if ($vat === null) {
                return 'Numéro de TVA invalide : « ' . $rawVat . ' » (format belge BE0123.456.789).';
            }
            $company = true;
        }
        $email = $str('bill_email', 190);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Adresse e-mail de facturation invalide.';
        }
        $address = implode("\n", array_values(array_filter(
            array_map(static fn (string $l): string => trim($l), preg_split('/\R/u', (string) ($in['bill_address'] ?? '')) ?: []),
            static fn (string $l): bool => $l !== '',
        )));
        if (mb_strlen($address) > 500) {
            return 'Adresse de facturation trop longue.';
        }
        $rate = (int) ($in['vat_rate_bp'] ?? 2100);
        if (!array_key_exists($rate, self::VAT_RATES)) {
            return 'Taux de TVA inconnu.';
        }

        $lines = [];
        foreach (is_array($in['lines'] ?? null) ? $in['lines'] : [] as $n => $row) {
            $desc = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($row['description'] ?? ''))), 0, 255);
            $qtyRaw = str_replace([' ', ','], ['', '.'], trim((string) ($row['quantity'] ?? '')));
            $priceRaw = str_replace([' ', '€', ','], ['', '', '.'], trim((string) ($row['unit_ttc'] ?? '')));
            if (($desc === '' && $priceRaw === '' && ($qtyRaw === '' || $qtyRaw === '1')) || $desc === self::ROUNDING_LABEL) {
                continue; // ligne vide, ou arrondi recalculé ci-dessous
            }
            $label = 'Ligne ' . (count($lines) + 1);
            if ($desc === '') {
                return $label . ' : indiquez l\'intitulé.';
            }
            if ($qtyRaw === '') {
                $qtyRaw = '1';
            }
            if (!is_numeric($qtyRaw) || (float) $qtyRaw <= 0 || (float) $qtyRaw > 99999) {
                return $label . ' (« ' . $desc . ' ») : quantité invalide.';
            }
            if ($priceRaw === '' || !is_numeric($priceRaw) || abs((float) $priceRaw) > 100000) {
                return $label . ' (« ' . $desc . ' ») : prix invalide.';
            }
            $qty = round((float) $qtyRaw, 2);
            $unitHt = Money::removeVat((int) round((float) $priceRaw * 100), $rate);
            $lines[] = [
                'description' => $desc,
                'quantity' => $qty,
                'unit_price_cents' => $unitHt,
                'line_total_cents' => (int) round($qty * $unitHt),
            ];
        }
        if ($lines === []) {
            return 'La facture doit compter au moins une ligne.';
        }
        if (array_sum(array_column($lines, 'line_total_cents')) < 0) {
            return 'Le total de la facture ne peut pas être négatif.';
        }

        return $this->db->transaction(function (Database $db) use ($invoiceId, $company, $name, $vat, $email, $address, $rate, $lines, $in, $str): ?string {
            $invoice = $db->selectOne('SELECT id, status FROM invoices WHERE id = :id FOR UPDATE', ['id' => $invoiceId]);
            if ($invoice === null) {
                return 'Facture introuvable.';
            }
            if ($invoice['status'] !== 'draft') {
                return 'Cette facture est déjà émise : elle ne se modifie plus (corrigez-la par une note de crédit).';
            }
            $contact = $company ? $str('bill_contact', 190) : '';
            $note = $str('note', 255);
            $db->run(
                'UPDATE invoices SET bill_name = :n, bill_contact = :c, bill_vat = :v, bill_address = :a, bill_email = :e,
                        bill_company = :co, bill_full = :f, note = :note, vat_rate_bp = :r, edited_at = :at WHERE id = :id',
                [
                    'n' => $name, 'c' => $contact !== '' && $contact !== $name ? $contact : null, 'v' => $vat,
                    'a' => $address !== '' ? $address : null, 'e' => $email !== '' ? $email : null,
                    'co' => $company ? 1 : 0, 'f' => !$company && !empty($in['bill_full']) ? 1 : 0,
                    'note' => $note !== '' ? $note : null, 'r' => $rate,
                    'at' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'id' => $invoiceId,
                ],
            );
            $this->replaceLines($db, $invoiceId, $lines, $rate);

            return null;
        });
    }

    /**
     * Émet un brouillon : il reçoit son numéro (ticket ou facture complète
     * selon « Facturer à » et le montant), sa date, et ne se modifie plus.
     * Déjà émise : renvoyée telle quelle (sans `just_created`).
     *
     * @return array<string, mixed>
     * @throws \DomainException brouillon sans ligne
     */
    public function issue(int $invoiceId): array
    {
        return $this->db->transaction(function (Database $db) use ($invoiceId): array {
            $invoice = $db->selectOne('SELECT * FROM invoices WHERE id = :id FOR UPDATE', ['id' => $invoiceId]);
            if ($invoice === null) {
                throw new NotFoundException('Facture introuvable.');
            }
            if ($invoice['status'] !== 'draft') {
                return $invoice;
            }
            if ((int) $db->scalar('SELECT COUNT(*) FROM invoice_lines WHERE invoice_id = :id', ['id' => $invoiceId]) === 0) {
                throw new \DomainException('La facture doit compter au moins une ligne.');
            }
            $kind = self::kindFor($db, $invoice);
            $year = (int) Clock::toDisplay(Clock::nowUtc())->format('Y');
            $number = $this->nextNumber($db, $kind['series'], $year);
            $bookingId = $invoice['booking_id'] !== null ? (int) $invoice['booking_id'] : null;
            $paidId = $bookingId !== null
                ? $db->scalar("SELECT id FROM payments WHERE booking_id = :b AND status = 'paid' ORDER BY id DESC LIMIT 1", ['b' => $bookingId])
                : null;
            $isCompany = (int) $invoice['bill_company'] === 1;
            // Accountable (Réglages → Comptabilité) : la facture complète y
            // part en PDF. C'est Accountable qui l'envoie au client, et
            // Keepnew ne lui envoie rien, quand elle n'est pas encore payée
            // (« sur facture ») ou quand elle doit passer par Peppol.
            $toAccountable = $kind['series'] === 'F' && self::accountableEnabled($db);
            $viaAccountable = $toAccountable && ($paidId === null || self::needsPeppol($invoice));

            $db->run(
                'UPDATE invoices SET number = :n, series = :s, invoice_type = :t, status = :st, issued_at = :at,
                        peppol_status = :pp, to_accountable = :ta, client_via_accountable = :cv WHERE id = :id',
                [
                    'n' => $number, 's' => $kind['series'], 't' => $kind['type'],
                    // Facture d'une commande déjà payée : elle naît payée.
                    'st' => $paidId !== null ? 'paid' : 'issued',
                    'at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
                    // Peppol uniquement pour le B2B (obligatoire BE depuis 2026),
                    // et seulement avec un n° de TVA : c'est lui qui désigne
                    // le destinataire sur le réseau.
                    'pp' => $isCompany && trim((string) $invoice['bill_vat']) !== '' ? 'pending' : 'not_applicable',
                    'ta' => $toAccountable ? 1 : 0,
                    'cv' => $viaAccountable ? 1 : 0,
                    'id' => $invoiceId,
                ],
            );
            if ($bookingId !== null) {
                $db->run('UPDATE payments SET invoice_id = :i WHERE booking_id = :b', ['i' => $invoiceId, 'b' => $bookingId]);
            }

            return ($db->selectOne('SELECT * FROM invoices WHERE id = :id', ['id' => $invoiceId]) ?? []) + ['just_created' => true];
        });
    }

    /**
     * La facture doit-elle partir par Peppol ? Oui entre assujettis belges :
     * une entreprise avec un n° de TVA belge, déjà payée ou non.
     *
     * @param array<string, mixed> $invoice bill_company, bill_vat
     */
    public static function needsPeppol(array $invoice): bool
    {
        return (int) ($invoice['bill_company'] ?? 0) === 1
            && str_starts_with(strtoupper(trim((string) ($invoice['bill_vat'] ?? ''))), 'BE');
    }

    /**
     * Entreprise sans n° de TVA : à confirmer avant d'émettre, car la facture
     * ne pourra pas partir par Peppol et ne se modifiera plus.
     *
     * @param array<string, mixed> $invoice bill_company, bill_vat
     */
    public static function lacksVat(array $invoice): bool
    {
        return (int) ($invoice['bill_company'] ?? 0) === 1 && trim((string) ($invoice['bill_vat'] ?? '')) === '';
    }

    /** Supprime un brouillon (une facture émise, jamais). */
    public function deleteDraft(int $invoiceId): bool
    {
        return $this->db->run("DELETE FROM invoices WHERE id = :id AND status = 'draft'", ['id' => $invoiceId])->rowCount() === 1;
    }

    /**
     * Ticket ou facture complète, d'après « Facturer à » et le montant :
     * ticket pour un particulier sans n° de TVA, sous le seuil, qui n'a pas
     * demandé de facture complète.
     *
     * @param array<string, mixed> $invoice
     * @return array{series: string, type: string}
     */
    public static function kindOf(array $invoice, int $threshold): array
    {
        $simplified = (int) ($invoice['bill_company'] ?? 0) === 0
            && (int) ($invoice['bill_full'] ?? 0) === 0
            && trim((string) ($invoice['bill_vat'] ?? '')) === ''
            && (int) $invoice['total_cents'] < $threshold;

        return $simplified ? ['series' => 'T', 'type' => 'simplified'] : ['series' => 'F', 'type' => 'full'];
    }

    /**
     * Pareil, avec les services qui donnent toujours une facture complète
     * (terrasse, polissage : FullInvoiceRule). C'est la règle à utiliser pour
     * un brouillon.
     *
     * @param array<string, mixed> $invoice
     * @return array{series: string, type: string}
     */
    public static function kindFor(Database $db, array $invoice): array
    {
        return FullInvoiceRule::forBooking($db, (int) ($invoice['booking_id'] ?? 0)) !== null
            ? ['series' => 'F', 'type' => 'full']
            : self::kindOf($invoice, self::threshold($db));
    }

    /** Seuil TVAC de la facture simplifiée (250 € par défaut). */
    public static function threshold(Database $db): int
    {
        return (int) ($db->scalar("SELECT `value` FROM settings WHERE `key` = 'finance.simplified_invoice_max_cents'") ?? 25000);
    }

    /**
     * Lignes, montants et « Facturer à » repris de la commande.
     *
     * @param array<string, mixed> $booking
     */
    private function fillFromBooking(Database $db, int $invoiceId, array $booking): void
    {
        $bookingId = (int) $booking['id'];
        $bill = (new BillingProfile($db))->snapshot($bookingId);
        $db->run(
            'UPDATE invoices SET customer_id = :cu, bill_name = :n, bill_contact = :c, bill_vat = :v, bill_address = :a, bill_email = :e,
                    bill_company = :co, bill_full = :f WHERE id = :id',
            [
                'cu' => (int) $booking['customer_id'],
                'n' => $bill['bill_name'], 'c' => $bill['bill_contact'] !== '' ? $bill['bill_contact'] : null, 'v' => $bill['bill_vat'],
                'a' => $bill['bill_address'] !== '' ? $bill['bill_address'] : null, 'e' => $bill['bill_email'],
                'co' => $bill['is_company'] ? 1 : 0,
                'f' => !$bill['is_company'] && (int) ($booking['bill_full'] ?? 0) === 1 ? 1 : 0,
                'id' => $invoiceId,
            ],
        );

        // Une ligne par prestation, une par extra, puis remise et déplacement :
        // le total des lignes est le HTVA de la commande.
        $lines = [];
        $items = $db->select('SELECT * FROM booking_items WHERE booking_id = :b ORDER BY id', ['b' => $bookingId]);
        foreach ($items as $item) {
            $qty = max(1, (int) $item['quantity']);
            $unit = (int) $item['unit_price_cents'];
            $lines[] = ['description' => (string) ($item['label_snapshot'] ?? 'Prestation'), 'quantity' => $qty, 'unit_price_cents' => $unit, 'line_total_cents' => $unit * $qty];
            $extras = $db->select('SELECT label_snapshot, unit_price_cents FROM booking_item_extras WHERE booking_item_id = :i ORDER BY id', ['i' => (int) $item['id']]);
            foreach ($extras as $x) {
                $lines[] = ['description' => (string) $x['label_snapshot'], 'quantity' => $qty, 'unit_price_cents' => (int) $x['unit_price_cents'], 'line_total_cents' => (int) $x['unit_price_cents'] * $qty];
            }
            // Ancienne commande dont le total de ligne ne suit pas prix × quantité.
            $gap = (int) $item['line_total_cents'] - array_sum(array_column(array_slice($lines, -1 - count($extras)), 'line_total_cents'));
            if ($gap !== 0) {
                $lines[] = ['description' => 'Ajustement', 'quantity' => 1, 'unit_price_cents' => $gap, 'line_total_cents' => $gap];
            }
        }
        $discount = (int) ($booking['discount_cents'] ?? 0);
        if ($discount > 0) {
            $lines[] = ['description' => 'Remise', 'quantity' => 1, 'unit_price_cents' => -$discount, 'line_total_cents' => -$discount];
        }
        $travel = (int) ($booking['travel_surcharge_cents'] ?? 0);
        if ($travel > 0) {
            $lines[] = ['description' => 'Frais de déplacement', 'quantity' => 1, 'unit_price_cents' => $travel, 'line_total_cents' => $travel];
        }
        $net = (int) $booking['total_cents'] - (int) $booking['vat_cents'];
        $gap = $net - array_sum(array_column($lines, 'line_total_cents'));
        if ($gap !== 0) {
            // Un ou deux centimes : l'arrondi qui fait tomber le total sur la
            // somme des prix TVAC. Au-delà : ancienne commande à ajuster.
            $label = abs($gap) <= 2 ? self::ROUNDING_LABEL : ($gap < 0 ? 'Remise' : 'Ajustement');
            $lines[] = ['description' => $label, 'quantity' => 1, 'unit_price_cents' => $gap, 'line_total_cents' => $gap];
        }
        if ($lines === []) {
            $lines[] = ['description' => 'Prestation', 'quantity' => 1, 'unit_price_cents' => 0, 'line_total_cents' => 0];
        }
        // Les montants de la commande font foi : le paiement attendu et la
        // facture tombent juste.
        $this->replaceLines($db, $invoiceId, $lines, (int) $booking['vat_rate_bp'], [
            'net' => $net, 'vat' => (int) $booking['vat_cents'], 'total' => (int) $booking['total_cents'],
        ]);
    }

    /**
     * Remplace les lignes et fixe les totaux : ceux donnés (repris de la
     * commande), sinon la somme des prix TVAC des lignes, avec au besoin une
     * ligne « Arrondi TVA » pour que le HTVA des lignes égale la base.
     *
     * @param list<array{description: string, quantity: int|float, unit_price_cents: int, line_total_cents: int}> $lines
     * @param array{net:int, vat:int, total:int}|null $totals
     */
    private function replaceLines(Database $db, int $invoiceId, array $lines, int $rate, ?array $totals = null): void
    {
        $lines = array_values(array_filter($lines, static fn (array $l): bool => $totals !== null || $l['description'] !== self::ROUNDING_LABEL));
        if ($totals === null) {
            $totals = Money::totalsFromTvacLines(array_map(static fn (array $l): int => (int) $l['line_total_cents'], $lines), $rate);
            if ($totals['rounding'] !== 0) {
                $lines[] = ['description' => self::ROUNDING_LABEL, 'quantity' => 1, 'unit_price_cents' => $totals['rounding'], 'line_total_cents' => $totals['rounding']];
            }
        }
        $db->run('DELETE FROM invoice_lines WHERE invoice_id = :id', ['id' => $invoiceId]);
        foreach ($lines as $i => $l) {
            $db->insert('invoice_lines', $l + ['invoice_id' => $invoiceId, 'vat_rate_bp' => $rate, 'sort_order' => $i]);
        }
        $db->run(
            'UPDATE invoices SET subtotal_cents = :s, vat_cents = :v, total_cents = :t WHERE id = :id',
            ['s' => $totals['net'], 'v' => $totals['vat'], 't' => $totals['total'], 'id' => $invoiceId],
        );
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
            if ($invoice['status'] === 'draft') {
                throw new \DomainException('Un brouillon ne s\'annule pas : modifiez-le ou supprimez-le.');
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
                'bill_company' => (int) ($invoice['bill_company'] ?? 0),
                'status' => 'issued',
                'issued_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
                'subtotal_cents' => (int) $invoice['subtotal_cents'],
                'vat_cents' => (int) $invoice['vat_cents'],
                'total_cents' => (int) $invoice['total_cents'],
                'vat_rate_bp' => (int) $invoice['vat_rate_bp'],
                'peppol_status' => $invoice['peppol_status'] === 'not_applicable' ? 'not_applicable' : 'pending',
            ] + (array_key_exists('to_accountable', $invoice) ? [
                // Suit la facture annulée : envoyée à Accountable si elle
                // l'était, au client par Accountable si elle l'était.
                'to_accountable' => (int) $invoice['to_accountable'],
                'client_via_accountable' => (int) $invoice['client_via_accountable'],
            ] : []) + (array_key_exists('work_ref', $invoice) ? [
                'service_on' => $invoice['service_on'],
                'work_ref' => $invoice['work_ref'],
            ] : []));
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

    /** Comme ACTIVE, sans les brouillons : la facture est émise (numérotée). */
    public const ISSUED = "status NOT IN ('draft', 'cancelled', 'credited') AND invoice_type <> 'credit_note'";

    /** Taux de TVA proposés sur un brouillon. */
    public const VAT_RATES = [2100 => '21 %', 1200 => '12 %', 600 => '6 %', 0 => '0 %'];

    /** Séries de numérotation : T = tickets simplifiés, F = factures complètes, NC = notes de crédit. */
    public const SERIES = ['T' => 'Tickets', 'F' => 'Factures complètes', 'NC' => 'Notes de crédit'];

    /**
     * Format des numéros par série (Réglages → Comptabilité) : {AAAA} =
     * l'année, {00000} = le numéro complété de zéros (autant de chiffres que
     * de zéros). F reprend le format d'Accountable.
     */
    public const DEFAULT_FORMATS = ['T' => 'T{AAAA}-{00000}', 'F' => 'INV / {AAAA} / {00000}', 'NC' => 'NC{AAAA}-{00000}'];

    public static function accountableEnabled(Database $db): bool
    {
        return (string) ($db->scalar("SELECT `value` FROM settings WHERE `key` = 'accountable.enabled'") ?? '0') === '1';
    }

    /** Numéro mis en forme : « INV / {AAAA} / {00000} », 2027, 1 → « INV / 2027 / 00001 ». */
    public static function applyFormat(string $format, int $year, int $n): string
    {
        $out = str_replace('{AAAA}', (string) $year, $format);

        return (string) preg_replace_callback('/\{(0+)\}/', static fn (array $m): string => str_pad((string) $n, strlen($m[1]), '0', STR_PAD_LEFT), $out);
    }

    /** Pourquoi un format de numéro est refusé, ou null s'il convient. */
    public static function formatError(string $format): ?string
    {
        if (preg_match_all('/\{0+\}/', $format) !== 1) {
            return 'il faut une seule fois {00000} (le numéro)';
        }
        if (!str_contains($format, '{AAAA}')) {
            return 'il faut {AAAA} (l\'année), sinon les numéros se répètent d\'une année à l\'autre';
        }
        if (mb_strlen(self::applyFormat($format, 2027, 1)) > 30) {
            return '30 caractères au plus';
        }
        if (preg_match('/[^\p{L}\p{N} \/._\-{}]/u', $format) === 1) {
            return 'lettres, chiffres, espaces, « / », « - », « . » et « _ » seulement';
        }

        return null;
    }

    /** Numéro sans espaces ni « / », pour un nom de fichier (« INV-2027-00001 »). */
    public static function fileSafe(string $number): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $number), '-');
    }

    /**
     * Le numéro que recevra la prochaine facture de la série, sans le réserver
     * (affiché sur le brouillon). Une autre facture émise entre-temps le
     * prendra : c'est une indication, pas une promesse.
     */
    public static function peekNumber(Database $db, string $series): string
    {
        $year = (int) Clock::toDisplay(Clock::nowUtc())->format('Y');
        $current = (int) ($db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => 'finance.invoice_seq_' . $series . '_' . $year]) ?? 0);
        $format = (string) ($db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => 'finance.number_format_' . $series]) ?? '');
        if ($format === '' || self::formatError($format) !== null) {
            $format = self::DEFAULT_FORMATS[$series];
        }

        return self::applyFormat($format, $year, $current + 1);
    }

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

        $format = (string) ($db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => 'finance.number_format_' . $series]) ?? '');
        if ($format === '' || self::formatError($format) !== null) {
            $format = self::DEFAULT_FORMATS[$series];
        }

        return self::applyFormat($format, $year, $next);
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
