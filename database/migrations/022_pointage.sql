-- Migration 022 — Pointage de la journée des techniciens.
--
-- * work_day_events : la journée de travail, événement par événement
--   (début, pause, reprise, fin). Une ligne n'est jamais modifiée : une
--   correction du bureau ajoute une ligne qui remplace l'originale
--   (replaces_id), avec son motif et son auteur. Le pointage d'origine
--   reste donc visible dans l'historique.
-- * technicians.weekly_hours : heures prévues au contrat (37 h par défaut),
--   pour comparer les heures prestées aux heures dues.
-- * Réglages : pause minimum retenue (30 min), à partir de combien d'heures
--   de travail (0 = toujours), tolérance d'écart au contrat (± 3 %).
--
-- Rejouable. Exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS work_day_events (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    technician_id  BIGINT UNSIGNED NOT NULL,
    work_date      DATE            NOT NULL,              -- jour local de la journée
    event_type     ENUM('day_start','pause_start','pause_end','day_end') NOT NULL,
    occurred_at    DATETIME        NOT NULL,              -- UTC
    -- tech : bouton de l'app ; auto : pointé avec « En route » ; admin : bureau.
    source         ENUM('tech','auto','admin') NOT NULL DEFAULT 'tech',
    replaces_id    BIGINT UNSIGNED NULL,                  -- correction de cette ligne
    is_void        TINYINT(1)      NOT NULL DEFAULT 0,    -- correction qui annule la ligne
    reason         VARCHAR(255)    NULL,
    created_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_workday_tech_date (technician_id, work_date),
    KEY idx_workday_replaces (replaces_id),
    CONSTRAINT fk_workday_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'technicians' AND COLUMN_NAME = 'weekly_hours');
SET @sql := IF(@n = 0, 'ALTER TABLE technicians ADD COLUMN weekly_hours DECIMAL(4,2) NOT NULL DEFAULT 37.00 AFTER max_jobs_per_day', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO settings (`key`, `value`) VALUES
('timeclock.min_break_min', '30'),
('timeclock.min_break_after_hours', '0'),
('timeclock.tolerance_pct', '3');
