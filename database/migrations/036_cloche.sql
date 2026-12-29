-- Migration 036 — La cloche : historique des notifications de chacun.
--
-- * user_news : ce qui est arrivé à chaque personne, vu ou pas encore. Rempli
--   pour tout le monde, même sans notifications activées sur le téléphone.
--   Effacé après 30 jours.
--
-- La cloche apparaît dès que cette table existe ; elle se remplit à partir de
-- ce moment-là.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_news (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        BIGINT UNSIGNED NOT NULL,
    type           VARCHAR(20)     NOT NULL,              -- comme push_queue
    title          VARCHAR(120)    NOT NULL,
    body           VARCHAR(255)    NOT NULL,
    url            VARCHAR(190)    NOT NULL,              -- page ouverte quand on touche la ligne
    tag            VARCHAR(60)     NOT NULL,              -- le rendez-vous, la commande ou la demande
    dedupe         VARCHAR(60)     NULL,                  -- une seule fois (programme du 29/12…)
    known_start    DATETIME        NULL,                  -- rendez-vous : horaire que la personne connaît
    push_id        BIGINT UNSIGNED NULL,                  -- envoi sur le téléphone (push_queue), s'il y en a un
    created_at     DATETIME        NOT NULL,              -- UTC : affichée à partir de ce moment
    seen_at        DATETIME        NULL,                  -- UTC : vue dans la cloche
    PRIMARY KEY (id),
    UNIQUE KEY uq_news_once (user_id, dedupe),
    KEY idx_news_unseen (user_id, seen_at),
    KEY idx_news_recent (user_id, created_at),
    KEY idx_news_push (push_id),
    CONSTRAINT fk_user_news_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
