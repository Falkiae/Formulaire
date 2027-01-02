# Keepnew Booking — Guide d'utilisation du back-office

Accès : `/admin/connexion`.

## Réglages

Les réglages ont leur propre menu, à gauche du contenu (sur téléphone : une
liste dépliable sous la barre du haut), rangé par thème : Entreprise,
Réservation, Facturation, Messages, puis « Diagnostic technique » à part.
Les pages de réglages proprement dites :

- **Coordonnées et paiement** (`/admin/reglages`) : raison sociale, TVA, téléphone, e-mail,
  IBAN et BIC (QR code de paiement du technicien), liens montrés au client
  (page de réservation, conditions générales, avis), signature des e-mails ;
- **Réservation en ligne** (`/admin/reglages/reservation`) : horizon, délai
  minimum, pas des créneaux, marge par rendez-vous, durée maximale, délai de
  modification par le client, créneau gardé, effacement des paniers ;
- **Prix et TVA** (`/admin/reglages/prix`) : remise groupée, TVA,
  ticket ou facture (seuil, services toujours facturés), journal des recettes
  (date de départ, heure du rappel).

Chaque rubrique n'enregistre que ses propres champs. Un nombre laissé vide garde
la valeur en place au lieu de bloquer l'enregistrement.

La page n'en exposait que six : changer un taux de TVA ou un pourcentage de
remise imposait d'ouvrir phpMyAdmin.

Deux règles tiennent cette page :

- **On n'affiche que ce qui agit.** Dix clés de la table `settings` ne sont
  lues par aucun code (`display.timezone`, les `geo.*` autres que la clé OpenRouteService,
  `booking.default_mode`, `booking.auto_advance`,
  `badge.most_requested_min_volume`). Les afficher ferait croire qu'on les
  règle. Elles restent en base, invisibles, jusqu'à ce qu'un code les lise.
- **On parle la langue du métier.** Un taux de TVA se saisit en pour cent, pas
  en points de base ; un seuil de facture en euros, pas en centimes.

`availability.horizon_days` mérite une mention : il commande à la fois le
moteur de disponibilité **et** jusqu'où le calendrier du tunnel laisse le
client avancer. Les deux sont alignés — un client ne peut plus tourner les
pages du calendrier sur des mois que le moteur ne desservira jamais.

## Lancement (Réglages → Lancement)

Page à usage unique, pour le passage de l'ancien outil à la plateforme. Elle
quitte le menu quand les trois étapes sont terminées. Rien ne part tant que le
mode test est actif.

1. **Rappels et Brevo** : « Activer » lève la pause des envois et met en file
   les clients pour Brevo. Seuls les vrais clients avec une adresse e-mail y
   partent ; un client désinscrit y arrive marqué comme désinscrit.
2. **E-mail de bienvenue** : un seul e-mail par client ayant un rendez-vous ou
   un abonnement à venir, avec son lien. Trois versions (un rendez-vous,
   plusieurs, abonnement), modifiables dans Messages aux clients → Lancement.
   « Voir la liste » permet de décocher un client.
3. **Relance des anciens clients** : du lundi au samedi, entre 9 h et 19 h, au
   rythme choisi. Un client qui a repris rendez-vous entre-temps n'est plus
   relancé. « Arrêter » garde le compte de ceux déjà relancés.

La relance avance avec la tâche planifiée (`cron/cron.php`).

## Trajets du mois

Équipe et zones → **Trajets** (administrateurs seulement) prépare les indemnités
de mobilité de la CP 121, technicien par technicien, avec deux montants séparés
pour la fiche de paie : domicile ↔ chantiers (chauffeur ou passager) et entre
chantiers.

- **Ce qui compte** : les prestations terminées, à domicile ou à l'atelier, et
  les tapis pris ou rendus chez un client, dans l'ordre réel. Une prestation
  annulée ou un client absent ne compte pas.
- **Les kilomètres** viennent d'OpenRouteService, par la route et dans le sens du
  trajet : la route la plus courte, si elle prend au plus 4 minutes de plus que la
  plus rapide (au-delà de 100 km, la plus rapide). Une distance mesurée est
  gardée : un mois exporté ne bouge plus. S'il en manque une, la case reste à
  compléter, rien n'est estimé. Un clic sur un jour permet de corriger.
- **Le rythme** : OpenRouteService accepte 40 trajets par minute et 2 000 par jour.
  La tâche planifiée mesure d'avance le mois en cours et le précédent, 30 trajets
  par passage. Chaque trajet n'est demandé qu'une fois.
- **Les montants** : tarif × kilomètres, arrondi une seule fois, au total du mois.
  Entre chantiers, rien jusqu'à 1 km, puis un minimum par trajet.
- **Dans le temps** : tarifs, domicile et rôle portent chacun leur date. Les
  changer ne touche pas les mois précédents.
- Le domicile et le rôle se règlent dans la fiche du technicien, les tarifs et la
  clé dans Réglages → Équipe → Trajets.
- Supprimer définitivement une prestation terminée enlève aussi ses trajets, même
  dans un mois passé : exportez avant.

## Ordre d'affichage du catalogue

Les catégories comme les prestations se réordonnent avec les flèches ▲ ▼ de
chaque ligne ; l'ordre obtenu est celui que verra le client. Le glisser-déposer
reste possible à la souris. Chaque déplacement est enregistré immédiatement, et
un message le confirme — ou avertit en rouge si l'enregistrement a échoué, au
lieu de laisser croire que c'est fait.

L'ordre des catégories n'était pas modifiable du tout : la route et le
contrôleur existaient, aucune interface ne les appelait.

## Navigation

Le menu compte **six entrées**, chacune ouvrant ses propres onglets juste sous
l'en-tête. Un groupe n'apparaît que si votre rôle donne accès à au moins un de
ses onglets — un admin voit les six, un dispatcher trois, un comptable trois.

| Entrée | Onglets |
|---|---|
| **Planning** | Jour · Semaine · Mois |
| **Clients** | Tous les clients · Doublons · Simulateur |
| **Services** | Services · Options et extras |
| **Équipe et zones** | Techniciens · Zones · Ateliers · Compétences |
| **Finances** | Factures · Chiffres · Parcours |
| **Réglages** | Menu à gauche, par thème : Entreprise · Réservation · Facturation · Messages, puis Diagnostic technique |

Sous Planning, changer d'onglet **conserve la période et les filtres affichés** :
depuis la semaine du 3 août filtrée sur un technicien, « Mois » ouvre août avec
le même filtre, pas le mois courant.

## Services (`/admin/catalogue`)

Le pilier, utilisable sans aide technique.

- **Onglets par catégorie** : une catégorie = un onglet, dans l'ordre vu par le
  client. « + Catégorie » en crée une (elle s'ouvre vide, prête pour un premier
  service).
- **Une carte par service** : photo, nom, tailles, options, durée, lieux
  (Domicile / Atelier), prix de départ TVAC. L'interrupteur **En ligne /
  Masqué** retire ou remet le service dans le formulaire, sans rien supprimer.
- **Ordre** : poignée à glisser à la souris, ou flèches ▲ ▼ au clavier et au
  doigt ; enregistré aussitôt.
- **Menu ⋯** : Modifier, Dupliquer (la copie arrive masquée), Supprimer (un
  service déjà commandé est masqué au lieu d'être supprimé).

### Fiche service

Une seule page en quatre parties, avec un seul bouton **Enregistrer** fixé en
bas (il signale les modifications non enregistrées) :

1. **Description** : nom, catégorie, accroche, badge, description, photo.
2. **Tailles et prix** : mode de réservation (créneau immédiat, sur demande ou
   les deux), prix et durée de départ, puis un tableau des tailles avec leur
   **prix final TVAC** et leur durée — plus de « Δ prix » à calculer. Une taille
   peut être masquée ou retirée (masquée automatiquement si déjà commandée).
3. **Options** : toutes les options du catalogue, à cocher ; prix et durée
   modifiables pour ce service.
4. **Lieu et équipe** : à domicile, à l'atelier ou les deux (prix propre à
   l'atelier possible), compétences requises, visibilité.

Enregistrer sans toucher à un prix ne le modifie pas, même d'un centime.

- **Options et extras** (`/admin/extras`) : catalogue central ; on crée l'option
  une fois puis on la coche sur les services.
- **Simulateur** (`/admin/simulateur`, onglet *Clients → Simulateur*) :
  vérifier une configuration et son prix, détail ligne par ligne.

## Planning → Jour (`/admin/dispatch`)

Agenda du jour par technicien. **Glisser-déposer** un rendez-vous d'une colonne à
l'autre pour le réassigner. Pendant le glisser, les zones hachurées montrent la
route avant et après chaque rendez-vous. Trop juste ? Rien n'est enregistré et
le planning propose la première heure possible. « Placer quand même » garde
votre heure, sauf si deux rendez-vous se chevauchent. Même règle dans la vue
Semaine et sur la fiche. Le trajet du matin depuis le domicile du technicien
n'est pas compté.
Cliquer une carte ouvre la **fiche job** (statut, note, photos, historique).

## Clients (`/admin/clients`)

- **Liste** : recherche par nom, téléphone (quel que soit le format), e-mail ou
  commune ; tri par dernière prestation, prochain RDV, total dépensé, nom ou
  date d'ajout ; filtres *RDV à venir*, *Fidèles* (3 prestations terminées et
  plus) et *Sans prestation depuis 1 an* (aucune prestation terminée depuis un
  an et rien de prévu : la liste à relancer).
- **Chiffres** : « Prestations » compte les rendez-vous terminés ; « Total
  dépensé » additionne les commandes terminées, TVA comprise.
- **Fiche** : contact (Appeler, E-mail), origine du client, prestations avec
  leur statut, adresses, notes de l'équipe et derniers messages envoyés.
- **Doublons** (`/admin/clients/doublons`) : fiches qui partagent un e-mail
  (sans tenir compte des majuscules) ou un téléphone (sans tenir compte du
  format). On choisit la fiche à garder et on décoche celles qui ne sont pas la
  même personne. La fusion déplace commandes, adresses, notes, factures,
  consentements et paniers, complète les champs vides de la fiche gardée,
  garde un éventuel désabonnement, laisse une note et une trace dans le journal,
  puis supprime les doublons. Elle est **irréversible**. Le contact Brevo de la
  fiche gardée est remis à jour ; l'ancien contact (autre e-mail) reste dans
  Brevo et peut y être supprimé à la main.

## Équipe (`/admin/techniciens`)

- **La semaine de chacun** : un tableau technicien × jour. Case colorée =
  travaille (heures et nombre de RDV), hachurée = repos, pointillés orange =
  congé ou absence (avec le motif). Flèches pour changer de semaine.
- **Une carte par technicien** : ce qu'il fait maintenant (en route, en cours,
  à l'atelier, journée terminée…), compétences, zones, RDV du jour, remplissage
  de la semaine, prochain congé. Les oublis sont signalés en orange (aucune
  compétence, aucune zone, pas d'accès à l'application terrain).

### Fiche technicien

Un seul bouton **Enregistrer** pour tout :

- **Horaires habituels** : un jour coché = un jour travaillé, avec jusqu'à 3
  plages (« + plage » ; la deuxième coupe une journée entière en matin et
  après-midi). Chaque plage dit **où** il travaille :
  - **Route** : seulement des rendez-vous chez les clients ;
  - **Atelier** : seulement des dépôts à l'atelier (il faut aussi un poste
    libre) ;
  - **Route ou atelier** : les deux restent possibles, le premier rendez-vous
    réservé prend la place.
  Une même journée peut mélanger les trois. Le trajet entre l'atelier et un
  client est compté : un dépôt à l'atelier n'est proposé que s'il a le temps de
  revenir du client précédent, et inversement. Une barre sous le nom du jour
  montre la journée (7 h – 19 h). « Copier lundi » recopie les plages du lundi
  sur les autres jours travaillés. Sans atelier actif, toutes les plages sont
  « Route » et le choix n'apparaît pas.
- **Coordonnées**, **point de départ** (code postal : les coordonnées GPS sont
  cherchées automatiquement pour le calcul des trajets), RDV maximum par jour.
- **Ce qu'il sait faire** (compétences) et **où il intervient** (zones).
- **Application terrain** : compte de connexion, et la case *Actif* pour le
  retirer du planning sans perdre son historique.

**Horaires temporaires** (sous les congés) : une plage en plus des horaires
habituels pour une période, par exemple un samedi matin à l'atelier en
janvier. Elle ne compte qu'entre ses dates, dans le formulaire de réservation
comme dans le planning.

**Congés et absences** s'ajoutent à part, en jours entiers (du … au …
inclus). Si des rendez-vous sont déjà planifiés pendant le congé, un message
orange le signale avec un lien vers ses prestations, pour les confier à
quelqu'un d'autre.

## Zones d'intervention (`/admin/zones`)

- **Une carte par zone** : nombre de codes postaux, déplacement (offert,
  supplément, non desservie), techniciens. Un avertissement orange signale une
  zone sans code postal, sans technicien ou avec un seul technicien.
- **Tester un code postal** : montre ce que verra un client qui le tape
  (desservi ou non, supplément, techniciens qui peuvent y aller).
- **Fiche zone** : nom, codes postaux (une plage comme `4000-4999` ajoute tous
  les codes postaux belges connus entre les deux), déplacement en un choix,
  techniciens. Les remises ou pourcentages déjà en place sont gardés.

## Ateliers (`/admin/ateliers`)

Adresse, heures d'ouverture, postes de travail (autant d'objets traités en même
temps) et **fermetures exceptionnelles** en jours entiers. Une fermeture bloque
désormais vraiment les dépôts et reprises sur tous les postes ces jours-là
(elle était enregistrée, mais le moteur de créneaux l'ignorait).

## Compétences (`/admin/competences`)

Un service qui demande une compétence n'est confié qu'aux techniciens qui l'ont.
Chaque compétence affiche combien de techniciens et de services l'utilisent ;
une compétence demandée par un service mais que personne n'a est signalée.

## Formulaire (`/admin/formulaire`)

Éditer un **brouillon** (champs, options, conditions SI/ALORS) puis **publier** :
la version publiée devient le formulaire du tunnel, sans redéploiement.

## Factures (`/admin/factures`)

- **En haut**, trois chiffres : **À émettre** (en orange : brouillons à
  relire et prestations à facturer), **À encaisser** (montant, nombre de
  factures, ancienneté de la plus vieille) et **Encaissé** ce mois-ci.
- **À émettre** : d'abord les **brouillons** à relire (« Relire et
  émettre »), puis les prestations terminées sans facture (« Préparer la
  facture »). Rien ne part au client sans votre clic. Une prestation non
  terminée ne peut pas être facturée.
- **Factures émises** : recherche (numéro, client, e-mail), filtre par
  **type** (factures complètes, tickets, notes de crédit) et filtres
  *Toutes*, *À encaisser*, *Payées*, *Annulées*. Les factures sont groupées
  par mois (nombre et total du mois), 25 par page. Une ligne par facture :
  numéro, client avec une seule ligne d'état (« Envoyée par e-mail le … »,
  « Envoyée au client par Accountable »…), date, montant, paiement
  (« Payée · QR code », « À encaisser · 4 j »…). Le bouton **Payée** pointe
  un virement reçu (ou un paiement en cash / QR code) ; le paiement attendu
  passe à « payé », sans doublon. Le reste est dans le menu ⋯.
- **Envoi au client** : quand vous émettez une facture (case « L'envoyer au
  client », cochée par défaut), elle part par e-mail avec le **PDF en pièce
  jointe**. Le texte de cet e-mail se modifie dans *Messages aux clients →
  Facture envoyée au client* ; `{{invoice.payment}}` y dit « Payée le … par
  QR code » ou donne l'IBAN et la communication. Sous le nom du client, la
  liste indique « Envoyée par e-mail le … ». Le menu ⋯ propose **Envoyer** ou
  **Renvoyer par e-mail**.
- **Deux formats de PDF** :
  - **ticket TVA** (format ticket de caisse, 80 mm) pour un particulier
    sans numéro de TVA, quand le total est sous 250 € TVAC (seuil dans
    *Réglages → Prix et TVA*) ;
  - **facture complète** (A4) pour une entreprise, un client avec numéro de
    TVA, au-delà du seuil, ou dès que la commande contient un service coché
    dans *Réglages → Prix et TVA → Toujours une facture complète pour*
    (terrasses et polissages au départ), quel que soit le montant.
- **Voir le PDF** (menu ⋯, ou clic sur le numéro) ouvre la facture telle que
  le client la reçoit. L'adresse du siège et l'IBAN se règlent dans
  *Réglages → Coordonnées et paiement* ; un bandeau prévient si l'adresse manque. Pour un
  client B2B, le menu propose aussi le fichier **Peppol (UBL)**.
- **Exporter pour le comptable** :
  - **PDF des factures du mois** : un fichier ZIP avec le PDF de chaque
    facture émise dans le mois, tel que le client l'a reçu, rangé en dossiers
    *Factures*, *Tickets* et *Notes de crédit* (ou une seule série au choix) ;
  - la **liste des factures et tickets** d'un mois (CSV) — numéro, date,
    client, HTVA, TVA, TVAC, avec les totaux ;
  - le **récap des tickets** du mois (PDF ou CSV), pour les tickets émis avant
    la date de départ du journal des recettes. Ensuite : *Finances → Recettes*.

### Recettes du jour (Finances → Recettes)

Le journal des recettes officiel est tenu **dans Accountable**. Keepnew calcule
le montant de chaque jour, à y recopier ; rien n'est envoyé tout seul.

- **Ce qui compte** : les tickets TVA payés, le jour où l'argent est reçu. Un
  ticket réglé plus tard par virement s'ajoute au jour où il est noté payé. Une
  facture complète ne va jamais dans le journal.
- **Chaque soir** (19 h au départ), le montant du jour est prêt et un rappel
  arrive sur le téléphone et dans la cloche des administrateurs et de la
  comptabilité. Rien si le magasin était fermé et que tout est reporté.
- Dans Accountable, sur ordinateur : *Revenus → Journal des recettes*, choisir
  le jour, puis « Recettes journalières », « Aucune vente » (du travail, mais
  aucun ticket payé) ou « Magasin fermé » (aucun rendez-vous). Dans Keepnew,
  **C'est reporté** passe au jour suivant. Les jours se reportent dans l'ordre ;
  une suite de jours sans vente se note d'un coup.
- **À corriger** : un jour déjà reporté dont le montant change (paiement
  corrigé, note de crédit) affiche l'ancien et le nouveau montant, et le motif à
  indiquer dans Accountable.
- **Date de départ** (*Réglages → Prix et TVA*, 1er janvier 2027) : les tickets
  émis avant restent dans le récap mensuel. Rien n'est compté deux fois.

### Brouillon de facture : relire et modifier avant d'émettre

Toute facture commence en **brouillon**, sans numéro. Il est préparé quand la
prestation est terminée (fiche prestation, app technicien, ou la nuit par la
tâche planifiée), et « Marquer terminée » vous y mène directement.

Sur l'écran du brouillon, tout ce qui est imprimé se modifie :

- **Facturé à** : particulier ou entreprise, nom ou raison sociale, contact,
  n° de TVA (contrôlé), adresse, e-mail de facturation, « facture complète ».
- **Lignes** : intitulé (par ex. celui demandé par le client), quantité, prix
  unitaire **TVAC**, taux de TVA ; ajouter une ligne, une remise, en retirer.
  Les totaux se recalculent en direct. Si le total ne correspond plus à la
  prestation, un message le signale : le paiement attendu se règle sur la
  fiche prestation.
- **Remarque** imprimée sous les montants (bon de commande, période…).

L'en-tête reste visible en haut de l'écran avec trois boutons : **Aperçu
PDF** (enregistre et ouvre le PDF marqué BROUILLON dans un nouvel onglet),
*Enregistrer* et **Émettre la facture**. Sur téléphone et tablette,
*Enregistrer* et *Émettre* sont dans une barre fixée en bas.

La colonne de droite dit ce qui se passera : **Sera émise comme** (ticket ou
facture complète, et le numéro qu'elle recevra), **Envoi** (vous par e-mail,
ou Accountable), **Paiement** et **Prestation** (avec l'écart éventuel de
montant). L'émission donne le numéro suivant de la série et fige la facture.
En dessous : *Reprendre depuis la prestation* (annule vos modifications) et
*Supprimer le brouillon*.

Tant que vous ne l'avez pas modifié, le brouillon suit la prestation (lignes,
remise, « Facturer à »). Une fois modifié, il garde vos changements.

## Chiffres (`/admin/rapports`)

Choisir **Mois**, **Trimestre** ou **Année** et avancer avec les flèches. Le
chiffre d'affaires compte les **prestations terminées, à la date de la
prestation** (TVAC), comparé à la même période un an plus tôt. S'y ajoutent les
prestations déjà réservées d'ici la fin de la période, le panier moyen et la
part de clients revenus. Le graphique montre l'année mois par mois (survol :
montant et nombre de prestations ; clic : ouvre le mois), avec un tableau
dépliable. Puis le chiffre d'affaires par catégorie de service et par
technicien, et la conversion de la réservation en ligne.

## Parcours (`/admin/parcours`)

Finances → **Parcours** (administrateurs) : combien de personnes visitent le
site, ouvrent le formulaire, réservent, et à quelle étape les autres
s'arrêtent. Par semaine, mois ou année.

- Cliquer sur une étape ouvre le détail : hors zone, sans eau ni électricité,
  aucun créneau libre, erreur affichée…
- Une ouverture du formulaire = une ligne, à son étape la plus avancée. La même
  personne qui revient plus tard compte deux fois.
- Une demande de devis saute l'étape Rendez-vous.
- **Rien n'est rétroactif** : les chiffres commencent le jour de la mise en
  ligne ; les visites, le jour où le site est mis à jour lui aussi.
- Ne sont pas comptés : les robots, l'équipe connectée au bureau ou à l'app dans
  le même navigateur, les adresses d'essai du site.
- « Accès direct ou inconnu » : adresse tapée, favori, ou provenance non
  transmise par le navigateur.
- Aucun cookie, aucun nom, e-mail, téléphone ni adresse IP dans ces chiffres. La
  clé qui relie les étapes d'une ouverture est effacée par la tâche planifiée.

## Terminer une prestation, paiement et facture (fiche prestation)

- **Marquer terminée** ouvre un petit encadré : mode de paiement (QR code,
  Virement, Cash, Sur facture ou *Pas encore*), montant (le total par défaut).
  « Terminer la prestation » fait tout d'un coup : statut, message
  « Intervention terminée », paiement, puis ouvre le **brouillon de facture**
  à relire et émettre.
- Même règle que l'app technicien : QR code et cash sont **payés** ; virement
  et « sur facture » restent **en attente**.
- L'encadré **Paiement · Facture**, sous les prestations, permet ensuite de :
  *Noter le paiement* s'il manque, *Marquer payé* un virement reçu, relire le
  brouillon, ouvrir la facture en PDF ou la renvoyer par e-mail.

### Facturer à (entreprise, n° de TVA, autre adresse)

Le client ne donne pas son n° de TVA à la réservation. On le complète au
moment de terminer :

- **Fiche prestation** : dans « Marquer terminée », l'encadré **Facturer à**
  s'ouvre de lui-même quand on choisit *Sur facture* (case « Modifier » pour
  les autres modes). Tant que la facture n'existe pas, le même encadré est
  aussi dans **Paiement · Facture**.
- **App technicien** : sur l'écran de fin, « Facture au nom d'une
  entreprise ? » s'ouvre quand on choisit *Sur facture*.
- Champs : particulier ou entreprise, raison sociale, n° de TVA (format belge
  contrôlé, clé incluse), adresse de facturation (par défaut celle de
  l'intervention), e-mail pour la facture (par ex. la comptabilité du client).
  Tout est enregistré sur la fiche client et prérempli la fois suivante.
- Un n° de TVA mal tapé est refusé et **rien n'est clôturé** : on corrige et
  on revalide.
- Depuis l'app technicien, la fin de prestation prépare le brouillon : le
  bureau le relit et l'émet depuis Finances → Factures.

### Facture complète pour un particulier

Dans l'encadré **Facturer à** (fiche prestation et app technicien), la case
**« Le client veut une facture complète »** donne une facture `F` même pour un
petit montant. Elle disparaît quand « Entreprise » est coché : une entreprise
reçoit toujours une facture complète. Si le client la demande après avoir reçu
un ticket : *Corriger la facture* (note de crédit), cochez la case, émettez.

### Numérotation des factures

Trois séries, sans trou, remises à 1 chaque année. Leur format se règle dans
**Réglages → Comptabilité** (`{AAAA}` = l'année, `{00000}` = le numéro sur
5 chiffres) :

- **F** — factures complètes (toute entreprise ou n° de TVA, tout montant de
  250 € ou plus, service toujours facturé, ou « facture complète » demandée) : `INV / 2027 / 00001`… ;
- **T** — tickets TVA (particulier sans n° de TVA, moins de 250 €) :
  `T2027-00001`… ;
- **NC** — notes de crédit : `NC2027-00001`…

Ne changez un format qu'en début d'année. La remise à zéro de test
(Réglages → Diagnostic) remet les compteurs à 0.

La facture garde une copie du nom, de l'adresse et du n° de TVA au jour de
son émission : modifier la fiche client ensuite ne la change pas. L'export
comptable (Finances → Factures) se filtre par série ; les notes de crédit y
figurent en négatif.

### Accountable

Activé dans **Réglages → Comptabilité** (désactivé par défaut) :

- chaque facture **F** et chaque note de crédit qui l'annule part en PDF vers
  l'adresse d'import d'Accountable (`revenue@accountable.eu`), **depuis
  info@keepnew.be** — l'adresse de connexion à Accountable, sinon la facture
  est ignorée. Elle arrive dans « Factures à valider » ;
- **sur facture** (pas encore payée) : Keepnew n'envoie rien au client. Vous
  validez puis envoyez depuis Accountable, qui suit aussi le paiement et les
  rappels ;
- **déjà payée** (QR, virement, cash) par un particulier : Keepnew envoie la
  facture au client et en dépose une copie dans Accountable (à marquer payée
  là-bas) ;
- **entreprise avec un n° de TVA belge** : toujours depuis Accountable, **par
  Peppol**, même déjà payée sur place (à marquer payée là-bas). Keepnew
  n'envoie rien au client ;
- **entreprise sans n° de TVA** : « Émettre la facture » s'arrête et demande
  le numéro, ou de cocher « Ce client n'a pas de n° de TVA » (association,
  copropriété…) ;
- les **tickets T** ne partent jamais vers Accountable : leur total de chaque
  jour se recopie dans son journal des recettes, depuis *Finances → Recettes*
  (avant la date de départ : récap des tickets du mois) ;
- un envoi en échec est retenté par la tâche planifiée (5 essais), et peut
  être relancé à la main : ⋯ → *Envoyer à Accountable*. La liste des factures
  indique « Transmise à Accountable le … » ou l'échec.

Dans Accountable, réglez l'import pour **ne pas renuméroter** les factures
importées : le numéro Keepnew fait foi. Les notes de crédit des tickets ne
partent pas : la série NC aura donc des trous côté Accountable.

### Corriger une facture déjà émise (note de crédit)

Une facture émise ne se modifie pas. Fiche prestation → **Paiement ·
Facture** → **Corriger la facture** (ou Finances → Factures → ⋯ →
*Corriger (note de crédit)…*) :

1. un **motif** (facultatif, imprimé sur la note de crédit) ;
2. **Facturer à** : corrigez le nom, la TVA, l'adresse ou l'e-mail si c'est
   l'erreur ;
3. **Préparer tout de suite la facture corrigée** (coché par défaut).

« Annuler par une note de crédit » crée la note `NC…` (mêmes lignes et
montants que la facture annulée), l'envoie au client avec son PDF, puis ouvre
le **brouillon** de la facture corrigée : changez ce qu'il faut (intitulés,
prix, client), puis émettez-la. Si vous décochez la case, la prestation
redevient modifiable et attend dans *À émettre* (« Préparer la facture »). Une commande dont la facture a été
annulée n'est **pas** refacturée automatiquement : elle attend dans
*À émettre*.

Le paiement déjà reçu reste acquis : la facture corrigée est émise « payée ».
Le message envoyé avec la note de crédit se modifie dans Messages aux
clients (« Note de crédit envoyée au client »). Pour une entreprise, le
fichier Peppol (UBL) de la note de crédit est au format *CreditNote*.

## Modifier une commande déjà planifiée

Depuis la fiche d'un rendez-vous (Planning → cliquer un rendez-vous), le bloc
**Prestations** permet de corriger un prix ou une quantité, d'ajouter une
prestation du catalogue ou **sur mesure** (libellé et prix libres), d'en retirer
une, d'**ajouter ou retirer un extra** sur chaque prestation. Sous-total et total
se recalculent à chaque modification.

**Donner une remise** : bouton **+ Remise**, en euros ou en pourcentage, TVA
comprise. Il se trouve à deux endroits :

- dans **Nouvelle prestation**, sous la liste des prestations : le client reçoit
  le bon prix dès le premier message, et un rendez-vous qui se répète porte la
  remise à chaque date. Elle s'ajoute à la remise groupée éventuelle ;
- sur la **fiche**, sous le total : elle remplace la remise déjà en place. Un
  code promo appliqué est alors retiré.

Une remise de 10 € retire exactement 10,00 € du total, jusque sur la facture.
Elle n'est plus modifiable une fois la facture émise.

**Tous les montants sont TVA comprise**, comme dans le catalogue : vous saisissez
le prix client, la TVA est calculée pour vous.

**Le total est toujours la somme des prix affichés** : 150 € + 2 × 90 € + 15 €
font 345,00 €, pas 345,01 €. Le catalogue étant enregistré hors TVA, la base
HTVA est ajustée d'un ou deux centimes quand il le faut : sur la facture
complète, une ligne **« Arrondi TVA »** (−0,01 € par exemple) le montre ; elle
n'apparaît ni sur le ticket ni dans l'écran d'édition du brouillon (elle est
recalculée à chaque enregistrement). Dans environ un cas sur six, aucun HTVA ne
donne exactement le total : la TVA s'écarte alors d'un centime du calcul
« HTVA × 21 % ».

Deux limites voulues : une commande **déjà facturée** n'est plus modifiable (la
raison s'affiche en clair — passez par un avoir), et on ne peut pas retirer la
dernière prestation (annulez la commande à la place).

Ajouter une prestation **allonge le rendez-vous**. Si la nouvelle durée
chevauche l'intervention suivante du technicien, un message vous le signale :
replanifiez depuis le même écran.

Pour une prestation qui a plusieurs tailles (canapé, matelas, véhicule…),
**Modifier** fait apparaître sous son nom un choix **« Changer la taille »** :
prix et durée repartent du catalogue pour la nouvelle taille, les extras
restent.

### Modifiée sur place par le technicien

Le technicien peut, lui aussi, corriger la commande chez le client (voir
*App technicien*). Vous le voyez à trois endroits :

- **Accueil → À traiter** : une ligne « Modifiée sur place » pendant 48 h, avec
  qui, quand, et l'ancien et le nouveau total ;
- **historique de la prestation** : le détail (« Canapé 1 à 3 places → 4 à 5
  places ; ajouté : 2 × matelas… ») ;
- **fiche client** : la même phrase en note.

Le total, la durée dans le planning et le brouillon de facture sont déjà à jour.

## App technicien (`/tech`)

Les comptes « technicien » sont redirigés vers leur app terrain : planning,
pointage, statuts, photos, signature, encaissement.

**Pour qu'un technicien puisse se connecter, il lui faut deux choses :** un
compte de rôle « technicien » *et* une fiche technicien rattachée à ce compte.
Le plus simple est de partir de *Utilisateurs → + Nouveau compte* : choisissez
le rôle « Technicien », le bloc « Fiche technicien » apparaît et crée la fiche
automatiquement. Si la fiche existe déjà, sélectionnez-la dans la même liste.

Un compte sans fiche est signalé par « ⚠ sans fiche technicien » dans la liste
des utilisateurs, et sa connexion est refusée avec un message explicite.

Pensez ensuite à compléter, sur la fiche (*Techniciens*), ses **compétences**,
ses **zones** et ses **disponibilités** : sans elles, le moteur ne lui attribue
aucun rendez-vous et son planning reste vide.

**Modifier la prestation sur place.** Sur l'écran du rendez-vous et sur « Fin
d'intervention », le bouton **Modifier la prestation** permet au technicien de
changer la taille, le nombre et les options de chaque prestation, d'en ajouter
une du catalogue (aux prix du site) ou une « Autre » à prix libre (TVAC), ou
d'en retirer une. Le total à payer suit ; l'écran de fin affiche « Modifiée sur
place », ce qui a changé et l'ancien total barré. Le technicien ne peut plus
saisir un montant libre : une remise passe par le bureau. Impossible une fois la
facture émise ou la commande annulée.

## Réglages

Les barèmes et seuils (TVA, remise cumul, délais de
réservation, fournisseurs) vivent dans la table `settings` — jamais en dur.

## Jeu de rendez-vous de démonstration

`Réglages → Diagnostic` propose de remplir le planning de rendez-vous fictifs,
pour vérifier que les vues Jour / Semaine / Mois, la carte et les filtres
tiennent la charge sans attendre d'avoir de vrais clients.

Ces données sont écrites dans la **vraie** base. Deux garde-fous, et ils sont
la raison d'être de cet outil :

- **Tout est marqué.** Les commandes portent une référence `KN-DEMO-……` et les
  clients une adresse en `@demo.invalid` — un domaine que la RFC 2606 réserve
  et qu'aucun serveur ne peut livrer, donc une notification partie par accident
  ne touchera jamais personne.
- **Tout se retire.** Un second bouton supprime exactement ce que le premier a
  créé, et rien d'autre.

Un créneau déjà occupé par une vraie intervention est **sauté** : le jeu
d'essai ne masque ni ne concurrence le travail réel.

Deux choses à savoir :

- Tant qu'elles sont en base, ces commandes **comptent dans les rapports**
  (chiffre d'affaires, conversion, annulations) et dans la liste des clients.
  Retirez-les avant de lire vos chiffres.
- Les états « en route » et « en cours » n'apparaissent que si la génération a
  lieu pendant les heures ouvrées. Marquer « en cours » une intervention à 22 h
  serait faux, et un back-office rempli de statuts impossibles ne prouve rien.

La logique de placement (`Keepnew\Admin\DemoPlanner`) est une classe pure,
testée sans base : pas de chevauchement pour un même technicien, heures
ouvrées, pas de dimanche, statuts cohérents avec la date, et jeu reproductible
à graine donnée.
