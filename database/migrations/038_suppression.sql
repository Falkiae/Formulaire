-- Migration 038 — Supprimer définitivement (prestation, client, demande, tapis).
--
-- Un ticket, une facture ou une note de crédit numérotés se gardent 10 ans,
-- même quand la prestation est supprimée. Ces colonnes gardent sur le document
-- ce qui était lu dans la prestation :
-- * invoices.service_on : date de la prestation (mention obligatoire).
-- * invoices.work_ref   : référence de la commande, imprimée et reprise dans
--   la communication du paiement.
-- * booking_series.dates_until : dernière date déjà créée d'une série sans fin,
--   pour qu'une date supprimée ne revienne pas toute seule.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'service_on');
SET @sql := IF(@n = 0, 'ALTER TABLE invoices ADD COLUMN service_on DATETIME NULL AFTER issued_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'booking_series' AND COLUMN_NAME = 'dates_until');
SET @sql := IF(@n = 0, 'ALTER TABLE booking_series ADD COLUMN dates_until DATE NULL AFTER end_date', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'work_ref');
SET @sql := IF(@n = 0, 'ALTER TABLE invoices ADD COLUMN work_ref VARCHAR(40) NULL AFTER service_on', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
