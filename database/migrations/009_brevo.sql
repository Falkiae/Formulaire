-- Migration 009 — Synchronisation Brevo.
--
-- 1. File d'attente des envois vers Brevo (contacts, événements,
--    suppressions) : une réservation ne dépend jamais de la disponibilité de
--    Brevo, le cron envoie et réessaie.
-- 2. Relances par catégorie : code CRM (nom des champs Brevo) et délai de
--    relance (jours après la dernière prestation de la catégorie).
-- 3. Modèle Brevo facultatif par message (numéro du modèle conçu dans Brevo).
-- 4. Retours de Brevo : statut de livraison des messages, adresse en échec ou
--    désinscrite sur la fiche client.
--
-- Rejouable, exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS brevo_sync_queue (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind            ENUM('contact','event','delete') NOT NULL,
    customer_id     BIGINT UNSIGNED NULL,
    email           VARCHAR(190)    NOT NULL,
    event_name      VARCHAR(80)     NULL,
    payload         JSON            NULL,
    status          ENUM('queued','done','failed') NOT NULL DEFAULT 'queued',
    attempts        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_error      VARCHAR(255)    NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    done_at         DATETIME        NULL,
    PRIMARY KEY (id),
    KEY idx_brevoq_due (status, next_attempt_at),
    KEY idx_brevoq_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Relances déjà signalées à Brevo : une par client, catégorie et prestation.
CREATE TABLE IF NOT EXISTS brevo_rebook_signals (
    customer_id     BIGINT UNSIGNED NOT NULL,
    category_id     BIGINT UNSIGNED NOT NULL,
    last_service_on DATE            NOT NULL,
    signaled_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customer_id, category_id, last_service_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_categories' AND COLUMN_NAME = 'crm_code');
SET @sql := IF(@n = 0, 'ALTER TABLE service_categories ADD COLUMN crm_code VARCHAR(40) NULL AFTER slug', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_categories' AND COLUMN_NAME = 'rebook_after_days');
SET @sql := IF(@n = 0, 'ALTER TABLE service_categories ADD COLUMN rebook_after_days INT NULL AFTER crm_code', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_templates' AND COLUMN_NAME = 'brevo_template_id');
SET @sql := IF(@n = 0, 'ALTER TABLE notification_templates ADD COLUMN brevo_template_id INT UNSIGNED NULL AFTER body', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'delivery_status');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN delivery_status VARCHAR(30) NULL AFTER status', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'delivery_at');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN delivery_at DATETIME NULL AFTER delivery_status', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'email_status');
SET @sql := IF(@n = 0, 'ALTER TABLE customers ADD COLUMN email_status VARCHAR(30) NULL AFTER email', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'unsubscribed_at');
SET @sql := IF(@n = 0, 'ALTER TABLE customers ADD COLUMN unsubscribed_at DATETIME NULL AFTER email_status', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND INDEX_NAME = 'idx_notiflog_provider');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD KEY idx_notiflog_provider (provider_ref)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Codes CRM et délais de relance par défaut (modifiables dans Admin → Brevo).
UPDATE service_categories SET crm_code = 'CANAPE',      rebook_after_days = COALESCE(rebook_after_days, 365) WHERE slug IN ('keepnew-canapes', 'canape') AND crm_code IS NULL;
UPDATE service_categories SET crm_code = 'MATELAS',     rebook_after_days = COALESCE(rebook_after_days, 365) WHERE slug IN ('keepnew-matelas', 'matelas') AND crm_code IS NULL;
UPDATE service_categories SET crm_code = 'VEHICULE',    rebook_after_days = COALESCE(rebook_after_days, 120) WHERE slug IN ('keepnew-vehicules', 'vehicule') AND crm_code IS NULL;
UPDATE service_categories SET crm_code = 'POLISSAGE',   rebook_after_days = COALESCE(rebook_after_days, 365) WHERE slug = 'keepnew-polissage' AND crm_code IS NULL;
UPDATE service_categories SET crm_code = 'TERRASSE',    rebook_after_days = COALESCE(rebook_after_days, 365) WHERE slug = 'keepnew-terrasses' AND crm_code IS NULL;
UPDATE service_categories SET crm_code = 'CAMPING_CAR', rebook_after_days = COALESCE(rebook_after_days, 365) WHERE slug = 'keepnew-camping-cars' AND crm_code IS NULL;
UPDATE service_categories SET crm_code = 'FLOTTE'                                                         WHERE slug = 'keepnew-pro' AND crm_code IS NULL;
UPDATE service_categories SET crm_code = 'MOBILIER',    rebook_after_days = COALESCE(rebook_after_days, 365) WHERE slug = 'mobilier' AND crm_code IS NULL;

-- Réglages Brevo (la clé API, elle, reste dans .env : BREVO_API_KEY).
INSERT INTO settings (`key`, `value`, value_type, `group`, label, is_secret)
SELECT 'brevo.sync_enabled', '0', 'bool', 'integrations', 'Brevo : synchroniser les clients et les événements', 0
 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE `key` = 'brevo.sync_enabled');
INSERT INTO settings (`key`, `value`, value_type, `group`, label, is_secret)
SELECT 'brevo.send_email', '0', 'bool', 'integrations', 'Brevo : envoyer les e-mails aux clients', 0
 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE `key` = 'brevo.send_email');
INSERT INTO settings (`key`, `value`, value_type, `group`, label, is_secret)
SELECT 'brevo.list_id', '', 'int', 'integrations', 'Brevo : liste des clients Keepnew', 0
 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE `key` = 'brevo.list_id');
INSERT INTO settings (`key`, `value`, value_type, `group`, label, is_secret)
SELECT 'brevo.prospect_list_id', '', 'int', 'integrations', 'Brevo : liste des prospects (panier non terminé)', 0
 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE `key` = 'brevo.prospect_list_id');
INSERT INTO settings (`key`, `value`, value_type, `group`, label, is_secret)
SELECT 'brevo.sync_cursor', '', 'string', 'integrations', 'Brevo : dernière synchronisation des fiches', 0
 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE `key` = 'brevo.sync_cursor');
