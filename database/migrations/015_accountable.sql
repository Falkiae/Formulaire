-- Migration 015 — Factures transmises à Accountable, et facture complète à la demande.
--
-- 1. invoices.to_accountable : la facture part vers Accountable (factures
--    complètes et leurs notes de crédit, quand l'envoi est activé dans
--    Réglages → Comptabilité au moment où elle est émise) ;
-- 2. invoices.client_via_accountable : c'est Accountable qui l'envoie au
--    client (facture « sur facture », pas encore payée) : Keepnew ne lui
--    envoie rien ;
-- 3. invoices.accountable_sent_at / accountable_error / accountable_attempts :
--    suivi de l'envoi du PDF à l'adresse d'import d'Accountable ;
-- 4. bookings.bill_full : le client veut une facture complète, même sous le
--    seuil de la facture simplifiée.
--
-- Rejouable : chaque changement n'est fait que s'il manque. Exécutable tel
-- quel dans phpMyAdmin.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'to_accountable');
SET @sql := IF(@n = 0, 'ALTER TABLE invoices ADD COLUMN to_accountable TINYINT(1) NOT NULL DEFAULT 0 AFTER peppol_sent_at, ADD COLUMN client_via_accountable TINYINT(1) NOT NULL DEFAULT 0 AFTER to_accountable, ADD COLUMN accountable_sent_at DATETIME NULL AFTER client_via_accountable, ADD COLUMN accountable_error VARCHAR(255) NULL AFTER accountable_sent_at, ADD COLUMN accountable_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER accountable_error', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'bill_full');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN bill_full TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
