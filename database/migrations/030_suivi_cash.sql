-- Migration 030 — Suivi du cash (Finances → Cash).
--
-- * payments.cash_technician_id : qui a l'argent d'un paiement en cash
--   (l'ouvrier ; NULL = la caisse du bureau). Rempli tout seul par l'app.
-- * cash_movements : ce qui n'est pas un paiement de client. Dépôt en
--   banque, remise au bureau, fond de base, dépense, correction, et le
--   montant réel au démarrage du suivi. Rien ne s'efface : une ligne
--   annulée garde sa date d'annulation.
-- * Réglages : date de départ (vide = suivi pas encore démarré) et seuil
--   d'alerte (300 €).
--
-- À importer une fois, dans phpMyAdmin. Rejouable sans risque.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'cash_technician_id');
SET @sql := IF(@n = 0, 'ALTER TABLE payments ADD COLUMN cash_technician_id BIGINT UNSIGNED NULL AFTER collected_by, ADD KEY idx_payments_cash (method, status, paid_at)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Paiements cash déjà encaissés par un technicien : c'est lui qui a l'argent.
SET @sql := IF(@n = 0, 'UPDATE payments p JOIN technicians t ON t.user_id = p.collected_by SET p.cash_technician_id = t.id WHERE p.method = ''cash''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS cash_movements (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    moved_on       DATE            NOT NULL,
    kind           ENUM('opening','float','handover','bank','expense','correction') NOT NULL,
    technician_id  BIGINT UNSIGNED NULL,                  -- NULL = caisse du bureau
    amount_cents   INT             NOT NULL DEFAULT 0,    -- signé pour opening, float et correction
    float_cents    INT             NOT NULL DEFAULT 0,    -- changement du fond de base
    note           VARCHAR(255)    NULL,
    receipt_path   VARCHAR(255)    NULL,                  -- photo du justificatif (hors webroot)
    created_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_at   DATETIME        NULL,
    cancelled_by   BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_cash_date (moved_on),
    KEY idx_cash_tech (technician_id, moved_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (`key`, `value`) VALUES
('cash.start_date', ''),
('cash.alert_cents', '30000');
