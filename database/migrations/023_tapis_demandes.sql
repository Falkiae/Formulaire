-- Migration 023 — Demandes (devis du site) et Tapis.
--
-- Demandes
-- * requests : une demande reçue (site, téléphone) : devis caravane,
--   polissage…, terrasse (prix du simulateur, date à fixer), être rappelé.
-- * request_photos, request_events : photos du client, historique.
-- * quotes / quote_lines : le devis DEV / AAAA / NNNNN, envoyé en PDF,
--   accepté en ligne (/d/{token}), relancé à 3 et 10 jours.
--
-- Tapis
-- * rug_orders : la demande tapis (à domicile ou dépôt à l'atelier).
-- * rugs : chaque tapis (numéro T-AA-NNNN, mesures, prix, étape).
-- * rug_tours / rug_tour_stops : tournées (retraits et retours), validées
--   par l'admin avant l'envoi des SMS d'heure de passage.
-- * rug_lots : lots remis au partenaire du lundi (coût, marge).
-- * rug_photos, rug_events : photos et historique.
--
-- * short_links.ref_id : lien court vers un devis ou une demande tapis.
-- * notifications_log.request_id / rug_order_id.
-- * Réglages rug.* et site.api_secret (clé partagée avec le site).
-- * Onze nouveaux messages (e-mails et SMS).
--
-- Rejouable. Exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS requests (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    -- quote : devis à faire · terrace : prix du simulateur, date à fixer · callback : être rappelé
    kind            ENUM('quote','terrace','callback') NOT NULL DEFAULT 'quote',
    service_id      BIGINT UNSIGNED NULL,
    customer_id     BIGINT UNSIGNED NOT NULL,
    address_id      BIGINT UNSIGNED NULL,
    city            VARCHAR(120)    NULL,       -- commune donnée sans adresse complète
    title           VARCHAR(190)    NOT NULL,   -- « Camping-car 7 m · extérieur + toit »
    status          ENUM('new','quote_sent','accepted','to_schedule','scheduled','refused','no_answer','closed') NOT NULL DEFAULT 'new',
    message         TEXT            NULL,
    details         TEXT            NULL,       -- JSON : [[libellé, valeur], …]
    estimate_cents  INT             NULL,       -- prix du simulateur (terrasse)
    source          VARCHAR(20)     NOT NULL DEFAULT 'site',   -- site | phone
    source_page     VARCHAR(255)    NULL,
    booking_id      BIGINT UNSIGNED NULL,
    preferred_days  VARCHAR(255)    NULL,       -- préférence donnée après acceptation
    internal_note   TEXT            NULL,
    closed_reason   VARCHAR(255)    NULL,
    created_by      BIGINT UNSIGNED NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_requests_status (status, created_at),
    KEY idx_requests_customer (customer_id),
    KEY idx_requests_booking (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS request_photos (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id  BIGINT UNSIGNED NOT NULL,
    path        VARCHAR(255)    NOT NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_reqphotos_request (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS request_events (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id  BIGINT UNSIGNED NOT NULL,
    kind        VARCHAR(40)     NOT NULL,
    note        VARCHAR(500)    NULL,
    created_by  BIGINT UNSIGNED NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_reqevents_request (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quotes (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id       BIGINT UNSIGNED NOT NULL,
    number           VARCHAR(40)     NULL,       -- donné à l'envoi : DEV / 2027 / 00001
    year             SMALLINT UNSIGNED NULL,
    seq              INT UNSIGNED    NULL,
    status           ENUM('draft','sent','accepted','refused','expired') NOT NULL DEFAULT 'draft',
    valid_until      DATE            NULL,
    duration_min     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    note             TEXT            NULL,       -- mot pour le client (e-mail et PDF)
    subtotal_cents   INT             NOT NULL DEFAULT 0,   -- HTVA
    vat_cents        INT             NOT NULL DEFAULT 0,
    total_cents      INT             NOT NULL DEFAULT 0,   -- TVAC
    token            CHAR(48)        NOT NULL,
    sent_at          DATETIME        NULL,
    reminded1_at     DATETIME        NULL,
    reminded2_at     DATETIME        NULL,
    viewed_at        DATETIME        NULL,
    views            INT UNSIGNED    NOT NULL DEFAULT 0,
    accepted_at      DATETIME        NULL,
    accepted_ip      VARCHAR(45)     NULL,
    refused_at       DATETIME        NULL,
    refuse_reason    VARCHAR(500)    NULL,
    question         TEXT            NULL,
    question_at      DATETIME        NULL,
    created_by       BIGINT UNSIGNED NULL,
    created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_quotes_token (token),
    UNIQUE KEY uq_quotes_number (number),
    KEY idx_quotes_request (request_id),
    KEY idx_quotes_status (status, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quote_lines (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    quote_id         BIGINT UNSIGNED NOT NULL,
    position         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    label            VARCHAR(255)    NOT NULL,
    quantity         DECIMAL(8,2)    NOT NULL DEFAULT 1,
    unit_price_cents INT             NOT NULL DEFAULT 0,   -- TVAC
    vat_rate         DECIMAL(4,2)    NOT NULL DEFAULT 21.00,
    total_cents      INT             NOT NULL DEFAULT 0,   -- TVAC
    PRIMARY KEY (id),
    KEY idx_quotelines_quote (quote_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rug_orders (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id       BIGINT UNSIGNED NOT NULL,
    address_id        BIGINT UNSIGNED NULL,
    mode              ENUM('home','atelier') NOT NULL DEFAULT 'home',
    status            ENUM('open','returned','cancelled') NOT NULL DEFAULT 'open',
    -- Dépôt et retrait à l'atelier (mode atelier) : date et plage locales.
    dropoff_on        DATE            NULL,
    dropoff_from      TIME            NULL,
    dropoff_to        TIME            NULL,
    return_on         DATE            NULL,
    return_from       TIME            NULL,
    return_to         TIME            NULL,
    announced_cents   INT             NOT NULL DEFAULT 0,   -- prix annoncé à la demande
    total_cents       INT             NOT NULL DEFAULT 0,   -- prix actuel (après mesure)
    discount_cents    INT             NOT NULL DEFAULT 0,   -- remise atelier
    fee_cents         INT             NOT NULL DEFAULT 0,   -- frais d'absence facturés
    -- Client absent : pending (à décider), billed (ajouté), waived (pas facturé)
    absent_status     ENUM('pending','billed','waived') NULL,
    absent_at         DATETIME        NULL,
    notes             TEXT            NULL,
    source            VARCHAR(20)     NOT NULL DEFAULT 'site',
    source_page       VARCHAR(255)    NULL,
    manage_token      CHAR(48)        NOT NULL,
    ready_notified_at DATETIME        NULL,
    return_reminded_at DATETIME       NULL,
    booking_id        BIGINT UNSIGNED NULL,     -- créée au paiement (ticket ou facture)
    returned_at       DATETIME        NULL,
    created_by        BIGINT UNSIGNED NULL,
    created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rugorders_token (manage_token),
    KEY idx_rugorders_customer (customer_id),
    KEY idx_rugorders_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rugs (
    id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id             BIGINT UNSIGNED NOT NULL,
    number               VARCHAR(16)     NULL,      -- T-26-0419, donné à la collecte
    position             SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    announced_length_cm  SMALLINT UNSIGNED NULL,
    announced_width_cm   SMALLINT UNSIGNED NULL,
    length_cm            SMALLINT UNSIGNED NULL,    -- mesuré
    width_cm             SMALLINT UNSIGNED NULL,
    material             VARCHAR(60)     NULL,
    defects              VARCHAR(500)    NULL,
    client_note          VARCHAR(500)    NULL,
    announced_cents      INT             NOT NULL DEFAULT 0,
    price_cents          INT             NOT NULL DEFAULT 0,
    status               ENUM('to_collect','atelier','partner','control','ready','returned','cancelled') NOT NULL DEFAULT 'to_collect',
    lot_id               BIGINT UNSIGNED NULL,
    anomaly              VARCHAR(500)    NULL,      -- bloque le retour tant qu'elle est ouverte
    collected_at         DATETIME        NULL,
    returned_at          DATETIME        NULL,
    created_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rugs_number (number),
    KEY idx_rugs_order (order_id),
    KEY idx_rugs_status (status),
    KEY idx_rugs_lot (lot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rug_photos (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rug_id      BIGINT UNSIGNED NOT NULL,
    stage       ENUM('pickup','control','return','other') NOT NULL DEFAULT 'pickup',
    path        VARCHAR(255)    NOT NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rugphotos_rug (rug_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rug_events (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id       BIGINT UNSIGNED NOT NULL,
    rug_id         BIGINT UNSIGNED NULL,
    kind           VARCHAR(40)     NOT NULL,
    note           VARCHAR(500)    NULL,
    user_id        BIGINT UNSIGNED NULL,
    technician_id  BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rugevents_order (order_id),
    KEY idx_rugevents_rug (rug_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rug_tours (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tour_date      DATE            NOT NULL,
    window_from    TIME            NOT NULL,    -- heure locale
    window_to      TIME            NOT NULL,
    technician_id  BIGINT UNSIGNED NULL,
    -- open : réservable en ligne · closed : fermée (pas de réservation) ·
    -- validated : SMS envoyés, visible dans l'app · done : terminée
    status         ENUM('open','closed','validated','done') NOT NULL DEFAULT 'open',
    is_extra       TINYINT(1)      NOT NULL DEFAULT 0,   -- tournée exceptionnelle
    validated_at   DATETIME        NULL,
    validated_by   BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rugtours_slot (tour_date, window_from),
    KEY idx_rugtours_tech (technician_id, tour_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rug_tour_stops (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tour_id      BIGINT UNSIGNED NOT NULL,
    order_id     BIGINT UNSIGNED NOT NULL,
    kind         ENUM('pickup','return') NOT NULL,
    position     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    eta          TIME            NULL,          -- heure d'arrivée calculée
    notified_slot VARCHAR(5)     NULL,          -- demi-heure envoyée par SMS (« 09:30 »)
    notified_at  DATETIME        NULL,
    status       ENUM('planned','done','absent','cancelled') NOT NULL DEFAULT 'planned',
    done_at      DATETIME        NULL,
    payment_method VARCHAR(20)   NULL,
    amount_cents INT             NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rugstops_tour (tour_id, position),
    KEY idx_rugstops_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rug_lots (
    id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    departure_date         DATE            NOT NULL,
    expected_return        DATE            NULL,
    status                 ENUM('at_partner','returned') NOT NULL DEFAULT 'at_partner',
    partner_invoice_cents  INT             NULL,     -- facture réelle (HTVA)
    note                   VARCHAR(500)    NULL,
    returned_at            DATETIME        NULL,
    created_by             BIGINT UNSIGNED NULL,
    created_at             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ruglots_date (departure_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'short_links' AND COLUMN_NAME = 'ref_id');
SET @sql := IF(@n = 0, 'ALTER TABLE short_links ADD COLUMN ref_id BIGINT UNSIGNED NULL AFTER customer_id, ADD KEY idx_shortlinks_ref (kind, ref_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'request_id');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN request_id BIGINT UNSIGNED NULL AFTER subscription_id, ADD COLUMN rug_order_id BIGINT UNSIGNED NULL AFTER request_id, ADD KEY idx_notiflog_request (request_id), ADD KEY idx_notiflog_rug (rug_order_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO settings (`key`, `value`, value_type, `group`, label, is_secret) VALUES
('site.api_secret', SHA2(CONCAT(RAND(), UUID(), NOW(6)), 256), 'string', 'integrations', 'Clé partagée avec le site keepnew.be (demandes et tapis)', 1),
('request.quote_valid_days', '30', 'int', 'general', 'Devis : validité (jours)', 0),
('request.reminder1_days', '3', 'int', 'general', 'Devis : première relance (jours après l''envoi)', 0),
('request.reminder2_days', '10', 'int', 'general', 'Devis : deuxième relance (jours après l''envoi)', 0),
('request.no_answer_days', '17', 'int', 'general', 'Devis : « sans réponse » après N jours', 0),
('rug.tour_rules', '[{"day":2,"from":"09:00","to":"12:30","technician_id":null},{"day":4,"from":"09:00","to":"12:30","technician_id":null},{"day":6,"from":"09:00","to":"12:30","technician_id":null}]', 'json', 'rugs', 'Tapis : tournées de la semaine', 0),
('rug.atelier_rules', '[{"day":1,"kind":"dropoff","from":"10:00","to":"11:30"},{"day":3,"kind":"pickup","from":"16:00","to":"18:00"},{"day":6,"kind":"pickup","from":"10:00","to":"12:00"}]', 'json', 'rugs', 'Tapis : créneaux de dépôt et de retrait à l''atelier', 0),
('rug.closed_dates', '[]', 'json', 'rugs', 'Tapis : dates fermées', 0),
('rug.stop_minutes', '10', 'int', 'rugs', 'Tapis : temps par arrêt (minutes)', 0),
('rug.close_days', '2', 'int', 'rugs', 'Tapis : fermeture en ligne (jours avant la tournée)', 0),
('rug.van_max_rugs', '', 'string', 'rugs', 'Tapis : limite de la camionnette (tapis)', 0),
('rug.van_max_m2', '', 'string', 'rugs', 'Tapis : limite de la camionnette (m²)', 0),
('rug.price_tiers', '[{"to":4,"rate":2700},{"to":8,"rate":2000},{"to":15,"rate":1700},{"to":null,"rate":1600}]', 'json', 'rugs', 'Tapis : prix au m² par tranche', 0),
('rug.min_rug_cents', '3900', 'int', 'rugs', 'Tapis : minimum par tapis', 0),
('rug.min_order_cents', '8900', 'int', 'rugs', 'Tapis : minimum par commande', 0),
('rug.atelier_discount_cents', '2000', 'int', 'rugs', 'Tapis : remise dépôt et retrait à l''atelier', 0),
('rug.partner_day', '1', 'int', 'rugs', 'Tapis : jour d''enlèvement du partenaire (1 = lundi)', 0),
('rug.partner_days', '7', 'int', 'rugs', 'Tapis : retour du lot (jours)', 0),
('rug.zone', '4000-4999', 'string', 'rugs', 'Tapis : codes postaux desservis', 0),
('rug.partner_price_cents', '1999', 'int', 'rugs', 'Tapis : tarif du partenaire (€/m² TVAC)', 0),
('rug.partner_discount_pct', '35', 'int', 'rugs', 'Tapis : remise du partenaire (%)', 0),
('rug.absent_fee_cents', '2500', 'int', 'rugs', 'Tapis : frais si client absent (TVAC)', 0),
('rug.return_reminder_days', '3', 'int', 'rugs', 'Tapis : relance du choix de retour (jours)', 0),
('rug.weeks_ahead', '4', 'int', 'rugs', 'Tapis : semaines proposées sur le site', 0);

-- ----------------------------------------------------------------------------
-- Messages
-- ----------------------------------------------------------------------------
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'request_received', 'Demande : bien reçue', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'request_received');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'quote_sent', 'Devis : envoi (PDF joint)', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'quote_sent');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'quote_reminder', 'Devis : relance à 3 jours', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'quote_reminder');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'quote_reminder_last', 'Devis : relance à 10 jours', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'quote_reminder_last');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'quote_accepted', 'Devis : accepté', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'quote_accepted');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_received', 'Tapis : demande reçue', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_received');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_pickup_time', 'Tapis : heure de passage (retrait)', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_pickup_time');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_collected', 'Tapis : collectés (mesures et prix)', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_collected');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_ready', 'Tapis : prêts (choisir le retour)', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_ready');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_return_reminder', 'Tapis : relance du choix de retour', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_return_reminder');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_return_time', 'Tapis : heure de retour', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_return_time');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Demande bien reçue · {{request.title}}', 'Merci {{customer.first_name}}, c''est bien reçu.', '{{request.next_step}}', 'Nous avons bien reçu votre demande. {{request.next_step}}', 1
    FROM notification_events e WHERE e.event_key = 'request_received'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre devis Keepnew · {{request.title}}', 'Votre devis est prêt, {{customer.first_name}}', '{{quote.total}} TVAC · valable jusqu''au {{quote.valid_until}}.', '{{quote.note}}', 1
    FROM notification_events e WHERE e.event_key = 'quote_sent'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre devis vous attend · {{request.title}}', 'Votre devis vous attend, {{customer.first_name}}', 'Un clic suffit pour l''accepter.', 'Nous vous avons envoyé votre devis il y a quelques jours. Il suffit d''un clic pour l''accepter : nous vous appelons ensuite pour fixer la date ensemble.\n\nUne question ? Répondez simplement à cet e-mail.', 1
    FROM notification_events e WHERE e.event_key = 'quote_reminder'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre devis est valable jusqu''au {{quote.valid_until}}', 'Toujours partant, {{customer.first_name}} ?', 'Votre devis est valable jusqu''au {{quote.valid_until}}.', 'Petit rappel : votre devis reste valable jusqu''au {{quote.valid_until}}. Si vous avez changé d''avis, un clic sur « Refuser » nous évite de vous relancer.', 1
    FROM notification_events e WHERE e.event_key = 'quote_reminder_last'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Devis accepté · merci {{customer.first_name}} !', 'Merci {{customer.first_name}}, c''est noté !', 'Nous vous appelons sous 2 jours ouvrables pour fixer la date.', 'Vous avez accepté le devis {{quote.number}}. Nous vous appelons sous 2 jours ouvrables pour fixer la date ensemble.\n\nVous trouverez le devis accepté en pièce jointe.', 1
    FROM notification_events e WHERE e.event_key = 'quote_accepted'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Demande bien reçue · nettoyage de vos tapis', 'Merci {{customer.first_name}}, c''est bien reçu.', '{{rug.when_label}}', 'Nous avons bien reçu votre demande de nettoyage de tapis. Voici le récapitulatif.\n\nVotre présence est requise lors de l''enlèvement et de la remise des tapis. En cas d''absence, des frais de déplacement peuvent être facturés, conformément à nos conditions générales.', 1
    FROM notification_events e WHERE e.event_key = 'rug_received'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'Keepnew : passage pour vos tapis {{rug.sms_when}}. Un imprévu ? {{rug.short_link}}', 1
    FROM notification_events e WHERE e.event_key = 'rug_pickup_time'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos tapis sont chez nous · {{rug.total}}', 'Vos tapis sont entre de bonnes mains, {{customer.first_name}}', 'Mesures, numéros et prix confirmé.', 'Nous avons collecté vos tapis et les avons mesurés. Voici leurs numéros, leurs mesures et le prix confirmé.\n\nNous vous prévenons dès qu''ils sont prêts : vous choisirez alors quand nous les rapportons.', 1
    FROM notification_events e WHERE e.event_key = 'rug_collected'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre tapis est prêt : choisissez votre retour', 'Vos tapis sont tout propres, {{customer.first_name}} !', 'Il ne reste qu''à choisir quand nous vous les rapportons.', 'Ils sont revenus du nettoyage et nous les avons contrôlés. Il ne reste qu''à choisir quand nous vous les rapportons.', 1
    FROM notification_events e WHERE e.event_key = 'rug_ready'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'Keepnew : vos tapis sont propres ! Choisissez votre jour de retour : {{rug.short_link}}', 1
    FROM notification_events e WHERE e.event_key = 'rug_ready'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos tapis vous attendent · choisissez votre retour', 'Vos tapis vous attendent, {{customer.first_name}}', 'Choisissez le jour qui vous arrange.', 'Vos tapis sont propres et prêts à rentrer à la maison. Choisissez le jour qui vous arrange : cela prend une minute.\n\nAucune date ne vous convient ? Répondez à cet e-mail ou appelez-nous.', 1
    FROM notification_events e WHERE e.event_key = 'rug_return_reminder'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'Keepnew : retour de vos tapis {{rug.sms_when}}. {{rug.sms_amount}} Un imprévu ? {{rug.short_link}}', 1
    FROM notification_events e WHERE e.event_key = 'rug_return_time'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');
