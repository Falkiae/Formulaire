-- Migration 013 — Informations de facturation et séries de numéros.
--
-- 1. Client : adresse et e-mail de facturation (facultatifs). Sans eux, la
--    facture prend l'adresse de l'intervention et l'e-mail du client.
-- 2. Facture : série (T = ticket simplifié, F = facture complète) et copie
--    figée de « Facturé à » (nom, contact, TVA, adresse, e-mail) au moment de
--    l'émission : corriger la fiche client ensuite ne change plus une facture
--    déjà émise.
--
-- Rejouable : chaque colonne n'est ajoutée que si elle manque. Exécutable tel
-- quel dans phpMyAdmin.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'billing_address_id');
SET @sql := IF(@n = 0, 'ALTER TABLE customers ADD COLUMN billing_address_id BIGINT UNSIGNED NULL AFTER vat_number, ADD COLUMN billing_email VARCHAR(190) NULL AFTER billing_address_id, ADD CONSTRAINT fk_customers_billing_address FOREIGN KEY (billing_address_id) REFERENCES addresses(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'series');
SET @sql := IF(@n = 0, 'ALTER TABLE invoices ADD COLUMN series VARCHAR(4) NOT NULL DEFAULT '''' AFTER number, ADD COLUMN bill_name VARCHAR(190) NULL AFTER invoice_type, ADD COLUMN bill_contact VARCHAR(190) NULL AFTER bill_name, ADD COLUMN bill_vat VARCHAR(20) NULL AFTER bill_contact, ADD COLUMN bill_address VARCHAR(500) NULL AFTER bill_vat, ADD COLUMN bill_email VARCHAR(190) NULL AFTER bill_address', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
