-- Migration 047 — Finances → Parcours : où s'arrêtent les visiteurs, et pourquoi.
--
-- * funnel_visits : une ligne anonyme par ouverture du formulaire (jusqu'à
--   quelle étape, sur téléphone ou ordinateur, venu d'où).
-- * site_visits : le nombre de visites du site, par jour.
--
-- Ni nom, ni e-mail, ni adresse IP, ni cookie : ces tables ne permettent pas de
-- retrouver quelqu'un.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS funnel_visits (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    visit_key       CHAR(32)        NULL,                  -- hasard gardé dans la page ouverte, effacé ici le lendemain
    day             DATE            NOT NULL,              -- jour belge, sans l'heure
    device          VARCHAR(8)      NOT NULL,              -- phone, desktop
    source          VARCHAR(12)     NOT NULL,              -- google-ads, google, meta, mails, autres, direct
    page            VARCHAR(80)     NOT NULL DEFAULT '',   -- page du site d'où il a ouvert le formulaire
    step            TINYINT UNSIGNED NOT NULL DEFAULT 1,   -- étape la plus loin : 1 lieu … 6 récapitulatif, 7 confirmé
    out_postal      CHAR(4)         NULL,                  -- code postal demandé, hors de nos zones
    no_utilities    TINYINT(1)      NOT NULL DEFAULT 0,    -- a répondu : pas d'eau ni d'électricité
    in_cart         TINYINT(1)      NOT NULL DEFAULT 0,
    slots           VARCHAR(4)      NULL,                  -- créneaux affichés : some, none
    first_slot_days SMALLINT UNSIGNED NULL,                -- premier créneau proposé, dans combien de jours
    category_id     BIGINT UNSIGNED NULL,                  -- première prestation du panier
    contact_error   TINYINT(1)      NOT NULL DEFAULT 0,
    submit_error    TINYINT(1)      NOT NULL DEFAULT 0,
    outcome         VARCHAR(8)      NULL,                  -- booking, quote (noté par le serveur)
    total_cents     INT             NULL,                  -- TVA comprise
    PRIMARY KEY (id),
    UNIQUE KEY uq_funnel_visits_key (visit_key),
    KEY idx_funnel_visits_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_visits (
    day             DATE            NOT NULL,
    device          VARCHAR(8)      NOT NULL,
    source          VARCHAR(12)     NOT NULL,
    visits          INT UNSIGNED    NOT NULL DEFAULT 0,
    PRIMARY KEY (day, device, source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
