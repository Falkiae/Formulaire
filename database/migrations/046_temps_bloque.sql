-- Migration 046 — Temps bloqué dans l'agenda des techniciens.
--
-- Une réunion, l'entretien du matériel, de l'administratif… : un créneau, une
-- fois ou à répétition, pour une ou plusieurs personnes. Rien ne peut y être
-- placé et il n'est plus proposé aux clients. Ce n'est ni un congé, ni un
-- pointage, ni un trajet.
--
-- * time_blocks : quoi, quand, à quel rythme.
-- * time_block_technicians : pour qui.
-- * time_block_skips : un jour retiré d'une série (« seulement ce lundi »).
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS time_blocks (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title          VARCHAR(80)     NOT NULL,              -- vu par la personne et par le bureau
    starts_on      DATE            NOT NULL,              -- le jour, ou le début de la série
    start_time     TIME            NOT NULL,              -- heure belge
    end_time       TIME            NOT NULL,
    rhythm         VARCHAR(4)      NOT NULL DEFAULT 'once', -- once, w1, w2, w3 (semaines), m1 (chaque mois, le n-ième jour)
    weekdays       VARCHAR(13)     NOT NULL DEFAULT '',   -- jours des rythmes en semaines : « 1,4 » = lundi et jeudi
    until_date     DATE            NULL,                  -- dernier jour possible, vide : sans fin
    created_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_time_blocks_dates (starts_on, until_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS time_block_technicians (
    block_id       BIGINT UNSIGNED NOT NULL,
    technician_id  BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (block_id, technician_id),
    KEY idx_time_block_tech (technician_id),
    CONSTRAINT fk_time_block_tech_block FOREIGN KEY (block_id) REFERENCES time_blocks(id) ON DELETE CASCADE,
    CONSTRAINT fk_time_block_tech_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS time_block_skips (
    block_id       BIGINT UNSIGNED NOT NULL,
    skip_date      DATE            NOT NULL,
    PRIMARY KEY (block_id, skip_date),
    CONSTRAINT fk_time_block_skips_block FOREIGN KEY (block_id) REFERENCES time_blocks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
