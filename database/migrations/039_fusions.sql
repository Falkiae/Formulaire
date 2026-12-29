-- Migration 039 — Rattacher ce qui était resté sur des fiches fusionnées.
--
-- Avant cette version, fusionner deux fiches clients déplaçait les commandes et
-- les factures, mais pas les demandes et devis, les abonnements, les tapis, les
-- rendez-vous récurrents, les codes promo et les liens courts : ils restaient
-- sur l'ancienne fiche, supprimée, donc comptés mais invisibles.
--
-- Chaque fusion est notée dans audit_log (ancienne fiche → fiche gardée) : on
-- s'en sert pour tout remettre sur la bonne fiche. Rien n'est supprimé.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

DROP TABLE IF EXISTS tmp_fusions;
CREATE TABLE tmp_fusions (old_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, keep_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB;

-- Seulement les anciennes fiches qui n'existent vraiment plus.
INSERT IGNORE INTO tmp_fusions (old_id, keep_id)
SELECT m.old_id, m.keep_id
  FROM (SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(old_values, '$.merged_customer.id')) AS UNSIGNED) AS old_id, entity_id AS keep_id
          FROM audit_log WHERE action = 'customer.merge' AND entity_id IS NOT NULL) m
  LEFT JOIN customers c ON c.id = m.old_id
 WHERE m.old_id > 0 AND c.id IS NULL;

-- Fiche gardée fusionnée à son tour : on suit jusqu'à la dernière.
UPDATE tmp_fusions a JOIN tmp_fusions b ON b.old_id = a.keep_id SET a.keep_id = b.keep_id;
UPDATE tmp_fusions a JOIN tmp_fusions b ON b.old_id = a.keep_id SET a.keep_id = b.keep_id;
UPDATE tmp_fusions a JOIN tmp_fusions b ON b.old_id = a.keep_id SET a.keep_id = b.keep_id;
UPDATE tmp_fusions a JOIN tmp_fusions b ON b.old_id = a.keep_id SET a.keep_id = b.keep_id;

-- La fiche gardée a été supprimée depuis : il n'y a plus où rattacher.
DELETE f FROM tmp_fusions f LEFT JOIN customers c ON c.id = f.keep_id WHERE c.id IS NULL;

UPDATE requests x JOIN tmp_fusions f ON f.old_id = x.customer_id SET x.customer_id = f.keep_id, x.updated_at = x.updated_at;
UPDATE subscriptions x JOIN tmp_fusions f ON f.old_id = x.customer_id SET x.customer_id = f.keep_id, x.updated_at = x.updated_at;
UPDATE rug_orders x JOIN tmp_fusions f ON f.old_id = x.customer_id SET x.customer_id = f.keep_id, x.updated_at = x.updated_at;
UPDATE booking_series x JOIN tmp_fusions f ON f.old_id = x.customer_id SET x.customer_id = f.keep_id, x.updated_at = x.updated_at;
UPDATE coupon_redemptions x JOIN tmp_fusions f ON f.old_id = x.customer_id SET x.customer_id = f.keep_id;
UPDATE short_links x JOIN tmp_fusions f ON f.old_id = x.customer_id SET x.customer_id = f.keep_id;
UPDATE IGNORE customer_followups x JOIN tmp_fusions f ON f.old_id = x.customer_id SET x.customer_id = f.keep_id;

DROP TABLE tmp_fusions;
