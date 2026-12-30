# Adresses belges (BeST Address)

Le formulaire propose les **localités** du code postal (premier écran) et des
**suggestions de rues** pendant la saisie de l'adresse (étape Coordonnées).
La saisie libre reste toujours possible.

## Source

BeST Address, le registre fédéral des adresses (données ouvertes BOSA),
fichier Wallonie : `https://opendata.bosa.be/download/best/openaddress-bewal.zip`.
Seules les provinces couvertes sont gardées : Liège (4000-4999), Namur
(5000-5999) et Luxembourg (6600-6999).

## Installation

1. phpMyAdmin → Importer `database/migrations/010_adresses_best.sql` (tables vides).
2. phpMyAdmin → Importer `database/geo/best-liege-namur-luxembourg.sql` (données, ~1,5 Mo).

La version importée est notée dans le réglage `geo.best_version`.

## Mise à jour (quelques fois par an)

```sh
curl -O https://opendata.bosa.be/download/best/openaddress-bewal.zip
unzip openaddress-bewal.zip
php -d memory_limit=1G bin/best-import.php openaddress-bewal.csv \
    > database/geo/best-liege-namur-luxembourg.sql
```

Puis réimporter ce fichier dans phpMyAdmin : il remplace tout le contenu des
deux tables.

## Position des codes postaux

`config/postal-points.php` donne le centre habité de chaque code postal belge
(moyenne des adresses). Il sert à estimer la route quand l'adresse n'est pas
connue. Il ne dépend pas de la base ; pour le refaire :

```sh
php bin/postal-points.php openaddress-bewal.csv openaddress-bevlg.csv openaddress-bebru.csv \
    > config/postal-points.php
```

## Position des rues

`config/street-points.tsv` donne le milieu et l'étendue de chaque rue des trois
provinces. Il sert à refuser la rue du même nom d'une autre commune, que la
recherche sur la carte (Nominatim) propose quand elle ne connaît pas le numéro :

- la position trouvée est dans la rue, à 500 m près : elle est gardée ;
- sinon, c'est le milieu de la bonne rue qui est retenu ;
- rue absente du registre : le code postal du résultat doit correspondre.

`AddressCheck` recontrôle une seule fois les positions déjà enregistrées (tâche
planifiée et page Trajets) et remet au milieu de leur rue celles qui en sont loin. Pour
tout recontrôler, supprimer les réglages `geo.checked.addresses` et
`geo.checked.technician_homes`. Pour refaire le fichier :

```sh
php -d memory_limit=1G bin/street-points.php openaddress-bewal.csv > config/street-points.tsv
```

## API

- `GET /api/zones/check?postal=4600` renvoie aussi `localities` (la principale d'abord).
- `GET /api/addresses/streets?postal=4600&q=rue de` renvoie au plus 8 rues
  (insensible aux accents et aux majuscules), avec leur localité.
