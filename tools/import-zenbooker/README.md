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

Sortie : `import-clients-zenbooker.sql` et `controle-import.xlsx`.

## Règles

- Le SQL s'importe après toutes les migrations. Il est rejouable (rien n'est créé deux fois).
- Passé / futur est décidé au moment de l'import : une prestation passée reçoit la
  référence `ZH-…` (terminée, payée, jamais facturée par la plateforme), une
  prestation future `ZB-…` (confirmée, sans technicien).
- Les passages d'abonnement futurs ne sont pas importés : à encoder en abonnement.
- Les contacts sans achat sont marqués désinscrits des e-mails commerciaux.
