-- Migration 034 — Notifications sur le téléphone (équipe et bureau).
--
-- * push_devices   : les téléphones et ordinateurs où quelqu'un a activé les
--   notifications.
-- * push_settings  : ce que chacun a coupé, et le silence la nuit.
-- * push_queue     : notifications à envoyer (effacées après 7 jours).
-- * push_job_state : dernier état connu des rendez-vous à venir, pour voir ce
--   qui a changé.
--
-- Rien ne part tant que personne n'a activé les notifications sur un appareil.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS push_devices (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        BIGINT UNSIGNED NOT NULL,
    token          CHAR(32)        NOT NULL,              -- cookie « kn_appareil »
    endpoint       VARCHAR(1000)   NOT NULL,              -- adresse donnée par le navigateur
    endpoint_hash  CHAR(64)        NOT NULL,
    p256dh         VARCHAR(120)    NOT NULL,              -- clés de chiffrement du navigateur
    auth           VARCHAR(60)     NOT NULL,
    label          VARCHAR(60)     NOT NULL DEFAULT '',   -- « iPhone », « Téléphone Android »…
    status         ENUM('on','removed','gone') NOT NULL DEFAULT 'on', -- retiré à la main / expiré
    created_at     DATETIME        NOT NULL,
    last_sent_at   DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_push_endpoint (endpoint_hash),
    KEY idx_push_user (user_id, status),
    KEY idx_push_token (token),
    CONSTRAINT fk_push_devices_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_settings (
    user_id        BIGINT UNSIGNED NOT NULL,
    muted          VARCHAR(255)    NOT NULL DEFAULT '',   -- familles coupées, séparées par des virgules
    quiet          TINYINT(1)      NOT NULL DEFAULT 1,    -- rien entre 21 h et 7 h
    PRIMARY KEY (user_id),
    CONSTRAINT fk_push_settings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_queue (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        BIGINT UNSIGNED NOT NULL,
    type           VARCHAR(20)     NOT NULL,
    title          VARCHAR(120)    NOT NULL,
    body           VARCHAR(255)    NOT NULL,
    url            VARCHAR(190)    NOT NULL,
    tag            VARCHAR(60)     NOT NULL,              -- une nouvelle remplace l'ancienne sur l'écran
    dedupe         VARCHAR(60)     NULL,                  -- une seule fois (programme du 29/12…)
    known_start    DATETIME        NULL,                  -- rendez-vous : horaire que la personne connaît
    not_before     DATETIME        NOT NULL,              -- UTC (7 h quand c'est la nuit)
    attempts       TINYINT UNSIGNED NOT NULL DEFAULT 0,
    status         ENUM('waiting','sent','failed') NOT NULL DEFAULT 'waiting',
    created_at     DATETIME        NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_push_once (user_id, dedupe),
    KEY idx_push_due (status, not_before),
    KEY idx_push_tag (user_id, status, tag),
    CONSTRAINT fk_push_queue_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_job_state (
    job_id           BIGINT UNSIGNED NOT NULL,
    technician_id    BIGINT UNSIGNED NOT NULL,
    scheduled_start  DATETIME        NOT NULL,
    PRIMARY KEY (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
