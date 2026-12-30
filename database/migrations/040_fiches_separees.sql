-- Migration 040 — Doublons clients : « Laisser séparées ».
--
-- Retient les fiches qui partagent un e-mail ou un téléphone mais que vous avez
-- choisi de ne pas fusionner : elles ne sont plus signalées comme doublons.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS customer_distinct (
    customer_a_id  BIGINT UNSIGNED NOT NULL,              -- toujours le plus petit des deux
    customer_b_id  BIGINT UNSIGNED NOT NULL,
    created_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customer_a_id, customer_b_id),
    KEY idx_distinct_b (customer_b_id),
    CONSTRAINT fk_distinct_a FOREIGN KEY (customer_a_id) REFERENCES customers(id) ON DELETE CASCADE,
    CONSTRAINT fk_distinct_b FOREIGN KEY (customer_b_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
