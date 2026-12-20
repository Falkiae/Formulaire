-- Migration 025 — Espace d'édition des messages (e-mails et SMS).
--
-- * notification_templates.send_time : heure fixe d'envoi d'un rappel
--   (« la veille à 18:00 »), en plus du délai en minutes. NULL = délai seul.
-- * notification_templates.updated_at, notification_events.updated_at :
--   « Modifié le… », « Désactivé le… » dans la liste.
-- * notification_template_versions : historique des 20 dernières versions
--   de chaque message, plus le « texte d'origine » (restaurable).
--
-- Rejouable. Exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_templates' AND COLUMN_NAME = 'send_time');
SET @sql := IF(@n = 0, 'ALTER TABLE notification_templates ADD COLUMN send_time TIME NULL AFTER offset_minutes', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_templates' AND COLUMN_NAME = 'updated_at');
SET @sql := IF(@n = 0, 'ALTER TABLE notification_templates ADD COLUMN updated_at DATETIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_events' AND COLUMN_NAME = 'updated_at');
SET @sql := IF(@n = 0, 'ALTER TABLE notification_events ADD COLUMN updated_at DATETIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS notification_template_versions (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    template_id    BIGINT UNSIGNED NOT NULL,
    subject        VARCHAR(255)    NULL,
    headline       VARCHAR(190)    NULL,
    preheader      VARCHAR(190)    NULL,
    body           TEXT            NOT NULL,
    offset_minutes INT             NOT NULL DEFAULT 0,
    send_time      TIME            NULL,
    is_active      TINYINT(1)      NOT NULL DEFAULT 1,
    is_original    TINYINT(1)      NOT NULL DEFAULT 0,  -- texte d'origine Keepnew
    note           VARCHAR(190)    NULL,                -- « Objet modifié », « SMS raccourci »…
    user_id        BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL,
    PRIMARY KEY (id),
    KEY idx_ntv_template (template_id, created_at),
    CONSTRAINT fk_ntv_template FOREIGN KEY (template_id) REFERENCES notification_templates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Le texte actuel de chaque message devient son « texte d'origine ».
INSERT INTO notification_template_versions
       (template_id, subject, headline, preheader, body, offset_minutes, send_time, is_active, is_original, note, user_id, created_at)
SELECT t.id, t.subject, t.headline, t.preheader, t.body, t.offset_minutes, t.send_time, t.is_active, 1, 'Texte d''origine Keepnew', NULL, UTC_TIMESTAMP()
  FROM notification_templates t
 WHERE NOT EXISTS (SELECT 1 FROM notification_template_versions v WHERE v.template_id = t.id AND v.is_original = 1);
