-- Migration 044 — Lancement : bienvenue, relance des anciens clients, Brevo, logo.
--
-- * launch_recipients : qui reçoit l'e-mail de bienvenue sur la nouvelle
--   plateforme. Une ligne par client : personne ne le reçoit deux fois.
-- * notifications_log.customer_id : un message adressé à un client, sans
--   passer par une réservation.
-- * customer_followups.catchup : 1 = relance envoyée depuis la page Lancement.
-- * customers.past_client : déjà client avant la plateforme (facturé dans
--   Accountable), même sans prestation dans l'historique. Sert à savoir qui
--   entre dans Brevo.
-- * Trois messages modifiables dans Messages aux clients, groupe Lancement.
-- * L'offre des clients pas revenus depuis plus de 18 mois : −15 % avec le code
--   RETOUR15, une fois par client. Le message « Client sans rendez-vous depuis
--   longtemps » est activé.
-- * Le logo Keepnew remplace le nom en lettres en haut des e-mails.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque : vos
-- textes, votre offre et votre logo ne sont pas remis à zéro.

SET NAMES utf8mb4;

-- Première fois ? L'offre, le message et le logo ne sont réglés qu'à ce moment-là.
SET @first := (SELECT COUNT(*) = 0 FROM settings WHERE `key` = 'launch.installed');

CREATE TABLE IF NOT EXISTS launch_recipients (
    customer_id    BIGINT UNSIGNED NOT NULL,
    -- skipped : décoché dans la liste ; queued : part dans les prochaines minutes.
    status         ENUM('skipped','queued','sending','sent','failed') NOT NULL,
    event_key      VARCHAR(80)     NULL,                 -- version envoyée
    detail         VARCHAR(190)    NULL,                 -- « 3 rendez-vous, premier le lundi 18 janvier »
    error          VARCHAR(255)    NULL,
    sent_at        DATETIME        NULL,                 -- UTC
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customer_id),
    KEY idx_launch_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications_log' AND COLUMN_NAME = 'customer_id');
SET @sql := IF(@n = 0, 'ALTER TABLE notifications_log ADD COLUMN customer_id BIGINT UNSIGNED NULL AFTER rug_order_id, ADD KEY idx_notiflog_customer (customer_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_followups' AND COLUMN_NAME = 'catchup');
SET @sql := IF(@n = 0, 'ALTER TABLE customer_followups ADD COLUMN catchup TINYINT(1) NOT NULL DEFAULT 0 AFTER booking_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'past_client');
SET @sql := IF(@n = 0, 'ALTER TABLE customers ADD COLUMN past_client TINYINT(1) NOT NULL DEFAULT 0 AFTER unsubscribed_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Les trois versions de l'e-mail de bienvenue.
INSERT INTO notification_events (event_key, label, is_active)
SELECT 'launch_booking', 'Bienvenue : un rendez-vous à venir', 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'launch_booking');
INSERT INTO notification_events (event_key, label, is_active)
SELECT 'launch_bookings', 'Bienvenue : plusieurs rendez-vous à venir', 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'launch_bookings');
INSERT INTO notification_events (event_key, label, is_active)
SELECT 'launch_subscription', 'Bienvenue : abonnement en cours', 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'launch_subscription');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
SELECT e.id, 'email', 0,
       'Votre rendez-vous Keepnew a maintenant sa page',
       'Bienvenue sur notre nouvelle plateforme de réservation.',
       'Votre rendez-vous ne change pas. Voici votre lien pour le gérer.',
       'Bonjour {{customer.first_name}}, nous avons changé d''outil de réservation. Votre rendez-vous ne change pas : même date, même heure, même prix.

Vous pouvez le consulter, le déplacer ou l''annuler en ligne avec le bouton ci-dessous. Il remplace l''ancien lien.', 1
  FROM notification_events e
 WHERE e.event_key = 'launch_booking' AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id);
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
SELECT e.id, 'email', 0,
       'Vos rendez-vous Keepnew ont maintenant leur page',
       'Bienvenue sur notre nouvelle plateforme de réservation.',
       'Vos rendez-vous ne changent pas. Voici vos liens pour les gérer.',
       'Bonjour {{customer.first_name}}, nous avons changé d''outil de réservation. Vos rendez-vous ne changent pas : mêmes dates, mêmes heures, mêmes prix.

Vous pouvez consulter, déplacer ou annuler chacun d''eux en ligne. Ces liens remplacent les anciens.', 1
  FROM notification_events e
 WHERE e.event_key = 'launch_bookings' AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id);
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
SELECT e.id, 'email', 0,
       'Votre abonnement Keepnew a maintenant sa page',
       'Bienvenue sur notre nouvelle plateforme de réservation.',
       'Votre abonnement continue sans changement. Voici votre page.',
       'Bonjour {{customer.first_name}}, nous avons changé d''outil de réservation. Votre abonnement continue sans changement, avec les passages déjà prévus.

Vous avez maintenant votre page : passages à venir, passages restants et factures.', 1
  FROM notification_events e
 WHERE e.event_key = 'launch_subscription' AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id);

-- L'offre de retour : seulement si vous n'en avez pas déjà choisi une.
SET @offer := (SELECT @first = 1 AND NOT EXISTS (
    SELECT 1 FROM settings WHERE `key` IN ('winback.offer', 'winback.coupon_code') AND TRIM(`value`) <> ''));
INSERT INTO coupons (code, label, discount_type, discount_value, per_customer_limit, is_active)
SELECT 'RETOUR15', 'Offre de retour −15 %', 'percent', 1500, 1, 1 FROM DUAL
 WHERE @offer = 1 AND NOT EXISTS (SELECT 1 FROM coupons WHERE code = 'RETOUR15');
INSERT INTO settings (`key`, `value`)
SELECT 'winback.offer', '−15 % sur votre prochain nettoyage' FROM DUAL WHERE @offer = 1
    ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
INSERT INTO settings (`key`, `value`)
SELECT 'winback.coupon_code', 'RETOUR15' FROM DUAL WHERE @offer = 1
    ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
UPDATE notification_events SET is_active = 1 WHERE event_key = 'winback' AND @first = 1;
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.is_active = 1 WHERE e.event_key = 'winback' AND t.channel = 'email' AND @first = 1;

-- Le logo Keepnew à la place du nom en lettres.
UPDATE settings SET `value` = 'keepnew' WHERE `key` = 'email.logo_mode' AND `value` = 'text' AND @first = 1;

INSERT INTO settings (`key`, `value`)
SELECT 'launch.installed', '1' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE `key` = 'launch.installed');
