-- Migration 017 — Horaires « Route », « Atelier » ou « Route ou atelier ».
--
-- Chaque plage horaire d'un technicien dit où il travaille :
--   onsite   = sur la route, chez les clients ;
--   workshop = à l'atelier (location_id) ;
--   both     = l'un ou l'autre, selon les réservations : le premier rendez-vous
--              réservé prend la place.
-- Une même journée peut mélanger les trois.
--
-- Les plages existantes gardent leur sens : avec un atelier = « workshop »,
-- sans atelier = « onsite ».
--
-- Rejouable : la colonne n'est ajoutée que si elle manque. Exécutable tel quel
-- dans phpMyAdmin.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'technician_availability' AND COLUMN_NAME = 'mode');
SET @sql := IF(@n = 0, 'ALTER TABLE technician_availability ADD COLUMN mode ENUM(''onsite'',''workshop'',''both'') NOT NULL DEFAULT ''onsite'' AFTER end_time', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE technician_availability SET mode = 'workshop' WHERE location_id IS NOT NULL AND mode = 'onsite';
