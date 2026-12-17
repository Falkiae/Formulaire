<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;
use Keepnew\Notification\NotificationService;

/**
 * Ce qui suit l'émission d'une facture : l'e-mail au client (PDF joint) et
 * l'envoi à Accountable. Un seul endroit, pour que la fiche prestation, la
 * page Factures et l'écran du brouillon disent la même chose.
 */
final class InvoiceDispatcher
{
    public function __construct(
        private readonly Database $db,
        private readonly NotificationService $notifications,
        private readonly AccountableBridge $accountable,
    ) {
    }

    /**
     * Facture qui vient d'être émise : elle part au client (sauf si
     * Accountable s'en charge, ou $emailClient = false) et vers Accountable.
     * Renvoie la phrase à afficher.
     *
     * @param array<string, mixed> $invoice
     */
    public function afterIssue(array $invoice, bool $emailClient = true): string
    {
        $head = 'Facture ' . $invoice['number'] . ' émise';
        $toAccountable = $this->accountable->afterIssue($invoice);
        if ((int) ($invoice['client_via_accountable'] ?? 0) === 1) {
            return $head . '.' . $toAccountable;
        }
        if (!$emailClient || $invoice['booking_id'] === null) {
            return $head . ' (pas envoyée au client).' . $toAccountable;
        }
        $outcome = $this->sendToClient((int) $invoice['booking_id']);
        if ($outcome['status'] === 'sent') {
            return $head . ' et envoyée à ' . $outcome['recipient'] . '.' . $toAccountable;
        }

        return $head . ', mais non envoyée' . ($outcome['error'] !== '' ? ' : ' . $outcome['error'] : '') . '.' . $toAccountable;
    }

    /**
     * Envoie (ou renvoie) au client la facture ou la note de crédit de la
     * commande, et dit ce qui s'est passé.
     *
     * @return array{status: string, recipient: string, error: string}
     */
    public function sendToClient(int $bookingId, string $event = NotificationService::INVOICE_ISSUED): array
    {
        $before = (int) ($this->db->scalar('SELECT COALESCE(MAX(id), 0) FROM notifications_log') ?? 0);
        $this->notifications->trigger($event, $bookingId);
        $log = $this->db->selectOne(
            "SELECT status, recipient, error FROM notifications_log
              WHERE id > :before AND booking_id = :b AND event_key = :k AND channel = 'email'
              ORDER BY id DESC LIMIT 1",
            ['before' => $before, 'b' => $bookingId, 'k' => $event],
        );
        if ($log === null) {
            return ['status' => 'none', 'recipient' => '', 'error' => 'client sans e-mail, ou message coupé dans Messages aux clients'];
        }

        return ['status' => (string) $log['status'], 'recipient' => (string) $log['recipient'], 'error' => (string) ($log['error'] ?? '')];
    }
}
