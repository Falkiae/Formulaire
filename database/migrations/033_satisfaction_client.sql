-- Migration 033 — Satisfaction du client et demande d'avis.
--
-- * booking_satisfaction : le visage choisi à la fin de la prestation
--   (top = Ravi, ok = Correct, ko = Un souci), la raison et les mots du
--   technicien, ce que le bureau en a fait.
--
-- Dès que cette table existe, la demande d'avis ne part plus que pour les
-- clients notés « Ravi ». Les demandes déjà programmées pour des clients pas
-- encore notés ne partent pas.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS booking_satisfaction (
    booking_id     BIGINT UNSIGNED NOT NULL,
    face           ENUM('top','ok','ko') NOT NULL,
    reason         VARCHAR(20)     NULL,       -- un souci : result, late, price, damage, other
    note           VARCHAR(500)    NULL,       -- quelques mots pour le bureau
    rated_by       BIGINT UNSIGNED NULL,
    rated_at       DATETIME        NOT NULL,   -- UTC
    resolved_by    BIGINT UNSIGNED NULL,
    resolved_at    DATETIME        NULL,       -- UTC, « C'est réglé »
    review_blocked TINYINT(1)      NOT NULL DEFAULT 0, -- « Ne pas envoyer »
    PRIMARY KEY (booking_id),
    KEY idx_satisfaction_open (face, resolved_at),
    CONSTRAINT fk_satisfaction_booking  FOREIGN KEY (booking_id)  REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT fk_satisfaction_rated    FOREIGN KEY (rated_by)    REFERENCES users(id)    ON DELETE SET NULL,
    CONSTRAINT fk_satisfaction_resolved FOREIGN KEY (resolved_by) REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
