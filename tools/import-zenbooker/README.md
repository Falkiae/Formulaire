# Import des clients Zenbooker + Accountable

Génère un fichier SQL rejouable (clients, adresses, historique des prestations)
et un classeur de contrôle à relire avant l'import.

## Fichiers d'entrée (jamais dans git : données personnelles)

Dans un dossier hors du dépôt :

- `zb.csv` : export clients Zenbooker
- `acc.xlsx` : export Accountable (seul l'onglet « Clients » est lu)
- `jobs.csv` : export « All Jobs » Zenbooker

## Lancer

    pip install phonenumbers openpyxl
    KN_INTERNAL_EMAILS="adresse@interne.be" KN_OWNER_NAMES="Prénom Nom" \
      python3 -I tools/import-zenbooker/build.py <dossier_entrée> <dossier_sortie>

- `KN_INTERNAL_EMAILS` : e-mails internes à écarter (les adresses @keepnew.be le sont toujours).
- `KN_OWNER_NAMES` : noms des fiches d'essai du gérant à écarter.

- `KN_CREW` : `identifiant=Prénom;identifiant=Prénom` quand l'export donne des codes
  d'équipiers au lieu des noms (onglet « Équipiers à identifier » du classeur).
- `KN_GIVE` : `Prénom=Prénom`, les rendez-vous du premier passent au second.
- `KN_BEST` : `openaddress-bewal.csv` (registre officiel des adresses, opendata.bosa.be)
  pour placer les maisons. Sans lui, la plateforme les cherche au besoin.

Sortie : `import-clients-zenbooker.sql` et `controle-import.xlsx`.

## Règles

- Le SQL s'importe après toutes les migrations. Il est rejouable (rien n'est créé deux fois).
- Passé / futur est décidé au moment de l'import : une prestation passée reçoit la
  référence `ZH-…` (terminée, payée, jamais facturée par la plateforme), une
  prestation future `ZB-…` (confirmée, avec son technicien, retrouvé par son prénom parmi les fiches actives).
- Les passages d'abonnement futurs ne sont pas importés : à encoder en abonnement.
- Les contacts sans achat sont marqués désinscrits des e-mails commerciaux.
- À deux sur une prestation : le premier équipier l'a au planning, les autres sont
  notés sur la commande (onglet « À venir à deux »).
- Eau et électricité : « Oui » pour les véhicules à domicile à venir, la question
  a déjà été posée dans Zenbooker.
- Client facturé dans Accountable : marqué comme ancien client (`past_client`).
- Aucune notification sur les téléphones pour le planning repris.
- Le SQL se termine par un tableau de contrôle.
- Rendez-vous répétitifs à venir (abonnements et colonne « Recurring ») : jamais
  importés, ils sont encodés à la main (onglet « Répétitifs à venir exclus »).
  Ceux qui sont déjà passés restent dans l'historique.
- Deux formats de l'export des prestations sont lus : l'export brut et l'export
  « lisible » (colonnes « Job ID », « Assigned to »…). Le second apporte les notes
  et, pour les rendez-vous à venir, le véhicule et les suppléments choisis.
- `suivi.sqlite` (facultatif, base de l'application de suivi) : seulement l'onglet
  « Abonnements à encoder » du classeur. Ses prestations ne sont pas importées,
  elles n'ont pas de client et feraient double emploi avec Zenbooker.
