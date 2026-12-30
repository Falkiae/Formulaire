-- Migration 041 — Eau et électricité pour les véhicules à domicile.
--
-- * services.needs_utilities : à domicile, ce service demande un robinet et une
--   prise. Coché au départ pour les nettoyages de véhicules réservables en
--   ligne. À changer dans Services → Lieu et équipe.
-- * carts / bookings / booking_series / subscriptions .utilities_at : le moment
--   où le client a répondu « Oui » (vide = pas de réponse). Sans réponse,
--   aucune date n'est posée à domicile.
-- * bookings.utilities_by : qui a répondu (client, office, tech), ou 'missing'
--   quand il en manque finalement.
-- * Réglages : les quatre textes montrés au client.
--
-- Les anciennes questions « accès à l'eau » et « accès à l'électricité » du
-- formulaire sont désactivées. Qui avait déjà répondu « Oui » aux deux est
-- repris tel quel.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque : vos
-- choix ne sont pas remis à zéro.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'services' AND COLUMN_NAME = 'needs_utilities');
SET @sql := IF(@n = 0, 'ALTER TABLE services ADD COLUMN needs_utilities TINYINT(1) NOT NULL DEFAULT 0 AFTER always_invoice', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@n = 0, 'UPDATE services s JOIN service_categories c ON c.id = s.category_id SET s.needs_utilities = 1
  WHERE s.booking_mode <> ''request'' AND (s.slug LIKE ''%voiture%'' OR s.slug LIKE ''%vehicule%'' OR c.slug LIKE ''%vehicule%'' OR c.slug LIKE ''%voiture%'')', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carts' AND COLUMN_NAME = 'utilities_at');
SET @sql := IF(@n = 0, 'ALTER TABLE carts ADD COLUMN utilities_at DATETIME NULL AFTER coupon_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'booking_series' AND COLUMN_NAME = 'utilities_at');
SET @sql := IF(@n = 0, 'ALTER TABLE booking_series ADD COLUMN utilities_at DATETIME NULL AFTER template', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscriptions' AND COLUMN_NAME = 'utilities_at');
SET @sql := IF(@n = 0, 'ALTER TABLE subscriptions ADD COLUMN utilities_at DATETIME NULL AFTER technician_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'utilities_by');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN utilities_by VARCHAR(10) NULL AFTER bill_full', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- En dernier : c'est cette colonne qui met la règle en route.
SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'utilities_at');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN utilities_at DATETIME NULL AFTER bill_full', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@n = 0, 'UPDATE bookings b SET b.utilities_at = b.created_at, b.utilities_by = ''client''
  WHERE EXISTS (SELECT 1 FROM booking_answers w WHERE w.booking_id = b.id AND w.field_key = ''water_access'' AND w.value_text = ''yes'')
    AND EXISTS (SELECT 1 FROM booking_answers p WHERE p.booking_id = b.id AND p.field_key = ''power_access'' AND p.value_text = ''yes'')', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@n = 0, 'UPDATE form_fields SET is_active = 0 WHERE field_key IN (''water_access'', ''power_access'')', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO settings (`key`, `value`, value_type, `group`, label) VALUES
('utilities.question', 'Pouvez-vous nous fournir l''eau et l''électricité ?', 'string', 'booking', 'Eau et électricité : la question'),
('utilities.help',     'C''est indispensable pour nettoyer un véhicule à domicile. Nous apportons tout le reste.', 'string', 'booking', 'Eau et électricité : l''explication'),
('utilities.no',       'Sans eau ni électricité, nous ne pouvons pas nettoyer votre véhicule chez vous. À l''atelier, tout est prévu.', 'string', 'booking', 'Eau et électricité : si le client répond non'),
('utilities.prep',     'Un robinet et une prise électrique près du véhicule.', 'string', 'booking', 'Eau et électricité : à prévoir');
