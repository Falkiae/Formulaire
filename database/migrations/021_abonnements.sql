-- Migration 021 — Abonnements de nettoyage auto prépayés.
--
-- * subscriptions : l'abonnement (client, prestation incluse, nombre de
--   nettoyages, prix, rythme des passages, lien personnel du client).
-- * subscription_ledger : le solde, ligne par ligne (achat, reprise,
--   passage réalisé, correction). Solde = somme des mouvements.
-- * bookings.subscription_id : chaque passage est un rendez-vous normal
--   (planning, app technicien, rappels), à 0 €, relié à son abonnement.
-- * notifications_log.subscription_id : messages de l'abonnement.
-- * Quatre nouveaux e-mails : bienvenue, décompte après chaque passage,
--   « bientôt la fin », fin d'abonnement (merci + renouvellement).
-- * Le SMS de rappel mentionne les voitures incluses dans l'abonnement
--   (seulement s'il n'a pas été retouché).
--
-- Rejouable. Exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS subscriptions (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id       BIGINT UNSIGNED NOT NULL,
    address_id        BIGINT UNSIGNED NULL,
    service_id        BIGINT UNSIGNED NOT NULL,
    variant_id        BIGINT UNSIGNED NULL,
    label             VARCHAR(190)    NOT NULL,              -- « Nettoyage complet auto »
    -- new : vendu ici (brouillon de facture) ; reprise : en cours dans l'ancien outil.
    kind              ENUM('new','reprise') NOT NULL DEFAULT 'new',
    total_cleanings   SMALLINT UNSIGNED NOT NULL,            -- 1 voiture = 1 nettoyage
    price_cents       INT UNSIGNED    NOT NULL DEFAULT 0,    -- prix total TVAC
    start_date        DATE            NOT NULL,
    limit_date        DATE            NULL,                  -- facultative
    status            ENUM('active','finished','cancelled') NOT NULL DEFAULT 'active',
    manage_token      CHAR(48)        NOT NULL,
    invoice_id        BIGINT UNSIGNED NULL,
    -- Rythme des passages : weekly, biweekly, monthly_nth (2ᵉ mercredi), monthly_day (le 12).
    rhythm            VARCHAR(20)     NULL,
    cars_per_passage  TINYINT UNSIGNED NOT NULL DEFAULT 1,
    arrival_from      TIME            NULL,                  -- heure locale
    arrival_to        TIME            NULL,
    technician_id     BIGINT UNSIGNED NULL,
    note              TEXT            NULL,
    low_notified_at   DATETIME        NULL,
    ended_notified_at DATETIME        NULL,
    renewal_requested_at DATETIME     NULL,
    renewed_to_id     BIGINT UNSIGNED NULL,
    created_by        BIGINT UNSIGNED NULL,
    created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_subscriptions_token (manage_token),
    KEY idx_subscriptions_customer (customer_id),
    KEY idx_subscriptions_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_ledger (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    subscription_id  BIGINT UNSIGNED NOT NULL,
    booking_id       BIGINT UNSIGNED NULL,
    delta            SMALLINT        NOT NULL,               -- +24 achat, −2 passage…
    -- purchase | reprise | passage | adjustment
    kind             VARCHAR(20)     NOT NULL,
    note             VARCHAR(255)    NULL,
    created_by       BIGINT UNSIGNED NULL,
    created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_subledger_subscription (subscription_id),
    KEY idx_subledger_booking (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'subscription_id');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN subscription_id BIGINT UNSIGNED NULL AFTER customer_id, ADD KEY idx_bookings_subscription (subscription_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'subscription_id');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN subscription_id BIGINT UNSIGNED NULL AFTER followup_id, ADD KEY idx_notiflog_subscription (subscription_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO settings (`key`, `value`) VALUES
('subscription.low_threshold', '4');

INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'subscription_welcome', 'Abonnement : bienvenue', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'subscription_welcome');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'subscription_usage', 'Abonnement : décompte après un passage', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'subscription_usage');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'subscription_low', 'Abonnement : bientôt la fin', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'subscription_low');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'subscription_ended', 'Abonnement : terminé (merci et renouvellement)', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'subscription_ended');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre abonnement Keepnew est prêt · {{subscription.planned_label}}', 'Bienvenue, {{customer.first_name}} !', 'Vos dates, votre solde et votre espace pour tout gérer.', 'Votre abonnement de {{subscription.total_label}} est en place. Voici vos prochains passages : chaque date reste modifiable en ligne jusqu''à 48 h avant.\n\nSans date de fin : vos nettoyages restent valables jusqu''au dernier.', 1
    FROM notification_events e
   WHERE e.event_key = 'subscription_welcome'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, '{{subscription.cars_done_label}} · il vous reste {{subscription.balance_label}}', 'C''est fait, {{customer.first_name}} !', 'Votre décompte après notre passage.', 'Nous venons de nettoyer {{subscription.cars_done_label}}. Voici où en est votre abonnement.', 1
    FROM notification_events e
   WHERE e.event_key = 'subscription_usage'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Plus que {{subscription.balance_label}} dans votre abonnement · on continue ?', 'Plus que {{subscription.balance_label}}, {{customer.first_name}}', 'Renouvelez en un clic pour garder vos passages.', 'Votre abonnement touche à sa fin. Pour garder le même rythme, renouvelez-le en un clic : nous préparons la suite et vous envoyons les nouvelles dates.\n\nSans réponse, l''abonnement s''arrête simplement après le dernier nettoyage.', 1
    FROM notification_events e
   WHERE e.event_key = 'subscription_low'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 1440, 'Votre abonnement Keepnew est terminé · merci !', 'Merci, {{customer.first_name}} !', 'Envie de continuer ? Il suffit d''un clic.', 'Votre dernier nettoyage est fait : votre abonnement est terminé. Merci pour votre confiance.\n\nPour repartir sur un nouvel abonnement, cliquez ci-dessous : nous préparons la suite et vous envoyons les nouvelles dates.', 1
    FROM notification_events e
   WHERE e.event_key = 'subscription_ended'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

-- SMS de rappel : « …, 2 voitures, inclus dans votre abonnement » pour un
-- passage d'abonnement (vide pour les autres). Seulement le texte d'origine.
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.body = 'Rappel Keepnew : RDV {{job.sms_when}}{{subscription.sms_note}}. Un imprévu ? {{booking.short_link}}'
 WHERE e.event_key = 'appointment_reminder' AND t.channel = 'sms'
   AND t.body = 'Rappel Keepnew : RDV {{job.sms_when}}. Un imprévu ? {{booking.short_link}}';
