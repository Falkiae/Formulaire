-- Migration 011 — Prestation créée dans l'admin + lien « choisissez votre
-- rendez-vous ».
--
-- 1. Réservation : date d'envoi du lien de prise de rendez-vous, et date de
--    la relance automatique (une seule relance par envoi).
-- 2. Deux nouveaux messages, modifiables dans /admin/notifications :
--    - « Lien pour choisir son rendez-vous » (e-mail et SMS, envoyés quand
--      vous cliquez sur « Envoyer le lien ») ;
--    - « Relance du lien de rendez-vous » (e-mail, 3 jours après l'envoi si
--      le client n'a toujours pas choisi de date).
--
-- Rejouable : chaque colonne n'est ajoutée que si elle manque, chaque
-- insertion est conditionnée. Exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'link_sent_at');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN link_sent_at DATETIME NULL AFTER manage_token', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'link_reminded_at');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN link_reminded_at DATETIME NULL AFTER link_sent_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO notification_events (event_key, label, is_active)
SELECT 'booking_link', 'Lien pour choisir son rendez-vous', 1
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'booking_link');

INSERT INTO notification_events (event_key, label, is_active)
SELECT 'booking_link_reminder', 'Relance du lien de rendez-vous', 1
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'booking_link_reminder');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, body, is_active)
SELECT e.id, 'email', 0,
       'Choisissez la date de votre rendez-vous Keepnew',
       'Bonjour {{customer.first_name}}, comme convenu, votre prestation est prête : {{job.services}} ({{booking.total}}). Il ne vous reste qu''à choisir le jour et l''heure qui vous conviennent : {{booking.schedule_url}}',
       1
  FROM notification_events e
 WHERE e.event_key = 'booking_link'
   AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, body, is_active)
SELECT e.id, 'sms', 0, NULL,
       'Keepnew : choisissez la date de votre rendez-vous ici : {{booking.schedule_url}}',
       1
  FROM notification_events e
 WHERE e.event_key = 'booking_link'
   AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, body, is_active)
SELECT e.id, 'email', 4320,
       'Votre rendez-vous Keepnew attend sa date',
       'Bonjour {{customer.first_name}}, votre prestation ({{job.services}}) n''a pas encore de date. Choisissez le moment qui vous arrange, cela prend une minute : {{booking.schedule_url}} Une question ? Répondez simplement à cet e-mail.',
       1
  FROM notification_events e
 WHERE e.event_key = 'booking_link_reminder'
   AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
