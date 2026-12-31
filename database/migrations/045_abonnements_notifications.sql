-- Migration 045 — Abonnements et récurrents : toutes les dates d'un coup,
-- et prestations pour lesquelles le client n'est pas prévenu.
--
-- * subscriptions.anchor_date : date dont part le rythme des passages, quand
--   on les a modifiés ensemble (« toutes les 3 semaines, le dimanche »).
-- * notify_client sur bookings, booking_series et subscriptions : 0 = le client
--   ne reçoit aucun message pour ce rendez-vous (ni confirmation, ni rappel, ni
--   changement de date…). Le ticket TVA et la facture partent toujours.
-- * Un e-mail « Vos nouvelles dates de passage », modifiable dans Réglages →
--   Messages aux clients, groupe Abonnements.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscriptions' AND COLUMN_NAME = 'anchor_date');
SET @sql := IF(@n = 0, 'ALTER TABLE subscriptions ADD COLUMN anchor_date DATE NULL AFTER rhythm', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscriptions' AND COLUMN_NAME = 'notify_client');
SET @sql := IF(@n = 0, 'ALTER TABLE subscriptions ADD COLUMN notify_client TINYINT(1) NOT NULL DEFAULT 1 AFTER technician_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'booking_series' AND COLUMN_NAME = 'notify_client');
SET @sql := IF(@n = 0, 'ALTER TABLE booking_series ADD COLUMN notify_client TINYINT(1) NOT NULL DEFAULT 1 AFTER technician_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'notify_client');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN notify_client TINYINT(1) NOT NULL DEFAULT 1 AFTER bill_full', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'subscription_updated', 'Abonnement : dates modifiées', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'subscription_updated');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos nouvelles dates de passage', 'Vos nouvelles dates de passage.', 'Elles remplacent les précédentes. Votre solde ne change pas.', 'Bonjour {{customer.first_name}}, nous avons mis à jour les dates de vos passages. Elles remplacent les précédentes.\n\nVotre abonnement et votre solde ne changent pas.', 1
    FROM notification_events e
   WHERE e.event_key = 'subscription_updated'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
