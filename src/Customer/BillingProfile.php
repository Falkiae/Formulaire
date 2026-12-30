<?php

declare(strict_types=1);

namespace Keepnew\Customer;

use Keepnew\Core\Database;

/**
 * « Facturer à » : à qui la facture d'une commande est adressée.
 *
 * Rien n'est demandé à la réservation. Les informations se complètent au
 * moment du paiement (app technicien, fiche prestation) : particulier ou
 * entreprise, raison sociale, n° de TVA, adresse et e-mail de facturation.
 * Elles sont gardées sur la fiche client (préremplies la fois suivante), puis
 * copiées sur la facture à son émission (snapshot()) : la facture ne change
 * plus ensuite.
 */
final class BillingProfile
{
    /** Champs du formulaire « Facturer à » (views/_billing_fields.php). */
    public const FIELDS = ['bill_edit', 'bill_kind', 'bill_company', 'bill_vat', 'bill_street', 'bill_number', 'bill_postal', 'bill_city', 'bill_email', 'bill_full'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Ce qui figurera sur la facture de la commande, à cet instant.
     *
     * @return array{kind:string, company:string, vat:string, contact:string, name:string,
     *               street:string, number:string, box:string, postal:string, city:string,
     *               email:string, billing_email:string, custom_address:bool, full:bool}
     */
    public function forBooking(int $bookingId): array
    {
        // « Le client veut une facture complète » : colonne ajoutée par la
        // migration 015, d'où le SELECT *.
        $booking = $this->db->selectOne('SELECT * FROM bookings WHERE id = :b', ['b' => $bookingId]) ?? [];
        $addressId = !empty($booking['address_id']) ? (int) $booking['address_id'] : null;
        if ($addressId === null || $this->db->scalar('SELECT 1 FROM addresses WHERE id = :id', ['id' => $addressId]) === null) {
            $job = $this->db->scalar(
                'SELECT a.id FROM jobs j JOIN addresses a ON a.id = j.address_id WHERE j.booking_id = :b ORDER BY j.id LIMIT 1',
                ['b' => $bookingId],
            );
            $addressId = $job !== null ? (int) $job : null;
        }

        return $this->forCustomer((int) ($booking['customer_id'] ?? 0), $addressId, (int) ($booking['bill_full'] ?? 0) === 1);
    }

    /**
     * Même chose sans commande (tapis à rendre : la commande est créée au
     * moment du paiement). $addressId : adresse du rendez-vous, à défaut
     * d'une adresse de facturation propre au client.
     *
     * @return array<string, mixed>
     */
    public function forCustomer(int $customerId, ?int $addressId, bool $full = false): array
    {
        $row = $this->db->selectOne(
            'SELECT type, first_name, last_name, company_name, vat_number, email, billing_email, billing_address_id FROM customers WHERE id = :id',
            ['id' => $customerId],
        ) ?? [];
        $address = null;
        if (!empty($row['billing_address_id'])) {
            $address = $this->db->selectOne('SELECT * FROM addresses WHERE id = :id', ['id' => (int) $row['billing_address_id']]);
        }
        $custom = $address !== null;
        if ($address === null && $addressId !== null) {
            $address = $this->db->selectOne('SELECT * FROM addresses WHERE id = :id', ['id' => $addressId]);
        }

        $company = trim((string) ($row['company_name'] ?? ''));
        $vat = trim((string) ($row['vat_number'] ?? ''));
        $contact = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        $isCompany = ($row['type'] ?? 'b2c') === 'b2b' || $vat !== '';
        $billingEmail = trim((string) ($row['billing_email'] ?? ''));

        return [
            'kind' => $isCompany ? 'entreprise' : 'particulier',
            'company' => $company,
            'vat' => $vat,
            'contact' => $contact,
            'name' => $isCompany && $company !== '' ? $company : $contact,
            'street' => (string) ($address['street'] ?? ''),
            'number' => (string) ($address['number'] ?? ''),
            'box' => (string) ($address['box'] ?? ''),
            'postal' => (string) ($address['postal_code'] ?? ''),
            'city' => (string) ($address['city'] ?? ''),
            'email' => $billingEmail !== '' ? $billingEmail : (string) ($row['email'] ?? ''),
            'billing_email' => $billingEmail,
            'custom_address' => $custom,
            'full' => $full,
        ];
    }

    /**
     * Les lignes « Facturé à », en une phrase courte pour l'admin.
     *
     * @param array<string, mixed> $p
     */
    public static function summary(array $p): string
    {
        $parts = [(string) $p['name']];
        if ($p['kind'] === 'entreprise' && $p['vat'] !== '') {
            $parts[] = 'TVA ' . self::formatVat((string) $p['vat']);
        }
        $street = trim($p['street'] . ' ' . $p['number'] . ($p['box'] !== '' ? ' bte ' . $p['box'] : ''));
        if ($street !== '') {
            $parts[] = $street . ', ' . trim($p['postal'] . ' ' . $p['city']);
        }

        return implode(' · ', array_filter($parts, static fn (string $v): bool => $v !== ''));
    }

    /**
     * Le formulaire apporte-t-il un changement ? (Les champs arrivent
     * préremplis même quand personne n'y a touché.)
     *
     * @param array<string, mixed> $in
     */
    public function changed(int $bookingId, array $in): bool
    {
        if (($in['bill_edit'] ?? '') !== '1') {
            return false;
        }
        $p = $this->forBooking($bookingId);
        $now = [
            'bill_kind' => $p['kind'], 'bill_company' => $p['company'], 'bill_vat' => $p['vat'],
            'bill_street' => $p['street'], 'bill_number' => $p['number'], 'bill_postal' => $p['postal'],
            'bill_city' => $p['city'], 'bill_email' => $p['billing_email'],
            'bill_full' => $p['full'] ? '1' : '',
        ];
        foreach ($now as $k => $v) {
            if (trim((string) ($in[$k] ?? '')) !== trim((string) $v)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enregistre ce qui a été saisi (champs « bill_* » d'un formulaire).
     * Renvoie un message d'erreur, ou null si tout est enregistré.
     *
     * @param array<string, mixed> $in
     */
    public function save(int $bookingId, array $in): ?string
    {
        $row = $this->db->selectOne(
            'SELECT b.customer_id, b.address_id, c.billing_address_id FROM bookings b JOIN customers c ON c.id = b.customer_id WHERE b.id = :b',
            ['b' => $bookingId],
        );
        if ($row === null) {
            return 'Commande introuvable.';
        }
        $get = static fn (string $k): string => trim((string) ($in[$k] ?? ''));
        $isCompany = $get('bill_kind') === 'entreprise';
        $company = $get('bill_company');
        $vat = '';
        if ($isCompany) {
            if ($company === '') {
                return 'Indiquez le nom de l\'entreprise.';
            }
            if ($get('bill_vat') !== '') {
                $vat = self::normalizeVat($get('bill_vat'));
                if ($vat === null) {
                    return 'Numéro de TVA invalide : « ' . $get('bill_vat') . ' ». Format belge attendu : BE0123.456.789.';
                }
            }
        }
        $email = $get('bill_email');
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'E-mail de facturation invalide.';
        }

        $current = $this->forBooking($bookingId);
        $address = [
            'street' => $get('bill_street'),
            'number' => $get('bill_number'),
            'postal_code' => $get('bill_postal'),
            'city' => $get('bill_city'),
        ];
        $sameAsJob = $this->isJobAddress($bookingId, $address);
        if (!$sameAsJob && ($address['street'] === '' || $address['postal_code'] === '' || $address['city'] === '')) {
            return 'Adresse de facturation incomplète (rue, code postal et ville).';
        }

        $customerId = (int) $row['customer_id'];
        // Facture complète demandée (particulier sous le seuil du ticket).
        $wantsFull = !$isCompany && $get('bill_full') === '1';
        if ($wantsFull !== $current['full']) {
            $this->db->run('UPDATE bookings SET bill_full = :f WHERE id = :b', ['f' => $wantsFull ? 1 : 0, 'b' => $bookingId]);
        }
        $this->db->transaction(function (Database $db) use ($row, $customerId, $isCompany, $company, $vat, $email, $address, $sameAsJob, $current): void {
            $billingAddressId = $row['billing_address_id'] !== null ? (int) $row['billing_address_id'] : null;
            if ($sameAsJob) {
                $billingAddressId = null;
            } elseif ($billingAddressId !== null) {
                $db->run(
                    // Autre rue : l'ancienne position serait fausse (lue avant d'être remplacée, dans cet ordre).
                    'UPDATE addresses SET lat = IF(street = :s2 AND postal_code = :p2 AND number <=> :n2, lat, NULL), lng = IF(lat IS NULL, NULL, lng),
                            street = :street, number = :number, box = NULL, postal_code = :postal_code, city = :city WHERE id = :id',
                    $address + ['s2' => $address['street'], 'p2' => $address['postal_code'], 'n2' => $address['number'], 'id' => $billingAddressId],
                );
            } else {
                $billingAddressId = $db->insert('addresses', $address + ['customer_id' => $customerId, 'label' => 'Facturation', 'number' => $address['number'] ?: null]);
            }
            $db->run(
                'UPDATE customers SET type = :t, company_name = :co, vat_number = :vat, billing_email = :em, billing_address_id = :ba WHERE id = :id',
                [
                    't' => $isCompany ? 'b2b' : 'b2c',
                    // Repasser en particulier ne perd pas la raison sociale
                    // déjà connue, mais la TVA ne s'applique plus.
                    'co' => $isCompany ? $company : ($current['company'] !== '' ? $current['company'] : null),
                    'vat' => $isCompany && $vat !== '' ? $vat : null,
                    'em' => $email !== '' ? $email : null,
                    'ba' => $billingAddressId,
                    'id' => $customerId,
                ],
            );
        });
        // Brouillon de facture pas encore retouché : il suit « Facturer à ».
        (new \Keepnew\Invoice\InvoiceService($this->db))->syncDraft($bookingId);

        return null;
    }

    /**
     * Copie figée pour la facture (colonnes invoices.bill_*), et le type de
     * client qui décide de la série.
     *
     * @return array{bill_name:string, bill_contact:string, bill_vat:?string, bill_address:string, bill_email:?string, is_company:bool}
     */
    public function snapshot(int $bookingId): array
    {
        $p = $this->forBooking($bookingId);
        $isCompany = $p['kind'] === 'entreprise';
        $lines = array_filter([
            trim($p['street'] . ' ' . $p['number'] . ($p['box'] !== '' ? ' bte ' . $p['box'] : '')),
            trim($p['postal'] . ' ' . $p['city']),
        ], static fn (string $l): bool => $l !== '');

        return [
            'bill_name' => $p['name'],
            'bill_contact' => $isCompany && $p['contact'] !== $p['name'] ? $p['contact'] : '',
            'bill_vat' => $isCompany && $p['vat'] !== '' ? $p['vat'] : null,
            'bill_address' => implode("\n", $lines),
            'bill_email' => $p['billing_email'] !== '' ? $p['billing_email'] : null,
            'is_company' => $isCompany,
        ];
    }

    /**
     * N° de TVA nettoyé (« BE0123456789 »), ou null s'il est invalide.
     * Belgique : 10 chiffres commençant par 0 ou 1, clé modulo 97 vérifiée.
     * Autres pays de l'UE : préfixe de deux lettres et 2 à 13 caractères.
     */
    public static function normalizeVat(string $raw): ?string
    {
        $v = strtoupper((string) preg_replace('/[\s.\-\/]/', '', $raw));
        if (preg_match('/^\d{9,10}$/', $v) === 1) {
            $v = 'BE' . $v;
        }
        if (preg_match('/^BE(\d{9,10})$/', $v, $m) === 1) {
            $digits = str_pad($m[1], 10, '0', STR_PAD_LEFT);
            if (!in_array($digits[0], ['0', '1'], true)) {
                return null;
            }
            $check = 97 - ((int) substr($digits, 0, 8) % 97);

            return $check === (int) substr($digits, 8, 2) ? 'BE' . $digits : null;
        }

        return preg_match('/^(AT|BG|CY|CZ|DE|DK|EE|EL|ES|FI|FR|HR|HU|IE|IT|LT|LU|LV|MT|NL|PL|PT|RO|SE|SI|SK|XI)[0-9A-Z]{2,13}$/', $v) === 1 ? $v : null;
    }

    /**
     * BE0123456789 → BE 0123.456.789 (lisible sur la facture).
     */
    public static function formatVat(string $vat): string
    {
        return preg_match('/^BE(\d{4})(\d{3})(\d{3})$/', $vat, $m) === 1 ? 'BE ' . $m[1] . '.' . $m[2] . '.' . $m[3] : $vat;
    }

    /**
     * @param array{street:string, number:string, postal_code:string, city:string} $address
     */
    private function isJobAddress(int $bookingId, array $address): bool
    {
        $job = $this->db->selectOne(
            'SELECT a.street, a.number, a.postal_code, a.city FROM bookings b JOIN addresses a ON a.id = b.address_id WHERE b.id = :b',
            ['b' => $bookingId],
        ) ?? $this->db->selectOne(
            'SELECT a.street, a.number, a.postal_code, a.city FROM jobs j JOIN addresses a ON a.id = j.address_id WHERE j.booking_id = :b ORDER BY j.id LIMIT 1',
            ['b' => $bookingId],
        );
        if ($job === null) {
            return $address['street'] === '' && $address['postal_code'] === '' && $address['city'] === '';
        }
        $norm = static fn (?string $v): string => mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $v)));
        foreach (['street', 'number', 'postal_code', 'city'] as $k) {
            if ($norm($job[$k]) !== $norm($address[$k])) {
                return false;
            }
        }

        return true;
    }
}
