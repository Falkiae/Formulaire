<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SendingPause;
use Keepnew\Notification\TestMode;
use Keepnew\Support\SchemaStatus;

/**
 * Ce qui suit l'émission d'une facture : l'e-mail au client (PDF joint) et
 * l'envoi à Accountable. Un seul endroit, pour que la fiche prestation, la
 * page Factures et l'écran du brouillon disent la même chose.
 */
final class InvoiceDispatcher
{
    private const FULL_BY_METHOD = 'invoice.full_by_method';

    public function __construct(
        private readonly Database $db,
        private readonly NotificationService $notifications,
        private readonly AccountableBridge $accountable,
    ) {
    }

    /**
     * Fin d'une prestation (app technicien, fiche prestation, tapis rendus) :
     * ticket ou facture, selon une seule règle.
     *
     *  - Ticket TVA (particulier, sous le seuil, pas de facture demandée) :
     *    numéroté et envoyé au client tout de suite, rien à valider.
     *  - Facture complète (à partir du seuil, entreprise, facture demandée,
     *    « sur facture », voitures hors abonnement, service toujours facturé
     *    comme une terrasse) : un brouillon, que le bureau relit et envoie.
     *  - Passage d'abonnement sans supplément : rien.
     *
     * Sans effet sur une commande déjà facturée : aucun second envoi.
     *
     * @return array{kind:'ticket'|'draft'|'issued'|'none'|'later', number:string, invoice_id:int,
     *               status:string, recipient:string, error:string}
     */
    public function settle(int $bookingId): array
    {
        $out = ['kind' => 'none', 'number' => '', 'invoice_id' => 0, 'status' => '', 'recipient' => '', 'error' => ''];
        $booking = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null || str_starts_with((string) $booking['reference'], InvoiceService::HISTORY_PREFIX)) {
            return $out;
        }
        if ($booking['status'] !== 'completed') {
            // Commande en plusieurs rendez-vous : le document attend le dernier.
            return ['kind' => 'later'] + $out;
        }
        $hadCredit = $this->db->scalar("SELECT 1 FROM invoices WHERE booking_id = :b AND status = 'credited' LIMIT 1", ['b' => $bookingId]) !== null;
        $service = new InvoiceService($this->db);
        // « Sur facture » et voitures hors abonnement : toujours une facture
        // complète, même sous le seuil du ticket.
        $mustBeFull = !empty($booking['subscription_id'])
            || $this->db->scalar("SELECT 1 FROM payments WHERE booking_id = :b AND method = 'invoice' AND status IN ('pending', 'paid') LIMIT 1", ['b' => $bookingId]) !== null;
        if ($mustBeFull && (int) $booking['total_cents'] > 0 && SchemaStatus::hasColumn($this->db, 'bookings', 'bill_full')) {
            if ((int) $booking['bill_full'] === 0) {
                // Imposée par le mode, pas demandée par le client : une
                // correction du paiement doit pouvoir revenir au ticket.
                $this->db->insert('audit_log', ['action' => self::FULL_BY_METHOD, 'entity_type' => 'booking', 'entity_id' => $bookingId]);
            }
            $this->db->run('UPDATE bookings SET bill_full = 1 WHERE id = :b', ['b' => $bookingId]);
            $service->syncDraft($bookingId);
        }
        $invoice = $service->draftFromBooking($bookingId);
        if ($invoice['status'] === InvoiceService::NOT_NEEDED) {
            return $out;
        }
        $out['invoice_id'] = (int) $invoice['id'];
        if ($invoice['status'] !== 'draft') {
            return ['kind' => 'issued', 'number' => (string) $invoice['number']] + $out;
        }
        $isTicket = InvoiceService::kindFor($this->db, $invoice)['series'] === 'T';
        // Au bureau aussi : un brouillon retouché à la main, une commande déjà
        // corrigée par une note de crédit, un montant à 0 €.
        if (!$isTicket || $mustBeFull || $hadCredit || $invoice['edited_at'] !== null || (int) $invoice['total_cents'] <= 0) {
            return ['kind' => 'draft'] + $out;
        }
        $issued = $service->issue((int) $invoice['id']);
        if (empty($issued['just_created'])) {
            return ['kind' => 'issued', 'number' => (string) $issued['number']] + $out;
        }
        $out = ['kind' => 'ticket', 'number' => (string) $issued['number']] + $out;
        if (SendingPause::isPaused($this->db) && !TestMode::isActive($this->db)) {
            return ['status' => 'paused', 'error' => 'envois aux clients en pause'] + $out;
        }

        return $this->sendToClient($bookingId) + $out;
    }

    /**
     * La facture complète est-elle voulue par le client, ou seulement due au
     * mode « sur facture » ? Dans le doute (commandes d'avant ce suivi) : oui.
     */
    public function fullWantedByClient(int $bookingId): bool
    {
        return (int) ($this->db->scalar('SELECT bill_full FROM bookings WHERE id = :b', ['b' => $bookingId]) ?? 0) === 1
            && $this->db->scalar(
                "SELECT 1 FROM audit_log WHERE entity_type = 'booking' AND entity_id = :b AND action = :a LIMIT 1",
                ['b' => $bookingId, 'a' => self::FULL_BY_METHOD],
            ) === null;
    }

    /**
     * Le document d'une commande terminée, relu dans la base (écran rouvert
     * plus tard) : mêmes clés que settle().
     *
     * @return array<string, mixed>
     */
    public static function document(Database $db, int $bookingId): array
    {
        $out = ['kind' => 'none', 'number' => '', 'status' => '', 'recipient' => '', 'error' => ''];
        if ($db->scalar('SELECT status FROM bookings WHERE id = :b', ['b' => $bookingId]) !== 'completed') {
            return ['kind' => 'later'] + $out;
        }
        $i = $db->selectOne('SELECT number, status FROM invoices WHERE booking_id = :b AND ' . InvoiceService::ACTIVE . ' ORDER BY id DESC LIMIT 1', ['b' => $bookingId]);
        if ($i === null) {
            return $out;
        }
        if ($i['status'] === 'draft') {
            return ['kind' => 'draft'] + $out;
        }
        if (!str_starts_with((string) $i['number'], 'T')) {
            return ['kind' => 'issued', 'number' => (string) $i['number']] + $out;
        }
        $log = $db->selectOne(
            "SELECT status, recipient FROM notifications_log
              WHERE booking_id = :b AND event_key = :k AND channel = 'email' ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId, 'k' => NotificationService::INVOICE_ISSUED],
        );

        return ['kind' => 'ticket', 'number' => (string) $i['number'], 'status' => (string) ($log['status'] ?? 'none'), 'recipient' => (string) ($log['recipient'] ?? '')] + $out;
    }

    /**
     * Phrase pour le bureau après settle().
     *
     * @param array<string, mixed> $r
     */
    public static function officeSentence(array $r): string
    {
        if ($r['kind'] === 'draft') {
            return 'Le brouillon de facture est prêt : relisez-le, puis émettez-le.';
        }
        if ($r['kind'] !== 'ticket') {
            return '';
        }

        return 'Ticket ' . $r['number'] . match ($r['status']) {
            'sent' => ' créé et envoyé à ' . $r['recipient'] . '.',
            'queued' => ' créé : il part au client dans quelques minutes.',
            default => ' créé, mais pas envoyé' . ($r['error'] !== '' ? ' (' . $r['error'] . ')' : '') . ' : envoyez-le ou imprimez-le depuis Finances → Factures.',
        };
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
