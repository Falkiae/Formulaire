<?php

declare(strict_types=1);

namespace Keepnew\Support;

use Keepnew\Core\Database;

/**
 * Migrations SQL pas encore importées dans la base.
 *
 * Le code part par FTP et la base se met à jour à la main (phpMyAdmin) : si
 * une migration est oubliée, une page plante sur « Unknown column ». Ce
 * contrôle dit laquelle importer, au lieu d'une erreur 500 muette.
 */
final class SchemaStatus
{
    /**
     * Migration → ce qu'elle ajoute : [table, colonne] (colonne null = la
     * table elle-même), ['event', clé d'événement de notification] ou
     * ['setting', clé de réglage].
     */
    private const MARKERS = [
        '008_rappels_panier_origine.sql' => ['notifications_log', 'template_id'],
        '009_brevo.sql' => ['brevo_sync_queue', null],
        '010_adresses_best.sql' => ['geo_streets', null],
        '011_prestation_admin_lien.sql' => ['bookings', 'link_sent_at'],
        '012_facture_email.sql' => ['event', 'invoice_issued'],
        '013_facturation_series.sql' => ['invoices', 'series'],
        '014_note_de_credit.sql' => ['invoices', 'credits_invoice_id'],
        '015_accountable.sql' => ['invoices', 'to_accountable'],
        '016_brouillon_facture.sql' => ['invoices', 'bill_company'],
        '017_horaires_route_atelier.sql' => ['technician_availability', 'mode'],
        '018_modification_sur_place.sql' => ['jobs', 'field_edit_before'],
        '020_nouveaux_messages.sql' => ['notification_templates', 'headline'],
        '021_abonnements.sql' => ['bookings', 'subscription_id'],
        '022_pointage.sql' => ['technicians', 'weekly_hours'],
        '023_tapis_demandes.sql' => ['rug_orders', null],
        '024_demandes_messages.sql' => ['requests', 'last_reply'],
        '025_messages_editeur.sql' => ['notification_templates', 'send_time'],
        '026_envois_en_pause.sql' => ['setting', 'messages.paused'],
        '027_tapis_rdv_codes_promo.sql' => ['rug_orders', 'visit_booking_id'],
        '030_suivi_cash.sql' => ['cash_movements', null],
        '031_rdv_recurrents.sql' => ['bookings', 'series_id'],
        '032_agenda_equipe.sql' => ['technicians', 'can_move'],
        '033_satisfaction_client.sql' => ['booking_satisfaction', null],
        '034_notifications_telephone.sql' => ['push_devices', null],
        '035_rester_connecte.sql' => ['user_logins', null],
        '036_cloche.sql' => ['user_news', null],
        '037_recettes_du_jour.sql' => ['receipt_days', null],
        '038_suppression.sql' => ['invoices', 'work_ref'],
        '040_fiches_separees.sql' => ['customer_distinct', null],
        '041_eau_electricite.sql' => ['bookings', 'utilities_at'],
        '042_trajets.sql' => ['travel_distances', null],
        '044_lancement.sql' => ['launch_recipients', null],
        '045_abonnements_notifications.sql' => ['bookings', 'notify_client'],
        '046_temps_bloque.sql' => ['time_blocks', null],
        '047_parcours.sql' => ['site_visits', null],
    ];

    /** @var array<string, bool> */
    private static array $columns = [];

    /**
     * La colonne existe-t-elle ? Sert aux écrans qui doivent rester ouverts
     * tant qu'une migration n'est pas importée (accueil de l'admin…).
     */
    public static function hasColumn(Database $db, string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (!isset(self::$columns[$key])) {
            try {
                self::$columns[$key] = $db->scalar(
                    'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
                    ['t' => $table, 'c' => $column],
                ) !== null;
            } catch (\Throwable) {
                self::$columns[$key] = false;
            }
        }

        return self::$columns[$key];
    }

    /**
     * @return list<string> fichiers de database/migrations/ à importer, dans l'ordre
     */
    public static function missing(Database $db): array
    {
        $missing = [];
        foreach (self::MARKERS as $file => [$table, $what]) {
            try {
                if ($table === 'event') {
                    $ok = $db->scalar('SELECT 1 FROM notification_events WHERE event_key = :k', ['k' => $what]) !== null;
                } elseif ($table === 'setting') {
                    $ok = $db->scalar('SELECT 1 FROM settings WHERE `key` = :k', ['k' => $what]) !== null;
                } elseif ($what === null) {
                    $ok = $db->scalar(
                        'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
                        ['t' => $table],
                    ) !== null;
                } else {
                    $ok = $db->scalar(
                        'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
                        ['t' => $table, 'c' => $what],
                    ) !== null;
                }
            } catch (\Throwable) {
                $ok = true; // Contrôle impossible : ne rien affirmer.
            }
            if (!$ok) {
                $missing[] = $file;
            }
        }

        return $missing;
    }

    /** L'erreur vient-elle d'une colonne ou d'une table absente ? */
    public static function isSchemaError(\Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof \PDOException && in_array((string) $e->getCode(), ['42S22', '42S02'], true)) {
                return true;
            }
        }

        return false;
    }
}
