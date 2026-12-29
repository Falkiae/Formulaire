-- Migration 037 — Recettes du jour, et services toujours facturés.
--
-- * services.always_invoice : ce service donne toujours une facture complète,
--   jamais un ticket, quel que soit le montant. Coché au départ pour les
--   terrasses et les polissages. À changer dans Réglages → Prix et TVA.
-- * receipt_days : les jours déjà recopiés dans le journal des recettes
--   d'Accountable, avec le montant recopié. Le journal officiel est dans
--   Accountable ; ici, seulement le suivi.
-- * Réglages : date de départ du journal (1er janvier 2027) et heure du
--   rappel du soir (19 h).
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque : vos
-- choix ne sont pas remis à zéro.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'services' AND COLUMN_NAME = 'always_invoice');
SET @sql := IF(@n = 0, 'ALTER TABLE services ADD COLUMN always_invoice TINYINT(1) NOT NULL DEFAULT 0 AFTER kind', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@n = 0, 'UPDATE services SET always_invoice = 1 WHERE slug LIKE ''%terrasse%'' OR slug LIKE ''%polissage%''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS receipt_days (
    day           DATE            NOT NULL,               -- jour belge
    kind          ENUM('sales','none','closed') NOT NULL, -- recettes, aucune vente, magasin fermé
    amount_cents  INT             NOT NULL DEFAULT 0,     -- TVAC, tel que recopié dans Accountable
    tickets       TEXT            NULL,                   -- JSON {"T2027-00031": 11000} : ce qui composait le montant
    reported_at   DATETIME        NOT NULL,               -- UTC
    reported_by   BIGINT UNSIGNED NULL,
    corrected_at  DATETIME        NULL,                   -- UTC : montant changé aussi dans Accountable
    PRIMARY KEY (day),
    KEY idx_receipt_days_reported (reported_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (`key`, `value`, value_type, `group`, label) VALUES
('receipts.start_date',    '2027-01-01', 'string', 'finance', 'Journal des recettes tenu dans Accountable depuis le'),
('receipts.reminder_hour', '19',         'int',    'finance', 'Rappel du soir, recettes à reporter (heure)');
