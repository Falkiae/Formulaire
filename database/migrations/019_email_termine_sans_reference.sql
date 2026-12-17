-- Migration 019 — E-mail « C'est terminé » : plus de référence KN-… présentée
-- comme une facture.
--
-- Le texte d'origine disait « Votre facture (KN-2026-…, 90 €) vous parvient
-- séparément » : la référence de réservation ressemblait à un numéro de
-- facture. Le vrai numéro (INV / 2026 / …, ticket T…) n'existe qu'à l'émission
-- de la facture, après la prestation ; il figure dans l'e-mail de la facture.
--
-- Seule la phrase d'origine est remplacée : un texte déjà réécrit dans
-- Réglages → Messages n'est pas touché. Rejouable, exécutable tel quel dans
-- phpMyAdmin.

SET NAMES utf8mb4;

UPDATE notification_templates t
  JOIN notification_events e ON e.id = t.event_id
   SET t.body = REPLACE(t.body,
         'Votre facture ({{booking.reference}}, {{booking.total}}) vous parvient séparément.',
         'Votre facture de {{booking.total}} vous parviendra séparément par e-mail.')
 WHERE e.event_key = 'job_completed'
   AND t.body LIKE '%Votre facture ({{booking.reference}}, {{booking.total}}) vous parvient séparément.%';
