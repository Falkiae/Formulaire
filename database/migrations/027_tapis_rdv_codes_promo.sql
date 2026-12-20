-- Migration 027 — Tapis dans le formulaire de réservation + codes promo.
--
-- Codes promo
-- * coupons.channel : « all » (formulaire et admin) ou « admin » (admin seulement).
-- * coupon_categories : un code limité à certaines catégories de services
--   (aucune ligne = valable pour tous les services).
-- * coupon_redemptions : chaque utilisation (réservation ou commande de
--   tapis), libérée à l'annulation. Sert à la limite « par client » et au suivi.
-- * bookings.coupon_id / coupon_discount_cents : la part « code promo » de la
--   remise (discount_cents = remise prestations suivantes + code promo).
--
-- Tapis dans le formulaire
-- * Catégorie « Tapis » et service « Nettoyage de tapis » (services.kind = 'rug') :
--   le prix vient des mesures (grille des réglages Tapis), pas du catalogue.
-- * rug_orders.visit_booking_id : le rendez-vous à domicile pendant lequel le
--   technicien emporte les tapis (annuler le rendez-vous annule la commande).
-- * rug_orders.multi_bp / multi_skip_first / multi_discount_cents : remise sur
--   les prestations suivantes, recalculée sur les mesures.
-- * rug_orders.coupon_* : part du code promo portée par les tapis.
-- * rugs.status « taken » (Emporté : dans la camionnette, pas encore déposé).
-- * rug_orders.not_taken_* : « Pas emporté » signalé par le technicien.
--
-- Rejouable. Exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

-- --- Codes promo ------------------------------------------------------------

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'coupons' AND COLUMN_NAME = 'channel');
SET @sql := IF(@n = 0, 'ALTER TABLE coupons ADD COLUMN channel ENUM(''all'',''admin'') NOT NULL DEFAULT ''all'' AFTER is_active', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS coupon_categories (
    coupon_id    BIGINT UNSIGNED NOT NULL,
    category_id  BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (coupon_id, category_id),
    KEY idx_couponcat_category (category_id),
    CONSTRAINT fk_couponcat_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE CASCADE,
    CONSTRAINT fk_couponcat_category FOREIGN KEY (category_id) REFERENCES service_categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS coupon_redemptions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    coupon_id       BIGINT UNSIGNED NOT NULL,
    booking_id      BIGINT UNSIGNED NULL,
    rug_order_id    BIGINT UNSIGNED NULL,
    customer_id     BIGINT UNSIGNED NULL,
    email           VARCHAR(190)    NULL,      -- en minuscules : limite « par client »
    discount_cents  INT             NOT NULL DEFAULT 0,   -- remise accordée (TVAC)
    source          ENUM('form','admin') NOT NULL DEFAULT 'form',
    forced          TINYINT(1)      NOT NULL DEFAULT 0,   -- « Appliquer quand même »
    new_customer    TINYINT(1)      NOT NULL DEFAULT 0,
    user_id         BIGINT UNSIGNED NULL,
    released_at     DATETIME        NULL,      -- annulation : l'utilisation ne compte plus
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_redemptions_coupon (coupon_id, released_at),
    KEY idx_redemptions_email (email),
    KEY idx_redemptions_booking (booking_id),
    KEY idx_redemptions_rug (rug_order_id),
    CONSTRAINT fk_redemptions_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'coupon_discount_cents');
SET @sql := IF(@n = 0, 'ALTER TABLE bookings ADD COLUMN coupon_discount_cents INT NOT NULL DEFAULT 0 AFTER discount_cents', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Les utilisations déjà comptées avant cette migration n'existaient pas :
-- le compteur repart des utilisations enregistrées.
UPDATE coupons c SET redeemed_count = (SELECT COUNT(*) FROM coupon_redemptions r WHERE r.coupon_id = c.id AND r.released_at IS NULL);

-- --- Tapis : catalogue ------------------------------------------------------

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'services' AND COLUMN_NAME = 'kind');
SET @sql := IF(@n = 0, 'ALTER TABLE services ADD COLUMN kind VARCHAR(20) NOT NULL DEFAULT ''standard'' AFTER booking_mode', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO service_categories (name, slug, crm_code, description, sort_order, is_visible)
  SELECT 'Tapis', 'keepnew-tapis', 'TAPIS', 'Nettoyage de tapis : emportés lors de votre rendez-vous ou lors d''une tournée tapis.', 25, 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM service_categories WHERE slug = 'keepnew-tapis');

INSERT INTO services (category_id, name, slug, short_description, variant_type, base_price_cents, base_duration_min, booking_mode, kind, is_active, sort_order)
  SELECT c.id, 'Nettoyage de tapis', 'keepnew-tapis', 'Prix selon la taille, payé au retour', 'none', 0, 0, 'instant', 'rug', 1, 0
    FROM service_categories c WHERE c.slug = 'keepnew-tapis'
     AND NOT EXISTS (SELECT 1 FROM services WHERE slug = 'keepnew-tapis');

INSERT INTO service_delivery_modes (service_id, mode, price_cents, active_duration_min, is_active)
  SELECT s.id, 'onsite', 0, 0, 1 FROM services s WHERE s.slug = 'keepnew-tapis'
     AND NOT EXISTS (SELECT 1 FROM service_delivery_modes m WHERE m.service_id = s.id AND m.mode = 'onsite');

INSERT IGNORE INTO settings (`key`, `value`, value_type, `group`, label, is_secret) VALUES
    ('rug.visit_extra_min', '10', 'int', 'rugs', 'Tapis : temps ajouté au rendez-vous quand le technicien emporte des tapis (min)', 0),
    ('rug.taken_alert_hours', '24', 'int', 'rugs', 'Tapis : alerte si des tapis emportés ne sont pas déposés à l''atelier après (heures)', 0);

-- --- Tapis : commandes ------------------------------------------------------

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rug_orders' AND COLUMN_NAME = 'visit_booking_id');
SET @sql := IF(@n = 0, 'ALTER TABLE rug_orders
    ADD COLUMN visit_booking_id BIGINT UNSIGNED NULL AFTER booking_id,
    ADD COLUMN multi_bp INT NOT NULL DEFAULT 0 AFTER discount_cents,
    ADD COLUMN multi_skip_first TINYINT(1) NOT NULL DEFAULT 1 AFTER multi_bp,
    ADD COLUMN multi_discount_cents INT NOT NULL DEFAULT 0 AFTER multi_skip_first,
    ADD COLUMN coupon_id BIGINT UNSIGNED NULL AFTER multi_discount_cents,
    ADD COLUMN coupon_type ENUM(''fixed'',''percent'') NULL AFTER coupon_id,
    ADD COLUMN coupon_value INT NOT NULL DEFAULT 0 AFTER coupon_type,
    ADD COLUMN coupon_discount_cents INT NOT NULL DEFAULT 0 AFTER coupon_value,
    ADD COLUMN not_taken_reason VARCHAR(120) NULL AFTER absent_at,
    ADD COLUMN not_taken_at DATETIME NULL AFTER not_taken_reason,
    ADD KEY idx_rugorders_visit (visit_booking_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE rugs
  MODIFY status ENUM('to_collect','taken','atelier','partner','control','ready','returned','cancelled') NOT NULL DEFAULT 'to_collect';

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rugs' AND COLUMN_NAME = 'taken_at');
SET @sql := IF(@n = 0, 'ALTER TABLE rugs
    ADD COLUMN taken_at DATETIME NULL AFTER collected_at,
    ADD COLUMN taken_by BIGINT UNSIGNED NULL AFTER taken_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- SMS de confirmation et de rappel : « Nous emporterons vos 2 tapis. » quand
-- des tapis partent avec le rendez-vous (vide sinon). Seulement le texte d'origine.
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.body = 'RDV Keepnew confirmé {{job.day_short}}, {{job.sms_slot}}.{{rugs.sms}} Détails ou modification : {{booking.short_link}}'
 WHERE e.event_key = 'booking_confirmed' AND t.channel = 'sms'
   AND t.body = 'RDV Keepnew confirmé {{job.day_short}}, {{job.sms_slot}}. Détails ou modification : {{booking.short_link}}';
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.body = 'Rappel Keepnew : RDV {{job.sms_when}}{{subscription.sms_note}}.{{rugs.sms}} Un imprévu ? {{booking.short_link}}'
 WHERE e.event_key = 'appointment_reminder' AND t.channel = 'sms'
   AND t.body = 'Rappel Keepnew : RDV {{job.sms_when}}{{subscription.sms_note}}. Un imprévu ? {{booking.short_link}}';
