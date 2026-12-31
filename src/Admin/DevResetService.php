<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Database;

/**
 * OUTIL DE DÉVELOPPEMENT — à retirer avant la mise en service réelle.
 *
 * Remet la base à zéro pour les essais : TOUTE l'activité (rendez-vous,
 * demandes et devis, tapis, abonnements, pointages, factures, messages),
 * pas seulement les données de démonstration. Catalogue, équipe, zones,
 * modèles de messages et réglages restent. Pour retirer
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
     * Plateforme en service : l'historique de l'ancien outil est repris et les
     * envois aux clients sont actifs. Plus rien ne se supprime en bloc.
     */
    public function locked(): bool
    {
        return !\Keepnew\Notification\SendingPause::isPaused($this->db)
            && $this->db->scalar("SELECT 1 FROM bookings WHERE reference LIKE 'ZH-%' OR reference LIKE 'ZB-%' LIMIT 1") !== null;
    }

    /**
     * @return array<string, int>
     */
    public function counts(): array
    {
        $n = fn (string $sql): int => (int) $this->db->scalar($sql);

        return [
            'bookings' => $n('SELECT COUNT(*) FROM bookings'),
            'requests' => $n('SELECT COUNT(*) FROM requests'),
            'quotes' => $n('SELECT COUNT(*) FROM quotes'),
            'rug_orders' => $n('SELECT COUNT(*) FROM rug_orders'),
            'subscriptions' => $n('SELECT COUNT(*) FROM subscriptions'),
            'time_entries' => $n('SELECT COUNT(*) FROM time_entries') + $n('SELECT COUNT(*) FROM work_day_events'),
            'invoices' => $n('SELECT COUNT(*) FROM invoices'),
            'queued' => $n("SELECT COUNT(*) FROM notifications_log WHERE status = 'queued'"),
            'customers' => $n('SELECT COUNT(*) FROM customers'),
        ];
    }

    /**
     * Supprime toute l'activité : rendez-vous, demandes et devis, tapis,
     * abonnements, pointages, factures, messages programmés et envoyés.
     *
     * @return array<string, int>
     */
    public function wipe(bool $withCustomers): array
    {
        // Photos stockées sur le disque : chemins relevés avant de vider les tables.
        $files = array_merge(
            $this->db->select('SELECT path AS p FROM request_photos'),
            $this->db->select('SELECT path AS p FROM rug_photos'),
            $this->db->select('SELECT file_path AS p FROM booking_photos'),
        );
        $cash = \Keepnew\Cash\CashService::enabled($this->db);
        if ($cash) {
            $files = array_merge($files, $this->db->select("SELECT receipt_path AS p FROM cash_movements WHERE receipt_path IS NOT NULL AND receipt_path <> ''"));
        }

        $done = $this->db->transaction(function (Database $db) use ($withCustomers, $cash): array {
            $count = static fn (string $t): int => (int) $db->scalar("SELECT COUNT(*) FROM {$t}");
            $out = [
                'bookings' => $count('bookings'),
                'requests' => $count('requests'),
                'rug_orders' => $count('rug_orders'),
                'subscriptions' => $count('subscriptions'),
                'time_entries' => $count('time_entries') + $count('work_day_events'),
                'invoices' => $count('invoices'),
                'notifications' => $count('notifications_log'),
                'customers' => 0,
            ];

            // Messages (programmés et historique), liens courts, relances : sans ça
            // des rappels partiraient pour des rendez-vous ou des devis disparus.
            foreach (['notifications_log', 'short_links', 'customer_followups', 'brevo_rebook_signals'] as $t) {
                $db->run("DELETE FROM {$t}");
            }

            // Page Lancement : tout est de nouveau à faire.
            if (\Keepnew\Launch\Welcome::enabled($db)) {
                $db->run('DELETE FROM launch_recipients');
                $db->run("DELETE FROM settings WHERE `key` IN ('" . \Keepnew\Launch\Welcome::SENT_KEY . "', '" . \Keepnew\Notification\SendingPause::CATCHUP_KEY
                    . "', '" . \Keepnew\Notification\SendingPause::CATCHUP_FROM_KEY . "', '" . \Keepnew\Notification\SendingPause::CATCHUP_DONE_KEY . "')");
                \Keepnew\Notification\SendingPause::forget();
            }

            // Notifications sur le téléphone : sans ça, chaque rendez-vous effacé
            // serait annoncé comme annulé.
            if (\Keepnew\Push\PushDevices::enabled($db)) {
                $db->run('DELETE FROM push_queue');
                $db->run('DELETE FROM push_job_state');
            }
            if (\Keepnew\Push\Bell::enabled($db)) {
                $db->run('DELETE FROM user_news');
            }
            // Jours reportés dans Accountable : leurs tickets n'existent plus.
            if (\Keepnew\Receipts\ReceiptJournal::enabled($db)) {
                $db->run('DELETE FROM receipt_days');
            }

            // Pointages et journées des techniciens, kilomètres corrigés.
            if (\Keepnew\Support\SchemaStatus::hasColumn($db, 'travel_fixes', 'from_key')) {
                $db->run('DELETE FROM travel_fixes');
            }
            $db->run('DELETE FROM time_entries');
            $db->run('DELETE FROM work_day_events');

            // Demandes de devis (site, téléphone) et devis envoyés.
            foreach (['quote_lines', 'quotes', 'request_photos', 'request_events', 'requests'] as $t) {
                $db->run("DELETE FROM {$t}");
            }

            // Tapis : commandes, tapis, photos, historique, lots chez le partenaire
            // et tournées (recréées automatiquement à partir des créneaux réglés).
            foreach (['rug_tour_stops', 'rug_photos', 'rug_events', 'rugs', 'rug_orders', 'rug_lots', 'rug_tours'] as $t) {
                $db->run("DELETE FROM {$t}");
            }

            // Abonnements et leur décompte.
            $db->run('DELETE FROM subscription_ledger');
            $db->run('UPDATE subscriptions SET renewed_to_id = NULL');
            $db->run('DELETE FROM subscriptions');

            // Factures, notes de crédit et paiements : toutes, y compris celles
            // d'abonnement (sans rendez-vous).
            $db->run('DELETE FROM payments');
            if ($cash) {
                $db->run('DELETE FROM cash_movements');
            }
            $db->run('UPDATE invoices SET credits_invoice_id = NULL');
            $db->run('DELETE FROM invoice_lines');
            $db->run('DELETE FROM invoices');
            $db->run('DELETE FROM consents WHERE booking_id IS NOT NULL');
            $db->run('DELETE FROM slot_holds');

            // Le reste suit en cascade : lignes, options, interventions,
            // affectations, réponses au formulaire, historique, photos.
            $db->run('DELETE FROM bookings');
            // Séries récurrentes : sans ça, la tâche planifiée recréerait leurs dates.
            if (\Keepnew\Booking\SeriesService::enabled($db)) {
                $db->run('DELETE FROM booking_series');
            }

            if ($withCustomers) {
                $db->run('UPDATE carts SET customer_id = NULL, address_id = NULL');
                $db->run('UPDATE customers SET billing_address_id = NULL');
                $db->run('DELETE FROM consents');
                $db->run('DELETE FROM addresses');
                $out['customers'] = $db->run('DELETE FROM customers')->rowCount();
            }

            // Plus aucune facture : chaque série repart du n° 1 (la loi impose une
            // suite sans trou). Les devis (DEV / AAAA / 00001) repartent d'eux-mêmes.
            $db->run("UPDATE settings SET `value` = '0' WHERE `key` LIKE 'finance.invoice\\_seq\\_%'");

            return $out;
        });

        foreach ($files as $f) {
            $this->removeUpload((string) $f['p']);
        }

        // Les références (KN-2026-000017…) suivent l'identifiant : on fait
        // repartir les compteurs. Hors transaction, ALTER TABLE validant
        // implicitement. MariaDB les ramène au plus grand id restant + 1.
        $tables = ['bookings', 'jobs', 'invoices', 'requests', 'quotes', 'rug_orders', 'rugs', 'rug_lots', 'rug_tours', 'subscriptions', 'time_entries'];
        if ($withCustomers) {
            array_push($tables, 'customers', 'addresses');
        }
        foreach ($tables as $t) {
            $this->db->run("ALTER TABLE {$t} AUTO_INCREMENT = 1");
        }

        return $done;
    }

    /** Fichier d'upload (chemin relatif à storage/uploads) ; rien hors de ce dossier. */
    private function removeUpload(string $rel): void
    {
        $root = realpath(dirname(__DIR__, 2) . '/storage/uploads');
        if ($root === false || $rel === '' || str_contains($rel, '..')) {
            return;
        }
        $full = realpath($root . '/' . ltrim($rel, '/'));
        if ($full !== false && str_starts_with($full, $root . DIRECTORY_SEPARATOR) && is_file($full)) {
            @unlink($full);
        }
    }
}
