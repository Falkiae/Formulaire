-- Migration 028 — Description sur les tailles (variantes) d'un service.
--
-- La photo existait déjà (service_variants.image_path) mais ne se réglait pas
-- dans l'admin ; elle se règle maintenant sur la fiche service, comme la
-- description. Les options (extras) avaient déjà description et photo.

ALTER TABLE service_variants
    ADD COLUMN description VARCHAR(255) NULL AFTER label;
