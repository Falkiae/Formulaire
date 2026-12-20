-- Migration 026 — Envois aux clients en pause.
--
-- Tant que la plateforme n'est pas en service, la tâche planifiée ne
-- programme ni n'envoie aucun message automatique : rappels, relances
-- (panier, lien de réservation, devis, entretien, 18 mois, retour tapis) et
-- événements Brevo. Les e-mails liés à une action (réservation, devis
-- envoyé, « M'envoyer un test ») partent toujours.
--
-- La base démarre EN PAUSE. Le jour du lancement : Réglages → Messages →
-- « Réactiver les envois ». Rien n'est rattrapé : seules les échéances qui
-- tombent après la reprise donnent lieu à un message.
--
-- Rejouable (INSERT IGNORE : ne change pas un réglage déjà posé).
-- Exécutable tel quel dans phpMyAdmin.

SET NAMES utf8mb4;

INSERT IGNORE INTO settings (`key`, `value`, value_type, `group`, label, is_secret) VALUES
    ('messages.paused', '1', 'bool', 'messages', 'Envois automatiques aux clients en pause', 0),
    ('messages.paused_at', DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s'), 'string', 'messages', 'Mise en pause des envois', 0);
