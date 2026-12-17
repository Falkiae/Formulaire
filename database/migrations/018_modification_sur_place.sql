-- Migration 018 — Modification de la prestation sur place (app technicien).
--
-- Quand un technicien change la commande chez le client (taille du canapé,
-- prestation ajoutée, option…), on garde une photo de ce qui était prévu au
-- moment de la PREMIÈRE modification :
--   field_edit_before : lignes et total prévus (JSON) ;
--   field_edited_at   : date de la dernière modification sur place ;
--   field_edited_by   : utilisateur qui l'a faite.
-- L'écran de fin affiche ainsi « Modifiée sur place », l'ancien total barré et
-- ce qui a changé ; le bureau la voit dans « À traiter ».
--
-- Rejouable : chaque colonne n'est ajoutée que si elle manque. Exécutable tel
-- quel dans phpMyAdmin.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jobs' AND COLUMN_NAME = 'field_edit_before');
SET @sql := IF(@n = 0, 'ALTER TABLE jobs ADD COLUMN field_edit_before TEXT NULL AFTER sequence_no', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jobs' AND COLUMN_NAME = 'field_edited_at');
SET @sql := IF(@n = 0, 'ALTER TABLE jobs ADD COLUMN field_edited_at DATETIME NULL AFTER field_edit_before', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jobs' AND COLUMN_NAME = 'field_edited_by');
SET @sql := IF(@n = 0, 'ALTER TABLE jobs ADD COLUMN field_edited_by BIGINT UNSIGNED NULL AFTER field_edited_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
