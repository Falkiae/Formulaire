-- Migration 010 — Adresses belges (BeST Address).
--
-- Localités et rues des provinces de Liège, Namur et Luxembourg, tirées de
-- BeST Address (registre fédéral des adresses, données ouvertes BOSA).
-- Elles servent :
--   - au premier écran du formulaire : localités du code postal saisi ;
--   - à l'étape Coordonnées : suggestions de rues pendant la saisie.
-- La saisie libre reste toujours possible.
--
-- Cette migration crée les tables vides. Les données s'importent ensuite
-- avec database/geo/best-liege-namur-luxembourg.sql (phpMyAdmin → Importer).
--
-- Rejouable, exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS geo_localities (
    postal_code    CHAR(4)        NOT NULL,
    name           VARCHAR(80)    NOT NULL,
    municipality   VARCHAR(80)    NOT NULL,
    address_count  INT UNSIGNED   NOT NULL DEFAULT 0,
    PRIMARY KEY (postal_code, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS geo_streets (
    id             INT UNSIGNED   NOT NULL AUTO_INCREMENT,
    postal_code    CHAR(4)        NOT NULL,
    name           VARCHAR(120)   NOT NULL,
    locality       VARCHAR(80)    NOT NULL,
    address_count  INT UNSIGNED   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_geo_street (postal_code, name),
    KEY idx_geo_street_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
