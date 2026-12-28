-- Migration 032 — Agenda de l'équipe dans l'app technicien.
--
-- * technicians.sees_team : la personne voit l'agenda de ses collègues.
-- * technicians.can_move  : elle peut déplacer des rendez-vous depuis l'app :
--   'none' (non), 'own' (les siens), 'team' (toute l'équipe).
--   Réglage de départ : toute l'équipe. À changer dans la fiche technicien.
--
-- Un compte administrateur ou planification a toujours tous les droits.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'technicians' AND COLUMN_NAME = 'sees_team');
SET @sql := IF(@n = 0, 'ALTER TABLE technicians ADD COLUMN sees_team TINYINT(1) NOT NULL DEFAULT 1 AFTER weekly_hours', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'technicians' AND COLUMN_NAME = 'can_move');
SET @sql := IF(@n = 0, 'ALTER TABLE technicians ADD COLUMN can_move ENUM(''none'',''own'',''team'') NOT NULL DEFAULT ''team'' AFTER sees_team', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
