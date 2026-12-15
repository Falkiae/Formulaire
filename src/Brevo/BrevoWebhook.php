<?php

declare(strict_types=1);

namespace Keepnew\Brevo;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * Retours de Brevo (webhooks) : sort de chaque e-mail ou SMS envoyé, et état
 * des adresses (rebond définitif, plainte, désinscription).
 *
 * Effets :
 *  - notifications_log.delivery_status : le journal de l'admin montre si le
 *    message est arrivé, a été ouvert, ou a rebondi ;
 *  - customers.email_status : une adresse en rebond définitif est signalée
 *    sur la fiche client et dans le planning, pour la corriger AVANT le
 *    rendez-vous (sinon le client ne reçoit ni confirmation ni rappel) ;
 *  - customers.unsubscribed_at : désinscription des communications
 *    commerciales (Brevo bloque lui-même les campagnes ; on le garde ici pour
 *    le savoir côté Keepnew).
 */
final class BrevoWebhook
{
    /** Événement Brevo normalisé → statut de livraison enregistré. */
    private const DELIVERY = [
        'request' => 'envoyé', 'sent' => 'envoyé', 'accepted' => 'envoyé',
        'delivered' => 'délivré',
        'opened' => 'ouvert', 'uniqueopened' => 'ouvert', 'proxyopen' => 'ouvert', 'uniqueproxyopen' => 'ouvert',
        'click' => 'cliqué', 'clicked' => 'cliqué',
        'softbounce' => 'rebond temporaire', 'deferred' => 'différé',
        'hardbounce' => 'rebond définitif', 'invalid' => 'adresse invalide', 'invalidemail' => 'adresse invalide',
        'blocked' => 'bloqué', 'spam' => 'signalé comme spam', 'complaint' => 'signalé comme spam',
        'error' => 'erreur', 'rejected' => 'refusé', 'unsubscribed' => 'désinscrit', 'unsubscribe' => 'désinscrit',
    ];

    /** Rang : un « délivré » arrivé après un « ouvert » ne le remplace pas. */
    private const RANK = [
        'envoyé' => 1, 'différé' => 2, 'rebond temporaire' => 2, 'délivré' => 3, 'ouvert' => 4, 'cliqué' => 5,
        'erreur' => 6, 'refusé' => 6, 'bloqué' => 7, 'adresse invalide' => 7, 'rebond définitif' => 7,
        'signalé comme spam' => 8, 'désinscrit' => 8,
    ];

    /** Événements qui rendent une adresse inutilisable. */
    private const BAD_ADDRESS = [
        'hardbounce' => 'hard_bounce', 'invalid' => 'invalid', 'invalidemail' => 'invalid',
        'blocked' => 'blocked', 'spam' => 'spam', 'complaint' => 'spam',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    public static function normalize(string $event): string
    {
        return strtolower(str_replace(['_', '-', ' '], '', $event));
    }

    /**
     * @param array<int|string, mixed> $payload un événement, ou une liste d'événements
     * @return int événements pris en compte
     */
    public function handle(array $payload): int
    {
        $events = array_is_list($payload) ? $payload : [$payload];
        $handled = 0;
        foreach ($events as $event) {
            if (is_array($event) && $this->handleOne($event)) {
                $handled++;
            }
        }

        return $handled;
    }

    /** @param array<string, mixed> $e */
    private function handleOne(array $e): bool
    {
        $name = self::normalize((string) ($e['event'] ?? $e['msg_status'] ?? $e['status'] ?? ''));
        if ($name === '') {
            return false;
        }
        $email = mb_strtolower(trim((string) ($e['email'] ?? '')));
        $messageId = (string) ($e['message-id'] ?? $e['messageId'] ?? $e['message_id'] ?? '');
        $at = $this->eventDate($e);
        $done = false;

        $status = self::DELIVERY[$name] ?? null;
        if ($status !== null && $messageId !== '') {
            foreach ($this->db->select(
                'SELECT id, delivery_status FROM notifications_log WHERE provider_ref = :r OR provider_ref = :r2',
                ['r' => $messageId, 'r2' => trim($messageId, '<>')],
            ) as $log) {
                $current = (string) ($log['delivery_status'] ?? '');
                if ((self::RANK[$status] ?? 0) >= (self::RANK[$current] ?? 0)) {
                    $this->db->run(
                        'UPDATE notifications_log SET delivery_status = :s, delivery_at = :at WHERE id = :id',
                        ['s' => $status, 'at' => $at, 'id' => (int) $log['id']],
                    );
                }
                $done = true;
            }
        }

        if ($email !== '') {
            if (isset(self::BAD_ADDRESS[$name])) {
                $done = $this->db->run(
                    "UPDATE customers SET email_status = :s WHERE email = :e AND (email_status IS NULL OR email_status <> 'spam')",
                    ['s' => self::BAD_ADDRESS[$name], 'e' => $email],
                )->rowCount() > 0 || $done;
            } elseif (in_array($name, ['delivered', 'opened', 'uniqueopened', 'click'], true)) {
                // Une adresse corrigée et de nouveau délivrée redevient valide.
                $this->db->run(
                    "UPDATE customers SET email_status = NULL WHERE email = :e AND email_status IN ('hard_bounce','invalid','blocked')",
                    ['e' => $email],
                );
            }
            if ($name === 'unsubscribed' || $name === 'unsubscribe') {
                $done = $this->db->run(
                    'UPDATE customers SET unsubscribed_at = COALESCE(unsubscribed_at, :at) WHERE email = :e',
                    ['at' => $at, 'e' => $email],
                )->rowCount() > 0 || $done;
            }
        }

        return $done;
    }

    /** @param array<string, mixed> $e */
    private function eventDate(array $e): string
    {
        if (isset($e['ts_event']) && is_numeric($e['ts_event'])) {
            return gmdate('Y-m-d H:i:s', (int) $e['ts_event']);
        }
        if (isset($e['ts']) && is_numeric($e['ts'])) {
            return gmdate('Y-m-d H:i:s', (int) $e['ts']);
        }

        return Clock::nowUtc()->format('Y-m-d H:i:s');
    }

    /** Clé secrète de l'adresse de retour, dérivée de APP_KEY. */
    public static function key(string $appKey): string
    {
        return substr(hash_hmac('sha256', 'brevo-webhook', $appKey), 0, 32);
    }
}
