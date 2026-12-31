-- =============================================================================
--  KEEPNEW BOOKING — Schéma de base de données
--  Keepnew SRL (BE 1009.875.116) — plateforme de prise de rendez-vous
--
--  Cible      : MySQL 8 / MariaDB 10.6+
--  Moteur     : InnoDB, utf8mb4_unicode_ci
--  Conventions :
--    - Tous les MONTANTS sont stockés en ENTIERS = centimes d'euro (jamais de float).
--    - Toutes les DATES/HEURES sont en UTC (type DATETIME). L'affichage se fait en
--      Europe/Brussels côté application.
--    - Toutes les DURÉES sont en MINUTES (entiers).
--    - Clés primaires : BIGINT UNSIGNED AUTO_INCREMENT.
--    - Colonnes de traçabilité : created_at / updated_at systématiques.
--
--  Phase 1 du projet : ce fichier crée la structure complète du modèle de données.
--  Le jeu de données de démonstration est dans database/seed.sql.
-- =============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- =============================================================================
--  0. RÉGLAGES GÉNÉRAUX & UTILISATEURS BACK-OFFICE
-- =============================================================================

-- Réglages clé/valeur de l'application (barèmes, seuils, intégrations…).
-- Jamais de valeurs « en dur » dans le code : TVA,
-- seuils instant/request, etc. vivent ici et sont éditables en back-office.
CREATE TABLE settings (
    `key`        VARCHAR(120)    NOT NULL,
    `value`      TEXT            NULL,
    value_type   ENUM('string','int','bool','json','decimal') NOT NULL DEFAULT 'string',
    `group`      VARCHAR(60)     NOT NULL DEFAULT 'general',
    label        VARCHAR(190)    NULL,
    is_secret    TINYINT(1)      NOT NULL DEFAULT 0,  -- secrets → jamais exposés côté public
    updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`key`),
    KEY idx_settings_group (`group`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Comptes du back-office et de l'app technicien.
CREATE TABLE users (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email          VARCHAR(190)    NOT NULL,
    password_hash  VARCHAR(255)    NOT NULL,             -- Argon2id
    first_name     VARCHAR(120)    NOT NULL,
    last_name      VARCHAR(120)    NOT NULL,
    phone          VARCHAR(40)     NULL,
    role           ENUM('admin','dispatcher','technician','accountant') NOT NULL,
    is_active      TINYINT(1)      NOT NULL DEFAULT 1,
    last_login_at  DATETIME        NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Permissions granulaires (au-delà du rôle) — assignables à un compte.
CREATE TABLE permissions (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code        VARCHAR(120)    NOT NULL,   -- ex. 'catalog.edit', 'dispatch.reassign'
    description VARCHAR(255)    NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_permissions_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_permissions (
    user_id       BIGINT UNSIGNED NOT NULL,
    permission_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, permission_id),
    CONSTRAINT fk_userperm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_userperm_perm FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catalogue de compétences (skills) requis par service / détenus par technicien.
CREATE TABLE skills (
    id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code   VARCHAR(80)     NOT NULL,   -- ex. 'auto_interior', 'sofa_leather', 'mattress'
    label  VARCHAR(160)    NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_skills_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  1. ATELIERS (LOCATIONS) & POSTES DE TRAVAIL
--     Un seul atelier actif au lancement, mais la structure supporte le multi-site.
-- =============================================================================

CREATE TABLE locations (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name           VARCHAR(160)    NOT NULL,
    slug           VARCHAR(160)    NOT NULL,
    address_line   VARCHAR(255)    NULL,
    postal_code    VARCHAR(12)     NULL,
    city           VARCHAR(120)    NULL,
    country        CHAR(2)         NOT NULL DEFAULT 'BE',
    lat            DECIMAL(10,7)   NULL,
    lng            DECIMAL(10,7)   NULL,
    phone          VARCHAR(40)     NULL,
    -- horaires d'ouverture propres à l'atelier, JSON par jour de semaine
    -- ex. {"1":[["08:00","18:00"]], "6":[["09:00","13:00"]], "0":[]}  (0=dimanche)
    opening_hours  JSON            NULL,
    is_active      TINYINT(1)      NOT NULL DEFAULT 1,
    sort_order     INT             NOT NULL DEFAULT 0,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_locations_slug (slug),
    KEY idx_locations_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Postes de travail (bays) : ressource limitante en mode atelier.
CREATE TABLE workshop_bays (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    location_id  BIGINT UNSIGNED NOT NULL,
    name         VARCHAR(120)    NOT NULL,   -- ex. 'Poste 1', 'Cabine ozone'
    -- restriction éventuelle : un poste peut n'accepter que certains types de service
    accepts_json JSON            NULL,       -- ex. ["sofa","mattress"] ; null = tout
    is_active    TINYINT(1)      NOT NULL DEFAULT 1,
    sort_order   INT             NOT NULL DEFAULT 0,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_bays_location (location_id),
    CONSTRAINT fk_bays_location FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fermetures exceptionnelles d'un atelier (jours fériés spécifiques, congés).
CREATE TABLE location_closures (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    location_id  BIGINT UNSIGNED NOT NULL,
    starts_at    DATETIME        NOT NULL,  -- UTC
    ends_at      DATETIME        NOT NULL,
    reason       VARCHAR(190)    NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_closures_location (location_id, starts_at),
    CONSTRAINT fk_closures_location FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  2. CATALOGUE & TARIFICATION
-- =============================================================================

-- Arborescence des catégories (Véhicule / Mobilier / …).
CREATE TABLE service_categories (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    parent_id    BIGINT UNSIGNED NULL,
    name         VARCHAR(160)    NOT NULL,
    slug         VARCHAR(180)    NOT NULL,      -- slug SEO
    crm_code     VARCHAR(40)     NULL,          -- code Brevo : champ DERNIER_<CODE>
    rebook_after_days INT        NULL,          -- relance N jours après la dernière prestation
    description  TEXT            NULL,
    icon         VARCHAR(120)    NULL,          -- nom d'icône SVG du set
    image_path   VARCHAR(255)    NULL,
    sort_order   INT             NOT NULL DEFAULT 0,
    is_visible   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_slug (slug),
    KEY idx_categories_parent (parent_id, sort_order),
    CONSTRAINT fk_categories_parent FOREIGN KEY (parent_id) REFERENCES service_categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Services (rattachés à une catégorie). Prix/durée de base ; les modes de
-- livraison (onsite/workshop) portent leurs propres prix/durée (voir plus bas).
CREATE TABLE services (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id         BIGINT UNSIGNED NOT NULL,
    name                VARCHAR(190)    NOT NULL,
    slug                VARCHAR(200)    NOT NULL,
    short_description   VARCHAR(255)    NULL,
    badge_label         VARCHAR(40)     NULL,   -- mise en avant ("Plus demandée"…), affiché tel quel
    description         TEXT            NULL,
    -- conseils de préparation (un par ligne), repris dans la confirmation et le rappel
    prep_tips           TEXT            NULL,
    -- 'variantless' | 'gabarit' | 'places' | 'dimension' : nature des variantes
    variant_type        ENUM('none','gabarit','places','dimension') NOT NULL DEFAULT 'none',
    base_price_cents    INT             NOT NULL DEFAULT 0,   -- prix de base (centimes)
    base_duration_min   SMALLINT UNSIGNED NOT NULL DEFAULT 60,-- durée active de base (min)
    image_path          VARCHAR(255)    NULL,
    -- photo avant/après spécifique à ce service (réassurance étape « choix du service »)
    before_after_path   VARCHAR(255)    NULL,
    booking_mode        ENUM('instant','request','hybrid') NOT NULL DEFAULT 'instant',
    kind                VARCHAR(20)     NOT NULL DEFAULT 'standard', -- 'rug' : prix selon les mesures (Tapis)
    always_invoice      TINYINT(1)      NOT NULL DEFAULT 0,          -- toujours une facture complète, jamais un ticket
    needs_utilities     TINYINT(1)      NOT NULL DEFAULT 0,          -- à domicile : le client fournit l'eau et l'électricité
    -- seuils du mode hybride (au-delà → passage en 'request')
    hybrid_max_price_cents INT          NULL,
    hybrid_max_duration_min SMALLINT UNSIGNED NULL,
    is_active           TINYINT(1)      NOT NULL DEFAULT 1,
    sort_order          INT             NOT NULL DEFAULT 0,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_services_slug (slug),
    KEY idx_services_category (category_id, sort_order),
    KEY idx_services_active (is_active),
    CONSTRAINT fk_services_category FOREIGN KEY (category_id) REFERENCES service_categories(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Compétences requises par un service (pour le filtrage des techniciens).
CREATE TABLE service_skills (
    service_id BIGINT UNSIGNED NOT NULL,
    skill_id   BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (service_id, skill_id),
    CONSTRAINT fk_serviceskill_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE,
    CONSTRAINT fk_serviceskill_skill   FOREIGN KEY (skill_id)   REFERENCES skills(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Modes d'exécution d'un service : à domicile (onsite) et/ou atelier (workshop),
-- chacun avec son prix et sa durée propres. Dimension de premier niveau.
CREATE TABLE service_delivery_modes (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    service_id          BIGINT UNSIGNED NOT NULL,
    mode                ENUM('onsite','workshop') NOT NULL,
    -- Surcharge du prix/durée de base pour ce mode. NULL = on retombe sur la base.
    price_cents         INT             NULL,
    active_duration_min SMALLINT UNSIGNED NULL,   -- travail actif du technicien
    -- Immobilisation d'un poste au-delà du travail actif (séchage) — mode atelier.
    occupancy_duration_min SMALLINT UNSIGNED NULL,
    -- Supplément déplacement propre au mode onsite (souvent 0, la zone module).
    travel_surcharge_cents INT          NOT NULL DEFAULT 0,
    is_active           TINYINT(1)      NOT NULL DEFAULT 1,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_service_mode (service_id, mode),
    CONSTRAINT fk_delivmode_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Variantes d'un service (gabarit véhicule / nombre de places / dimension matelas).
-- Portent un delta de prix et de durée par rapport à la base du service.
CREATE TABLE service_variants (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    service_id          BIGINT UNSIGNED NOT NULL,
    code                VARCHAR(80)     NOT NULL,  -- ex. 'suv', 'places_3', 'dim_160'
    label               VARCHAR(160)    NOT NULL,  -- ex. 'SUV', '3 places', '160 cm'
    description         VARCHAR(255)    NULL,      -- texte court sous la taille dans le formulaire
    image_path          VARCHAR(255)    NULL,
    -- Modificateurs appliqués sur le prix/durée du service pour cette variante.
    price_delta_cents   INT             NOT NULL DEFAULT 0,
    duration_delta_min  SMALLINT        NOT NULL DEFAULT 0,
    -- Optionnel : prix/durée absolus si la variante remplace complètement la base.
    price_override_cents    INT         NULL,
    duration_override_min   SMALLINT UNSIGNED NULL,
    is_default          TINYINT(1)      NOT NULL DEFAULT 0,
    is_active           TINYINT(1)      NOT NULL DEFAULT 1,
    sort_order          INT             NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_variant_service_code (service_id, code),
    KEY idx_variants_service (service_id, sort_order),
    CONSTRAINT fk_variants_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catalogue d'extras MUTUALISÉ : créé une seule fois, réutilisé par N services.
CREATE TABLE extras (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code                VARCHAR(80)     NOT NULL,   -- ex. 'ozone', 'ceramic', 'pet_hair'
    label               VARCHAR(190)    NOT NULL,
    description         VARCHAR(255)    NULL,
    icon                VARCHAR(120)    NULL,
    image_path          VARCHAR(255)    NULL,
    -- Prix/durée par défaut de l'extra (surchargeables par service, voir pivot).
    default_price_cents INT             NOT NULL DEFAULT 0,
    default_duration_min SMALLINT       NOT NULL DEFAULT 0,
    is_active           TINYINT(1)      NOT NULL DEFAULT 1,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_extras_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pivot service <-> extra : quel extra s'applique à quel service, avec surcharge
-- possible de prix/durée, exclusivité (radio) ou cumul (checkbox), et condition
-- éventuelle sur une variante précise.
CREATE TABLE service_extras (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    service_id          BIGINT UNSIGNED NOT NULL,
    extra_id            BIGINT UNSIGNED NOT NULL,
    -- Surcharge : NULL = on retombe sur les valeurs par défaut de l'extra.
    price_cents         INT             NULL,
    duration_min        SMALLINT        NULL,
    -- 'checkbox' = cumulable, 'radio' = exclusif au sein d'un même groupe.
    selection_type      ENUM('checkbox','radio') NOT NULL DEFAULT 'checkbox',
    exclusive_group     VARCHAR(60)     NULL,   -- pour regrouper des extras 'radio'
    -- Condition : extra visible uniquement si cette variante est choisie (ou NULL).
    requires_variant_id BIGINT UNSIGNED NULL,
    is_active           TINYINT(1)      NOT NULL DEFAULT 1,
    sort_order          INT             NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_service_extra (service_id, extra_id),
    KEY idx_serviceextras_service (service_id, sort_order),
    CONSTRAINT fk_serviceextra_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE,
    CONSTRAINT fk_serviceextra_extra   FOREIGN KEY (extra_id)   REFERENCES extras(id)   ON DELETE CASCADE,
    CONSTRAINT fk_serviceextra_variant FOREIGN KEY (requires_variant_id) REFERENCES service_variants(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Règles de tarification transverses (remises multi-prestations, majorations…).
-- Le moteur de prix (phase 3) les applique dans un ordre explicite (priority).
CREATE TABLE pricing_rules (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code          VARCHAR(80)     NOT NULL,
    label         VARCHAR(190)    NOT NULL,
    -- type de règle : remise cumul, majoration weekend/urgence, etc.
    rule_type     ENUM('multi_item_discount','surcharge','min_order','zone_modifier') NOT NULL,
    -- calcul : fixe (centimes), pourcentage (base 10000 = 100.00%), multiplicateur
    calc_type     ENUM('fixed','percent','multiplier') NOT NULL,
    calc_value    INT             NOT NULL,   -- centimes / points de base / x1000
    -- conditions d'application encodées en JSON (seuils, jours, min items…)
    conditions    JSON            NULL,
    priority      INT             NOT NULL DEFAULT 100,  -- ordre d'application croissant
    is_active     TINYINT(1)      NOT NULL DEFAULT 1,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pricing_rules_code (code),
    KEY idx_pricing_rules_active (is_active, priority)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Règles de durée (décote de cumul, buffers de setup/rangement…).
CREATE TABLE duration_rules (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code          VARCHAR(80)     NOT NULL,
    label         VARCHAR(190)    NOT NULL,
    rule_type     ENUM('setup_buffer','cumul_discount','mode_modifier') NOT NULL,
    calc_type     ENUM('fixed','percent','multiplier') NOT NULL,
    calc_value    INT             NOT NULL,   -- minutes / points de base / x1000
    conditions    JSON            NULL,
    priority      INT             NOT NULL DEFAULT 100,
    is_active     TINYINT(1)      NOT NULL DEFAULT 1,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_duration_rules_code (code),
    KEY idx_duration_rules_active (is_active, priority)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Codes promo / coupons.
CREATE TABLE coupons (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code               VARCHAR(60)     NOT NULL,
    label              VARCHAR(190)    NULL,
    discount_type      ENUM('fixed','percent') NOT NULL,
    discount_value     INT             NOT NULL,   -- centimes ou points de base
    min_order_cents    INT             NOT NULL DEFAULT 0,
    max_redemptions    INT             NULL,        -- NULL = illimité
    redeemed_count     INT             NOT NULL DEFAULT 0,
    per_customer_limit INT             NULL,
    starts_at          DATETIME        NULL,
    ends_at            DATETIME        NULL,
    is_active          TINYINT(1)      NOT NULL DEFAULT 1,
    channel            ENUM('all','admin') NOT NULL DEFAULT 'all',  -- admin = code utilisable seulement depuis l'admin
    created_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_coupons_code (code),
    KEY idx_coupons_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Code limité à certaines catégories (aucune ligne = tous les services).
CREATE TABLE coupon_categories (
    coupon_id    BIGINT UNSIGNED NOT NULL,
    category_id  BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (coupon_id, category_id),
    KEY idx_couponcat_category (category_id),
    CONSTRAINT fk_couponcat_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE CASCADE,
    CONSTRAINT fk_couponcat_category FOREIGN KEY (category_id) REFERENCES service_categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Utilisations d'un code (réservation ou commande de tapis), libérées à l'annulation.
CREATE TABLE coupon_redemptions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    coupon_id       BIGINT UNSIGNED NOT NULL,
    booking_id      BIGINT UNSIGNED NULL,
    rug_order_id    BIGINT UNSIGNED NULL,
    customer_id     BIGINT UNSIGNED NULL,
    email           VARCHAR(190)    NULL,
    discount_cents  INT             NOT NULL DEFAULT 0,
    source          ENUM('form','admin') NOT NULL DEFAULT 'form',
    forced          TINYINT(1)      NOT NULL DEFAULT 0,
    new_customer    TINYINT(1)      NOT NULL DEFAULT 0,
    user_id         BIGINT UNSIGNED NULL,
    released_at     DATETIME        NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_redemptions_coupon (coupon_id, released_at),
    KEY idx_redemptions_email (email),
    KEY idx_redemptions_booking (booking_id),
    KEY idx_redemptions_rug (rug_order_id),
    CONSTRAINT fk_redemptions_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Historisation des prix (pour ne pas fausser les commandes passées lors d'un
-- changement de tarif). Écrit à chaque modification d'un prix de service/mode.
CREATE TABLE price_history (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type   ENUM('service','service_delivery_mode','service_variant','service_extra','extra') NOT NULL,
    entity_id     BIGINT UNSIGNED NOT NULL,
    old_price_cents INT           NULL,
    new_price_cents INT           NULL,
    old_duration_min SMALLINT     NULL,
    new_duration_min SMALLINT     NULL,
    changed_by    BIGINT UNSIGNED NULL,
    changed_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_price_history_entity (entity_type, entity_id, changed_at),
    CONSTRAINT fk_pricehist_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  3. ZONES DE SERVICE
-- =============================================================================

CREATE TABLE service_zones (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name         VARCHAR(160)    NOT NULL,
    zone_type    ENUM('polygon','radius','postal_codes') NOT NULL,
    -- radius : centre + rayon ; polygon : géométrie GeoJSON en JSON.
    center_lat   DECIMAL(10,7)   NULL,
    center_lng   DECIMAL(10,7)   NULL,
    radius_km    DECIMAL(6,2)    NULL,
    polygon_json JSON            NULL,   -- GeoJSON Polygon si zone_type='polygon'
    -- comportement hors zone stricte : refus ou supplément (voir modifiers).
    is_active    TINYINT(1)      NOT NULL DEFAULT 1,
    priority     INT             NOT NULL DEFAULT 100,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_zones_active (is_active, priority)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE zone_postal_codes (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    zone_id     BIGINT UNSIGNED NOT NULL,
    postal_code VARCHAR(12)     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_zone_postal (zone_id, postal_code),
    KEY idx_zone_postal_code (postal_code),
    CONSTRAINT fk_zonepostal_zone FOREIGN KEY (zone_id) REFERENCES service_zones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Modificateurs tarifaires liés à une zone (supplément déplacement, refus…).
CREATE TABLE zone_pricing_modifiers (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    zone_id      BIGINT UNSIGNED NOT NULL,
    modifier_type ENUM('surcharge','discount','refuse') NOT NULL,
    calc_type    ENUM('fixed','percent') NULL,
    calc_value   INT             NULL,       -- centimes ou points de base
    label        VARCHAR(190)    NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_zonemod_zone (zone_id),
    CONSTRAINT fk_zonemod_zone FOREIGN KEY (zone_id) REFERENCES service_zones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  4. CLIENTS & ADRESSES
-- =============================================================================

CREATE TABLE customers (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    type           ENUM('b2c','b2b') NOT NULL DEFAULT 'b2c',
    first_name     VARCHAR(120)    NULL,
    last_name      VARCHAR(120)    NULL,
    company_name   VARCHAR(190)    NULL,
    vat_number     VARCHAR(20)     NULL,   -- TVA intracom (B2B / Peppol)
    -- Facturation (facultatif) : sinon adresse de l'intervention et e-mail du client.
    billing_address_id BIGINT UNSIGNED NULL,
    billing_email  VARCHAR(190)    NULL,
    email          VARCHAR(190)    NOT NULL,
    email_status   VARCHAR(30)     NULL,   -- retour Brevo : hard_bounce, invalid, blocked, spam
    unsubscribed_at DATETIME       NULL,   -- désinscription des communications commerciales
    past_client    TINYINT(1)      NOT NULL DEFAULT 0, -- déjà client avant la plateforme (Accountable), sans prestation ici
    phone          VARCHAR(40)     NULL,
    -- segment marketing calculé (LTV, fréquence) ou saisi.
    segment        VARCHAR(60)     NULL,
    -- anonymisation RGPD : marque le client comme effacé sans casser la compta.
    anonymized_at  DATETIME        NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_customers_email (email),
    KEY idx_customers_phone (phone),
    KEY idx_customers_type (type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE addresses (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id   BIGINT UNSIGNED NULL,
    label         VARCHAR(120)    NULL,       -- ex. 'Domicile', 'Garage'
    street        VARCHAR(255)    NOT NULL,
    number        VARCHAR(20)     NULL,
    box           VARCHAR(20)     NULL,
    postal_code   VARCHAR(12)     NOT NULL,
    city          VARCHAR(120)    NOT NULL,
    country       CHAR(2)         NOT NULL DEFAULT 'BE',
    lat           DECIMAL(10,7)   NULL,       -- géocodage
    lng           DECIMAL(10,7)   NULL,
    -- informations d'accès (mode onsite) : étage, parking, eau, électricité…
    access_notes  TEXT            NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_addresses_customer (customer_id),
    KEY idx_addresses_postal (postal_code),
    CONSTRAINT fk_addresses_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Adresse de facturation d'un client (la table addresses vient après customers).
ALTER TABLE customers ADD CONSTRAINT fk_customers_billing_address
    FOREIGN KEY (billing_address_id) REFERENCES addresses(id) ON DELETE SET NULL;

CREATE TABLE customer_notes (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id  BIGINT UNSIGNED NOT NULL,
    author_id    BIGINT UNSIGNED NULL,
    body         TEXT            NOT NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_customer_notes_customer (customer_id),
    CONSTRAINT fk_customernotes_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    CONSTRAINT fk_customernotes_author   FOREIGN KEY (author_id)   REFERENCES users(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  5. RESSOURCES : TECHNICIENS & VÉHICULES
-- =============================================================================

CREATE TABLE technicians (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id       BIGINT UNSIGNED NULL,       -- compte de connexion (app technicien)
    first_name    VARCHAR(120)    NOT NULL,
    last_name     VARCHAR(120)    NOT NULL,
    phone         VARCHAR(40)     NULL,
    email         VARCHAR(190)    NULL,
    -- point de départ par défaut (domicile ou dépôt) pour le calcul de trajet.
    home_lat      DECIMAL(10,7)   NULL,
    home_lng      DECIMAL(10,7)   NULL,
    home_postal   VARCHAR(12)     NULL,
    max_jobs_per_day SMALLINT     NOT NULL DEFAULT 6,
    weekly_hours  DECIMAL(4,2)    NOT NULL DEFAULT 37.00, -- heures prévues au contrat (pointage)
    sees_team     TINYINT(1)      NOT NULL DEFAULT 1,     -- app : voit l'agenda de l'équipe
    can_move      ENUM('none','own','team') NOT NULL DEFAULT 'team', -- app : déplace des rendez-vous
    is_active     TINYINT(1)      NOT NULL DEFAULT 1,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    -- Un compte ne pilote qu'une fiche (l'app terrain n'en résout qu'une).
    -- Plusieurs NULL restent permis : une fiche sans compte de connexion est
    -- valide, elle n'a simplement pas accès à /tech.
    UNIQUE KEY uq_technicians_user (user_id),
    KEY idx_technicians_active (is_active),
    CONSTRAINT fk_technicians_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE technician_skills (
    technician_id BIGINT UNSIGNED NOT NULL,
    skill_id      BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (technician_id, skill_id),
    CONSTRAINT fk_techskill_tech  FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE,
    CONSTRAINT fk_techskill_skill FOREIGN KEY (skill_id)      REFERENCES skills(id)      ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Zones assignées à un technicien (sous-ensemble des service_zones).
CREATE TABLE technician_zones (
    technician_id BIGINT UNSIGNED NOT NULL,
    zone_id       BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (technician_id, zone_id),
    CONSTRAINT fk_techzone_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE,
    CONSTRAINT fk_techzone_zone FOREIGN KEY (zone_id)       REFERENCES service_zones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Disponibilité récurrente : une ligne par plage hebdomadaire.
CREATE TABLE technician_availability (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    technician_id BIGINT UNSIGNED NOT NULL,
    weekday       TINYINT         NOT NULL,   -- 0=dimanche … 6=samedi
    start_time    TIME            NOT NULL,   -- heure locale Europe/Brussels
    end_time      TIME            NOT NULL,
    -- où il travaille pendant cette plage : sur la route, à l'atelier, ou
    -- l'un ou l'autre selon les réservations (migration 017).
    mode          ENUM('onsite','workshop','both') NOT NULL DEFAULT 'onsite',
    -- atelier de la plage (modes workshop et both).
    location_id   BIGINT UNSIGNED NULL,
    valid_from    DATE            NULL,
    valid_until   DATE            NULL,
    PRIMARY KEY (id),
    KEY idx_techavail_tech (technician_id, weekday),
    CONSTRAINT fk_techavail_tech     FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE,
    CONSTRAINT fk_techavail_location FOREIGN KEY (location_id)   REFERENCES locations(id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Absences / congés ponctuels (bloque la génération de créneaux).
CREATE TABLE technician_time_off (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    technician_id BIGINT UNSIGNED NOT NULL,
    starts_at     DATETIME        NOT NULL,   -- UTC
    ends_at       DATETIME        NOT NULL,
    reason        VARCHAR(190)    NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_techtimeoff_tech (technician_id, starts_at),
    CONSTRAINT fk_techtimeoff_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE vehicles (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name          VARCHAR(120)    NOT NULL,
    plate         VARCHAR(20)     NULL,
    is_active     TINYINT(1)      NOT NULL DEFAULT 1,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  6. PANIER (CART) — anonyme, à token, avec expiration
-- =============================================================================

CREATE TABLE carts (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    token         CHAR(40)        NOT NULL,   -- token anonyme (URL/localStorage)
    customer_id   BIGINT UNSIGNED NULL,
    -- coordonnées saisies dans le tunnel (relance unique si non terminé)
    email         VARCHAR(190)    NULL,
    first_name    VARCHAR(100)    NULL,
    phone         VARCHAR(40)     NULL,
    contact_captured_at DATETIME  NULL,
    reminded_at   DATETIME        NULL,
    -- adresse & mode saisis au fil du tunnel (dénormalisés le temps du panier)
    postal_code   VARCHAR(12)     NULL,
    address_id    BIGINT UNSIGNED NULL,
    coupon_id     BIGINT UNSIGNED NULL,
    utilities_at  DATETIME        NULL,       -- « Oui » à l'eau et l'électricité (véhicule à domicile)
    -- statut : actif, converti (→ booking), expiré, abandonné.
    status        ENUM('active','converted','expired','abandoned') NOT NULL DEFAULT 'active',
    expires_at    DATETIME        NOT NULL,   -- +7 jours par défaut
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_carts_token (token),
    KEY idx_carts_status (status, expires_at),
    KEY idx_carts_contact (contact_captured_at, reminded_at),
    CONSTRAINT fk_carts_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
    CONSTRAINT fk_carts_address  FOREIGN KEY (address_id)  REFERENCES addresses(id) ON DELETE SET NULL,
    CONSTRAINT fk_carts_coupon   FOREIGN KEY (coupon_id)   REFERENCES coupons(id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Une ligne de panier = un service + variante + mode + quantité, prix/durée FIGÉS.
CREATE TABLE cart_items (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cart_id            BIGINT UNSIGNED NOT NULL,
    service_id         BIGINT UNSIGNED NOT NULL,
    variant_id         BIGINT UNSIGNED NULL,
    mode               ENUM('onsite','workshop') NOT NULL,
    quantity           SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    -- Prix/durée figés au moment de l'ajout (revalidés à la soumission).
    unit_price_cents   INT             NOT NULL DEFAULT 0,
    unit_duration_min  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    -- Libellé figé pour l'affichage même si le catalogue change ensuite.
    label_snapshot     VARCHAR(255)    NULL,
    config_snapshot    JSON            NULL,   -- config lisible (gabarit, matière…)
    sort_order         INT             NOT NULL DEFAULT 0,
    created_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_cartitems_cart (cart_id),
    CONSTRAINT fk_cartitems_cart    FOREIGN KEY (cart_id)    REFERENCES carts(id)            ON DELETE CASCADE,
    CONSTRAINT fk_cartitems_service FOREIGN KEY (service_id) REFERENCES services(id)         ON DELETE RESTRICT,
    CONSTRAINT fk_cartitems_variant FOREIGN KEY (variant_id) REFERENCES service_variants(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cart_item_extras (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cart_item_id       BIGINT UNSIGNED NOT NULL,
    extra_id           BIGINT UNSIGNED NOT NULL,
    unit_price_cents   INT             NOT NULL DEFAULT 0,
    unit_duration_min  SMALLINT        NOT NULL DEFAULT 0,
    label_snapshot     VARCHAR(190)    NULL,
    PRIMARY KEY (id),
    KEY idx_cartitemextras_item (cart_item_id),
    CONSTRAINT fk_cartitemextra_item  FOREIGN KEY (cart_item_id) REFERENCES cart_items(id) ON DELETE CASCADE,
    CONSTRAINT fk_cartitemextra_extra FOREIGN KEY (extra_id)     REFERENCES extras(id)     ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  7. RÉSERVATIONS — hiérarchie à trois niveaux
--     bookings (commande) > booking_items (lignes) > jobs (interventions)
-- =============================================================================

CREATE TABLE bookings (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference          VARCHAR(20)     NOT NULL,   -- ex. 'KN-2026-000123'
    customer_id        BIGINT UNSIGNED NOT NULL,
    subscription_id    BIGINT UNSIGNED NULL,     -- passage d'un abonnement (subscriptions)
    series_id          BIGINT UNSIGNED NULL,     -- rendez-vous récurrent (booking_series)
    series_date        DATE            NULL,     -- date prévue par le rythme, avant décalage
    address_id         BIGINT UNSIGNED NULL,       -- adresse d'intervention (onsite)
    source_cart_id     BIGINT UNSIGNED NULL,
    booking_mode       ENUM('instant','request') NOT NULL DEFAULT 'instant',
    -- statut global de la commande.
    status             ENUM('draft','pending','confirmed','in_progress','completed','cancelled','no_show')
                       NOT NULL DEFAULT 'pending',
    -- statut de paiement (NullGateway au lancement → 'not_required').
    payment_status     ENUM('not_required','pending','paid','partially_paid','refunded','failed')
                       NOT NULL DEFAULT 'not_required',
    -- Totaux figés (centimes). Détail : sous-total, remises, supplément, TVA.
    subtotal_cents     INT             NOT NULL DEFAULT 0,
    discount_cents     INT             NOT NULL DEFAULT 0,   -- remises cumul + coupon
    coupon_discount_cents INT          NOT NULL DEFAULT 0,   -- dont code promo
    travel_surcharge_cents INT         NOT NULL DEFAULT 0,
    vat_cents          INT             NOT NULL DEFAULT 0,
    total_cents        INT             NOT NULL DEFAULT 0,   -- TVAC
    vat_rate_bp        INT             NOT NULL DEFAULT 2100, -- 21.00% en points de base
    coupon_id          BIGINT UNSIGNED NULL,
    -- CGV + RGPD archivés avec la commande.
    terms_version_id   BIGINT UNSIGNED NULL,
    total_duration_min INT             NOT NULL DEFAULT 0,
    -- Lien de gestion client (report/annulation) via token signé, sans compte.
    manage_token       CHAR(48)        NULL,
    -- lien « choisissez votre rendez-vous » (prestation créée dans l'admin)
    link_sent_at       DATETIME        NULL,
    link_reminded_at   DATETIME        NULL,
    notes              TEXT            NULL,
    -- origine (UTM, identifiants de clic Google/Meta, page d'arrivée), JSON
    source             TEXT            NULL,
    -- le client veut une facture complète, même sous le seuil du ticket
    bill_full          TINYINT(1)      NOT NULL DEFAULT 0,
    -- 0 : le client ne reçoit aucun message pour ce rendez-vous (sauf ticket TVA et facture)
    notify_client      TINYINT(1)      NOT NULL DEFAULT 1,
    -- véhicule à domicile : eau et électricité confirmées (vide = pas de réponse)
    utilities_at       DATETIME        NULL,
    utilities_by       VARCHAR(10)     NULL,       -- client, office, tech ; 'missing' = il en manque finalement
    created_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bookings_reference (reference),
    UNIQUE KEY uq_bookings_manage_token (manage_token),
    KEY idx_bookings_customer (customer_id),
    KEY idx_bookings_subscription (subscription_id),
    KEY idx_bookings_series (series_id, series_date),
    KEY idx_bookings_status (status, created_at),
    CONSTRAINT fk_bookings_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_bookings_address  FOREIGN KEY (address_id)  REFERENCES addresses(id) ON DELETE SET NULL,
    CONSTRAINT fk_bookings_coupon   FOREIGN KEY (coupon_id)   REFERENCES coupons(id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lignes de la commande (issues du panier), prix/durée figés.
CREATE TABLE booking_items (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id         BIGINT UNSIGNED NOT NULL,
    job_id             BIGINT UNSIGNED NULL,     -- job auquel la ligne est rattachée
    -- NULL = ligne « sur mesure » ajoutée en back-office (hors catalogue) :
    -- le libellé et le prix vivent alors dans label_snapshot/unit_price_cents.
    service_id         BIGINT UNSIGNED NULL,
    variant_id         BIGINT UNSIGNED NULL,
    mode               ENUM('onsite','workshop') NOT NULL,
    quantity           SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    unit_price_cents   INT             NOT NULL DEFAULT 0,
    unit_duration_min  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    line_total_cents   INT             NOT NULL DEFAULT 0,
    label_snapshot     VARCHAR(255)    NULL,
    config_snapshot    JSON            NULL,
    created_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_bookingitems_booking (booking_id),
    KEY idx_bookingitems_job (job_id),
    CONSTRAINT fk_bookingitems_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT fk_bookingitems_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE RESTRICT,
    CONSTRAINT fk_bookingitems_variant FOREIGN KEY (variant_id) REFERENCES service_variants(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE booking_item_extras (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_item_id  BIGINT UNSIGNED NOT NULL,
    extra_id         BIGINT UNSIGNED NOT NULL,
    unit_price_cents INT             NOT NULL DEFAULT 0,
    unit_duration_min SMALLINT       NOT NULL DEFAULT 0,
    label_snapshot   VARCHAR(190)    NULL,
    PRIMARY KEY (id),
    KEY idx_bookingitemextras_item (booking_item_id),
    CONSTRAINT fk_bookingitemextra_item  FOREIGN KEY (booking_item_id) REFERENCES booking_items(id) ON DELETE CASCADE,
    CONSTRAINT fk_bookingitemextra_extra FOREIGN KEY (extra_id)        REFERENCES extras(id)         ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jobs = interventions planifiables. Une commande peut en générer plusieurs
-- (mélange domicile/atelier, ou fractionnement d'une durée trop longue).
CREATE TABLE jobs (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id         BIGINT UNSIGNED NOT NULL,
    mode               ENUM('onsite','workshop') NOT NULL,
    location_id        BIGINT UNSIGNED NULL,    -- atelier si mode workshop
    bay_id             BIGINT UNSIGNED NULL,    -- poste réservé si mode workshop
    technician_id      BIGINT UNSIGNED NULL,    -- assigné (peut rester NULL en 'request')
    address_id         BIGINT UNSIGNED NULL,    -- adresse d'intervention si onsite
    -- Créneau planifié (UTC). Onsite : fenêtre d'arrivée. Workshop : dépôt→reprise.
    scheduled_start    DATETIME        NULL,
    scheduled_end      DATETIME        NULL,
    -- Fenêtre d'arrivée affichée au client (onsite), ex. arrival_from 09:00.
    arrival_from       DATETIME        NULL,
    arrival_to         DATETIME        NULL,
    active_duration_min  SMALLINT UNSIGNED NOT NULL DEFAULT 0,  -- travail actif
    occupancy_duration_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,-- immobilisation poste
    -- Trajet estimé depuis le job précédent (min), pour information dispatch.
    travel_in_min      SMALLINT        NULL,
    travel_out_min     SMALLINT        NULL,
    status             ENUM('unscheduled','scheduled','en_route','in_progress','completed','cancelled','no_show')
                       NOT NULL DEFAULT 'unscheduled',
    sequence_no        SMALLINT        NOT NULL DEFAULT 1,   -- ordre au sein de la commande
    -- Modification sur place par le technicien : ce qui était prévu (JSON des
    -- lignes et du total, pris à la première modification), quand et par qui.
    field_edit_before  TEXT            NULL,
    field_edited_at    DATETIME        NULL,
    field_edited_by    BIGINT UNSIGNED NULL,
    created_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_jobs_booking (booking_id),
    KEY idx_jobs_tech_start (technician_id, scheduled_start),   -- (technician_id, starts_at)
    KEY idx_jobs_status_start (status, scheduled_start),        -- (status, starts_at)
    KEY idx_jobs_bay_start (bay_id, scheduled_start),
    KEY idx_jobs_location (location_id),
    CONSTRAINT fk_jobs_booking  FOREIGN KEY (booking_id)    REFERENCES bookings(id)     ON DELETE CASCADE,
    CONSTRAINT fk_jobs_location FOREIGN KEY (location_id)   REFERENCES locations(id)    ON DELETE SET NULL,
    CONSTRAINT fk_jobs_bay      FOREIGN KEY (bay_id)        REFERENCES workshop_bays(id) ON DELETE SET NULL,
    CONSTRAINT fk_jobs_tech     FOREIGN KEY (technician_id) REFERENCES technicians(id)  ON DELETE SET NULL,
    CONSTRAINT fk_jobs_address  FOREIGN KEY (address_id)    REFERENCES addresses(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Affectations (peut couvrir co-équipiers, véhicule) — au-delà du technicien
-- principal porté par jobs.technician_id.
CREATE TABLE assignments (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    job_id        BIGINT UNSIGNED NOT NULL,
    technician_id BIGINT UNSIGNED NULL,
    vehicle_id    BIGINT UNSIGNED NULL,
    role          ENUM('lead','helper') NOT NULL DEFAULT 'lead',
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_assignments_job (job_id),
    CONSTRAINT fk_assign_job     FOREIGN KEY (job_id)        REFERENCES jobs(id)        ON DELETE CASCADE,
    CONSTRAINT fk_assign_tech    FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE SET NULL,
    CONSTRAINT fk_assign_vehicle FOREIGN KEY (vehicle_id)    REFERENCES vehicles(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Réponses au formulaire dynamique (une fois pour l'ensemble du panier/commande).
CREATE TABLE booking_answers (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id    BIGINT UNSIGNED NOT NULL,
    field_id      BIGINT UNSIGNED NULL,       -- référence form_fields (peut être NULL)
    field_key     VARCHAR(120)    NOT NULL,   -- clé stable ('water_access', 'dirt_level'…)
    value_text    TEXT            NULL,
    value_json    JSON            NULL,        -- pour choix multiples
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_bookinganswers_booking (booking_id),
    CONSTRAINT fk_bookinganswers_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE booking_status_history (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id    BIGINT UNSIGNED NOT NULL,
    job_id        BIGINT UNSIGNED NULL,
    old_status    VARCHAR(40)     NULL,
    new_status    VARCHAR(40)     NOT NULL,
    changed_by    BIGINT UNSIGNED NULL,       -- user (NULL = système/client)
    note          VARCHAR(255)    NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_statushist_booking (booking_id, created_at),
    CONSTRAINT fk_statushist_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT fk_statushist_job     FOREIGN KEY (job_id)     REFERENCES jobs(id)     ON DELETE SET NULL,
    CONSTRAINT fk_statushist_user    FOREIGN KEY (changed_by) REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satisfaction du client, notée par le technicien à la fin (migration 033).
CREATE TABLE booking_satisfaction (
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

CREATE TABLE booking_photos (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id    BIGINT UNSIGNED NOT NULL,
    job_id        BIGINT UNSIGNED NULL,
    kind          ENUM('before','after','intake') NOT NULL,
    file_path     VARCHAR(255)    NOT NULL,   -- stockage hors webroot
    uploaded_by   BIGINT UNSIGNED NULL,
    consent_given TINYINT(1)      NOT NULL DEFAULT 0,  -- consentement pour usage vitrine
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_bookingphotos_booking (booking_id),
    CONSTRAINT fk_bookingphotos_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT fk_bookingphotos_job     FOREIGN KEY (job_id)     REFERENCES jobs(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Réservation temporaire d'un créneau (hold) pendant le tunnel — anti double-résa.
-- Purge par cron au bout de ~10 min. Verrou logique complémentaire du SELECT ... FOR UPDATE.
CREATE TABLE slot_holds (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cart_id       BIGINT UNSIGNED NULL,
    technician_id BIGINT UNSIGNED NULL,
    bay_id        BIGINT UNSIGNED NULL,
    mode          ENUM('onsite','workshop') NOT NULL,
    starts_at     DATETIME        NOT NULL,   -- UTC
    ends_at       DATETIME        NOT NULL,
    expires_at    DATETIME        NOT NULL,   -- +10 min
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_holds_tech_start (technician_id, starts_at),
    KEY idx_holds_bay_start (bay_id, starts_at),
    KEY idx_holds_expiry (expires_at),
    CONSTRAINT fk_holds_cart FOREIGN KEY (cart_id)       REFERENCES carts(id)       ON DELETE CASCADE,
    CONSTRAINT fk_holds_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE,
    CONSTRAINT fk_holds_bay  FOREIGN KEY (bay_id)        REFERENCES workshop_bays(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  8. MOTEUR DE DISPONIBILITÉ — CACHES & MATRICE DE REPLI
-- =============================================================================

-- Ancien cache des temps de trajet, plus utilisé (gardé pour les bases en place).
-- Clé = hash(origin,destination,mode). TTL par défaut 30 jours.
CREATE TABLE geo_distance_cache (
    cache_key     CHAR(64)        NOT NULL,   -- hash SHA-256
    origin_lat    DECIMAL(10,7)   NULL,
    origin_lng    DECIMAL(10,7)   NULL,
    dest_lat      DECIMAL(10,7)   NULL,
    dest_lng      DECIMAL(10,7)   NULL,
    travel_mode   VARCHAR(20)     NOT NULL DEFAULT 'driving',
    duration_sec  INT             NOT NULL,
    distance_m    INT             NULL,
    provider      VARCHAR(40)     NOT NULL,   -- 'ors' | 'google' | 'postal_matrix'
    expires_at    DATETIME        NOT NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (cache_key),
    KEY idx_geocache_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Matrice de repli code postal → code postal (si l'API est indisponible).
CREATE TABLE postal_travel_matrix (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    from_postal   VARCHAR(12)     NOT NULL,
    to_postal     VARCHAR(12)     NOT NULL,
    duration_min  SMALLINT UNSIGNED NOT NULL,
    distance_km   DECIMAL(6,2)    NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_postal_pair (from_postal, to_postal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  9. FORMULAIRE DYNAMIQUE (FORM BUILDER)
-- =============================================================================

CREATE TABLE form_versions (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    version       INT             NOT NULL,
    label         VARCHAR(160)    NULL,
    is_published  TINYINT(1)      NOT NULL DEFAULT 0,
    published_at  DATETIME        NULL,
    created_by    BIGINT UNSIGNED NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_form_version (version),
    CONSTRAINT fk_formversion_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE form_fields (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    version_id    BIGINT UNSIGNED NOT NULL,
    field_key     VARCHAR(120)    NOT NULL,   -- clé stable réutilisée dans booking_answers
    label         VARCHAR(255)    NOT NULL,
    help_text     VARCHAR(255)    NULL,
    field_type    ENUM('text','textarea','number','select','radio','checkbox',
                       'cards','stepper','date','photo','address','coupon','consent') NOT NULL,
    step          SMALLINT        NOT NULL DEFAULT 1,   -- étape du tunnel
    sort_order    INT             NOT NULL DEFAULT 0,
    is_required   TINYINT(1)      NOT NULL DEFAULT 0,
    -- modificateur tarifaire/durée porté par le champ lui-même (rare).
    price_modifier_type ENUM('none','fixed','percent','multiplier') NOT NULL DEFAULT 'none',
    price_modifier_value INT      NOT NULL DEFAULT 0,
    duration_modifier_type ENUM('none','fixed','percent','multiplier') NOT NULL DEFAULT 'none',
    duration_modifier_value INT   NOT NULL DEFAULT 0,
    config_json   JSON            NULL,        -- inputmode, autocomplete, min/max…
    is_active     TINYINT(1)      NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_formfield_version_key (version_id, field_key),
    KEY idx_formfields_version (version_id, step, sort_order),
    CONSTRAINT fk_formfields_version FOREIGN KEY (version_id) REFERENCES form_versions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE form_field_options (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    field_id      BIGINT UNSIGNED NOT NULL,
    value         VARCHAR(160)    NOT NULL,
    label         VARCHAR(255)    NOT NULL,
    image_path    VARCHAR(255)    NULL,        -- pour les cartes visuelles / échelle salissure
    -- modificateur porté par l'option (ex. niveau de salissure → +durée).
    price_modifier_type ENUM('none','fixed','percent','multiplier') NOT NULL DEFAULT 'none',
    price_modifier_value INT      NOT NULL DEFAULT 0,
    duration_modifier_type ENUM('none','fixed','percent','multiplier') NOT NULL DEFAULT 'none',
    duration_modifier_value INT   NOT NULL DEFAULT 0,
    sort_order    INT             NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_formoptions_field (field_id, sort_order),
    CONSTRAINT fk_formoptions_field FOREIGN KEY (field_id) REFERENCES form_fields(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Logique conditionnelle : SI field source = valeur ALORS action sur field cible.
CREATE TABLE form_conditions (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    version_id     BIGINT UNSIGNED NOT NULL,
    source_field_id BIGINT UNSIGNED NOT NULL,
    operator       ENUM('eq','neq','in','gt','lt','filled','empty') NOT NULL DEFAULT 'eq',
    compare_value  VARCHAR(255)    NULL,
    action         ENUM('show','hide','require','optional') NOT NULL,
    target_field_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_formcond_version (version_id),
    CONSTRAINT fk_formcond_version FOREIGN KEY (version_id)      REFERENCES form_versions(id) ON DELETE CASCADE,
    CONSTRAINT fk_formcond_source  FOREIGN KEY (source_field_id) REFERENCES form_fields(id)   ON DELETE CASCADE,
    CONSTRAINT fk_formcond_target  FOREIGN KEY (target_field_id) REFERENCES form_fields(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Assignation d'un champ à des prestations spécifiques. Aucune ligne pour un
-- champ = ce champ s'applique à toutes les prestations (comportement par défaut).
CREATE TABLE form_field_services (
    field_id   BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (field_id, service_id),
    CONSTRAINT fk_ffs_field   FOREIGN KEY (field_id)   REFERENCES form_fields(id) ON DELETE CASCADE,
    CONSTRAINT fk_ffs_service FOREIGN KEY (service_id) REFERENCES services(id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  10. OPÉRATIONNEL & FINANCE
-- =============================================================================

CREATE TABLE invoices (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id      BIGINT UNSIGNED NULL,
    customer_id     BIGINT UNSIGNED NOT NULL,
    -- Numérotation séquentielle SANS TROU (obligation TVA belge).
    number          VARCHAR(30)     NULL,       -- NULL tant que c'est un brouillon ; ex. 'T2026-00042' (ticket), 'F2026-00042', 'NC2026-00001' (note de crédit)
    series          VARCHAR(4)      NOT NULL DEFAULT '',  -- T = ticket simplifié, F = facture complète, NC = note de crédit
    invoice_type    ENUM('simplified','full','credit_note') NOT NULL DEFAULT 'full',  -- particulier sans TVA < 250 € TVAC = simplifiée
    credits_invoice_id BIGINT UNSIGNED NULL,       -- note de crédit : la facture qu'elle annule
    note            VARCHAR(255)    NULL,          -- note de crédit : motif
    -- « Facturé à », figé à l'émission.
    bill_name       VARCHAR(190)    NULL,
    bill_contact    VARCHAR(190)    NULL,
    bill_vat        VARCHAR(20)     NULL,
    bill_address    VARCHAR(500)    NULL,
    bill_email      VARCHAR(190)    NULL,
    bill_company    TINYINT(1)      NOT NULL DEFAULT 0,   -- facturé à une entreprise
    bill_full       TINYINT(1)      NOT NULL DEFAULT 0,   -- facture complète demandée (même sous le seuil)
    edited_at       DATETIME        NULL,                 -- brouillon retouché à la main
    status          ENUM('draft','issued','paid','cancelled','credited') NOT NULL DEFAULT 'draft',
    issued_at       DATETIME        NULL,
    -- Gardées sur le document quand la prestation est supprimée.
    service_on      DATETIME        NULL,                 -- date de la prestation
    work_ref        VARCHAR(40)     NULL,                 -- référence de la commande
    due_at          DATETIME        NULL,
    subtotal_cents  INT             NOT NULL DEFAULT 0,
    vat_cents       INT             NOT NULL DEFAULT 0,
    total_cents     INT             NOT NULL DEFAULT 0,
    vat_rate_bp     INT             NOT NULL DEFAULT 2100,
    -- Peppol / UBL BIS 3.0 : suivi de l'export B2B.
    peppol_status   ENUM('not_applicable','pending','sent','failed') NOT NULL DEFAULT 'not_applicable',
    peppol_sent_at  DATETIME        NULL,
    -- Accountable : factures complètes (et leurs notes de crédit) transmises
    -- en PDF à l'adresse d'import ; « sur facture » envoyée au client par
    -- Accountable (Keepnew ne lui envoie rien).
    to_accountable  TINYINT(1)      NOT NULL DEFAULT 0,
    client_via_accountable TINYINT(1) NOT NULL DEFAULT 0,
    accountable_sent_at DATETIME    NULL,
    accountable_error VARCHAR(255)  NULL,
    accountable_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ubl_path        VARCHAR(255)    NULL,
    pdf_path        VARCHAR(255)    NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invoices_number (number),
    KEY idx_invoices_customer (customer_id),
    KEY idx_invoices_booking (booking_id),
    KEY idx_invoices_credits (credits_invoice_id),
    CONSTRAINT fk_invoices_credits  FOREIGN KEY (credits_invoice_id) REFERENCES invoices(id) ON DELETE SET NULL,
    CONSTRAINT fk_invoices_booking  FOREIGN KEY (booking_id)  REFERENCES bookings(id)  ON DELETE SET NULL,
    CONSTRAINT fk_invoices_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invoice_lines (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    invoice_id     BIGINT UNSIGNED NOT NULL,
    description    VARCHAR(255)    NOT NULL,
    quantity       DECIMAL(8,2)    NOT NULL DEFAULT 1,
    unit_price_cents INT           NOT NULL DEFAULT 0,
    vat_rate_bp    INT             NOT NULL DEFAULT 2100,
    line_total_cents INT           NOT NULL DEFAULT 0,    -- HTVA
    sort_order     INT             NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_invoicelines_invoice (invoice_id),
    CONSTRAINT fk_invoicelines_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Paiements : table présente dès le lancement (NullGateway), prête pour Mollie/Stripe.
CREATE TABLE payments (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id     BIGINT UNSIGNED NULL,
    invoice_id     BIGINT UNSIGNED NULL,
    gateway        VARCHAR(40)     NOT NULL DEFAULT 'null',  -- 'null'|'mollie'|'stripe'
    external_ref   VARCHAR(120)    NULL,
    method         VARCHAR(40)     NULL,       -- 'bancontact','card','cash','transfer'
    amount_cents   INT             NOT NULL DEFAULT 0,
    currency       CHAR(3)         NOT NULL DEFAULT 'EUR',
    status         ENUM('pending','authorized','paid','failed','refunded','cancelled') NOT NULL DEFAULT 'pending',
    paid_at        DATETIME        NULL,
    -- Encaissement sur place par le technicien (app technicien).
    collected_by   BIGINT UNSIGNED NULL,
    -- Cash : l'ouvrier qui a l'argent (NULL = caisse du bureau).
    cash_technician_id BIGINT UNSIGNED NULL,
    payload_json   JSON            NULL,        -- réponse brute passerelle
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_payments_booking (booking_id),
    KEY idx_payments_status (status),
    KEY idx_payments_cash (method, status, paid_at),
    CONSTRAINT fk_payments_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL,
    CONSTRAINT fk_payments_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE SET NULL,
    CONSTRAINT fk_payments_user    FOREIGN KEY (collected_by) REFERENCES users(id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pointage CP 121 : horodatage début/fin non modifiable sans trace d'audit.
CREATE TABLE time_entries (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    technician_id  BIGINT UNSIGNED NOT NULL,
    job_id         BIGINT UNSIGNED NULL,
    entry_type     ENUM('start','stop','pause','resume') NOT NULL,
    occurred_at    DATETIME        NOT NULL,    -- UTC, horodatage réel
    lat            DECIMAL(10,7)   NULL,        -- géolocalisation du pointage
    lng            DECIMAL(10,7)   NULL,
    -- immuabilité : toute correction crée une nouvelle ligne + entrée audit_log.
    is_corrected   TINYINT(1)      NOT NULL DEFAULT 0,
    corrects_id    BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_timeentries_tech (technician_id, occurred_at),
    KEY idx_timeentries_job (job_id),
    CONSTRAINT fk_timeentries_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE RESTRICT,
    CONSTRAINT fk_timeentries_job  FOREIGN KEY (job_id)        REFERENCES jobs(id)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Note : les indemnités de mobilité CP 121 ne sont plus calculées par cette
-- application (table `mobility_allowances` retirée). Les heures pointées
-- (`time_entries`) restent la source de vérité côté application.

-- =============================================================================
--  11. NOTIFICATIONS (moteur d'événements configurable)
-- =============================================================================

CREATE TABLE notification_events (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_key      VARCHAR(80)     NOT NULL,   -- booking_created, reminder_48h…
    label          VARCHAR(190)    NOT NULL,
    is_active      TINYINT(1)      NOT NULL DEFAULT 1,
    updated_at     DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notifevent_key (event_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notification_templates (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id       BIGINT UNSIGNED NOT NULL,
    channel        ENUM('email','sms') NOT NULL,
    -- délai relatif à l'événement en minutes (ex. -2880 = 48h avant le RDV).
    offset_minutes INT             NOT NULL DEFAULT 0,
    send_time      TIME            NULL,       -- heure fixe d'un rappel (« la veille à 18:00 »)
    subject        VARCHAR(255)    NULL,       -- email uniquement
    headline       VARCHAR(190)    NULL,       -- titre de l'e-mail (gabarit commun)
    preheader      VARCHAR(190)    NULL,       -- aperçu affiché après l'objet
    body           TEXT            NOT NULL,   -- variables {{...}}
    brevo_template_id INT UNSIGNED NULL,       -- modèle conçu dans Brevo (facultatif)
    is_active      TINYINT(1)      NOT NULL DEFAULT 1,
    updated_at     DATETIME        NULL,
    PRIMARY KEY (id),
    KEY idx_notiftpl_event (event_id),
    CONSTRAINT fk_notiftpl_event FOREIGN KEY (event_id) REFERENCES notification_events(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Historique des messages (20 dernières versions + texte d'origine).
CREATE TABLE notification_template_versions (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    template_id    BIGINT UNSIGNED NOT NULL,
    subject        VARCHAR(255)    NULL,
    headline       VARCHAR(190)    NULL,
    preheader      VARCHAR(190)    NULL,
    body           TEXT            NOT NULL,
    offset_minutes INT             NOT NULL DEFAULT 0,
    send_time      TIME            NULL,
    is_active      TINYINT(1)      NOT NULL DEFAULT 1,
    is_original    TINYINT(1)      NOT NULL DEFAULT 0,
    note           VARCHAR(190)    NULL,
    user_id        BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL,
    PRIMARY KEY (id),
    KEY idx_ntv_template (template_id, created_at),
    CONSTRAINT fk_ntv_template FOREIGN KEY (template_id) REFERENCES notification_templates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications_log (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id     BIGINT UNSIGNED NULL,
    cart_id        BIGINT UNSIGNED NULL,       -- relance de panier (sans réservation)
    followup_id    BIGINT UNSIGNED NULL,       -- relance (customer_followups)
    subscription_id BIGINT UNSIGNED NULL,      -- message d'un abonnement
    series_id      BIGINT UNSIGNED NULL,       -- message d'une série de rendez-vous
    request_id     BIGINT UNSIGNED NULL,       -- message d'une demande / d'un devis
    rug_order_id   BIGINT UNSIGNED NULL,       -- message d'une demande tapis
    customer_id    BIGINT UNSIGNED NULL,       -- message adressé au client (bienvenue), sans réservation
    event_key      VARCHAR(80)     NOT NULL,
    template_id    BIGINT UNSIGNED NULL,       -- modèle qui a produit l'envoi
    channel        ENUM('email','sms') NOT NULL,
    recipient      VARCHAR(190)    NOT NULL,
    status         ENUM('queued','sent','failed','skipped') NOT NULL DEFAULT 'queued',
    delivery_status VARCHAR(30)    NULL,       -- retour Brevo : délivré, ouvert, rebond…
    delivery_at    DATETIME        NULL,
    provider_ref   VARCHAR(120)    NULL,
    error          VARCHAR(255)    NULL,
    scheduled_at   DATETIME        NULL,
    anchor_at      DATETIME        NULL,       -- rappel : horaire du RDV pour lequel il a été calculé
    sent_at        DATETIME        NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notiflog_booking (booking_id),
    KEY idx_notiflog_subscription (subscription_id),
    KEY idx_notiflog_series (series_id),
    KEY idx_notiflog_request (request_id),
    KEY idx_notiflog_rug (rug_order_id),
    KEY idx_notiflog_customer (customer_id),
    KEY idx_notiflog_booking_event (booking_id, event_key),
    KEY idx_notiflog_status (status, scheduled_at),
    KEY idx_notiflog_provider (provider_ref),
    CONSTRAINT fk_notiflog_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- E-mail de bienvenue sur la nouvelle plateforme (Réglages → Lancement) : une
-- ligne par client, personne ne le reçoit deux fois.
CREATE TABLE launch_recipients (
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

-- File d'envoi vers Brevo (contacts, événements) : une réservation ne dépend
-- jamais de la disponibilité de Brevo ; le cron envoie et réessaie.
CREATE TABLE brevo_sync_queue (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind            ENUM('contact','event','delete') NOT NULL,
    customer_id     BIGINT UNSIGNED NULL,
    email           VARCHAR(190)    NOT NULL,
    event_name      VARCHAR(80)     NULL,
    payload         JSON            NULL,
    status          ENUM('queued','done','failed') NOT NULL DEFAULT 'queued',
    attempts        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_error      VARCHAR(255)    NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    done_at         DATETIME        NULL,
    PRIMARY KEY (id),
    KEY idx_brevoq_due (status, next_attempt_at),
    KEY idx_brevoq_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Relances déjà signalées à Brevo : une par client, catégorie et prestation.
CREATE TABLE brevo_rebook_signals (
    customer_id     BIGINT UNSIGNED NOT NULL,
    category_id     BIGINT UNSIGNED NOT NULL,
    last_service_on DATE            NOT NULL,
    signaled_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customer_id, category_id, last_service_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  12. RGPD, CGV & AUDIT
-- =============================================================================

-- Versions des conditions générales (CGV) — archivées avec chaque commande.
CREATE TABLE terms_versions (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    version       VARCHAR(20)     NOT NULL,
    body          MEDIUMTEXT      NOT NULL,
    published_at  DATETIME        NULL,
    is_current    TINYINT(1)      NOT NULL DEFAULT 0,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_terms_version (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Consentements RGPD : explicites, horodatés et versionnés.
CREATE TABLE consents (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id   BIGINT UNSIGNED NULL,
    booking_id    BIGINT UNSIGNED NULL,
    consent_type  VARCHAR(80)     NOT NULL,   -- 'privacy','terms','marketing','photos'
    policy_version VARCHAR(20)    NULL,
    granted       TINYINT(1)      NOT NULL DEFAULT 1,
    ip_address    VARBINARY(16)   NULL,       -- INET6_ATON
    user_agent    VARCHAR(255)    NULL,
    granted_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_consents_customer (customer_id),
    KEY idx_consents_booking (booking_id),
    CONSTRAINT fk_consents_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
    CONSTRAINT fk_consents_booking  FOREIGN KEY (booking_id)  REFERENCES bookings(id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Journal d'audit : toute action admin sensible + corrections de pointage.
CREATE TABLE audit_log (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id       BIGINT UNSIGNED NULL,
    action        VARCHAR(120)    NOT NULL,   -- ex. 'booking.cancel', 'time_entry.correct'
    entity_type   VARCHAR(80)     NULL,
    entity_id     BIGINT UNSIGNED NULL,
    old_values    JSON            NULL,
    new_values    JSON            NULL,
    ip_address    VARBINARY(16)   NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_user (user_id, created_at),
    KEY idx_audit_entity (entity_type, entity_id),
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sécurité : limitation de débit (login, formulaire public, endpoint dispo).
CREATE TABLE rate_limits (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket        VARCHAR(120)    NOT NULL,   -- ex. 'login:ip:1.2.3.4', 'availability:ip'
    hits          INT             NOT NULL DEFAULT 0,
    window_start  DATETIME        NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ratelimit_bucket_window (bucket, window_start),
    KEY idx_ratelimit_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- Adresses belges (BeST Address) : voir database/migrations/010_adresses_best.sql

CREATE TABLE geo_localities (
    postal_code    CHAR(4)        NOT NULL,
    name           VARCHAR(80)    NOT NULL,
    municipality   VARCHAR(80)    NOT NULL,
    address_count  INT UNSIGNED   NOT NULL DEFAULT 0,
    PRIMARY KEY (postal_code, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE geo_streets (
    id             INT UNSIGNED   NOT NULL AUTO_INCREMENT,
    postal_code    CHAR(4)        NOT NULL,
    name           VARCHAR(120)   NOT NULL,
    locality       VARCHAR(80)    NOT NULL,
    address_count  INT UNSIGNED   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_geo_street (postal_code, name),
    KEY idx_geo_street_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  FIN DU SCHÉMA
-- =============================================================================

-- Liens courts (SMS) et relances clients (migration 020).
CREATE TABLE short_links (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code         VARCHAR(12)     NOT NULL,
    -- manage : gérer / choisir la date ; rebook : reprendre le même rendez-vous ;
    -- unsubscribe : ne plus recevoir les relances.
    kind         VARCHAR(20)     NOT NULL,
    booking_id   BIGINT UNSIGNED NULL,
    customer_id  BIGINT UNSIGNED NULL,
    ref_id       BIGINT UNSIGNED NULL,       -- devis (quote) ou demande tapis (rug)
    coupon_code  VARCHAR(60)     NULL,
    hits         INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_shortlinks_code (code),
    KEY idx_shortlinks_booking (booking_id, kind),
    KEY idx_shortlinks_customer (customer_id, kind),
    KEY idx_shortlinks_ref (kind, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Relances déjà faites (une seule par client, catégorie et dernière prestation).
CREATE TABLE customer_followups (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id     BIGINT UNSIGNED NOT NULL,
    kind            VARCHAR(20)     NOT NULL,          -- maintenance | winback
    category_id     BIGINT UNSIGNED NOT NULL DEFAULT 0, -- 0 pour winback
    last_service_on DATE            NOT NULL,
    booking_id      BIGINT UNSIGNED NULL,               -- dernière commande
    catchup         TINYINT(1)      NOT NULL DEFAULT 0, -- relance envoyée depuis la page Lancement
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_followups (customer_id, kind, category_id, last_service_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Abonnements de nettoyage auto prépayés (migration 021).
CREATE TABLE subscriptions (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id       BIGINT UNSIGNED NOT NULL,
    address_id        BIGINT UNSIGNED NULL,
    service_id        BIGINT UNSIGNED NOT NULL,
    variant_id        BIGINT UNSIGNED NULL,
    label             VARCHAR(190)    NOT NULL,              -- « Nettoyage complet auto »
    -- new : vendu ici (brouillon de facture) ; reprise : en cours dans l'ancien outil.
    kind              ENUM('new','reprise') NOT NULL DEFAULT 'new',
    total_cleanings   SMALLINT UNSIGNED NOT NULL,            -- 1 voiture = 1 nettoyage
    price_cents       INT UNSIGNED    NOT NULL DEFAULT 0,    -- prix total TVAC
    start_date        DATE            NOT NULL,
    limit_date        DATE            NULL,                  -- facultative
    status            ENUM('active','finished','cancelled') NOT NULL DEFAULT 'active',
    manage_token      CHAR(48)        NOT NULL,
    invoice_id        BIGINT UNSIGNED NULL,
    -- Rythme des passages : weekly, biweekly, monthly_nth (2ᵉ mercredi), monthly_day (le 12).
    -- Autres rythmes : w3 (3 semaines), m2 (2 mois, même jour), m2_day (2 mois, même date).
    rhythm            VARCHAR(20)     NULL,
    anchor_date       DATE            NULL,                  -- date dont part le rythme, si les passages ont été modifiés ensemble
    cars_per_passage  TINYINT UNSIGNED NOT NULL DEFAULT 1,
    arrival_from      TIME            NULL,                  -- heure locale
    arrival_to        TIME            NULL,
    technician_id     BIGINT UNSIGNED NULL,
    notify_client     TINYINT(1)      NOT NULL DEFAULT 1,    -- 0 : aucun message au client
    utilities_at      DATETIME        NULL,                  -- eau et électricité confirmées pour tous les passages
    note              TEXT            NULL,
    low_notified_at   DATETIME        NULL,
    ended_notified_at DATETIME        NULL,
    renewal_requested_at DATETIME     NULL,
    renewed_to_id     BIGINT UNSIGNED NULL,
    created_by        BIGINT UNSIGNED NULL,
    created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_subscriptions_token (manage_token),
    KEY idx_subscriptions_customer (customer_id),
    KEY idx_subscriptions_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE subscription_ledger (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    subscription_id  BIGINT UNSIGNED NOT NULL,
    booking_id       BIGINT UNSIGNED NULL,
    delta            SMALLINT        NOT NULL,               -- +24 achat, −2 passage…
    -- purchase | reprise | passage | adjustment
    kind             VARCHAR(20)     NOT NULL,
    note             VARCHAR(255)    NULL,
    created_by       BIGINT UNSIGNED NULL,
    created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_subledger_subscription (subscription_id),
    KEY idx_subledger_booking (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pointage de la journée des techniciens (migration 022). Immuable : une
-- correction ajoute une ligne qui remplace l'originale (replaces_id).
CREATE TABLE work_day_events (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    technician_id  BIGINT UNSIGNED NOT NULL,
    work_date      DATE            NOT NULL,
    event_type     ENUM('day_start','pause_start','pause_end','day_end') NOT NULL,
    occurred_at    DATETIME        NOT NULL,
    source         ENUM('tech','auto','admin') NOT NULL DEFAULT 'tech',
    replaces_id    BIGINT UNSIGNED NULL,
    is_void        TINYINT(1)      NOT NULL DEFAULT 0,
    reason         VARCHAR(255)    NULL,
    created_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_workday_tech_date (technician_id, work_date),
    KEY idx_workday_replaces (replaces_id),
    CONSTRAINT fk_workday_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Demandes (devis du site) et Tapis (migration 023).
CREATE TABLE requests (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    -- quote : devis à faire · terrace : prix du simulateur, date à fixer · callback : être rappelé · message : formulaire de contact
    kind            ENUM('quote','terrace','callback','message') NOT NULL DEFAULT 'quote',
    service_id      BIGINT UNSIGNED NULL,
    customer_id     BIGINT UNSIGNED NOT NULL,
    address_id      BIGINT UNSIGNED NULL,
    city            VARCHAR(120)    NULL,       -- commune donnée sans adresse complète
    title           VARCHAR(190)    NOT NULL,   -- « Camping-car 7 m · extérieur + toit »
    status          ENUM('new','quote_sent','accepted','to_schedule','scheduled','refused','no_answer','closed','handled','archived') NOT NULL DEFAULT 'new',
    message         TEXT            NULL,
    details         TEXT            NULL,       -- JSON : [[libellé, valeur], …]
    estimate_cents  INT             NULL,       -- prix du simulateur (terrasse)
    pricing         TEXT            NULL,       -- chiffrage du site (calculateur flotte, JSON)
    source          VARCHAR(20)     NOT NULL DEFAULT 'site',   -- site | phone
    source_page     VARCHAR(255)    NULL,
    booking_id      BIGINT UNSIGNED NULL,
    preferred_days  VARCHAR(255)    NULL,       -- préférence donnée après acceptation
    internal_note   TEXT            NULL,
    last_reply      TEXT            NULL,       -- dernière réponse envoyée (message)
    closed_reason   VARCHAR(255)    NULL,
    created_by      BIGINT UNSIGNED NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_requests_status (status, created_at),
    KEY idx_requests_customer (customer_id),
    KEY idx_requests_booking (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE request_photos (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id  BIGINT UNSIGNED NOT NULL,
    path        VARCHAR(255)    NOT NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_reqphotos_request (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE request_events (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id  BIGINT UNSIGNED NOT NULL,
    kind        VARCHAR(40)     NOT NULL,
    note        VARCHAR(500)    NULL,
    created_by  BIGINT UNSIGNED NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_reqevents_request (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE quotes (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id       BIGINT UNSIGNED NOT NULL,
    number           VARCHAR(40)     NULL,       -- donné à l'envoi : DEV / 2027 / 00001
    year             SMALLINT UNSIGNED NULL,
    seq              INT UNSIGNED    NULL,
    status           ENUM('draft','sent','accepted','refused','expired') NOT NULL DEFAULT 'draft',
    valid_until      DATE            NULL,
    duration_min     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    prices_ht        TINYINT(1)      NOT NULL DEFAULT 0,   -- 1 : prix des lignes en HTVA (pros)
    options          TEXT            NULL,                 -- formules au choix (JSON)
    note             TEXT            NULL,       -- mot pour le client (e-mail et PDF)
    subtotal_cents   INT             NOT NULL DEFAULT 0,   -- HTVA
    vat_cents        INT             NOT NULL DEFAULT 0,
    total_cents      INT             NOT NULL DEFAULT 0,   -- TVAC
    token            CHAR(48)        NOT NULL,
    sent_at          DATETIME        NULL,
    reminded1_at     DATETIME        NULL,
    reminded2_at     DATETIME        NULL,
    viewed_at        DATETIME        NULL,
    views            INT UNSIGNED    NOT NULL DEFAULT 0,
    accepted_at      DATETIME        NULL,
    accepted_ip      VARCHAR(45)     NULL,
    accepted_option  TINYINT UNSIGNED NULL,                -- formule choisie par le client
    refused_at       DATETIME        NULL,
    refuse_reason    VARCHAR(500)    NULL,
    question         TEXT            NULL,
    question_at      DATETIME        NULL,
    created_by       BIGINT UNSIGNED NULL,
    created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_quotes_token (token),
    UNIQUE KEY uq_quotes_number (number),
    KEY idx_quotes_request (request_id),
    KEY idx_quotes_status (status, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE quote_lines (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    quote_id         BIGINT UNSIGNED NOT NULL,
    position         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    option_no        TINYINT UNSIGNED NULL DEFAULT NULL,   -- NULL : ligne commune ; 1 / 2 : formule au choix
    label            VARCHAR(255)    NOT NULL,
    quantity         DECIMAL(8,2)    NOT NULL DEFAULT 1,
    unit_price_cents INT             NOT NULL DEFAULT 0,   -- TVAC (HTVA si quotes.prices_ht)
    vat_rate         DECIMAL(4,2)    NOT NULL DEFAULT 21.00,
    total_cents      INT             NOT NULL DEFAULT 0,   -- TVAC
    PRIMARY KEY (id),
    KEY idx_quotelines_quote (quote_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rug_orders (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id       BIGINT UNSIGNED NOT NULL,
    address_id        BIGINT UNSIGNED NULL,
    mode              ENUM('home','atelier') NOT NULL DEFAULT 'home',
    status            ENUM('open','returned','cancelled') NOT NULL DEFAULT 'open',
    -- Dépôt et retrait à l'atelier (mode atelier) : date et plage locales.
    dropoff_on        DATE            NULL,
    dropoff_from      TIME            NULL,
    dropoff_to        TIME            NULL,
    return_on         DATE            NULL,
    return_from       TIME            NULL,
    return_to         TIME            NULL,
    announced_cents   INT             NOT NULL DEFAULT 0,   -- prix annoncé à la demande
    total_cents       INT             NOT NULL DEFAULT 0,   -- prix actuel (après mesure)
    discount_cents    INT             NOT NULL DEFAULT 0,   -- remise atelier
    multi_bp          INT             NOT NULL DEFAULT 0,   -- remise prestations suivantes (points de base)
    multi_skip_first  TINYINT(1)      NOT NULL DEFAULT 1,   -- 0 : tous les tapis remisés (une autre prestation passe en 1er)
    multi_discount_cents INT          NOT NULL DEFAULT 0,
    coupon_id         BIGINT UNSIGNED NULL,
    coupon_type       ENUM('fixed','percent') NULL,
    coupon_value      INT             NOT NULL DEFAULT 0,
    coupon_discount_cents INT         NOT NULL DEFAULT 0,
    fee_cents         INT             NOT NULL DEFAULT 0,   -- frais d'absence facturés
    -- Client absent : pending (à décider), billed (ajouté), waived (pas facturé)
    absent_status     ENUM('pending','billed','waived') NULL,
    absent_at         DATETIME        NULL,
    not_taken_reason  VARCHAR(120)    NULL,     -- « Pas emporté » pendant le rendez-vous
    not_taken_at      DATETIME        NULL,
    notes             TEXT            NULL,
    source            VARCHAR(20)     NOT NULL DEFAULT 'site',
    source_page       VARCHAR(255)    NULL,
    manage_token      CHAR(48)        NOT NULL,
    ready_notified_at DATETIME        NULL,
    return_reminded_at DATETIME       NULL,
    booking_id        BIGINT UNSIGNED NULL,     -- créée au paiement (ticket ou facture)
    visit_booking_id  BIGINT UNSIGNED NULL,     -- rendez-vous à domicile où le technicien les emporte
    returned_at       DATETIME        NULL,
    created_by        BIGINT UNSIGNED NULL,
    created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rugorders_token (manage_token),
    KEY idx_rugorders_customer (customer_id),
    KEY idx_rugorders_status (status),
    KEY idx_rugorders_visit (visit_booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rugs (
    id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id             BIGINT UNSIGNED NOT NULL,
    number               VARCHAR(16)     NULL,      -- T-26-0419, donné à la collecte
    position             SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    announced_length_cm  SMALLINT UNSIGNED NULL,
    announced_width_cm   SMALLINT UNSIGNED NULL,
    length_cm            SMALLINT UNSIGNED NULL,    -- mesuré
    width_cm             SMALLINT UNSIGNED NULL,
    material             VARCHAR(60)     NULL,
    defects              VARCHAR(500)    NULL,
    client_note          VARCHAR(500)    NULL,
    announced_cents      INT             NOT NULL DEFAULT 0,
    price_cents          INT             NOT NULL DEFAULT 0,
    status               ENUM('to_collect','taken','atelier','partner','control','ready','returned','cancelled') NOT NULL DEFAULT 'to_collect',
    lot_id               BIGINT UNSIGNED NULL,
    anomaly              VARCHAR(500)    NULL,      -- bloque le retour tant qu'elle est ouverte
    collected_at         DATETIME        NULL,
    taken_at             DATETIME        NULL,      -- emporté pendant un rendez-vous
    taken_by             BIGINT UNSIGNED NULL,      -- technicien
    returned_at          DATETIME        NULL,
    created_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rugs_number (number),
    KEY idx_rugs_order (order_id),
    KEY idx_rugs_status (status),
    KEY idx_rugs_lot (lot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rug_photos (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rug_id      BIGINT UNSIGNED NOT NULL,
    stage       ENUM('pickup','control','return','other') NOT NULL DEFAULT 'pickup',
    path        VARCHAR(255)    NOT NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rugphotos_rug (rug_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rug_events (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id       BIGINT UNSIGNED NOT NULL,
    rug_id         BIGINT UNSIGNED NULL,
    kind           VARCHAR(40)     NOT NULL,
    note           VARCHAR(500)    NULL,
    user_id        BIGINT UNSIGNED NULL,
    technician_id  BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rugevents_order (order_id),
    KEY idx_rugevents_rug (rug_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rug_tours (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tour_date      DATE            NOT NULL,
    window_from    TIME            NOT NULL,    -- heure locale
    window_to      TIME            NOT NULL,
    technician_id  BIGINT UNSIGNED NULL,
    -- open : réservable en ligne · closed : fermée (pas de réservation) ·
    -- validated : SMS envoyés, visible dans l'app · done : terminée
    status         ENUM('open','closed','validated','done') NOT NULL DEFAULT 'open',
    is_extra       TINYINT(1)      NOT NULL DEFAULT 0,   -- tournée exceptionnelle
    validated_at   DATETIME        NULL,
    validated_by   BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rugtours_slot (tour_date, window_from),
    KEY idx_rugtours_tech (technician_id, tour_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rug_tour_stops (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tour_id      BIGINT UNSIGNED NOT NULL,
    order_id     BIGINT UNSIGNED NOT NULL,
    kind         ENUM('pickup','return') NOT NULL,
    position     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    eta          TIME            NULL,          -- heure d'arrivée calculée
    notified_slot VARCHAR(5)     NULL,          -- demi-heure envoyée par SMS (« 09:30 »)
    notified_at  DATETIME        NULL,
    status       ENUM('planned','done','absent','cancelled') NOT NULL DEFAULT 'planned',
    done_at      DATETIME        NULL,
    payment_method VARCHAR(20)   NULL,
    amount_cents INT             NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rugstops_tour (tour_id, position),
    KEY idx_rugstops_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rug_lots (
    id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    departure_date         DATE            NOT NULL,
    expected_return        DATE            NULL,
    status                 ENUM('at_partner','returned') NOT NULL DEFAULT 'at_partner',
    partner_invoice_cents  INT             NULL,     -- facture réelle (HTVA)
    note                   VARCHAR(500)    NULL,
    returned_at            DATETIME        NULL,
    created_by             BIGINT UNSIGNED NULL,
    created_at             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ruglots_date (departure_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Suivi du cash : tout ce qui n'est pas un paiement de client (Finances → Cash).
CREATE TABLE cash_movements (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    moved_on       DATE            NOT NULL,
    kind           ENUM('opening','float','handover','bank','expense','correction') NOT NULL,
    technician_id  BIGINT UNSIGNED NULL,                  -- NULL = caisse du bureau
    amount_cents   INT             NOT NULL DEFAULT 0,    -- signé pour opening, float et correction
    float_cents    INT             NOT NULL DEFAULT 0,    -- changement du fond de base
    note           VARCHAR(255)    NULL,
    receipt_path   VARCHAR(255)    NULL,                  -- photo du justificatif (hors webroot)
    created_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_at   DATETIME        NULL,
    cancelled_by   BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_cash_date (moved_on),
    KEY idx_cash_tech (technician_id, moved_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rendez-vous récurrents (hors abonnement) : le rythme et la commande type.
CREATE TABLE booking_series (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id    BIGINT UNSIGNED NOT NULL,
    label          VARCHAR(255)    NOT NULL DEFAULT '',   -- « Voiture, intérieur »
    every_n        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    every_unit     ENUM('week','month') NOT NULL DEFAULT 'month',
    month_mode     ENUM('nth','day') NOT NULL DEFAULT 'nth', -- 2ᵉ mardi / le 12
    anchor_date    DATE            NOT NULL,              -- date dont part le rythme
    arrival_time   TIME            NOT NULL,              -- heure belge
    technician_id  BIGINT UNSIGNED NULL,                  -- technicien habituel
    notify_client  TINYINT(1)      NOT NULL DEFAULT 1,    -- 0 : aucun message au client
    end_mode       ENUM('count','date','endless') NOT NULL DEFAULT 'count',
    end_date       DATE            NULL,
    dates_until    DATE            NULL,                  -- dernière date déjà créée (même supprimée depuis)
    status         ENUM('active','cancelled') NOT NULL DEFAULT 'active',
    template       MEDIUMTEXT      NOT NULL,              -- commande type (JSON)
    utilities_at   DATETIME        NULL,                  -- eau et électricité confirmées pour toute la série
    closed_at      DATETIME        NULL,                  -- « ne pas prolonger »
    created_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_series_customer (customer_id),
    KEY idx_series_status (status, end_mode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- « Rester connecté » : une ligne par appareil
CREATE TABLE user_logins (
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

-- Notifications sur le téléphone (équipe et bureau) : appareils, choix de
-- chacun, file d'envoi, dernier état connu des rendez-vous à venir.
CREATE TABLE push_devices (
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

CREATE TABLE push_settings (
    user_id        BIGINT UNSIGNED NOT NULL,
    muted          VARCHAR(255)    NOT NULL DEFAULT '',   -- familles coupées, séparées par des virgules
    quiet          TINYINT(1)      NOT NULL DEFAULT 1,    -- rien entre 21 h et 7 h
    PRIMARY KEY (user_id),
    CONSTRAINT fk_push_settings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE push_queue (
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

-- Recettes du jour : les jours déjà recopiés dans le journal d'Accountable
CREATE TABLE receipt_days (
    day           DATE            NOT NULL,               -- jour belge
    kind          ENUM('sales','none','closed') NOT NULL, -- recettes, aucune vente, magasin fermé
    amount_cents  INT             NOT NULL DEFAULT 0,     -- TVAC, tel que recopié dans Accountable
    tickets       TEXT            NULL,                   -- JSON {"T2027-00031": 11000} : ce qui composait le montant
    reported_at   DATETIME        NOT NULL,               -- UTC
    reported_by   BIGINT UNSIGNED NULL,
    corrected_at  DATETIME        NULL,                   -- UTC : montant changé aussi dans Accountable
    PRIMARY KEY (day),
    KEY idx_receipt_days_reported (reported_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- La cloche : ce qui est arrivé à chacun, vu ou pas (30 jours)
CREATE TABLE user_news (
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

CREATE TABLE push_job_state (
    job_id           BIGINT UNSIGNED NOT NULL,
    technician_id    BIGINT UNSIGNED NOT NULL,
    scheduled_start  DATETIME        NOT NULL,
    PRIMARY KEY (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Doublons laissés séparés : ces deux fiches partagent un contact, mais ne sont
-- pas à fusionner (migration 040).
CREATE TABLE customer_distinct (
    customer_a_id  BIGINT UNSIGNED NOT NULL,              -- toujours le plus petit des deux
    customer_b_id  BIGINT UNSIGNED NOT NULL,
    created_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customer_a_id, customer_b_id),
    KEY idx_distinct_b (customer_b_id),
    CONSTRAINT fk_distinct_a FOREIGN KEY (customer_a_id) REFERENCES customers(id) ON DELETE CASCADE,
    CONSTRAINT fk_distinct_b FOREIGN KEY (customer_b_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trajets du mois, indemnités de mobilité CP 121 (migration 042).
CREATE TABLE travel_rates (
    valid_from     DATE            NOT NULL,              -- toujours le 1er d'un mois
    driver_rate    DECIMAL(6,4)    NOT NULL,              -- € par km, domicile <-> chantier, au volant
    passenger_rate DECIMAL(6,4)    NOT NULL,              -- idem, comme passager
    between_rate   DECIMAL(6,4)    NOT NULL,              -- € par km, d'un chantier à l'autre
    between_min    DECIMAL(6,2)    NOT NULL,              -- minimum par trajet de plus de 1 km
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE technician_homes (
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

CREATE TABLE technician_travel (
    technician_id  BIGINT UNSIGNED NOT NULL,
    valid_from     DATE            NOT NULL,              -- toujours le 1er d'un mois
    is_paid        TINYINT(1)      NOT NULL DEFAULT 1,
    role           ENUM('driver','passenger') NOT NULL DEFAULT 'driver',
    PRIMARY KEY (technician_id, valid_from),
    CONSTRAINT fk_technician_travel_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE travel_fixes (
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

CREATE TABLE travel_distances (
    pair_key       CHAR(64)        NOT NULL,              -- empreinte des deux points, dans le sens du trajet
    distance_m     INT UNSIGNED    NOT NULL,
    measured_at    DATETIME        NOT NULL,
    PRIMARY KEY (pair_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Temps bloqué dans l'agenda des techniciens (migration 046).
CREATE TABLE time_blocks (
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

CREATE TABLE time_block_technicians (
    block_id       BIGINT UNSIGNED NOT NULL,
    technician_id  BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (block_id, technician_id),
    KEY idx_time_block_tech (technician_id),
    CONSTRAINT fk_time_block_tech_block FOREIGN KEY (block_id) REFERENCES time_blocks(id) ON DELETE CASCADE,
    CONSTRAINT fk_time_block_tech_tech FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE time_block_skips (
    block_id       BIGINT UNSIGNED NOT NULL,
    skip_date      DATE            NOT NULL,
    PRIMARY KEY (block_id, skip_date),
    CONSTRAINT fk_time_block_skips_block FOREIGN KEY (block_id) REFERENCES time_blocks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Parcours de réservation : étapes du formulaire et visites du site, anonymes (migration 047).
CREATE TABLE funnel_visits (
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

CREATE TABLE site_visits (
    day             DATE            NOT NULL,
    device          VARCHAR(8)      NOT NULL,
    source          VARCHAR(12)     NOT NULL,
    visits          INT UNSIGNED    NOT NULL DEFAULT 0,
    PRIMARY KEY (day, device, source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
