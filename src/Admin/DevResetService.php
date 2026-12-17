<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Database;

/**
 * OUTIL DE DÉVELOPPEMENT — à retirer avant la mise en service réelle.
 *
 * Supprime TOUS les rendez-vous de la base (pas seulement ceux de
 * démonstration), avec ce qui n'a de sens qu'attaché à eux. Pour retirer
 * l'outil : supprimer ce fichier, les deux routes « diagnostic/reinitialiser »
 * dans config/routes.php, l'entrée du conteneur et le bloc
 * « Zone de développement » de views/admin/diagnostic.php.
 */
final class DevResetService
{
    /** Mot à saisir pour confirmer : un clic seul ne suffit pas. */
    public const CONFIRMATION = 'SUPPRIMER';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{bookings:int, customers:int, invoices:int, queued:int}
     */
    public function counts(): array
    {
        return [
            'bookings' => (int) $this->db->scalar('SELECT COUNT(*) FROM bookings'),
            'customers' => (int) $this->db->scalar('SELECT COUNT(*) FROM customers'),
            'invoices' => (int) $this->db->scalar('SELECT COUNT(*) FROM invoices WHERE booking_id IS NOT NULL'),
            'queued' => (int) $this->db->scalar("SELECT COUNT(*) FROM notifications_log WHERE booking_id IS NOT NULL AND status = 'queued'"),
        ];
    }

    /**
     * @return array{bookings:int, invoices:int, notifications:int, customers:int}
     */
    public function wipe(bool $withCustomers): array
    {
        $done = $this->db->transaction(function (Database $db) use ($withCustomers): array {
            $bookings = (int) $db->scalar('SELECT COUNT(*) FROM bookings');

            // Ce que les clés étrangères ne suppriment PAS d'elles-mêmes (elles
            // mettraient booking_id à NULL) : sans ça, les rappels déjà
            // programmés partiraient encore pour des rendez-vous disparus.
            $notifications = $db->run('DELETE FROM notifications_log WHERE booking_id IS NOT NULL')->rowCount();
            $db->run('DELETE FROM time_entries WHERE job_id IN (SELECT id FROM jobs)');
            $db->run('DELETE FROM payments WHERE booking_id IS NOT NULL OR invoice_id IN (SELECT id FROM invoices WHERE booking_id IS NOT NULL)');
            $invoices = $db->run('DELETE FROM invoices WHERE booking_id IS NOT NULL')->rowCount();
            $db->run('DELETE FROM consents WHERE booking_id IS NOT NULL');
            $db->run('DELETE FROM slot_holds');

            // Le reste suit en cascade : lignes, options, interventions,
            // affectations, réponses au formulaire, historique, photos.
            $db->run('DELETE FROM bookings');

            $customers = 0;
            if ($withCustomers) {
                // Un client encore lié à une facture hors rendez-vous est gardé
                // (la clé étrangère l'interdirait de toute façon).
                $db->run('UPDATE carts SET customer_id = NULL, address_id = NULL');
                $db->run('DELETE FROM consents WHERE customer_id NOT IN (SELECT customer_id FROM invoices)');
                $db->run('DELETE FROM addresses WHERE customer_id IS NULL OR customer_id NOT IN (SELECT customer_id FROM invoices)');
                $customers = $db->run('DELETE FROM customers WHERE id NOT IN (SELECT customer_id FROM invoices)')->rowCount();
            }

            // Numérotation des factures : la loi impose une suite sans trou dans
            // chaque série (T, F). Quand plus aucune facture n'existe, tous les
            // compteurs repartent à zéro : la première vraie facture de chaque
            // série porte le n° 1 (T2026-00001, F2026-00001).
            if ((int) $db->scalar('SELECT COUNT(*) FROM invoices') === 0) {
                $db->run("UPDATE settings SET `value` = '0' WHERE `key` LIKE 'finance.invoice\\_seq\\_%'");
            }
            // Paniers en cours et file d'envoi vers Brevo des essais.
            $db->run('DELETE FROM notifications_log WHERE cart_id IS NOT NULL');

            return ['bookings' => $bookings, 'invoices' => $invoices, 'notifications' => $notifications, 'customers' => $customers];
        });

        // Les références (KN-2026-000017) suivent l'identifiant : on fait
        // repartir le compteur. Hors transaction, ALTER TABLE validant
        // implicitement. MariaDB le ramène au plus grand id restant + 1.
        $this->db->run('ALTER TABLE bookings AUTO_INCREMENT = 1');
        $this->db->run('ALTER TABLE jobs AUTO_INCREMENT = 1');
        if ($withCustomers) {
            $this->db->run('ALTER TABLE customers AUTO_INCREMENT = 1');
            $this->db->run('ALTER TABLE addresses AUTO_INCREMENT = 1');
        }

        return $done;
    }
}
