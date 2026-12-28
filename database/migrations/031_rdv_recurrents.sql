-- Migration 031 — Rendez-vous récurrents (hors abonnement).
--
-- * booking_series : le rythme d'une série (« tous les 2 mois, le 2ᵉ mardi
--   à 9 h »), jusqu'à quand, et la commande type (prix fixé à la création).
-- * bookings.series_id : chaque date est un rendez-vous normal, avec son
--   propre paiement et son propre ticket ou sa propre facture.
--   bookings.series_date : la date prévue par le rythme (avant décalage).
-- * notifications_log.series_id + 3 e-mails (dates fixées, dates modifiées,
--   série arrêtée), modifiables dans Réglages → Messages aux clients.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS booking_series (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id    BIGINT UNSIGNED NOT NULL,
    label          VARCHAR(255)    NOT NULL DEFAULT '',   -- « Voiture, intérieur »
    every_n        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    every_unit     ENUM('week','month') NOT NULL DEFAULT 'month',
    month_mode     ENUM('nth','day') NOT NULL DEFAULT 'nth', -- 2ᵉ mardi / le 12
    anchor_date    DATE            NOT NULL,              -- date dont part le rythme
    arrival_time   TIME            NOT NULL,              -- heure belge
    technician_id  BIGINT UNSIGNED NULL,                  -- technicien habituel
    end_mode       ENUM('count','date','endless') NOT NULL DEFAULT 'count',
    end_date       DATE            NULL,
    status         ENUM('active','cancelled') NOT NULL DEFAULT 'active',
    template       MEDIUMTEXT      NOT NULL,              -- commande type (JSON)
    closed_at      DATETIME        NULL,                  -- « ne pas prolonger »
    created_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_series_customer (customer_id),
    KEY idx_series_status (status, end_mode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'series_id');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN series_id BIGINT UNSIGNED NULL AFTER subscription_id, ADD COLUMN series_date DATE NULL AFTER series_id, ADD KEY idx_bookings_series (series_id, series_date)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'series_id');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN series_id BIGINT UNSIGNED NULL AFTER subscription_id, ADD KEY idx_notiflog_series (series_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'series_confirmed', 'Rendez-vous récurrents : toutes les dates', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'series_confirmed');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'series_updated', 'Rendez-vous récurrents : dates modifiées', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'series_updated');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'series_stopped', 'Rendez-vous récurrents : série arrêtée', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'series_stopped');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, '{{series.fixed_label}} · {{series.services}}', '{{series.fixed_label}}', 'Toutes vos dates, réunies dans un seul e-mail.', 'Bonjour {{customer.first_name}}, voici les dates prévues pour **{{series.services}}**, {{series.place}}.', 1
    FROM notification_events e
   WHERE e.event_key = 'series_confirmed'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos nouvelles dates · {{series.services}}', 'Vos dates ont changé, {{customer.first_name}}', 'Voici vos prochains rendez-vous à jour.', 'Nous avons mis à jour vos rendez-vous. Voici vos prochaines dates : elles remplacent les précédentes.', 1
    FROM notification_events e
   WHERE e.event_key = 'series_updated'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos rendez-vous récurrents sont arrêtés', 'C''est noté, {{customer.first_name}}', 'Vos prochains rendez-vous sont annulés.', 'Vos rendez-vous récurrents sont arrêtés : les prochaines dates sont annulées, vous n''avez rien à régler pour celles-ci.\n\nEnvie de reprendre plus tard ? Répondez simplement à cet e-mail.', 1
    FROM notification_events e
   WHERE e.event_key = 'series_stopped'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
