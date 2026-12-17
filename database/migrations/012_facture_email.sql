-- Migration 012 — Facture envoyée au client par e-mail, PDF en pièce jointe.
--
-- Un nouveau message, modifiable dans /admin/notifications (groupe « Le jour
-- même et après ») : « Facture envoyée au client ». Il part dès que la facture
-- est créée (automatiquement par le cron, ou depuis Finances → Factures), avec
-- le PDF joint : ticket de caisse (facture simplifiée) pour un particulier sans
-- numéro de TVA sous 250 €, facture A4 complète sinon.
--
-- Rejouable : chaque insertion est conditionnée. Exécutable tel quel dans
-- phpMyAdmin.

SET NAMES utf8mb4;

INSERT INTO notification_events (event_key, label, is_active)
SELECT 'invoice_issued', 'Facture envoyée au client', 1
 WHERE NOT EXISTS (SELECT 1 FROM notification_events WHERE event_key = 'invoice_issued');

INSERT INTO notification_templates (event_id, channel, offset_minutes, subject, body, is_active)
SELECT e.id, 'email', 0,
       'Votre facture Keepnew {{invoice.number}}',
       'Bonjour {{customer.first_name}}, merci pour votre confiance. Vous trouverez en pièce jointe votre facture {{invoice.number}} de {{invoice.total}} pour {{job.services}}. {{invoice.payment}} Une question ? Répondez simplement à cet e-mail.',
       1
  FROM notification_events e
 WHERE e.event_key = 'invoice_issued'
   AND NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email');
