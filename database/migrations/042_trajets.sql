-- Migration 042 — Trajets du mois (indemnités de mobilité, CP 121).
--
-- * travel_rates      : les tarifs, avec le mois à partir duquel ils valent.
--                       Un mois passé garde les tarifs de son époque.
-- * technician_homes  : l'adresse exacte du domicile de chaque technicien, avec
--                       sa date : après un déménagement, les anciens trajets
--                       ne changent pas.
-- * technician_travel : trajets comptés ou non, au volant ou passager, avec le
--                       mois à partir duquel ça vaut. Sans ligne : comptés, au
--                       volant.
-- * travel_fixes      : les kilomètres corrigés à la main.
-- * travel_distances  : les distances par la route déjà calculées. Elles ne
--                       sont jamais redemandées : un mois ne bouge plus.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque : vos
-- tarifs et vos corrections ne sont pas remis à zéro.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS travel_rates (
    valid_from     DATE            NOT NULL,              -- toujours le 1er d'un mois
    driver_rate    DECIMAL(6,4)    NOT NULL,              -- € par km, domicile <-> chantier, au volant
    passenger_rate DECIMAL(6,4)    NOT NULL,              -- idem, comme passager
    between_rate   DECIMAL(6,4)    NOT NULL,              -- € par km, d'un chantier à l'autre
    between_min    DECIMAL(6,2)    NOT NULL,              -- minimum par trajet de plus de 1 km
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO travel_rates (valid_from, driver_rate, passenger_rate, between_rate, between_min)
SELECT '2026-07-01', 0.1929, 0.0965, 0.1095, 2.19 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM travel_rates);

CREATE TABLE IF NOT EXISTS technician_homes (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    technician_id  BIGINT UNSIGNED NOT NULL,
    valid_from     DATE            NOT NULL,              -- la première vaut aussi pour les jours d'avant
    street         VARCHAR(255)    NOT NULL,
    number         VARCHAR(20)     NOT NULL,
    postal_code    VARCHAR(12)     NOT NULL,
    city           VARCHAR(120)    NOT NULL,
    lat            DECIMAL(10,7)   NULL,                  -- vide : adresse introuvable sur la carte
    lng            DECIMAL(10,7)   NULL,
    is_exact       TINYINT(1)      NOT NULL DEFAULT 0,    -- 0 : la rue seulement, pas le numéro
    PRIMARY KEY (id),
    UNIQUE KEY uq_technician_homes (technician_id, valid_from),
    CONSTRAINT fk_technician_homes_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS technician_travel (
    technician_id  BIGINT UNSIGNED NOT NULL,
    valid_from     DATE            NOT NULL,              -- toujours le 1er d'un mois
    is_paid        TINYINT(1)      NOT NULL DEFAULT 1,
    role           ENUM('driver','passenger') NOT NULL DEFAULT 'driver',
    PRIMARY KEY (technician_id, valid_from),
    CONSTRAINT fk_technician_travel_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS travel_fixes (
    technician_id  BIGINT UNSIGNED NOT NULL,
    work_date      DATE            NOT NULL,
    from_key       VARCHAR(24)     NOT NULL,              -- 'home', 'a<adresse>' ou 'l<atelier>'
    to_key         VARCHAR(24)     NOT NULL,
    km             DECIMAL(6,1)    NOT NULL,              -- 0 = trajet non compté
    user_id        BIGINT UNSIGNED NULL,
    updated_at     DATETIME        NOT NULL,
    PRIMARY KEY (technician_id, work_date, from_key, to_key),
    CONSTRAINT fk_travel_fixes_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS travel_distances (
    pair_key       CHAR(64)        NOT NULL,              -- empreinte des deux points, dans le sens du trajet
    distance_m     INT UNSIGNED    NOT NULL,
    measured_at    DATETIME        NOT NULL,
    PRIMARY KEY (pair_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
