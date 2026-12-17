-- Migration 016 — Brouillon de facture.
--
-- Une facture naît en brouillon (status = 'draft') : sans numéro, modifiable
-- (intitulés, quantités, prix, TVA, « Facturé à », mention). Le numéro n'est
-- donné qu'à l'émission, pour garder la numérotation sans trou.
--
-- 1. invoices.number devient facultatif (NULL tant que c'est un brouillon) ;
-- 2. invoices.bill_company / bill_full : entreprise, ou facture complète
--    demandée — ils décident à l'émission entre ticket et facture complète ;
-- 3. invoices.edited_at : brouillon retouché à la main (il n'est alors plus
--    remis à jour quand la prestation change).
--
-- Rejouable : chaque changement n'est fait que s'il manque. Exécutable tel
-- quel dans phpMyAdmin.

SET NAMES utf8mb4;

ALTER TABLE invoices MODIFY number VARCHAR(30) NULL;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'bill_company');
SET @sql := IF(@n = 0, 'ALTER TABLE invoices ADD COLUMN bill_company TINYINT(1) NOT NULL DEFAULT 0 AFTER bill_email, ADD COLUMN bill_full TINYINT(1) NOT NULL DEFAULT 0 AFTER bill_company, ADD COLUMN edited_at DATETIME NULL AFTER bill_full', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Factures déjà émises : entreprise si elles portent un n° de TVA ou sont complètes.
UPDATE invoices SET bill_company = 1 WHERE status <> 'draft' AND bill_company = 0 AND bill_vat IS NOT NULL AND bill_vat <> '';
