-- =============================================================================
--  KEEPNEW BOOKING — Jeu de données de démonstration (seed)
--
--  Contenu réaliste calé sur l'activité Keepnew :
--    - 1 atelier actif (Alleur, province de Liège) + 2 postes de travail
--    - 5 techniciens itinérants avec compétences et zones différenciées
--    - Catalogue : Véhicule (intérieur / extérieur / complet), Canapé, Matelas
--    - Extras mutualisés réutilisés par plusieurs services
--    - Modes d'exécution onsite / workshop avec prix et durées propres
--    - Zones province de Liège + extension Namur/Limbourg avec supplément
--    - Réglages métier, formulaire d'intake, notifications, CGV
--
--  Montants en CENTIMES d'euro. Durées en MINUTES. Dates en UTC.
--  À charger APRÈS database/schema.sql.
-- =============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- -----------------------------------------------------------------------------
--  Réglages métier (jamais de valeurs « en dur » dans le code)
-- -----------------------------------------------------------------------------
INSERT INTO settings (`key`, `value`, value_type, `group`, label, is_secret) VALUES
('company.name',                 'Keepnew SRL',           'string',  'company',      'Raison sociale', 0),
('company.vat',                  'BE1009875116',          'string',  'company',      'Numéro de TVA', 0),
('company.phone',                '+32 4 000 00 00',       'string',  'company',      'Téléphone public', 0),
('company.email',                'hello@keepnew.be',      'string',  'company',      'Email public', 0),
('company.review_url',           '',                      'string',  'general',      'Lien public de dépôt d''avis ({{review.url}})', 0),
('company.booking_page_url',     '',                      'string',  'general',      'Adresse de la page de réservation (lien de reprise du panier)', 0),
('company.short_link_base',      '',                      'string',  'general',      'Domaine des liens courts des SMS (ex. rdv.keepnew.be)', 0),
('winback.offer',                '',                      'string',  'general',      'Relance longue durée : offre proposée', 0),
('winback.coupon_code',          '',                      'string',  'general',      'Relance longue durée : code promo appliqué dans le lien', 0),
('winback.valid_days',           '30',                    'int',     'general',      'Relance longue durée : validité de l''offre (jours)', 0),
('subscription.low_threshold',   '4',                     'int',     'general',      'Abonnement : e-mail « bientôt la fin » quand il reste N nettoyages', 0),
('timeclock.min_break_min',      '30',                    'int',     'general',      'Pointage : pause minimum retenue (minutes)', 0),
('timeclock.min_break_after_hours','0',                   'int',     'general',      'Pointage : pause minimum à partir de N heures de travail (0 = toujours)', 0),
('timeclock.tolerance_pct',      '3',                     'int',     'general',      'Pointage : tolérance d''écart au contrat (%)', 0),
('brevo.sync_enabled',           '0',                     'bool',    'integrations', 'Brevo : synchroniser les clients et les événements', 0),
('brevo.send_email',             '0',                     'bool',    'integrations', 'Brevo : envoyer les e-mails aux clients', 0),
('brevo.list_id',                '',                      'int',     'integrations', 'Brevo : liste des clients Keepnew', 0),
('brevo.prospect_list_id',       '',                      'int',     'integrations', 'Brevo : liste des prospects (panier non terminé)', 0),
('brevo.sync_cursor',            '',                      'string',  'integrations', 'Brevo : dernière synchronisation des fiches', 0),
('display.timezone',             'Europe/Brussels',       'string',  'general',      'Fuseau d''affichage', 0),
('finance.vat_rate_bp',          '2100',                  'int',     'finance',      'Taux TVA (points de base, 2100 = 21%)', 0),
('finance.simplified_invoice_max_cents', '25000',         'int',     'finance',      'Seuil facture simplifiée TVAC (centimes)', 0),
('receipts.start_date',          '2027-01-01',            'string',  'finance',      'Journal des recettes tenu dans Accountable depuis le', 0),
('receipts.reminder_hour',       '19',                    'int',     'finance',      'Rappel du soir, recettes à reporter (heure)', 0),
('invoice.auto_delay_hours',      '24',                    'int',     'finance',      'Délai (h) après complétion avant facturation automatique par le cron', 0),
('geo.provider',                 'ors',                   'string',  'integrations', 'Fournisseur cartographie par défaut', 0),
('geo.fallback',                 'postal_matrix',         'string',  'integrations', 'Repli si API indisponible', 0),
('geo.cache_ttl_days',           '30',                    'int',     'integrations', 'TTL cache trajets (jours)', 0),
('geo.ors_api_key',              '',                      'string',  'integrations', 'Clé API OpenRouteService', 1),
('geo.google_maps_api_key',      '',                      'string',  'integrations', 'Clé API Google Maps', 1),
('booking.default_mode',         'instant',               'string',  'booking',      'Mode de réservation par défaut', 0),
('booking.hold_minutes',         '10',                    'int',     'booking',      'Durée de blocage temporaire d''un créneau (min)', 0),
('booking.auto_advance',         '1',                     'bool',    'booking',      'Avancement automatique du tunnel mobile', 0),
('cart.expiry_days',             '7',                     'int',     'booking',      'Expiration du panier (jours)', 0),
('availability.slot_step_min',   '30',                    'int',     'availability', 'Pas de génération de créneaux (min)', 0),
('availability.min_lead_hours',  '24',                    'int',     'availability', 'Délai minimum de réservation (h)', 0),
('availability.horizon_days',    '90',                    'int',     'availability', 'Horizon maximum de réservation (j)', 0),
('availability.max_job_duration_min', '360',              'int',     'availability', 'Durée max d''un job avant fractionnement (min)', 0),
('availability.setup_buffer_min','15',                    'int',     'availability', 'Buffer setup/rangement par job (min)', 0),
('discount.multi_item_percent_bp','1000',                 'int',     'pricing',      'Remise multi-prestations (points de base, 1000 = 10%)', 0),
('discount.multi_item_min_items','2',                     'int',     'pricing',      'Nb de prestations déclenchant la remise cumul', 0),
('badge.most_requested_min_volume','20',                  'int',     'ux',           'Volume minimal 90j pour afficher « Le plus demandé »', 0);

-- -----------------------------------------------------------------------------
--  Compétences (skills)
-- -----------------------------------------------------------------------------
INSERT INTO skills (id, code, label) VALUES
(1, 'auto_interior', 'Nettoyage intérieur véhicule'),
(2, 'auto_exterior', 'Nettoyage extérieur véhicule'),
(3, 'sofa',          'Nettoyage canapé / textile'),
(4, 'mattress',      'Nettoyage matelas'),
(5, 'ceramic',       'Traitement céramique'),
(6, 'ozone',         'Désinfection ozone');

-- -----------------------------------------------------------------------------
--  Utilisateurs back-office & app technicien.
--  Mot de passe de démonstration commun : « keepnew-demo » (hash Argon2id).
--  À CHANGER impérativement en production, à la première connexion.
-- -----------------------------------------------------------------------------
INSERT INTO users (id, email, password_hash, first_name, last_name, phone, role, is_active) VALUES
(1, 'antoine@keepnew.be', '$argon2id$v=19$m=65536,t=4,p=1$UW9raXVSbk5vQlZPSnkySg$M/1YTiF96nCbmOhPcKre3xIhNhuQzwxS7LRCGoiE/J4', 'Antoine', 'Keepnew', '+32 470 00 00 01', 'admin', 1),
(2, 'dispatch@keepnew.be', '$argon2id$v=19$m=65536,t=4,p=1$UW9raXVSbk5vQlZPSnkySg$M/1YTiF96nCbmOhPcKre3xIhNhuQzwxS7LRCGoiE/J4', 'Dispatch', 'Keepnew', '+32 470 00 00 02', 'dispatcher', 1),
(3, 'compta@keepnew.be',  '$argon2id$v=19$m=65536,t=4,p=1$UW9raXVSbk5vQlZPSnkySg$M/1YTiF96nCbmOhPcKre3xIhNhuQzwxS7LRCGoiE/J4', 'Compta', 'Keepnew', NULL, 'accountant', 1),
(4, 'tech.karim@keepnew.be', '$argon2id$v=19$m=65536,t=4,p=1$UW9raXVSbk5vQlZPSnkySg$M/1YTiF96nCbmOhPcKre3xIhNhuQzwxS7LRCGoiE/J4', 'Karim', 'B.', '+32 471 00 00 04', 'technician', 1),
(5, 'tech.lucas@keepnew.be', '$argon2id$v=19$m=65536,t=4,p=1$UW9raXVSbk5vQlZPSnkySg$M/1YTiF96nCbmOhPcKre3xIhNhuQzwxS7LRCGoiE/J4', 'Lucas', 'D.', '+32 471 00 00 05', 'technician', 1),
(6, 'tech.sofia@keepnew.be', '$argon2id$v=19$m=65536,t=4,p=1$UW9raXVSbk5vQlZPSnkySg$M/1YTiF96nCbmOhPcKre3xIhNhuQzwxS7LRCGoiE/J4', 'Sofia', 'M.', '+32 471 00 00 06', 'technician', 1),
(7, 'tech.mehdi@keepnew.be', '$argon2id$v=19$m=65536,t=4,p=1$UW9raXVSbk5vQlZPSnkySg$M/1YTiF96nCbmOhPcKre3xIhNhuQzwxS7LRCGoiE/J4', 'Mehdi', 'R.', '+32 471 00 00 07', 'technician', 1),
(8, 'tech.elena@keepnew.be', '$argon2id$v=19$m=65536,t=4,p=1$UW9raXVSbk5vQlZPSnkySg$M/1YTiF96nCbmOhPcKre3xIhNhuQzwxS7LRCGoiE/J4', 'Elena', 'V.', '+32 471 00 00 08', 'technician', 1);

INSERT INTO permissions (id, code, description) VALUES
(1, 'catalog.edit',      'Éditer le catalogue (catégories, services, extras)'),
(2, 'dispatch.reassign', 'Réassigner des jobs dans le dispatch'),
(3, 'invoices.manage',   'Gérer les factures et la comptabilité'),
(4, 'settings.manage',   'Modifier les réglages'),
(5, 'customers.export',  'Exporter les données clients (RGPD)');

INSERT INTO user_permissions (user_id, permission_id) VALUES
(1,1),(1,2),(1,3),(1,4),(1,5),
(2,2),
(3,3);

-- -----------------------------------------------------------------------------
--  Atelier (location) + postes de travail
-- -----------------------------------------------------------------------------
INSERT INTO locations (id, name, slug, address_line, postal_code, city, country, lat, lng, phone, opening_hours, is_active, sort_order) VALUES
(1, 'Atelier Keepnew Alleur', 'atelier-alleur', 'Rue de l''Atelier 12', '4432', 'Alleur', 'BE', 50.6650000, 5.5330000, '+32 4 000 00 10',
 '{"1":[["08:00","18:00"]],"2":[["08:00","18:00"]],"3":[["08:00","18:00"]],"4":[["08:00","18:00"]],"5":[["08:00","18:00"]],"6":[["09:00","13:00"]],"0":[]}',
 1, 0);

INSERT INTO workshop_bays (id, location_id, name, accepts_json, is_active, sort_order) VALUES
(1, 1, 'Poste 1 — Mobilier', '["sofa","mattress"]', 1, 0),
(2, 1, 'Poste 2 — Polyvalent', NULL, 1, 1);

-- -----------------------------------------------------------------------------
--  Catégories (arborescence)
-- -----------------------------------------------------------------------------
INSERT INTO service_categories (id, parent_id, name, slug, crm_code, rebook_after_days, description, icon, sort_order, is_visible) VALUES
(1, NULL, 'Véhicule', 'vehicule', 'VEHICULE', 120, 'Nettoyage intérieur et extérieur de votre véhicule.', 'car', 0, 1),
(2, NULL, 'Mobilier', 'mobilier', 'MOBILIER', 365, 'Canapés et matelas nettoyés en profondeur.', 'sofa', 1, 1),
(3, 2,    'Canapé',   'canape',   'CANAPE',   365, 'Nettoyage de canapé, tous tissus.', 'sofa', 0, 1),
(4, 2,    'Matelas',  'matelas',  'MATELAS',  365, 'Nettoyage et assainissement de matelas.', 'bed', 1, 1);

-- -----------------------------------------------------------------------------
--  Services
--  variant_type : gabarit (véhicule) / places (canapé) / dimension (matelas)
-- -----------------------------------------------------------------------------
INSERT INTO services (id, category_id, name, slug, short_description, variant_type, base_price_cents, base_duration_min, booking_mode, hybrid_max_price_cents, hybrid_max_duration_min, before_after_path, is_active, sort_order) VALUES
(1, 1, 'Nettoyage intérieur véhicule', 'nettoyage-interieur-vehicule', 'Aspiration, plastiques, vitres, sièges.', 'gabarit', 6900, 90, 'instant', NULL, NULL, '/img/ba/interieur.avif', 1, 0),
(2, 1, 'Nettoyage extérieur véhicule', 'nettoyage-exterieur-vehicule', 'Lavage carrosserie, jantes, séchage.', 'gabarit', 4900, 60, 'instant', NULL, NULL, '/img/ba/exterieur.avif', 1, 1),
(3, 1, 'Nettoyage complet véhicule',   'nettoyage-complet-vehicule',   'Intérieur + extérieur, du sol au plafond.', 'gabarit', 11900, 180, 'hybrid', 19900, 210, '/img/ba/complet.avif', 1, 2),
(4, 3, 'Nettoyage canapé',             'nettoyage-canape',             'Injection-extraction en profondeur.', 'places', 7900, 75, 'instant', NULL, NULL, '/img/ba/canape.avif', 1, 0),
(5, 4, 'Nettoyage matelas',            'nettoyage-matelas',            'Assainissement et détachage.', 'dimension', 5900, 45, 'instant', NULL, NULL, '/img/ba/matelas.avif', 1, 0);

-- Compétences requises par service
INSERT INTO service_skills (service_id, skill_id) VALUES
(1,1),
(2,2),
(3,1),(3,2),
(4,3),
(5,4);

-- -----------------------------------------------------------------------------
--  Modes d'exécution (onsite / workshop) avec prix & durées propres
--  Véhicules : essentiellement à domicile. Mobilier : domicile + atelier
--  (l'atelier est souvent moins cher — argument commercial).
-- -----------------------------------------------------------------------------
INSERT INTO service_delivery_modes (service_id, mode, price_cents, active_duration_min, occupancy_duration_min, travel_surcharge_cents, is_active) VALUES
-- Intérieur véhicule : domicile uniquement
(1, 'onsite',   6900, 90,  NULL, 0, 1),
-- Extérieur véhicule : domicile uniquement
(2, 'onsite',   4900, 60,  NULL, 0, 1),
-- Complet véhicule : domicile uniquement
(3, 'onsite',  11900, 180, NULL, 0, 1),
-- Canapé : domicile ET atelier (atelier 10€ moins cher, immobilisation séchage 120 min)
(4, 'onsite',   7900, 75,  NULL, 0, 1),
(4, 'workshop', 6900, 75,  195,  0, 1),
-- Matelas : domicile ET atelier (atelier 8€ moins cher, séchage 90 min)
(5, 'onsite',   5900, 45,  NULL, 0, 1),
(5, 'workshop', 5100, 45,  135,  0, 1);

-- -----------------------------------------------------------------------------
--  Variantes
-- -----------------------------------------------------------------------------
-- Gabarits véhicule (appliqués aux services 1,2,3). Deltas de prix/durée.
INSERT INTO service_variants (id, service_id, code, label, price_delta_cents, duration_delta_min, is_default, sort_order) VALUES
-- Intérieur (service 1)
(1, 1, 'citadine',   'Citadine',            0,     0,  1, 0),
(2, 1, 'berline',    'Berline',          1000,    10,  0, 1),
(3, 1, 'break',      'Break',            1500,    15,  0, 2),
(4, 1, 'suv',        'SUV / 4x4',        2000,    20,  0, 3),
(5, 1, 'monospace7', 'Monospace 7 places',2500,   30,  0, 4),
(6, 1, 'utilitaire', 'Utilitaire',       3000,    30,  0, 5),
-- Extérieur (service 2)
(7, 2, 'citadine',   'Citadine',            0,     0,  1, 0),
(8, 2, 'berline',    'Berline',           700,     5,  0, 1),
(9, 2, 'break',      'Break',            1000,    10,  0, 2),
(10,2, 'suv',        'SUV / 4x4',        1500,    15,  0, 3),
(11,2, 'monospace7', 'Monospace 7 places',1800,   15,  0, 4),
(12,2, 'utilitaire', 'Utilitaire',       2200,    20,  0, 5),
-- Complet (service 3)
(13,3, 'citadine',   'Citadine',            0,     0,  1, 0),
(14,3, 'berline',    'Berline',          1500,    15,  0, 1),
(15,3, 'break',      'Break',            2200,    25,  0, 2),
(16,3, 'suv',        'SUV / 4x4',        3200,    35,  0, 3),
(17,3, 'monospace7', 'Monospace 7 places',4000,   45,  0, 4),
(18,3, 'utilitaire', 'Utilitaire',       5000,    50,  0, 5),
-- Canapé : nombre de places (service 4)
(19,4, 'places_1', '1 place',            -2000,  -20,  0, 0),
(20,4, 'places_2', '2 places',           -1000,  -10,  0, 1),
(21,4, 'places_3', '3 places',               0,    0,  1, 2),
(22,4, 'places_4', '4 places',            1500,   15,  0, 3),
(23,4, 'places_5', '5 places',            3000,   30,  0, 4),
(24,4, 'places_6', '6 places et +',       4500,   45,  0, 5),
-- Matelas : dimension (service 5)
(25,5, 'dim_90',  '90 cm (1 personne)',  -1000,  -10,  0, 0),
(26,5, 'dim_140', '140 cm',                  0,    0,  0, 1),
(27,5, 'dim_160', '160 cm (queen)',        800,   10,  1, 2),
(28,5, 'dim_180', '180 cm (king)',        1500,   15,  0, 3);

-- -----------------------------------------------------------------------------
--  Extras — catalogue MUTUALISÉ (créés une fois, rattachés à N services)
-- -----------------------------------------------------------------------------
INSERT INTO extras (id, code, label, description, default_price_cents, default_duration_min, is_active) VALUES
(1, 'ozone',       'Désinfection ozone',      'Traitement anti-odeurs et bactéries à l''ozone.', 2500, 20, 1),
(2, 'ceramic',     'Traitement céramique',    'Protection hydrophobe longue durée (carrosserie).', 6900, 45, 1),
(3, 'seat_shampoo','Shampoing sièges',        'Injection-extraction des sièges tissu.', 3900, 30, 1),
(4, 'headlights',  'Rénovation phares',       'Polissage des optiques ternies.', 3500, 25, 1),
(5, 'pet_hair',    'Poils d''animaux',        'Retrait renforcé des poils incrustés.', 1900, 20, 1),
(6, 'deep_stains', 'Taches profondes',        'Traitement des taches tenaces.', 2200, 20, 1),
(7, 'anti_stain',  'Traitement anti-taches',  'Protection préventive du textile.', 2900, 15, 1),
(8, 'anti_mite',   'Traitement anti-acariens','Assainissement en profondeur.', 1900, 15, 1),
(9, 'double_face', 'Double face',             'Nettoyage des deux faces du matelas.', 1500, 15, 1),
-- Matière du canapé (groupe exclusif « radio »)
(10,'mat_tissu',   'Tissu',                   'Canapé en tissu.', 0, 0, 1),
(11,'mat_cuir',    'Cuir',                    'Canapé en cuir (nourrissage inclus).', 2500, 20, 1),
(12,'mat_alcantara','Alcantara',              'Canapé en alcantara / microfibre.', 1800, 15, 1);

-- Rattachement service <-> extra (avec surcharges et groupes exclusifs)
INSERT INTO service_extras (service_id, extra_id, price_cents, duration_min, selection_type, exclusive_group, sort_order) VALUES
-- Intérieur véhicule
(1, 1, NULL, NULL, 'checkbox', NULL, 0),
(1, 3, NULL, NULL, 'checkbox', NULL, 1),
(1, 5, NULL, NULL, 'checkbox', NULL, 2),
(1, 6, NULL, NULL, 'checkbox', NULL, 3),
-- Extérieur véhicule
(2, 2, NULL, NULL, 'checkbox', NULL, 0),
(2, 4, NULL, NULL, 'checkbox', NULL, 1),
-- Complet véhicule (hérite des deux)
(3, 1, NULL, NULL, 'checkbox', NULL, 0),
(3, 2, NULL, NULL, 'checkbox', NULL, 1),
(3, 4, NULL, NULL, 'checkbox', NULL, 2),
(3, 5, NULL, NULL, 'checkbox', NULL, 3),
(3, 6, NULL, NULL, 'checkbox', NULL, 4),
-- Canapé : matière (radio exclusif) + options
(4, 10, NULL, NULL, 'radio', 'matiere', 0),
(4, 11, NULL, NULL, 'radio', 'matiere', 1),
(4, 12, NULL, NULL, 'radio', 'matiere', 2),
(4, 1,  NULL, NULL, 'checkbox', NULL, 3),
(4, 7,  NULL, NULL, 'checkbox', NULL, 4),
(4, 6,  NULL, NULL, 'checkbox', NULL, 5),
-- Matelas : options
(5, 9,  NULL, NULL, 'checkbox', NULL, 0),
(5, 8,  NULL, NULL, 'checkbox', NULL, 1),
(5, 1,  NULL, NULL, 'checkbox', NULL, 2),
(5, 6,  NULL, NULL, 'checkbox', NULL, 3);

-- -----------------------------------------------------------------------------
--  Règles de tarification & de durée
-- -----------------------------------------------------------------------------
INSERT INTO pricing_rules (id, code, label, rule_type, calc_type, calc_value, conditions, priority, is_active) VALUES
(1, 'multi_item_10', 'Remise multi-prestations −10 % dès la 2e à la même adresse', 'multi_item_discount', 'percent', 1000, '{"min_items":2,"same_address":true,"applies_from_item":2}', 100, 1);

INSERT INTO duration_rules (id, code, label, rule_type, calc_type, calc_value, conditions, priority, is_active) VALUES
(1, 'setup_buffer_15', 'Buffer de setup/rangement par job', 'setup_buffer', 'fixed', 15, NULL, 10, 1),
(2, 'cumul_discount_10', 'Décote de cumul −10 % sur les durées additionnelles au même endroit', 'cumul_discount', 'percent', 1000, '{"same_address":true,"applies_from_item":2}', 50, 1);

-- Coupons
INSERT INTO coupons (id, code, label, discount_type, discount_value, min_order_cents, max_redemptions, is_active) VALUES
(1, 'BIENVENUE10', 'Remise de bienvenue 10 %', 'percent', 1000, 5000, NULL, 1),
(2, 'PRINTEMPS15', 'Offre de printemps 15 €', 'fixed', 1500, 8000, 100, 1);

-- -----------------------------------------------------------------------------
--  Zones de service
-- -----------------------------------------------------------------------------
INSERT INTO service_zones (id, name, zone_type, center_lat, center_lng, radius_km, is_active, priority) VALUES
(1, 'Liège — rayon 25 km', 'radius', 50.6326000, 5.5797000, 25.00, 1, 10),
(2, 'Province de Liège — codes postaux', 'postal_codes', NULL, NULL, NULL, 1, 20),
(3, 'Extension Namur / Limbourg', 'postal_codes', NULL, NULL, NULL, 1, 30);

INSERT INTO zone_postal_codes (zone_id, postal_code) VALUES
(2,'4000'),(2,'4020'),(2,'4030'),(2,'4031'),(2,'4032'),(2,'4040'),(2,'4100'),(2,'4300'),
(2,'4430'),(2,'4432'),(2,'4500'),(2,'4600'),(2,'4800'),(2,'4801'),(2,'4820'),(2,'4900'),
(3,'5000'),(3,'5100'),(3,'3500'),(3,'3800');

-- Extension = supplément déplacement de 15 €
INSERT INTO zone_pricing_modifiers (zone_id, modifier_type, calc_type, calc_value, label) VALUES
(3, 'surcharge', 'fixed', 1500, 'Supplément déplacement hors province de Liège');

-- -----------------------------------------------------------------------------
--  Techniciens (5) — compétences, zones, points de départ, disponibilités
-- -----------------------------------------------------------------------------
INSERT INTO technicians (id, user_id, first_name, last_name, phone, email, home_lat, home_lng, home_postal, max_jobs_per_day, is_active) VALUES
(1, 4, 'Karim', 'B.', '+32 471 00 00 04', 'tech.karim@keepnew.be', 50.6420000, 5.5710000, '4000', 6, 1),
(2, 5, 'Lucas', 'D.', '+32 471 00 00 05', 'tech.lucas@keepnew.be', 50.6100000, 5.5010000, '4100', 6, 1),
(3, 6, 'Sofia', 'M.', '+32 471 00 00 06', 'tech.sofia@keepnew.be', 50.6650000, 5.5330000, '4432', 5, 1),
(4, 7, 'Mehdi', 'R.', '+32 471 00 00 07', 'tech.mehdi@keepnew.be', 50.4230000, 5.2380000, '4500', 6, 1),
(5, 8, 'Elena', 'V.', '+32 471 00 00 08', 'tech.elena@keepnew.be', 50.5900000, 5.8600000, '4800', 5, 1);

-- Compétences par technicien (différenciées)
INSERT INTO technician_skills (technician_id, skill_id) VALUES
(1,1),(1,2),(1,5),            -- Karim : véhicule complet + céramique
(2,1),(2,2),                  -- Lucas : véhicule
(3,3),(3,4),(3,6),            -- Sofia : mobilier + ozone (aussi à l'atelier)
(4,1),(4,3),(4,4),            -- Mehdi : polyvalent (Huy/Condroz)
(5,2),(5,3),(5,4);            -- Elena : extérieur + mobilier (Verviers)

-- Zones assignées
INSERT INTO technician_zones (technician_id, zone_id) VALUES
(1,1),(1,2),
(2,1),(2,2),
(3,1),(3,2),
(4,2),(4,3),
(5,2),(5,3);

-- Disponibilités récurrentes (heures locales Europe/Brussels). 1=lun … 5=ven, 6=sam
INSERT INTO technician_availability (technician_id, weekday, start_time, end_time, mode, location_id) VALUES
(1,1,'08:00','17:00','onsite',NULL),(1,2,'08:00','17:00','onsite',NULL),(1,3,'08:00','17:00','onsite',NULL),(1,4,'08:00','17:00','onsite',NULL),(1,5,'08:00','16:00','onsite',NULL),
(2,1,'08:30','17:30','onsite',NULL),(2,2,'08:30','17:30','onsite',NULL),(2,3,'08:30','17:30','onsite',NULL),(2,4,'08:30','17:30','onsite',NULL),(2,5,'08:30','16:00','onsite',NULL),
-- Sofia travaille surtout à l'atelier (location_id=1)
(3,1,'08:00','18:00','workshop',1),(3,2,'08:00','18:00','workshop',1),(3,3,'08:00','18:00','workshop',1),(3,4,'08:00','18:00','workshop',1),(3,5,'08:00','17:00','workshop',1),(3,6,'09:00','13:00','workshop',1),
(4,1,'08:00','17:00','onsite',NULL),(4,2,'08:00','17:00','onsite',NULL),(4,3,'08:00','17:00','onsite',NULL),(4,4,'08:00','17:00','onsite',NULL),(4,5,'08:00','16:00','onsite',NULL),
(5,1,'08:00','17:00','onsite',NULL),(5,2,'08:00','17:00','onsite',NULL),(5,3,'08:00','17:00','onsite',NULL),(5,4,'08:00','17:00','onsite',NULL),(5,5,'08:00','16:00','onsite',NULL);

-- Un congé d'exemple (Lucas absent une journée)
INSERT INTO technician_time_off (technician_id, starts_at, ends_at, reason) VALUES
(2, '2026-07-27 06:00:00', '2026-07-27 20:00:00', 'Congé');

-- Véhicules de service
INSERT INTO vehicles (id, name, plate, is_active) VALUES
(1, 'Fourgon 1', '1-KEE-001', 1),
(2, 'Fourgon 2', '1-KEE-002', 1),
(3, 'Fourgon 3', '1-KEE-003', 1);

-- -----------------------------------------------------------------------------
--  Matrice de trajet de repli (codes postaux) — extrait province de Liège
-- -----------------------------------------------------------------------------
INSERT INTO postal_travel_matrix (from_postal, to_postal, duration_min, distance_km) VALUES
('4000','4000',5,2.0),('4000','4432',12,7.5),('4000','4100',15,9.0),('4000','4040',12,7.0),
('4000','4800',35,28.0),('4000','4500',30,32.0),('4432','4100',20,13.0),('4432','4000',12,7.5),
('4100','4000',15,9.0),('4800','4000',35,28.0),('4500','4000',30,32.0);

-- -----------------------------------------------------------------------------
--  Formulaire dynamique — version publiée + champs d'intake
-- -----------------------------------------------------------------------------
INSERT INTO form_versions (id, version, label, is_published, published_at, created_by) VALUES
(1, 1, 'Formulaire de réservation v1', 1, '2026-07-01 00:00:00', 1);

INSERT INTO form_fields (id, version_id, field_key, label, help_text, field_type, step, sort_order, is_required, config_json) VALUES
(1, 1, 'water_access',   'Avez-vous un accès à l''eau ?',        'Utile pour certaines prestations à domicile.', 'radio',  5, 0, 1, '{"onsite_only":true}'),
(2, 1, 'power_access',   'Avez-vous un accès à l''électricité ?', NULL, 'radio',  5, 1, 1, '{"onsite_only":true}'),
(3, 1, 'parking',        'Le stationnement est-il possible devant chez vous ?', NULL, 'radio', 5, 2, 0, '{"onsite_only":true}'),
(4, 1, 'floor',          'À quel étage se situe l''intervention ?', 'Sans ascenseur, précisez-le.', 'select', 5, 3, 0, '{"onsite_only":true}'),
(5, 1, 'pets',           'Avez-vous des animaux ?',              NULL, 'radio',  5, 4, 0, NULL),
(6, 1, 'dirt_level',     'Quel est l''état de salissure ?',      'Choisissez le visuel le plus proche.', 'cards', 5, 5, 1, '{"scale":true}'),
(7, 1, 'dirt_photo',     'Ajoutez une photo (facultatif)',       'Cela nous aide à mieux préparer l''intervention.', 'photo', 5, 6, 0, NULL);

-- Options du champ « niveau de salissure » — influence la DURÉE (échelle photo)
INSERT INTO form_field_options (field_id, value, label, image_path, duration_modifier_type, duration_modifier_value, sort_order) VALUES
(6, 'light',   'Léger',   '/img/dirt/light.avif',  'percent', 0,    0),
(6, 'marked',  'Marqué',  '/img/dirt/marked.avif', 'percent', 1500, 1),
(6, 'deep',    'Profond', '/img/dirt/deep.avif',   'percent', 3000, 2);

-- Options oui/non pour les champs radio
INSERT INTO form_field_options (field_id, value, label, sort_order) VALUES
(1,'yes','Oui',0),(1,'no','Non',1),
(2,'yes','Oui',0),(2,'no','Non',1),
(3,'yes','Oui',0),(3,'no','Non',1),
(5,'yes','Oui',0),(5,'no','Non',1),
(4,'0','Rez-de-chaussée',0),(4,'1','1er étage',1),(4,'2','2e étage',2),(4,'3','3e étage ou +',3);

-- Logique conditionnelle : si animaux = oui, exiger le niveau de salissure
INSERT INTO form_conditions (version_id, source_field_id, operator, compare_value, action, target_field_id) VALUES
(1, 5, 'eq', 'yes', 'require', 6);

-- -----------------------------------------------------------------------------
--  Conditions générales (archivées avec les commandes)
-- -----------------------------------------------------------------------------
INSERT INTO terms_versions (id, version, body, published_at, is_current) VALUES
(1, '2026-01', 'Conditions générales de vente Keepnew SRL (BE 1009.875.116). Paiement après intervention. Annulation sans frais jusqu''à 24 h avant le rendez-vous.', '2026-01-01 00:00:00', 1);

-- -----------------------------------------------------------------------------
--  Notifications — événements + templates
-- -----------------------------------------------------------------------------
INSERT INTO notification_events (id, event_key, label, is_active) VALUES
(1, 'booking_created',      'Demande de réservation reçue', 1),
(2, 'booking_confirmed',    'Réservation confirmée', 1),
(3, 'appointment_reminder', 'Rappel avant le rendez-vous', 1),
(5, 'technician_en_route',  'Technicien en route', 1),
(6, 'job_completed',        'Intervention terminée', 1),
(7, 'review_request',       'Demande d''avis', 1),
(8, 'cart_abandoned',       'Panier abandonné', 1),
(9, 'booking_cancelled',    'Réservation annulée', 1),
(10, 'booking_rescheduled', 'Rendez-vous déplacé', 1),
(11, 'booking_link',        'Lien pour choisir son rendez-vous', 1),
(12, 'booking_link_reminder', 'Relance du lien de rendez-vous', 1),
(13, 'invoice_issued',      'Facture envoyée au client', 1),
(14, 'credit_note_issued',  'Note de crédit envoyée au client', 1),
(15, 'maintenance_reminder', 'Entretien conseillé', 1),
(16, 'winback',             'Client sans rendez-vous depuis longtemps', 1),
(17, 'subscription_welcome', 'Abonnement : bienvenue', 1),
(18, 'subscription_usage',  'Abonnement : décompte après un passage', 1),
(19, 'subscription_low',    'Abonnement : bientôt la fin', 1),
(20, 'subscription_ended',  'Abonnement : terminé (merci et renouvellement)', 1);

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active) VALUES
(1, 'email', 0, 'Demande reçue : nous revenons vers vous très vite', 'Merci {{customer.first_name}}, c''est bien reçu.', 'Nous revenons vers vous avec un prix et une date.', 'Nous regardons votre demande et revenons vers vous très vite avec un prix précis et une date.\n\nPour un devis plus juste, répondez à cet e-mail avec une ou deux photos.', 1),
(2, 'email', 0, 'C''est confirmé : {{job.when_label}}', 'Merci {{customer.first_name}}, c''est confirmé.', 'Tout ce qu''il faut savoir avant notre passage.', 'Voici le récapitulatif de votre rendez-vous. Vous pouvez le déplacer ou l''annuler en ligne.', 1),
(2, 'sms', 0, NULL, NULL, NULL, 'RDV Keepnew confirmé {{job.day_short}}, {{job.sms_slot}}.{{rugs.sms}} Détails ou modification : {{booking.short_link}}', 1),
(3, 'email', -2880, 'Rappel : votre rendez-vous Keepnew {{job.when_label}}', 'À {{job.weekday}}, {{customer.first_name}}.', 'Quelques petites choses à préparer pour gagner du temps.', 'Petit rappel de votre rendez-vous, avec ce qu''il faut préparer.', 1),
(3, 'sms', -120, NULL, NULL, NULL, 'Rappel Keepnew : RDV {{job.sms_when}}{{subscription.sms_note}}.{{rugs.sms}} Un imprévu ? {{booking.short_link}}', 1),
(5, 'sms', 0, NULL, NULL, NULL, 'Keepnew : {{technician.who}} vient de partir et arrive chez vous d''ici peu. A tout de suite !', 1),
(10, 'email', 10, 'Votre rendez-vous Keepnew est déplacé au {{job.when_label}}', 'Votre rendez-vous est déplacé.', 'Votre nouvelle date, et comment la changer si besoin.', 'Voici votre nouvelle date. Si elle ne vous convient pas, choisissez-en une autre en ligne ou répondez à cet e-mail.\n\nVous recevrez un rappel avant le rendez-vous.', 1),
(10, 'sms', 10, NULL, NULL, NULL, 'Votre RDV Keepnew est déplacé au {{job.day_short}}, {{job.sms_slot}}. Détails : {{booking.short_link}}', 0),
(9, 'email', 0, 'Votre rendez-vous Keepnew est annulé', 'C''est annulé, {{customer.first_name}}.', 'Rien ne vous sera facturé.', 'Votre rendez-vous est bien annulé. Rien ne vous sera facturé.\n\nVos choix sont gardés : reprenez rendez-vous en deux clics quand vous le souhaitez.\n\nVous n''êtes pas à l''origine de cette annulation ? Répondez à cet e-mail.', 1),
(11, 'email', 0, 'Choisissez la date de votre rendez-vous Keepnew', 'Il ne reste qu''à choisir la date.', 'Votre prestation est prête, il ne manque que la date.', 'Bonjour {{customer.first_name}}, comme convenu, votre prestation est prête. Choisissez le jour et l''heure qui vous arrangent : cela prend une minute.\n\nCe lien reste valable : vous pouvez le garder pour plus tard.', 1),
(11, 'sms', 0, NULL, NULL, NULL, 'Keepnew : votre prestation vous attend, il ne reste qu''à choisir la date : {{booking.short_link}}', 1),
(12, 'email', 4320, 'Votre rendez-vous Keepnew attend toujours sa date', 'Votre prestation attend sa date.', 'Une minute suffit pour choisir le moment qui vous arrange.', 'Bonjour {{customer.first_name}}, votre prestation n''a pas encore de date. Choisissez le moment qui vous arrange en une minute.\n\nVous n''en avez plus besoin ? Répondez « non merci » et nous ne vous relancerons plus.', 1),
(8, 'email', 60, 'Votre réservation Keepnew n''est pas terminée', 'Vos choix sont gardés, {{customer.first_name}}.', 'Vos choix sont gardés, il ne reste qu''à choisir le créneau.', 'Vous avez commencé une réservation sans la terminer. Tout est prêt : il ne reste qu''à choisir votre créneau.\n\nCet e-mail n''est envoyé qu''une fois. Sans réservation, vos coordonnées sont effacées après 7 jours.', 1),
(6, 'email', 0, 'C''est terminé, merci {{customer.first_name}} !', 'Merci {{customer.first_name}} !', 'Votre facture suit par e-mail.', 'Votre intervention est terminée. Nous espérons que le résultat vous plaît.\n\nVotre facture vous parviendra séparément par e-mail.', 0),
(13, 'email', 0, 'Votre {{invoice.kind}} Keepnew {{invoice.number}}', 'Votre {{invoice.kind}} {{invoice.number}}', '{{invoice.kind_cap}} de {{invoice.total}} en pièce jointe.', 'Merci pour votre confiance, {{customer.first_name}}. Vous trouverez votre {{invoice.kind}} en pièce jointe (PDF).', 1),
(14, 'email', 0, 'Note de crédit Keepnew {{credit_note.number}}', 'Note de crédit {{credit_note.number}}', 'Elle annule la facture {{credit_note.invoice_number}}.', 'Bonjour {{customer.first_name}}, vous trouverez en pièce jointe la note de crédit {{credit_note.number}}, qui annule la facture {{credit_note.invoice_number}}.\n\nSi vous aviez déjà payé, le paiement est reporté sur la nouvelle facture.', 1),
(7, 'email', 1440, 'Comment s''est passée notre visite, {{customer.first_name}} ?', 'Comment s''est passé le passage de {{technician.who}} ?', 'Deux minutes, et une petite équipe vous dit merci.', 'Merci de nous avoir fait confiance. Si le résultat vous a plu, un avis Google aide énormément une petite équipe comme la nôtre. Deux minutes suffisent.\n\nQuelque chose n''allait pas ? Répondez à cet e-mail, nous le lisons personnellement.', 1),
(7, 'sms', 1440, NULL, NULL, NULL, 'Merci pour votre confiance ! Un avis Google aide beaucoup notre petite équipe : {{review.url}}', 0),
(15, 'email', 0, '{{followup.elapsed_cap}} déjà depuis votre dernier nettoyage', '{{followup.elapsed_cap}} déjà depuis le dernier nettoyage.', 'Reprenez le même rendez-vous en deux clics.', 'Bonjour {{customer.first_name}}, avec le temps, la poussière et les taches reviennent. Un entretien régulier garde le résultat plus longtemps.\n\nVotre dernière prestation est déjà dans le panier : il ne reste qu''à choisir la date.', 1),
(15, 'sms', 0, NULL, NULL, NULL, 'Keepnew : {{followup.elapsed}} depuis votre dernier nettoyage. Reprenez RDV en 2 clics : {{followup.short_link}} Stop SMS : {{customer.stop_link}}', 0),
(16, 'email', 787680, '{{customer.first_name}}, cela fait un moment', '{{customer.first_name}}, cela fait un moment.', '{{offer.text}}', 'Nous ne nous sommes pas vus depuis un moment. Pour vous donner envie de revenir, voici une petite attention.', 0),
(17, 'email', 0, 'Votre abonnement Keepnew est prêt · {{subscription.planned_label}}', 'Bienvenue, {{customer.first_name}} !', 'Vos dates, votre solde et votre espace pour tout gérer.', 'Votre abonnement de {{subscription.total_label}} est en place. Voici vos prochains passages : chaque date reste modifiable en ligne jusqu''à 48 h avant.\n\nSans date de fin : vos nettoyages restent valables jusqu''au dernier.', 1),
(18, 'email', 0, '{{subscription.cars_done_label}} · il vous reste {{subscription.balance_label}}', 'C''est fait, {{customer.first_name}} !', 'Votre décompte après notre passage.', 'Nous venons de nettoyer {{subscription.cars_done_label}}. Voici où en est votre abonnement.', 1),
(19, 'email', 0, 'Plus que {{subscription.balance_label}} dans votre abonnement · on continue ?', 'Plus que {{subscription.balance_label}}, {{customer.first_name}}', 'Renouvelez en un clic pour garder vos passages.', 'Votre abonnement touche à sa fin. Pour garder le même rythme, renouvelez-le en un clic : nous préparons la suite et vous envoyons les nouvelles dates.\n\nSans réponse, l''abonnement s''arrête simplement après le dernier nettoyage.', 1),
(20, 'email', 1440, 'Votre abonnement Keepnew est terminé · merci !', 'Merci, {{customer.first_name}} !', 'Envie de continuer ? Il suffit d''un clic.', 'Votre dernier nettoyage est fait : votre abonnement est terminé. Merci pour votre confiance.\n\nPour repartir sur un nouvel abonnement, cliquez ci-dessous : nous préparons la suite et vous envoyons les nouvelles dates.', 1);

-- Demandes et Tapis (migration 023)
INSERT IGNORE INTO settings (`key`, `value`, value_type, `group`, label, is_secret) VALUES
('site.api_secret', SHA2(CONCAT(RAND(), UUID(), NOW(6)), 256), 'string', 'integrations', 'Clé partagée avec le site keepnew.be (demandes et tapis)', 1),
('request.quote_valid_days', '30', 'int', 'general', 'Devis : validité (jours)', 0),
('request.reminder1_days', '3', 'int', 'general', 'Devis : première relance (jours après l''envoi)', 0),
('request.reminder2_days', '10', 'int', 'general', 'Devis : deuxième relance (jours après l''envoi)', 0),
('request.no_answer_days', '17', 'int', 'general', 'Devis : « sans réponse » après N jours', 0),
('rug.tour_rules', '[{"day":2,"from":"09:00","to":"12:30","technician_id":null},{"day":4,"from":"09:00","to":"12:30","technician_id":null},{"day":6,"from":"09:00","to":"12:30","technician_id":null}]', 'json', 'rugs', 'Tapis : tournées de la semaine', 0),
('rug.atelier_rules', '[{"day":1,"kind":"dropoff","from":"10:00","to":"11:30"},{"day":3,"kind":"pickup","from":"16:00","to":"18:00"},{"day":6,"kind":"pickup","from":"10:00","to":"12:00"}]', 'json', 'rugs', 'Tapis : créneaux de dépôt et de retrait à l''atelier', 0),
('rug.closed_dates', '[]', 'json', 'rugs', 'Tapis : dates fermées', 0),
('rug.stop_minutes', '10', 'int', 'rugs', 'Tapis : temps par arrêt (minutes)', 0),
('rug.close_days', '2', 'int', 'rugs', 'Tapis : fermeture en ligne (jours avant la tournée)', 0),
('rug.van_max_rugs', '', 'string', 'rugs', 'Tapis : limite de la camionnette (tapis)', 0),
('rug.van_max_m2', '', 'string', 'rugs', 'Tapis : limite de la camionnette (m²)', 0),
('rug.price_tiers', '[{"to":4,"rate":2700},{"to":8,"rate":2000},{"to":15,"rate":1700},{"to":null,"rate":1600}]', 'json', 'rugs', 'Tapis : prix au m² par tranche', 0),
('rug.min_rug_cents', '3900', 'int', 'rugs', 'Tapis : minimum par tapis', 0),
('rug.min_order_cents', '8900', 'int', 'rugs', 'Tapis : minimum par commande', 0),
('rug.atelier_discount_cents', '2000', 'int', 'rugs', 'Tapis : remise dépôt et retrait à l''atelier', 0),
('rug.partner_day', '1', 'int', 'rugs', 'Tapis : jour d''enlèvement du partenaire (1 = lundi)', 0),
('rug.partner_days', '7', 'int', 'rugs', 'Tapis : retour du lot (jours)', 0),
('rug.zone', '4000-4999', 'string', 'rugs', 'Tapis : codes postaux desservis', 0),
('rug.partner_price_cents', '1999', 'int', 'rugs', 'Tapis : tarif du partenaire (€/m² TVAC)', 0),
('rug.partner_discount_pct', '35', 'int', 'rugs', 'Tapis : remise du partenaire (%)', 0),
('rug.absent_fee_cents', '2500', 'int', 'rugs', 'Tapis : frais si client absent (TVAC)', 0),
('rug.return_reminder_days', '3', 'int', 'rugs', 'Tapis : relance du choix de retour (jours)', 0),
('rug.weeks_ahead', '4', 'int', 'rugs', 'Tapis : semaines proposées sur le site', 0),
('rug.visit_extra_min', '10', 'int', 'rugs', 'Tapis : temps ajouté au rendez-vous quand le technicien emporte des tapis (min)', 0),
('rug.taken_alert_hours', '24', 'int', 'rugs', 'Tapis : alerte si des tapis emportés ne sont pas déposés à l''atelier après (heures)', 0);

-- ----------------------------------------------------------------------------
-- Messages
-- ----------------------------------------------------------------------------
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'request_received', 'Demande : bien reçue', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'request_received');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'quote_sent', 'Devis : envoi (PDF joint)', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'quote_sent');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'quote_reminder', 'Devis : relance à 3 jours', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'quote_reminder');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'quote_reminder_last', 'Devis : relance à 10 jours', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'quote_reminder_last');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'quote_accepted', 'Devis : accepté', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'quote_accepted');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_received', 'Tapis : demande reçue', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_received');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_pickup_time', 'Tapis : heure de passage (retrait)', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_pickup_time');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_collected', 'Tapis : collectés (mesures et prix)', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_collected');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_ready', 'Tapis : prêts (choisir le retour)', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_ready');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_return_reminder', 'Tapis : relance du choix de retour', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_return_reminder');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'rug_return_time', 'Tapis : heure de retour', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'rug_return_time');

INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'request_reply', 'Demande : réponse de l''équipe', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'request_reply');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Re : {{request.title}}', 'Bonjour {{customer.first_name}},', 'Réponse à votre message', '{{reply.body}}', 1
    FROM notification_events e WHERE e.event_key = 'request_reply'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Demande bien reçue · {{request.title}}', 'Merci {{customer.first_name}}, c''est bien reçu.', '{{request.next_step}}', 'Nous avons bien reçu votre demande. {{request.next_step}}', 1
    FROM notification_events e WHERE e.event_key = 'request_received'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre devis Keepnew · {{request.title}}', 'Votre devis est prêt, {{customer.first_name}}', '{{quote.total}} TVAC · valable jusqu''au {{quote.valid_until}}.', '{{quote.note}}', 1
    FROM notification_events e WHERE e.event_key = 'quote_sent'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre devis vous attend · {{request.title}}', 'Votre devis vous attend, {{customer.first_name}}', 'Un clic suffit pour l''accepter.', 'Nous vous avons envoyé votre devis il y a quelques jours. Il suffit d''un clic pour l''accepter : nous vous appelons ensuite pour fixer la date ensemble.\n\nUne question ? Répondez simplement à cet e-mail.', 1
    FROM notification_events e WHERE e.event_key = 'quote_reminder'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre devis est valable jusqu''au {{quote.valid_until}}', 'Toujours partant, {{customer.first_name}} ?', 'Votre devis est valable jusqu''au {{quote.valid_until}}.', 'Petit rappel : votre devis reste valable jusqu''au {{quote.valid_until}}. Si vous avez changé d''avis, un clic sur « Refuser » nous évite de vous relancer.', 1
    FROM notification_events e WHERE e.event_key = 'quote_reminder_last'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Devis accepté · merci {{customer.first_name}} !', 'Merci {{customer.first_name}}, c''est noté !', 'Nous vous appelons sous 2 jours ouvrables pour fixer la date.', 'Vous avez accepté le devis {{quote.number}}. Nous vous appelons sous 2 jours ouvrables pour fixer la date ensemble.\n\nVous trouverez le devis accepté en pièce jointe.', 1
    FROM notification_events e WHERE e.event_key = 'quote_accepted'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Demande bien reçue · nettoyage de vos tapis', 'Merci {{customer.first_name}}, c''est bien reçu.', '{{rug.when_label}}', 'Nous avons bien reçu votre demande de nettoyage de tapis. Voici le récapitulatif.\n\nVotre présence est requise lors de l''enlèvement et de la remise des tapis. En cas d''absence, des frais de déplacement peuvent être facturés, conformément à nos conditions générales.', 1
    FROM notification_events e WHERE e.event_key = 'rug_received'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'Keepnew : passage pour vos tapis {{rug.sms_when}}. Un imprévu ? {{rug.short_link}}', 1
    FROM notification_events e WHERE e.event_key = 'rug_pickup_time'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos tapis sont chez nous · {{rug.total}}', 'Vos tapis sont entre de bonnes mains, {{customer.first_name}}', 'Mesures, numéros et prix confirmé.', 'Nous avons collecté vos tapis et les avons mesurés. Voici leurs numéros, leurs mesures et le prix confirmé.\n\nNous vous prévenons dès qu''ils sont prêts : vous choisirez alors quand nous les rapportons.', 1
    FROM notification_events e WHERE e.event_key = 'rug_collected'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Votre tapis est prêt : choisissez votre retour', 'Vos tapis sont tout propres, {{customer.first_name}} !', 'Il ne reste qu''à choisir quand nous vous les rapportons.', 'Ils sont revenus du nettoyage et nous les avons contrôlés. Il ne reste qu''à choisir quand nous vous les rapportons.', 1
    FROM notification_events e WHERE e.event_key = 'rug_ready'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'Keepnew : vos tapis sont propres ! Choisissez votre jour de retour : {{rug.short_link}}', 1
    FROM notification_events e WHERE e.event_key = 'rug_ready'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos tapis vous attendent · choisissez votre retour', 'Vos tapis vous attendent, {{customer.first_name}}', 'Choisissez le jour qui vous arrange.', 'Vos tapis sont propres et prêts à rentrer à la maison. Choisissez le jour qui vous arrange : cela prend une minute.\n\nAucune date ne vous convient ? Répondez à cet e-mail ou appelez-nous.', 1
    FROM notification_events e WHERE e.event_key = 'rug_return_reminder'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'sms', 0, NULL, NULL, NULL, 'Keepnew : retour de vos tapis {{rug.sms_when}}. {{rug.sms_amount}} Un imprévu ? {{rug.short_link}}', 1
    FROM notification_events e WHERE e.event_key = 'rug_return_time'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'sms');

-- ----------------------------------------------------------------------------
-- Tapis dans le formulaire (prix selon les mesures, voir Réglages → Tapis)
-- ----------------------------------------------------------------------------
INSERT INTO service_categories (name, slug, crm_code, description, sort_order, is_visible)
  SELECT 'Tapis', 'keepnew-tapis', 'TAPIS', 'Nettoyage de tapis : emportés lors de votre rendez-vous ou lors d''une tournée tapis.', 25, 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM service_categories WHERE slug = 'keepnew-tapis');
INSERT INTO services (category_id, name, slug, short_description, variant_type, base_price_cents, base_duration_min, booking_mode, kind, is_active, sort_order)
  SELECT c.id, 'Nettoyage de tapis', 'keepnew-tapis', 'Prix selon la taille, payé au retour', 'none', 0, 0, 'instant', 'rug', 1, 0
    FROM service_categories c WHERE c.slug = 'keepnew-tapis'
     AND NOT EXISTS (SELECT 1 FROM services WHERE slug = 'keepnew-tapis');
INSERT INTO service_delivery_modes (service_id, mode, price_cents, active_duration_min, is_active)
  SELECT s.id, 'onsite', 0, 0, 1 FROM services s WHERE s.slug = 'keepnew-tapis'
     AND NOT EXISTS (SELECT 1 FROM service_delivery_modes m WHERE m.service_id = s.id AND m.mode = 'onsite');

-- ----------------------------------------------------------------------------
-- Rendez-vous récurrents : un seul e-mail pour toutes les dates (migration 031)
-- ----------------------------------------------------------------------------
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'series_confirmed', 'Rendez-vous récurrents : toutes les dates', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'series_confirmed');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'series_updated', 'Rendez-vous récurrents : dates modifiées', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'series_updated');
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'series_stopped', 'Rendez-vous récurrents : série arrêtée', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'series_stopped');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, '{{series.fixed_label}} · {{series.services}}', '{{series.fixed_label}}', 'Toutes vos dates, réunies dans un seul e-mail.', 'Bonjour {{customer.first_name}}, voici les dates prévues pour **{{series.services}}**, {{series.place}}.', 1
    FROM notification_events e
   WHERE e.event_key = 'series_confirmed'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos nouvelles dates · {{series.services}}', 'Vos dates ont changé, {{customer.first_name}}', 'Voici vos prochains rendez-vous à jour.', 'Nous avons mis à jour vos rendez-vous. Voici vos prochaines dates : elles remplacent les précédentes.', 1
    FROM notification_events e
   WHERE e.event_key = 'series_updated'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos rendez-vous récurrents sont arrêtés', 'C''est noté, {{customer.first_name}}', 'Vos prochains rendez-vous sont annulés.', 'Vos rendez-vous récurrents sont arrêtés : les prochaines dates sont annulées, vous n''avez rien à régler pour celles-ci.\n\nEnvie de reprendre plus tard ? Répondez simplement à cet e-mail.', 1
    FROM notification_events e
   WHERE e.event_key = 'series_stopped'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

-- Abonnement : toutes les dates modifiées d'un coup (migration 045)
INSERT INTO notification_events (event_key, label, is_active)
  SELECT 'subscription_updated', 'Abonnement : dates modifiées', 1 FROM DUAL
   WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'subscription_updated');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
  SELECT e.id, 'email', 0, 'Vos nouvelles dates de passage', 'Vos nouvelles dates de passage.', 'Elles remplacent les précédentes. Votre solde ne change pas.', 'Bonjour {{customer.first_name}}, nous avons mis à jour les dates de vos passages. Elles remplacent les précédentes.\n\nVotre abonnement et votre solde ne changent pas.', 1
    FROM notification_events e
   WHERE e.event_key = 'subscription_updated'
     AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');

-- -----------------------------------------------------------------------------
--  Eau et électricité : question obligatoire avant tout nettoyage de véhicule à
--  domicile (elle remplace les deux anciennes questions du formulaire).
-- -----------------------------------------------------------------------------
UPDATE services SET needs_utilities = 1 WHERE id IN (1, 2, 3);
UPDATE form_fields SET is_active = 0 WHERE field_key IN ('water_access', 'power_access');
INSERT IGNORE INTO settings (`key`, `value`, value_type, `group`, label) VALUES
('utilities.question', 'Pouvez-vous nous fournir l''eau et l''électricité ?', 'string', 'booking', 'Eau et électricité : la question'),
('utilities.help',     'C''est indispensable pour nettoyer un véhicule à domicile. Nous apportons tout le reste.', 'string', 'booking', 'Eau et électricité : l''explication'),
('utilities.no',       'Sans eau ni électricité, nous ne pouvons pas nettoyer votre véhicule chez vous. À l''atelier, tout est prévu.', 'string', 'booking', 'Eau et électricité : si le client répond non'),
('utilities.prep',     'Un robinet et une prise électrique près du véhicule.', 'string', 'booking', 'Eau et électricité : à prévoir');

-- Trajets du mois : tarifs CP 121 connus fin 2026 (Réglages → Trajets).
INSERT INTO travel_rates (valid_from, driver_rate, passenger_rate, between_rate, between_min)
VALUES ('2026-07-01', 0.1929, 0.0965, 0.1095, 2.19);

SET FOREIGN_KEY_CHECKS = 1;

-- =============================================================================
--  FIN DU SEED
-- =============================================================================

-- ----------------------------------------------------------------------------
-- Lancement (migration 044)
-- ----------------------------------------------------------------------------
SET @first := 1;
-- Les trois versions de l'e-mail de bienvenue.
INSERT INTO notification_events (event_key, label, is_active)
SELECT 'launch_booking', 'Bienvenue : un rendez-vous à venir', 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'launch_booking');
INSERT INTO notification_events (event_key, label, is_active)
SELECT 'launch_bookings', 'Bienvenue : plusieurs rendez-vous à venir', 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'launch_bookings');
INSERT INTO notification_events (event_key, label, is_active)
SELECT 'launch_subscription', 'Bienvenue : abonnement en cours', 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'launch_subscription');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
SELECT e.id, 'email', 0,
       'Votre rendez-vous Keepnew a maintenant sa page',
       'Bienvenue sur notre nouvelle plateforme de réservation.',
       'Votre rendez-vous ne change pas. Voici votre lien pour le gérer.',
       'Bonjour {{customer.first_name}}, nous avons changé d''outil de réservation. Votre rendez-vous ne change pas : même date, même heure, même prix.

Vous pouvez le consulter, le déplacer ou l''annuler en ligne avec le bouton ci-dessous. Il remplace l''ancien lien.', 1
  FROM notification_events e
 WHERE e.event_key = 'launch_booking' AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id);
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
SELECT e.id, 'email', 0,
       'Vos rendez-vous Keepnew ont maintenant leur page',
       'Bienvenue sur notre nouvelle plateforme de réservation.',
       'Vos rendez-vous ne changent pas. Voici vos liens pour les gérer.',
       'Bonjour {{customer.first_name}}, nous avons changé d''outil de réservation. Vos rendez-vous ne changent pas : mêmes dates, mêmes heures, mêmes prix.

Vous pouvez consulter, déplacer ou annuler chacun d''eux en ligne. Ces liens remplacent les anciens.', 1
  FROM notification_events e
 WHERE e.event_key = 'launch_bookings' AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id);
INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, headline, preheader, body, is_active)
SELECT e.id, 'email', 0,
       'Votre abonnement Keepnew a maintenant sa page',
       'Bienvenue sur notre nouvelle plateforme de réservation.',
       'Votre abonnement continue sans changement. Voici votre page.',
       'Bonjour {{customer.first_name}}, nous avons changé d''outil de réservation. Votre abonnement continue sans changement, avec les passages déjà prévus.

Vous avez maintenant votre page : passages à venir, passages restants et factures.', 1
  FROM notification_events e
 WHERE e.event_key = 'launch_subscription' AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id);

-- L'offre de retour : seulement si vous n'en avez pas déjà choisi une.
SET @offer := (SELECT @first = 1 AND NOT EXISTS (
    SELECT 1 FROM settings WHERE `key` IN ('winback.offer', 'winback.coupon_code') AND TRIM(`value`) <> ''));
INSERT INTO coupons (code, label, discount_type, discount_value, per_customer_limit, is_active)
SELECT 'RETOUR15', 'Offre de retour −15 %', 'percent', 1500, 1, 1 FROM DUAL
 WHERE @offer = 1 AND NOT EXISTS (SELECT 1 FROM coupons WHERE code = 'RETOUR15');
INSERT INTO settings (`key`, `value`)
SELECT 'winback.offer', '−15 % sur votre prochain nettoyage' FROM DUAL WHERE @offer = 1
    ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
INSERT INTO settings (`key`, `value`)
SELECT 'winback.coupon_code', 'RETOUR15' FROM DUAL WHERE @offer = 1
    ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
UPDATE notification_events SET is_active = 1 WHERE event_key = 'winback' AND @first = 1;
UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id
   SET t.is_active = 1 WHERE e.event_key = 'winback' AND t.channel = 'email' AND @first = 1;

-- Le logo Keepnew à la place du nom en lettres.
UPDATE settings SET `value` = 'keepnew' WHERE `key` = 'email.logo_mode' AND `value` = 'text' AND @first = 1;

INSERT INTO settings (`key`, `value`)
SELECT 'launch.installed', '1' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE `key` = 'launch.installed');
