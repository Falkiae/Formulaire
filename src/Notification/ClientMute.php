<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Database;
use Keepnew\Support\SchemaStatus;

/**
 * Notifications au client coupées pour un rendez-vous, toute une série ou un
 * abonnement (choix du bureau) : ni confirmation, ni rappel, ni changement de
 * date, ni « en route », ni demande d'avis, ni relance d'entretien. Le ticket
 * TVA, la facture et la note de crédit partent toujours. L'équipe reste
 * prévenue. Sans effet tant que la migration 045 n'est pas importée.
 */
final class ClientMute
{
    public const REASON = 'Notifications au client coupées pour ce rendez-vous';

    /** Documents : ils partent toujours. */
    private const ALWAYS = [NotificationService::INVOICE_ISSUED, NotificationService::CREDIT_NOTE_ISSUED];

    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'bookings', 'notify_client');
    }

    public static function booking(Database $db, ?int $id): bool
    {
        return self::isMuted($db, 'bookings', $id);
    }

    public static function series(Database $db, ?int $id): bool
    {
        return self::isMuted($db, 'booking_series', $id);
    }

    public static function subscription(Database $db, ?int $id): bool
    {
        return self::isMuted($db, 'subscriptions', $id);
    }

    /** Commande de tapis emportés pendant un rendez-vous dont les notifications sont coupées. */
    public static function rug(Database $db, int $orderId): bool
    {
        return self::enabled($db) && SchemaStatus::hasColumn($db, 'rug_orders', 'visit_booking_id')
            && $db->scalar(
                'SELECT 1 FROM rug_orders o JOIN bookings b ON b.id = o.visit_booking_id WHERE o.id = :id AND b.notify_client = 0',
                ['id' => $orderId],
            ) !== null;
    }

    /** Ce message (ligne de notifications_log) doit-il rester ici ? Dernier contrôle avant l'envoi. */
    public static function blocks(Database $db, array $log): bool
    {
        if (in_array($log['event_key'], self::ALWAYS, true)) {
            return false;
        }

        return self::booking($db, (int) ($log['booking_id'] ?? 0)) || self::subscription($db, (int) ($log['subscription_id'] ?? 0))
            || self::series($db, (int) ($log['series_id'] ?? 0)) || self::rug($db, (int) ($log['rug_order_id'] ?? 0));
    }

    public static function always(string $eventKey): bool
    {
        return in_array($eventKey, self::ALWAYS, true);
    }

    /** @return array{notify_client?:int} colonne à écrire à la création */
    public static function columns(Database $db, bool $notify): array
    {
        return self::enabled($db) ? ['notify_client' => $notify ? 1 : 0] : [];
    }

    /** Colonne à lire dans une requête : 1 = le client est prévenu (toujours 1 si elle n'existe pas encore). */
    public static function select(Database $db, string $alias = 'b'): string
    {
        return (self::enabled($db) ? $alias . '.notify_client' : '1') . ' AS notify_client';
    }

    /** Condition SQL « notifications actives » (vide si la colonne n'existe pas encore). */
    public static function sql(Database $db, string $alias): string
    {
        return self::enabled($db) ? " AND {$alias}.notify_client = 1" : '';
    }

    public static function setBooking(Database $db, int $id, bool $notify): void
    {
        self::set($db, 'bookings', 'id', $id, $notify);
    }

    /**
     * Toute la série (ou l'abonnement) : la règle et les rendez-vous qui ne
     * sont pas encore faits.
     *
     * @param 'booking_series'|'subscriptions' $table
     * @return list<int> rendez-vous concernés
     */
    public static function setAll(Database $db, string $table, int $id, bool $notify): array
    {
        if (!self::enabled($db)) {
            return [];
        }
        $column = $table === 'subscriptions' ? 'subscription_id' : 'series_id';
        self::set($db, $table, 'id', $id, $notify);
        $ids = array_map('intval', array_column($db->select(
            "SELECT id FROM bookings WHERE {$column} = :id AND status NOT IN ('completed', 'cancelled')",
            ['id' => $id],
        ), 'id'));
        foreach ($ids as $bookingId) {
            self::setBooking($db, $bookingId, $notify);
        }

        return $ids;
    }

    private static function set(Database $db, string $table, string $key, int $id, bool $notify): void
    {
        if (self::enabled($db)) {
            $db->run("UPDATE {$table} SET notify_client = :n WHERE {$key} = :id", ['n' => $notify ? 1 : 0, 'id' => $id]);
        }
    }

    private static function isMuted(Database $db, string $table, ?int $id): bool
    {
        return $id !== null && $id > 0 && self::enabled($db)
            && (int) ($db->scalar("SELECT notify_client FROM {$table} WHERE id = :id", ['id' => $id]) ?? 1) === 0;
    }
}
