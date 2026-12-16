# 17 — Brevo : contacts, relances, e-mails et SMS

L'application reste maître des réservations et du moment des messages.
Brevo reçoit une copie à jour de chaque client et un événement à chaque étape,
pour la segmentation et les scénarios de relance. Il peut aussi expédier les
e-mails et SMS de l'application.

Une réservation ne dépend jamais de Brevo : tout passe par une file
(`brevo_sync_queue`) que le cron vide chaque minute, avec réessais (2, 4, 8…
minutes, jusqu'à 6 h d'écart, 8 essais).

## Mise en route (compte Brevo neuf)

1. Migrations 008 et 009 appliquées (phpMyAdmin).
2. Dans Brevo : authentifier le domaine (SPF, DKIM, DMARC), créer l'expéditeur
   `MAIL_FROM_ADDRESS`, acheter des crédits SMS, et générer une clé API
   (SMTP & API → Clés API).
3. Dans `.env` :
   ```ini
   APP_KEY=…            # 24+ caractères aléatoires : protège l'adresse des retours
   BREVO_API_KEY=xkeysib-…
   BREVO_SENDER=Keepnew # expéditeur des SMS, 11 caractères max.
   SMS_PROVIDER=brevo   # pour envoyer les SMS par Brevo
   ```
4. Admin → Réglages → Brevo :
   - « Préparer le compte » crée les champs de fiche, le dossier Keepnew, les
     la liste Clients, et branche les retours (webhooks) ;
   - cocher « Synchroniser » (et « Envoyer les e-mails par Brevo » si voulu) ;
   - « Envoyer tous les clients existants » une fois.

## Ce que Brevo reçoit

**Fiche client** (recalculée à chaque changement, jamais incrémentée) :
`KEEPNEW_ID`, `TYPE_CLIENT` (particulier / entreprise / prospect), `SOCIETE`,
`TVA`, `CODE_POSTAL`, `LOCALITE`, `SMS`, `PREMIERE_PRESTATION`,
`DERNIERE_PRESTATION`, `PROCHAIN_RDV`, `DERNIERE_RESERVATION`,
`NB_PRESTATIONS`, `CA_TOTAL`, `PANIER_MOYEN`, `DERNIERE_CATEGORIE`,
`DERNIERE_FORMULE`, `DERNIER_MODE`, `STATUT_DERNIERE_COMMANDE`,
`DEVIS_EN_ATTENTE`, `CODE_PROMO`, `SOURCE` (utm / référent), `AVIS_DEMANDE`,
`PROCHAINE_RELANCE`, et `DERNIER_<CODE>` par catégorie (`DERNIER_CANAPE`,
`DERNIER_MATELAS`, `DERNIER_VEHICULE`…).

**Événements** (déclencheurs de scénarios) : `demande_recue`,
`reservation_confirmee`, `rendez_vous_deplace`, `reservation_annulee`,
`prestation_terminee`, `avis_demande`, `panier_abandonne` (avec
`lien_reprise`, seulement pour quelqu'un qui est déjà client), `relance_prestation` (délai de la catégorie atteint, une seule
fois, jamais si un rendez-vous de la même catégorie est déjà prévu).

Les données de démonstration (`KN-DEMO-…`, `@demo.invalid`) ne partent jamais.

**Prospects (RGPD).** Une personne qui abandonne une réservation sans être
cliente n'entre jamais dans Brevo : ni fiche, ni liste, ni événement. Sa
relance unique part comme un e-mail ponctuel. Ses coordonnées sont effacées du
panier 7 jours après la relance (ou après leur saisie s'il n'y a pas eu de
relance), et son adresse disparaît du journal des envois au même moment
(`CartService::forgetStaleContacts`, lancé par le cron).

## Éviter les doublons

Un message envoyé par l'application ET par un scénario Brevo arrive deux fois.
Pour chaque message, choisir un seul expéditeur :
- confirmations, rappels, déplacement, annulation : l'application (délais
  réglés dans Admin → Notifications, recalculés si le rendez-vous bouge) ;
- relance de panier : le modèle « Panier abandonné » de l'application (un
  scénario Brevo ne toucherait que les clients déjà connus, pas les prospects) ;
- relances à 4 / 12 mois, avis, offres : scénarios Brevo.

## Modèles Brevo

Un e-mail de l'application peut utiliser un modèle conçu dans Brevo
(Admin → Notifications, « Modèle Brevo n° »). Les variables sont les mêmes,
préfixées par `params` : `{{ params.customer.first_name }}`,
`{{ params.job.day }}`, `{{ params.job.services }}`,
`{{ params.booking.manage_url }}`. Si le modèle échoue, le texte de
l'application part à la place.

## Retours

`POST /webhooks/brevo/<clé>` (clé dérivée de `APP_KEY`) enregistre le sort de
chaque message (délivré, ouvert, rebond…, visible dans le panneau du
rendez-vous) et signale les adresses inutilisables sur la fiche du rendez-vous
et dans Admin → Brevo. Corriger l'e-mail du client efface l'alerte.
