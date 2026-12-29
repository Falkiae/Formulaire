-- 035 — Rester connecté sur son téléphone.
--
-- Une ligne par appareil où quelqu'un a choisi « Rester connecté ». Seule
-- l'empreinte du secret est gardée : le secret lui-même n'est que dans le
-- cookie de l'appareil. Peut être importée plusieurs fois.

CREATE TABLE IF NOT EXISTS user_logins (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        BIGINT UNSIGNED NOT NULL,
    selector       CHAR(24)        NOT NULL,              -- partie publique du cookie « kn_reste »
    secret_hash    CHAR(64)        NOT NULL,              -- SHA-256 du secret
    password_mark  CHAR(64)        NOT NULL,              -- change avec le mot de passe : l'appareil est alors déconnecté
    csrf           CHAR(64)        NOT NULL,              -- une page restée ouverte peut encore être envoyée
    label          VARCHAR(60)     NOT NULL DEFAULT '',   -- « iPhone », « Téléphone Android »…
    created_at     DATETIME        NOT NULL,
    last_used_at   DATETIME        NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_logins_selector (selector),
    KEY idx_user_logins_used (last_used_at),
    CONSTRAINT fk_user_logins_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
