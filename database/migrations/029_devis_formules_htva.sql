-- Migration 029 — Devis plus précis depuis une demande.
--
--   * Deux formules au choix sur un même devis (polissage cire OU céramique) :
--     chaque ligne est commune (option_no NULL) ou propre à la formule 1 ou 2.
--     Le client choisit sa formule en acceptant le devis (accepted_option).
--   * Devis en HTVA pour les clients professionnels (abonnement flotte) :
--     prices_ht = 1, les prix des lignes sont alors hors TVA.
--   * Chiffrage envoyé par le site avec la demande (calculateur flotte :
--     véhicules, fréquence, engagement, remises) : requests.pricing.
--
-- À importer une fois, dans phpMyAdmin. Sans risque pour les devis existants
-- (tous restent en TVAC, sans formule).

ALTER TABLE quote_lines
    ADD COLUMN option_no TINYINT UNSIGNED NULL DEFAULT NULL AFTER position;

ALTER TABLE quotes
    ADD COLUMN prices_ht TINYINT(1) NOT NULL DEFAULT 0 AFTER duration_min,
    ADD COLUMN options TEXT NULL AFTER prices_ht,
    ADD COLUMN accepted_option TINYINT UNSIGNED NULL AFTER accepted_ip;

ALTER TABLE requests
    ADD COLUMN pricing TEXT NULL AFTER estimate_cents;
