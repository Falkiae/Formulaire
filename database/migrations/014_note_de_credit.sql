-- Migration 014 — Notes de crédit (série NC).
--
-- Une facture émise ne se modifie pas : pour la corriger, on l'annule par une
-- note de crédit (« NC2026-00001 »), puis on émet une facture corrigée.
--
-- 1. invoices.invoice_type accepte « credit_note » ;
-- 2. invoices.credits_invoice_id : la facture annulée par la note de crédit ;
-- 3. invoices.note : le motif (« Erreur de n° de TVA »…), imprimé sur la note ;
-- 4. nouveau message « Note de crédit envoyée au client » (PDF joint),
--    modifiable dans /admin/notifications.
--
-- Rejouable : chaque changement n'est fait que s'il manque. Exécutable tel
-- quel dans phpMyAdmin.

SET NAMES utf8mb4;

ALTER TABLE invoices MODIFY invoice_type ENUM('simplified','full','credit_note') NOT NULL DEFAULT 'full';

SET @n := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'credits_invoice_id');
SET @sql := IF(@n = 0, 'ALTER TABLE invoices ADD COLUMN credits_invoice_id BIGINT UNSIGNED NULL AFTER invoice_type, ADD COLUMN note VARCHAR(255) NULL AFTER credits_invoice_id, ADD KEY idx_invoices_credits (credits_invoice_id), ADD CONSTRAINT fk_invoices_credits FOREIGN KEY (credits_invoice_id) REFERENCES invoices(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO notification_events (event_key, label, is_active)
SELECT 'credit_note_issued', 'Note de crédit envoyée au client', 1
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'credit_note_issued');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, body, is_active)
SELECT e.id, 'email', 0,
       'Note de crédit Keepnew {{credit_note.number}}',
       'Bonjour {{customer.first_name}}, vous trouverez en pièce jointe la note de crédit {{credit_note.number}} de {{credit_note.total}}, qui annule la facture {{credit_note.invoice_number}}. {{credit_note.reason}} Une question ? Répondez simplement à cet e-mail.',
       1
  FROM notification_events e
 WHERE e.event_key = 'credit_note_issued'
   AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
