-- Migration 020 — Nouveaux messages aux clients (e-mails et SMS).
--
-- * E-mails : un gabarit commun (bandeau Keepnew, titre, récapitulatif,
--   bouton, pied de page). Chaque modèle gagne un TITRE (headline) et une
--   phrase d'aperçu (preheader, le texte gris affiché après l'objet dans la
--   boîte de réception). Tous les textes sont remplacés par ceux des
--   maquettes validées ; les délais et les cases « envoyer » sont conservés.
-- * « C'est terminé » est désactivé : la facture et la demande d'avis suivent.
-- * Demande d'avis : envoyée automatiquement le lendemain de la prestation.
-- * SMS : liens courts (table short_links) pour tenir dans un seul SMS ;
--   nouveau SMS « rendez-vous confirmé », SMS d'avis (désactivé).
-- * Nouvelles relances : « Entretien conseillé » (délai par catégorie, déjà
--   réglé dans Brevo → catégories) et « Client sans rendez-vous depuis
--   longtemps » (désactivée tant que l'offre n'est pas renseignée).
-- * Conseils de préparation par service (services.prep_tips).
--
-- Rejouable. Exécutable tel quel dans phpMyAdmin.
-- À importer à la place de la 019 (abandonnée).

SET NAMES utf8mb4;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_templates' AND COLUMN_NAME = 'headline');
SET @sql := IF(@n = 0, 'ALTER TABLE notification_templates ADD COLUMN headline VARCHAR(190) NULL AFTER subject', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_templates' AND COLUMN_NAME = 'preheader');
SET @sql := IF(@n = 0, 'ALTER TABLE notification_templates ADD COLUMN preheader VARCHAR(190) NULL AFTER headline', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'services' AND COLUMN_NAME = 'prep_tips');
SET @sql := IF(@n = 0, 'ALTER TABLE services ADD COLUMN prep_tips TEXT NULL AFTER description', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS short_links (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code         VARCHAR(12)     NOT NULL,
    -- manage : gérer / choisir la date ; rebook : reprendre le même rendez-vous ;
    -- unsubscribe : ne plus recevoir les relances.
    kind         VARCHAR(20)     NOT NULL,
    booking_id   BIGINT UNSIGNED NULL,
    customer_id  BIGINT UNSIGNED NULL,
    coupon_code  VARCHAR(60)     NULL,
    hits         INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_shortlinks_code (code),
    KEY idx_shortlinks_booking (booking_id, kind),
    KEY idx_shortlinks_customer (customer_id, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Relances déjà faites (une seule par client, catégorie et dernière prestation).
CREATE TABLE IF NOT EXISTS customer_followups (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id     BIGINT UNSIGNED NOT NULL,
    kind            VARCHAR(20)     NOT NULL,          -- maintenance | winback
    category_id     BIGINT UNSIGNED NOT NULL DEFAULT 0, -- 0 pour winback
    last_service_on DATE            NOT NULL,
    booking_id      BIGINT UNSIGNED NULL,               -- dernière commande
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_followups (customer_id, kind, category_id, last_service_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'followup_id');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN followup_id BIGINT UNSIGNED NULL AFTER cart_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO settings (`key`, `value`) VALUES
('company.short_link_base', ''),
('winback.offer', ''),
('winback.coupon_code', ''),
('winback.valid_days', '30');

INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'maintenance_reminder', 'Entretien conseillé', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'maintenance_reminder');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'winback', 'Client sans rendez-vous depuis longtemps', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'winback');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Demande reçue : nous revenons vers vous très vite', 'Merci {{customer.first_name}}, c''est bien reçu.', 'Nous revenons vers vous avec un prix et une date.', 'Nous regardons votre demande et revenons vers vous très vite avec un prix précis et une date.\n\nPour un devis plus juste, répondez à cet e-mail avec une ou deux photos.', 1
    FROM notification_events e
   WHERE e.event_key = 'booking_created'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Demande reçue : nous revenons vers vous très vite', t.headline = 'Merci {{customer.first_name}}, c''est bien reçu.', t.preheader = 'Nous revenons vers vous avec un prix et une date.', t.body = 'Nous regardons votre demande et revenons vers vous très vite avec un prix précis et une date.\n\nPour un devis plus juste, répondez à cet e-mail avec une ou deux photos.'
 WHERE e.event_key = 'booking_created' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'C''est confirmé : {{job.when_label}}', 'Merci {{customer.first_name}}, c''est confirmé.', 'Tout ce qu''il faut savoir avant notre passage.', 'Voici le récapitulatif de votre rendez-vous. Vous pouvez le déplacer ou l''annuler en ligne.', 1
    FROM notification_events e
   WHERE e.event_key = 'booking_confirmed'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'C''est confirmé : {{job.when_label}}', t.headline = 'Merci {{customer.first_name}}, c''est confirmé.', t.preheader = 'Tout ce qu''il faut savoir avant notre passage.', t.body = 'Voici le récapitulatif de votre rendez-vous. Vous pouvez le déplacer ou l''annuler en ligne.'
 WHERE e.event_key = 'booking_confirmed' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'RDV Keepnew confirmé {{job.day_short}}, {{job.sms_slot}}. Détails ou modification : {{booking.short_link}}', 1
    FROM notification_events e
   WHERE e.event_key = 'booking_confirmed'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = NULL, t.headline = NULL, t.preheader = NULL, t.body = 'RDV Keepnew confirmé {{job.day_short}}, {{job.sms_slot}}. Détails ou modification : {{booking.short_link}}'
 WHERE e.event_key = 'booking_confirmed' AND t.channel = 'sms';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', -2880, 'Rappel : votre rendez-vous Keepnew {{job.when_label}}', 'À {{job.weekday}}, {{customer.first_name}}.', 'Quelques petites choses à préparer pour gagner du temps.', 'Petit rappel de votre rendez-vous, avec ce qu''il faut préparer.', 1
    FROM notification_events e
   WHERE e.event_key = 'appointment_reminder'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Rappel : votre rendez-vous Keepnew {{job.when_label}}', t.headline = 'À {{job.weekday}}, {{customer.first_name}}.', t.preheader = 'Quelques petites choses à préparer pour gagner du temps.', t.body = 'Petit rappel de votre rendez-vous, avec ce qu''il faut préparer.'
 WHERE e.event_key = 'appointment_reminder' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', -120, NULL, NULL, NULL, 'Rappel Keepnew : RDV {{job.sms_when}}. Un imprévu ? {{booking.short_link}}', 1
    FROM notification_events e
   WHERE e.event_key = 'appointment_reminder'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = NULL, t.headline = NULL, t.preheader = NULL, t.body = 'Rappel Keepnew : RDV {{job.sms_when}}. Un imprévu ? {{booking.short_link}}'
 WHERE e.event_key = 'appointment_reminder' AND t.channel = 'sms';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'Keepnew : {{technician.who}} vient de partir et arrive chez vous d''ici peu. A tout de suite !', 1
    FROM notification_events e
   WHERE e.event_key = 'technician_en_route'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = NULL, t.headline = NULL, t.preheader = NULL, t.body = 'Keepnew : {{technician.who}} vient de partir et arrive chez vous d''ici peu. A tout de suite !'
 WHERE e.event_key = 'technician_en_route' AND t.channel = 'sms';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 10, 'Votre rendez-vous Keepnew est déplacé au {{job.when_label}}', 'Votre rendez-vous est déplacé.', 'Votre nouvelle date, et comment la changer si besoin.', 'Voici votre nouvelle date. Si elle ne vous convient pas, choisissez-en une autre en ligne ou répondez à cet e-mail.\n\nVous recevrez un rappel avant le rendez-vous.', 1
    FROM notification_events e
   WHERE e.event_key = 'booking_rescheduled'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Votre rendez-vous Keepnew est déplacé au {{job.when_label}}', t.headline = 'Votre rendez-vous est déplacé.', t.preheader = 'Votre nouvelle date, et comment la changer si besoin.', t.body = 'Voici votre nouvelle date. Si elle ne vous convient pas, choisissez-en une autre en ligne ou répondez à cet e-mail.\n\nVous recevrez un rappel avant le rendez-vous.'
 WHERE e.event_key = 'booking_rescheduled' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 10, NULL, NULL, NULL, 'Votre RDV Keepnew est déplacé au {{job.day_short}}, {{job.sms_slot}}. Détails : {{booking.short_link}}', 0
    FROM notification_events e
   WHERE e.event_key = 'booking_rescheduled'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = NULL, t.headline = NULL, t.preheader = NULL, t.body = 'Votre RDV Keepnew est déplacé au {{job.day_short}}, {{job.sms_slot}}. Détails : {{booking.short_link}}'
 WHERE e.event_key = 'booking_rescheduled' AND t.channel = 'sms';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre rendez-vous Keepnew est annulé', 'C''est annulé, {{customer.first_name}}.', 'Rien ne vous sera facturé.', 'Votre rendez-vous est bien annulé. Rien ne vous sera facturé.\n\nVos choix sont gardés : reprenez rendez-vous en deux clics quand vous le souhaitez.\n\nVous n''êtes pas à l''origine de cette annulation ? Répondez à cet e-mail.', 1
    FROM notification_events e
   WHERE e.event_key = 'booking_cancelled'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Votre rendez-vous Keepnew est annulé', t.headline = 'C''est annulé, {{customer.first_name}}.', t.preheader = 'Rien ne vous sera facturé.', t.body = 'Votre rendez-vous est bien annulé. Rien ne vous sera facturé.\n\nVos choix sont gardés : reprenez rendez-vous en deux clics quand vous le souhaitez.\n\nVous n''êtes pas à l''origine de cette annulation ? Répondez à cet e-mail.'
 WHERE e.event_key = 'booking_cancelled' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Choisissez la date de votre rendez-vous Keepnew', 'Il ne reste qu''à choisir la date.', 'Votre prestation est prête, il ne manque que la date.', 'Bonjour {{customer.first_name}}, comme convenu, votre prestation est prête. Choisissez le jour et l''heure qui vous arrangent : cela prend une minute.\n\nCe lien reste valable : vous pouvez le garder pour plus tard.', 1
    FROM notification_events e
   WHERE e.event_key = 'booking_link'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Choisissez la date de votre rendez-vous Keepnew', t.headline = 'Il ne reste qu''à choisir la date.', t.preheader = 'Votre prestation est prête, il ne manque que la date.', t.body = 'Bonjour {{customer.first_name}}, comme convenu, votre prestation est prête. Choisissez le jour et l''heure qui vous arrangent : cela prend une minute.\n\nCe lien reste valable : vous pouvez le garder pour plus tard.'
 WHERE e.event_key = 'booking_link' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'Keepnew : votre prestation vous attend, il ne reste qu''à choisir la date : {{booking.short_link}}', 1
    FROM notification_events e
   WHERE e.event_key = 'booking_link'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = NULL, t.headline = NULL, t.preheader = NULL, t.body = 'Keepnew : votre prestation vous attend, il ne reste qu''à choisir la date : {{booking.short_link}}'
 WHERE e.event_key = 'booking_link' AND t.channel = 'sms';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 4320, 'Votre rendez-vous Keepnew attend toujours sa date', 'Votre prestation attend sa date.', 'Une minute suffit pour choisir le moment qui vous arrange.', 'Bonjour {{customer.first_name}}, votre prestation n''a pas encore de date. Choisissez le moment qui vous arrange en une minute.\n\nVous n''en avez plus besoin ? Répondez « non merci » et nous ne vous relancerons plus.', 1
    FROM notification_events e
   WHERE e.event_key = 'booking_link_reminder'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Votre rendez-vous Keepnew attend toujours sa date', t.headline = 'Votre prestation attend sa date.', t.preheader = 'Une minute suffit pour choisir le moment qui vous arrange.', t.body = 'Bonjour {{customer.first_name}}, votre prestation n''a pas encore de date. Choisissez le moment qui vous arrange en une minute.\n\nVous n''en avez plus besoin ? Répondez « non merci » et nous ne vous relancerons plus.'
 WHERE e.event_key = 'booking_link_reminder' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 60, 'Votre réservation Keepnew n''est pas terminée', 'Vos choix sont gardés, {{customer.first_name}}.', 'Vos choix sont gardés, il ne reste qu''à choisir le créneau.', 'Vous avez commencé une réservation sans la terminer. Tout est prêt : il ne reste qu''à choisir votre créneau.\n\nCet e-mail n''est envoyé qu''une fois. Sans réservation, vos coordonnées sont effacées après 7 jours.', 1
    FROM notification_events e
   WHERE e.event_key = 'cart_abandoned'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Votre réservation Keepnew n''est pas terminée', t.headline = 'Vos choix sont gardés, {{customer.first_name}}.', t.preheader = 'Vos choix sont gardés, il ne reste qu''à choisir le créneau.', t.body = 'Vous avez commencé une réservation sans la terminer. Tout est prêt : il ne reste qu''à choisir votre créneau.\n\nCet e-mail n''est envoyé qu''une fois. Sans réservation, vos coordonnées sont effacées après 7 jours.'
 WHERE e.event_key = 'cart_abandoned' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'C''est terminé, merci {{customer.first_name}} !', 'Merci {{customer.first_name}} !', 'Votre facture suit par e-mail.', 'Votre intervention est terminée. Nous espérons que le résultat vous plaît.\n\nVotre facture vous parviendra séparément par e-mail.', 0
    FROM notification_events e
   WHERE e.event_key = 'job_completed'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'C''est terminé, merci {{customer.first_name}} !', t.headline = 'Merci {{customer.first_name}} !', t.preheader = 'Votre facture suit par e-mail.', t.body = 'Votre intervention est terminée. Nous espérons que le résultat vous plaît.\n\nVotre facture vous parviendra séparément par e-mail.'
 WHERE e.event_key = 'job_completed' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre {{invoice.kind}} Keepnew {{invoice.number}}', 'Votre {{invoice.kind}} {{invoice.number}}', '{{invoice.kind_cap}} de {{invoice.total}} en pièce jointe.', 'Merci pour votre confiance, {{customer.first_name}}. Vous trouverez votre {{invoice.kind}} en pièce jointe (PDF).', 1
    FROM notification_events e
   WHERE e.event_key = 'invoice_issued'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Votre {{invoice.kind}} Keepnew {{invoice.number}}', t.headline = 'Votre {{invoice.kind}} {{invoice.number}}', t.preheader = '{{invoice.kind_cap}} de {{invoice.total}} en pièce jointe.', t.body = 'Merci pour votre confiance, {{customer.first_name}}. Vous trouverez votre {{invoice.kind}} en pièce jointe (PDF).'
 WHERE e.event_key = 'invoice_issued' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Note de crédit Keepnew {{credit_note.number}}', 'Note de crédit {{credit_note.number}}', 'Elle annule la facture {{credit_note.invoice_number}}.', 'Bonjour {{customer.first_name}}, vous trouverez en pièce jointe la note de crédit {{credit_note.number}}, qui annule la facture {{credit_note.invoice_number}}.\n\nSi vous aviez déjà payé, le paiement est reporté sur la nouvelle facture.', 1
    FROM notification_events e
   WHERE e.event_key = 'credit_note_issued'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Note de crédit Keepnew {{credit_note.number}}', t.headline = 'Note de crédit {{credit_note.number}}', t.preheader = 'Elle annule la facture {{credit_note.invoice_number}}.', t.body = 'Bonjour {{customer.first_name}}, vous trouverez en pièce jointe la note de crédit {{credit_note.number}}, qui annule la facture {{credit_note.invoice_number}}.\n\nSi vous aviez déjà payé, le paiement est reporté sur la nouvelle facture.'
 WHERE e.event_key = 'credit_note_issued' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 1440, 'Comment s''est passée notre visite, {{customer.first_name}} ?', 'Comment s''est passé le passage de {{technician.who}} ?', 'Deux minutes, et une petite équipe vous dit merci.', 'Merci de nous avoir fait confiance. Si le résultat vous a plu, un avis Google aide énormément une petite équipe comme la nôtre. Deux minutes suffisent.\n\nQuelque chose n''allait pas ? Répondez à cet e-mail, nous le lisons personnellement.', 1
    FROM notification_events e
   WHERE e.event_key = 'review_request'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = 'Comment s''est passée notre visite, {{customer.first_name}} ?', t.headline = 'Comment s''est passé le passage de {{technician.who}} ?', t.preheader = 'Deux minutes, et une petite équipe vous dit merci.', t.body = 'Merci de nous avoir fait confiance. Si le résultat vous a plu, un avis Google aide énormément une petite équipe comme la nôtre. Deux minutes suffisent.\n\nQuelque chose n''allait pas ? Répondez à cet e-mail, nous le lisons personnellement.'
 WHERE e.event_key = 'review_request' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 1440, NULL, NULL, NULL, 'Merci pour votre confiance ! Un avis Google aide beaucoup notre petite équipe : {{review.url}}', 0
    FROM notification_events e
   WHERE e.event_key = 'review_request'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = NULL, t.headline = NULL, t.preheader = NULL, t.body = 'Merci pour votre confiance ! Un avis Google aide beaucoup notre petite équipe : {{review.url}}'
 WHERE e.event_key = 'review_request' AND t.channel = 'sms';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, '{{followup.elapsed_cap}} déjà depuis votre dernier nettoyage', '{{followup.elapsed_cap}} déjà depuis le dernier nettoyage.', 'Reprenez le même rendez-vous en deux clics.', 'Bonjour {{customer.first_name}}, avec le temps, la poussière et les taches reviennent. Un entretien régulier garde le résultat plus longtemps.\n\nVotre dernière prestation est déjà dans le panier : il ne reste qu''à choisir la date.', 1
    FROM notification_events e
   WHERE e.event_key = 'maintenance_reminder'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = '{{followup.elapsed_cap}} déjà depuis votre dernier nettoyage', t.headline = '{{followup.elapsed_cap}} déjà depuis le dernier nettoyage.', t.preheader = 'Reprenez le même rendez-vous en deux clics.', t.body = 'Bonjour {{customer.first_name}}, avec le temps, la poussière et les taches reviennent. Un entretien régulier garde le résultat plus longtemps.\n\nVotre dernière prestation est déjà dans le panier : il ne reste qu''à choisir la date.'
 WHERE e.event_key = 'maintenance_reminder' AND t.channel = 'email';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'Keepnew : {{followup.elapsed}} depuis votre dernier nettoyage. Reprenez RDV en 2 clics : {{followup.short_link}} Stop SMS : {{customer.stop_link}}', 0
    FROM notification_events e
   WHERE e.event_key = 'maintenance_reminder'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = NULL, t.headline = NULL, t.preheader = NULL, t.body = 'Keepnew : {{followup.elapsed}} depuis votre dernier nettoyage. Reprenez RDV en 2 clics : {{followup.short_link}} Stop SMS : {{customer.stop_link}}'
 WHERE e.event_key = 'maintenance_reminder' AND t.channel = 'sms';
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 787680, '{{customer.first_name}}, cela fait un moment', '{{customer.first_name}}, cela fait un moment.', '{{offer.text}}', 'Nous ne nous sommes pas vus depuis un moment. Pour vous donner envie de revenir, voici une petite attention.', 0
    FROM notification_events e
   WHERE e.event_key = 'winback'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.subject = '{{customer.first_name}}, cela fait un moment', t.headline = '{{customer.first_name}}, cela fait un moment.', t.preheader = '{{offer.text}}', t.body = 'Nous ne nous sommes pas vus depuis un moment. Pour vous donner envie de revenir, voici une petite attention.'
 WHERE e.event_key = 'winback' AND t.channel = 'email';

-- « C'est terminé » : remplacé par la facture et la demande d'avis.
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.is_active = 0 WHERE e.event_key = 'job_completed';
-- Demande d'avis : le lendemain de la prestation (si le délai n'a jamais été réglé).
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.offset_minutes = 1440 WHERE e.event_key = 'review_request' AND t.offset_minutes = 0;
-- La signature est désormais « L'équipe Keepnew » dans le gabarit.
UPDATE settings SET `value` = '' WHERE `key` = 'company.email_signature_html';

-- Conseils de préparation de départ (modifiables dans la fiche de chaque
-- service), seulement là où rien n'est encore saisi.
UPDATE services s JOIN service_categories c ON c.id = s.category_id
   SET s.prep_tips = 'Dégagez le canapé : coussins décoratifs, plaids et petits objets.\nUne prise électrique à quelques mètres, et un accès à l''eau.\nPrévoyez 4 à 6 h de séchage avant de vous y asseoir, fenêtre entrouverte si possible.'
 WHERE c.slug IN ('keepnew-canapes', 'canape', 'mobilier') AND s.prep_tips IS NULL;
UPDATE services s JOIN service_categories c ON c.id = s.category_id
   SET s.prep_tips = 'Retirez draps, protège-matelas et oreillers.\nUne prise électrique à quelques mètres, et un accès à l''eau.\nPrévoyez 4 à 6 h de séchage avant d''y dormir, fenêtre entrouverte si possible.'
 WHERE c.slug IN ('keepnew-matelas', 'matelas') AND s.prep_tips IS NULL;
