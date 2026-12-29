<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;
use Keepnew\Support\SchemaStatus;

/**
 * Services qui donnent toujours une facture complète, jamais un ticket, même
 * pour un petit montant : terrasses et polissages au départ, au choix dans
 * Réglages → Prix et TVA (services.always_invoice, migration 037).
 *
 * Un seul de ces services dans une commande suffit : la facture porte sur
 * toute la commande.
 */
final class FullInvoiceRule
{
    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'services', 'always_invoice');
    }

    /** Le service de cette commande qui impose la facture, ou null. */
    public static function forBooking(Database $db, int $bookingId): ?string
    {
        if ($bookingId <= 0 || !self::enabled($db)) {
            return null;
        }
        $name = $db->scalar(
            'SELECT s.name FROM booking_items i JOIN services s ON s.id = i.service_id
              WHERE i.booking_id = :b AND s.always_invoice = 1 ORDER BY i.id LIMIT 1',
            ['b' => $bookingId],
        );
        if ($name !== null) {
            return (string) $name;
        }

        // Tapis rendus : les lignes de la commande ne portent pas de service.
        return $db->scalar('SELECT 1 FROM rug_orders WHERE booking_id = :b LIMIT 1', ['b' => $bookingId]) !== null ? self::forRugs($db) : null;
    }

    /** Les tapis imposent-ils la facture ? (la commande naît à la remise) */
    public static function forRugs(Database $db): ?string
    {
        if (!self::enabled($db)) {
            return null;
        }
        $name = $db->scalar("SELECT name FROM services WHERE kind = 'rug' AND always_invoice = 1 ORDER BY id LIMIT 1");

        return $name !== null ? (string) $name : null;
    }

    /**
     * Les services proposés dans les réglages (actifs, ou déjà cochés).
     *
     * @return list<array{id:int, name:string, on:bool}>
     */
    public static function services(Database $db): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'on' => (int) $r['always_invoice'] === 1], $db->select(
            'SELECT s.id, s.name, s.always_invoice FROM services s JOIN service_categories c ON c.id = s.category_id
              WHERE s.is_active = 1 OR s.always_invoice = 1 ORDER BY c.sort_order, c.id, s.sort_order, s.id',
        ));
    }

    /**
     * Enregistre les cases cochées. Seuls les services montrés à l'écran
     * changent.
     *
     * @param list<int> $shown
     * @param list<int> $on
     */
    public static function save(Database $db, array $shown, array $on): void
    {
        foreach ($shown as $id) {
            $db->run('UPDATE services SET always_invoice = :v WHERE id = :id', ['v' => in_array($id, $on, true) ? 1 : 0, 'id' => $id]);
        }
    }
}
