-- Migration 008 — Rappels fiables, relance de panier, origine des réservations.
--
-- 1. Rappels avant rendez-vous : un seul événement « Rappel avant le
--    rendez-vous » avec un modèle e-mail ET un modèle SMS, chacun avec son
--    propre délai. Les anciens événements `reminder_48h` (e-mail) et
--    `reminder_2h` (SMS) sont fusionnés dedans, textes et délais conservés.
--    Chaque rappel programmé retient désormais le modèle qui l'a produit et
--    l'heure de rendez-vous pour laquelle il a été calculé (`anchor_at`) :
--    un rendez-vous déplacé ou annulé ne reçoit plus de rappel périmé.
-- 2. Nouvel événement « Rendez-vous déplacé ».
-- 3. Panier : coordonnées saisies dans le tunnel (pour une relance unique si
--    la réservation n'est pas terminée).
-- 4. Réservation : origine (UTM, identifiants de clic) au format JSON.
--
-- Rejouable : chaque colonne n'est ajoutée que si elle manque, chaque
-- insertion est conditionnée. Exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'template_id');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN template_id BIGINT UNSIGNED NULL AFTER event_key', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'anchor_at');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN anchor_at DATETIME NULL AFTER scheduled_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'cart_id');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN cart_id BIGINT UNSIGNED NULL AFTER booking_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carts' AND COLUMN_NAME = 'email');
SET @sql := IF(@n = 0, 'ALTER TABLE carts ADD COLUMN email VARCHAR(190) NULL AFTER customer_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carts' AND COLUMN_NAME = 'first_name');
SET @sql := IF(@n = 0, 'ALTER TABLE carts ADD COLUMN first_name VARCHAR(100) NULL AFTER email', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carts' AND COLUMN_NAME = 'phone');
SET @sql := IF(@n = 0, 'ALTER TABLE carts ADD COLUMN phone VARCHAR(40) NULL AFTER first_name', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carts' AND COLUMN_NAME = 'contact_captured_at');
SET @sql := IF(@n = 0, 'ALTER TABLE carts ADD COLUMN contact_captured_at DATETIME NULL AFTER phone', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carts' AND COLUMN_NAME = 'reminded_at');
SET @sql := IF(@n = 0, 'ALTER TABLE carts ADD COLUMN reminded_at DATETIME NULL AFTER contact_captured_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'source');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN source TEXT NULL AFTER notes', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND INDEX_NAME = 'idx_notiflog_booking_event');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD KEY idx_notiflog_booking_event (booking_id, event_key)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carts' AND INDEX_NAME = 'idx_carts_contact');
SET @sql := IF(@n = 0, 'ALTER TABLE carts ADD KEY idx_carts_contact (contact_captured_at, reminded_at)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1. Fusion des rappels. L'ancien événement e-mail devient l'événement unique.
UPDATE notification_events
   SET event_key = 'appointment_reminder', label = 'Rappel avant le rendez-vous'
 WHERE event_key = 'reminder_48h'
   AND NOT EXISTS (SELECT 1 FROM (SELECT event_key FROM notification_events) x WHERE x.event_key = 'appointment_reminder');

-- Le modèle SMS du rappel 2 h rejoint l'événement unique (délai conservé).
UPDATE notification_templates t
  JOIN notification_events old_e ON old_e.id = t.event_id AND old_e.event_key = 'reminder_2h'
  JOIN notification_events new_e ON new_e.event_key = 'appointment_reminder'
   SET t.event_id = new_e.id;

DELETE FROM notification_events
 WHERE event_key = 'reminder_2h'
   AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = notification_events.id);

-- Les rappels déjà en file sont recalculés par le cron à partir du rendez-vous
-- réel (le moteur ne sait pas à quel horaire ils avaient été calculés).
UPDATE notifications_log
   SET status = 'skipped', error = 'Remplacé par le nouveau calcul des rappels'
 WHERE status = 'queued' AND event_key IN ('reminder_48h', 'reminder_2h');

-- Textes par défaut : « dans 48 h » devient faux dès qu'on change le délai.
-- Seuls les textes jamais modifiés sont remplacés.
UPDATE notification_templates t
  JOIN notification_events e ON e.id = t.event_id AND e.event_key = 'appointment_reminder'
   SET t.subject = 'Rappel — votre rendez-vous Keepnew {{job.day}}',
       t.body = 'Bonjour {{customer.first_name}}, petit rappel de votre rendez-vous {{job.day}} : {{job.services}}. {{job.where_sentence}} Pour consulter, modifier ou annuler : {{booking.manage_url}}'
 WHERE t.channel = 'email'
   AND t.subject = 'Rappel — rendez-vous Keepnew dans 48 h';

UPDATE notification_templates t
  JOIN notification_events e ON e.id = t.event_id AND e.event_key = 'appointment_reminder'
   SET t.body = 'Keepnew : rappel de votre rendez-vous {{job.day}} ({{job.slot_label}}). Infos : {{booking.manage_url}}'
 WHERE t.channel = 'sms'
   AND t.body = 'Keepnew : votre technicien passera vers {{job.arrival_from}}. À tout à l''heure !';

-- Confirmation : la date en toutes lettres, les prestations et le lieu.
UPDATE notification_templates t
  JOIN notification_events e ON e.id = t.event_id AND e.event_key = 'booking_confirmed'
   SET t.body = 'Bonjour {{customer.first_name}}, votre rendez-vous est confirmé {{job.day}} : {{job.services}}. {{job.where_sentence}} Vous payez après l''intervention. Pour consulter, modifier ou annuler votre réservation : {{booking.manage_url}}'
 WHERE t.channel = 'email'
   AND t.body = 'Bonjour {{customer.first_name}}, votre rendez-vous est confirmé pour le {{job.date}}. Vous payez après l''intervention. Pour consulter, modifier ou annuler votre réservation : {{booking.manage_url}}';

-- 2. Rendez-vous déplacé (envoyé 10 minutes après le dernier déplacement :
--    plusieurs ajustements successifs dans le planning ne font qu'un message).
INSERT INTO notification_events (event_key, label, is_active)
SELECT 'booking_rescheduled', 'Rendez-vous déplacé', 1
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'booking_rescheduled');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, body, is_active)
SELECT e.id, 'email', 10,
       'Votre rendez-vous Keepnew est déplacé au {{job.day}}',
       'Bonjour {{customer.first_name}}, votre rendez-vous {{booking.reference}} a été déplacé. Nouvelle date : {{job.day}}. {{job.where_sentence}} Si cette date ne vous convient pas, répondez à cet e-mail ou gérez votre réservation ici : {{booking.manage_url}}',
       1
  FROM notification_events e
 WHERE e.event_key = 'booking_rescheduled'
   AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, body, is_active)
SELECT e.id, 'sms', 10, NULL,
       'Keepnew : votre rendez-vous est déplacé au {{job.day}}. Détails : {{booking.manage_url}}',
       0
  FROM notification_events e
 WHERE e.event_key = 'booking_rescheduled'
   AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');

-- 3. Relance de panier : texte par défaut réécrit (l'ancien parlait de
--    « devis » et n'avait jamais été envoyé), lien de reprise.
UPDATE notification_templates t
  JOIN notification_events e ON e.id = t.event_id AND e.event_key = 'cart_abandoned'
   SET t.subject = 'Votre réservation Keepnew n''est pas terminée',
       t.body = 'Bonjour {{customer.first_name}}, vous avez commencé une réservation sans la terminer : {{cart.services}} ({{cart.total}}). Vos choix sont gardés, il ne reste qu''à choisir votre créneau : {{cart.resume_url}}'
 WHERE t.channel = 'email'
   AND t.subject = 'Votre devis Keepnew vous attend';

-- Page publique où le formulaire est intégré (lien de reprise du panier).
INSERT INTO settings (`key`, `value`, value_type, `group`, label, is_secret)
SELECT 'company.booking_page_url', '', 'string', 'general',
       'Adresse de la page de réservation (lien de reprise du panier)', 0
 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE `key` = 'company.booking_page_url');
