<?php

declare(strict_types=1);

namespace Keepnew\Tech;

use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Customer\BillingProfile;
use Keepnew\Invoice\InvoiceService;

/**
 * Étape « Ticket ou facture » de l'app technicien (fin de prestation et
 * tapis rendus) : ce que l'écran affiche, ce qui manque, ce qu'on enregistre.
 *
 * Facture complète : à partir du seuil (250 €), client professionnel, facture
 * demandée, paiement « Sur facture », ou service toujours facturé (terrasse,
 * polissage : FullInvoiceRule). Sinon, ticket TVA envoyé tout seul.
 * L'émission elle-même est faite par InvoiceDispatcher::settle().
 */
final class EndDocument
{
    /** Champs du formulaire (views/tech/_document.php). */
    private const FIELDS = ['wants_invoice', 'bill_kind', 'bill_company', 'bill_vat', 'bill_first', 'bill_last',
        'bill_street', 'bill_number', 'bill_postal', 'bill_city', 'bill_email', 'client_email', 'no_email'];

    public function __construct(private readonly Database $db, private readonly BillingProfile $billing)
    {
    }

    /**
     * Ce qu'il faut pour afficher l'étape.
     *
     * @param ?string $always le service qui impose la facture (FullInvoiceRule), ou null
     * @return array<string, mixed>
     */
    public function view(int $customerId, ?int $addressId, bool $wantsFull, ?string $always = null): array
    {
        $c = $this->db->selectOne('SELECT first_name, last_name, email FROM customers WHERE id = :id', ['id' => $customerId]) ?? [];
        $bill = $this->billing->forCustomer($customerId, $addressId, $wantsFull);

        return [
            'bill' => $bill,
            'first' => trim((string) ($c['first_name'] ?? '')),
            'last' => trim((string) ($c['last_name'] ?? '')),
            'email' => trim($bill['email']),
            'masked' => self::mask($bill['email']),
            'threshold' => InvoiceService::threshold($this->db),
            'is_company' => $bill['kind'] === 'entreprise',
            'always' => $always,
        ];
    }

    /** @return array<string, string> */
    public static function read(Request $request): array
    {
        $in = [];
        foreach (self::FIELDS as $k) {
            $in[$k] = trim($request->string($k));
        }

        return $in;
    }

    /**
     * @param array<string, string> $in
     * @param array<string, mixed> $view
     */
    public static function isFull(array $in, array $view, int $total, string $method): bool
    {
        return $total >= (int) $view['threshold'] || $method === 'invoice' || $in['wants_invoice'] === '1' || $view['is_company'] || ($view['always'] ?? null) !== null;
    }

    /**
     * Ce qui manque pour terminer, ou null.
     *
     * @param array<string, string> $in
     * @param array<string, mixed> $view
     */
    public static function missing(array $in, array $view, bool $full): ?string
    {
        $isMail = static fn (string $v): bool => filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
        if (!$full) {
            if ($view['email'] === '' && $in['no_email'] !== '1' && !$isMail($in['client_email'])) {
                return $in['client_email'] === ''
                    ? 'Ajoutez l\'e-mail du client, ou indiquez qu\'il n\'a pas d\'e-mail.'
                    : 'E-mail du client invalide.';
            }

            return null;
        }
        if ($in['bill_kind'] === 'entreprise') {
            if ($in['bill_company'] === '') {
                return 'Indiquez le nom de la société.';
            }
            if ($in['bill_vat'] === '' || BillingProfile::normalizeVat($in['bill_vat']) === null) {
                return $in['bill_vat'] === '' ? 'Indiquez le n° de TVA de la société.' : 'N° de TVA invalide : vérifiez les chiffres.';
            }
        } elseif ($in['bill_first'] . $in['bill_last'] === '') {
            return 'Indiquez le nom du client.';
        }
        foreach (['bill_street' => 'la rue', 'bill_number' => 'le numéro', 'bill_postal' => 'le code postal', 'bill_city' => 'la ville'] as $k => $label) {
            if ($in[$k] === '') {
                return 'Adresse de facturation : indiquez ' . $label . '.';
            }
        }

        return $in['bill_email'] !== '' && !$isMail($in['bill_email']) ? 'E-mail pour la facture invalide.' : null;
    }

    /**
     * Enregistre « Facturer à » et l'e-mail (après missing()). Renvoie un
     * message d'erreur, ou null.
     *
     * @param array<string, string> $in
     * @param array<string, mixed> $view
     */
    public function save(int $bookingId, array $in, array $view, bool $full): ?string
    {
        $customerId = (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $bookingId]);
        if (!$full) {
            if (!empty($view['bill']['full'])) {
                // La facture demandée plus tôt ne l'est plus.
                $this->db->run('UPDATE bookings SET bill_full = 0 WHERE id = :b', ['b' => $bookingId]);
            }
            if ($view['email'] === '' && $in['no_email'] !== '1') {
                $this->db->run("UPDATE customers SET email = :e WHERE id = :id AND email = ''", ['e' => mb_strtolower($in['client_email']), 'id' => $customerId]);
            }

            return null;
        }
        if ($in['bill_kind'] !== 'entreprise' && ($in['bill_first'] !== $view['first'] || $in['bill_last'] !== $view['last'])) {
            $this->db->run('UPDATE customers SET first_name = :f, last_name = :l WHERE id = :id', [
                'f' => mb_substr($in['bill_first'], 0, 120), 'l' => mb_substr($in['bill_last'], 0, 120), 'id' => $customerId,
            ]);
        }
        $bill = ['bill_edit' => '1', 'bill_full' => $in['bill_kind'] !== 'entreprise' && $in['wants_invoice'] === '1' ? '1' : ''] + $in;

        return $this->billing->changed($bookingId, $bill) ? $this->billing->save($bookingId, $bill) : null;
    }

    /** f•••@gmail.com : le client est à côté, l'écran n'affiche pas tout. */
    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false || $at === 0 ? $email : mb_substr($email, 0, 1) . '•••' . substr($email, $at);
    }
}
