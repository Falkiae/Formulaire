-- Migration 024 — Messages du formulaire de contact dans Demandes.
--
-- * requests.kind : nouveau type « message » (question posée sur le site,
--   sans prix ni devis).
-- * requests.status : « handled » (Traité) et « archived » (Archivé).
-- * requests.last_reply : dernière réponse envoyée par e-mail au client.
-- * Message « Demande : réponse de l'équipe » (e-mail).
--
-- Rejouable. Exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

ALTER TABLE requests
  MODIFY kind ENUM('quote','terrace','callback','message') NOT NULL DEFAULT 'quote',
  MODIFY status ENUM('new','quote_sent','accepted','to_schedule','scheduled','refused','no_answer','closed','handled','archived') NOT NULL DEFAULT 'new';

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'requests' AND COLUMN_NAME = 'last_reply');
SET @sql := IF(@n = 0, 'ALTER TABLE requests ADD COLUMN last_reply TEXT NULL AFTER internal_note', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'request_reply', 'Demande : réponse de l''équipe', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'request_reply');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Re : {{request.title}}', 'Bonjour {{customer.first_name}},', 'Réponse à votre message', '{{reply.body}}', 1
    FROM notification_events e WHERE e.event_key = 'request_reply'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
