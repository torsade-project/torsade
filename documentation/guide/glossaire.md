<!-- torsade/documentation/guide/glossaire.md -->

# Glossaire

Les termes du réseau et de Torsade employés dans ce guide, par ordre alphabétique. Chacun renvoie à la page qui l'utilise.

## Accès

Mode d'un port qui ne transporte qu'un VLAN, non étiqueté : celui de la machine branchée. Un port en accès peut porter en plus un VLAN voix. Voir [équipements et ports](equipements-et-ports.md).

## Adresse de diffusion

Dernière adresse d'un sous-réseau, qui s'adresse à toutes ses machines : elle n'est jamais attribuée. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## Agrégat

Groupe de ports d'un même équipement qui fonctionnent comme un seul lien, plus rapide et redondant. Ses ports peuvent être sur plusieurs membres d'une stack. Dans Torsade, le mode et les VLAN se règlent sur l'agrégat, pas sur ses ports. Voir [équipements et ports](equipements-et-ports.md).

## AOC

Câble optique actif : une fibre livrée avec ses émetteurs, qui se branche directement dans deux ports SFP+ ou QSFP+. Il va d'un port à l'autre sans traverser de panneau. Voir [liaisons](liaisons.md).

## Bloc (d'une façade)

Suite de ports dessinés ensemble sur la façade d'un membre, sur une ou deux rangées. Un changement de connecteur commence toujours un bloc ; on peut aussi en couper un avant un port, pour mettre à part un port d'administration. Voir [équipements et ports](equipements-et-ports.md#comment-les-ports-sont-placés).

## Bloc d'adressage

Préfixe IPv4 réservé à l'organisation (par exemple `10.0.0.0/8`) ou à un site (`10.1.0.0/16`), dans lequel se rangent les sous-réseaux. Le bloc d'un site est l'enveloppe de tous ses sous-réseaux, pas le réseau d'un de ses VLAN ; un site sans plan hiérarchique peut n'en avoir aucun. Il fait partie de la norme. Voir [norme](norme.md).

## Brassage

Action de relier un port de panneau à un port d'équipement par un cordon. Voir [câblage](cablage.md).

## Câble capillaire

Câble fixe, posé dans les murs, qui relie une prise murale à un port d'un panneau de brassage. Il se saisit une fois, souvent avec les prises en série. Voir [câblage](cablage.md).

## Catalogue des VLAN

Liste des VLAN normalisés de l'organisation : numéro, nom et rôle. Chaque VLAN d'un site peut y être rattaché. Voir [norme](norme.md).

## Catégorie de câble

Qualité d'un câble, imprimée sur sa gaine : Cat. 5e à Cat. 8 pour le cuivre, OM1 à OM5 pour la fibre multimode, OS1 à OS2 pour la fibre monomode. Elle borne le débit et la distance. Voir [liaisons](liaisons.md#support-et-catégorie).

## Chemin câblé

Chemin physique entre deux ports, déduit des cordons, des capillaires et des rocades : un port brassé vers une prise sur laquelle un autre port est branché lui est câblé (« par PB-B 13 › B.13 »), comme deux ports brassés aux deux bouts d'une rocade (« par PB-A 3 › R-01 › PB-B 3 »). Quand une liaison relie ces deux ports, c'est son chemin physique ; sinon, Torsade signale un écart, sauf entre deux membres d'un même équipement. Voir [câblage](cablage.md).

## Chemin d'une prise

Suite qui va d'une prise murale jusqu'au réseau : l'équipement branché sur la prise s'il y en a un, la prise, le port de panneau, l'équipement et le port au bout du cordon, puis mode et VLAN de ce port (« Accès 10, voix 30 »). Voir [câblage](cablage.md).

## CIDR

Notation d'un réseau par son adresse et la longueur de son préfixe : `10.10.20.0/24` désigne les 256 adresses de `10.10.20.0` à `10.10.20.255`. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## Configuration effective

Mode et VLAN d'un port tels qu'ils s'appliquent : ceux du port, ou ceux de son agrégat s'il en fait partie. Les écarts d'une liaison comparent les configurations effectives de ses deux bouts. Voir [liaisons](liaisons.md).

## Cordon de brassage

Câble court et mobile, dans la baie, qui relie un port de panneau à un port d'équipement. Il peut avoir une couleur. Voir [câblage](cablage.md).

## Cordon de prise

Cordon mobile, côté bureau, qui branche le port d'un équipement sur une prise murale de son site : une borne Wi-Fi, un téléphone, un petit switch de salle de réunion. Une prise n'a qu'un cordon de prise, et un port n'a qu'un cordon, de brassage ou de prise. Voir [câblage](cablage.md).

## Cordon entre panneaux

Cordon mobile, de l'avant d'un port de panneau à l'avant d'un autre, qui enchaîne deux rocades dans un local intermédiaire ou relie deux prises. Sa saisie est facultative. Voir [câblage](cablage.md#brasser-vers-un-panneau).

## DAC

Câble direct en cuivre, aux connecteurs SFP+ ou QSFP+ moulés, pour relier deux équipements proches, souvent dans la même baie. Il ne traverse pas de panneau. Voir [liaisons](liaisons.md).

## Découpage type

Partie de la règle d'adressage qui découpe chaque sous-réseau de VLAN en plages (infrastructure, adresses fixes, DHCP…), exprimées en décalages depuis l'adresse réseau. Voir [norme](norme.md).

## Double authentification

Second facteur de connexion : un code à six chiffres donné par une application d'authentification, en plus du mot de passe. Voir [premiers pas](premiers-pas.md).

## Écart

Décalage entre la norme et l'existant, ou incohérence entre deux objets déclarés, signalé avec sa raison. Un écart est calculé à l'affichage et ne bloque jamais une saisie. Voir [écarts](ecarts.md).

## État déclaré

Ce que les utilisateurs ont saisi dans Torsade, et non ce qu'un outil aurait mesuré sur le réseau. Torsade ne scanne rien. Voir [notions](notions.md).

## Étiqueté

Se dit d'un VLAN transporté avec son numéro dans chaque trame, ce qui permet à un même câble de porter plusieurs VLAN. Un port en trunk porte des VLAN étiquetés ; le VLAN voix d'un port en accès est étiqueté. Voir [équipements et ports](equipements-et-ports.md).

## Façade

Dessin d'un membre d'un équipement, ses ports placés comme sur le boîtier, avec leur VLAN, ce qui les utilise et leurs écarts. Elle est déduite des ports et se corrige membre par membre. Voir [équipements et ports](equipements-et-ports.md#lire-la-façade-dun-équipement).

## Journal

Historique en lecture seule de toutes les créations, modifications et suppressions, et des événements de connexion : qui, quand, quoi, avant et après. Les entrées sont supprimées au terme de leur durée de conservation, un an par défaut. Voir [comptes et journal](comptes-et-journal.md).

## LACP

Protocole par lequel deux équipements négocient un agrégat de liens. Un agrégat est LACP ou statique. Voir [équipements et ports](equipements-et-ports.md).

## Liaison

Connexion entre deux ports de deux équipements, quel que soit le chemin physique qu'elle emprunte. Un port n'a qu'une liaison. Voir [liaisons](liaisons.md).

## Liaison agrégée

Ensemble des liaisons qui relient les ports de deux agrégats, affiché comme une seule liaison. Voir [liaisons](liaisons.md).

## Local technique

Local qui abrite des switchs, des panneaux de brassage ou une baie. Voir [sites et lieux](sites-et-lieux.md).

## Membre

Boîtier physique d'un équipement. Un switch seul a un membre ; une stack en a plusieurs. Les ports appartiennent aux membres. Voir [équipements et ports](equipements-et-ports.md).

## Modèle d'équipement

Description des ports d'un type de machine, par groupes : nombre, motif de nom, connecteur, débit, PoE. Les ports d'un membre sont copiés de son modèle. Voir [équipements et ports](equipements-et-ports.md).

## Natif

VLAN non étiqueté d'un port en trunk : les trames sans numéro de VLAN lui appartiennent. Un trunk a au plus un VLAN natif. Voir [équipements et ports](equipements-et-ports.md).

## Non étiqueté

Se dit d'un VLAN transporté sans numéro dans les trames : le VLAN d'un port en accès, ou le VLAN natif d'un trunk. Voir [équipements et ports](equipements-et-ports.md).

## Norme

Conventions de l'organisation : catalogue des VLAN, blocs d'adressage, règle d'adressage. Elle s'oppose à l'existant, et leurs différences sont les écarts. Voir [norme](norme.md).

## Numérotation en colonnes, en rangées

Les deux façons de numéroter les ports d'un boîtier sur deux rangées. En colonnes, le port 2 est sous le port 1, et le 3 à côté du 1 ; en rangées, la première moitié des ports est en haut, l'autre en bas. Voir [équipements et ports](equipements-et-ports.md#disposer-la-façade-dun-membre).

## OM et OS

Catégories des fibres optiques. OM1 à OM5 : fibres multimodes, pour les courtes distances, dans un bâtiment ou entre bâtiments voisins. OS1, OS1a et OS2 : fibres monomodes, pour les longues distances. Deux équipements reliés par une fibre ont des modules faits pour elle : une liaison monomode ne passe pas par une rocade multimode. Voir [liaisons](liaisons.md#support-et-catégorie).

## Panneau de brassage

Panneau de la baie dont chaque port reçoit, à l'arrière, le câble capillaire d'une prise ou un lien de rocade ; à l'avant, un cordon le relie à un port d'équipement ou à un autre port de panneau. Voir [câblage](cablage.md).

## Passerelle

Adresse du routeur ou du pare-feu dans un sous-réseau, par laquelle les machines sortent de ce sous-réseau. Elle n'est jamais dans une plage DHCP. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## Plage DHCP

Plage d'adresses qu'un serveur DHCP distribue dynamiquement. Une adresse fixe n'y est pas acceptée ; une réservation DHCP, si. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## Plage fixe, plage réservée

Plage d'un sous-réseau destinée aux adresses fixes, ou mise de côté (infrastructure, usage futur). La prochaine adresse libre est cherchée d'abord dans les plages fixes, jamais dans une plage réservée. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## Plan d'adressage

Dessin d'un sous-réseau, une case par adresse, comme les ports d'un panneau ; chaque état a sa forme. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## PoE

Alimentation électrique fournie par le port d'un switch à travers le câble réseau (téléphone, borne Wi-Fi, caméra). Torsade l'enregistre par type de norme IEEE. Voir [équipements et ports](equipements-et-ports.md).

## Préfixe

Longueur, en bits, de la partie réseau d'une adresse : `/24` pour 256 adresses, `/16` pour 65 536. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## Prise murale

Prise réseau d'un bureau, libellée sur son étage (« B.15 ») et reliée par son câble capillaire à un port de panneau. Voir [câblage](cablage.md).

## Règle d'adressage

Règle facultative qui dit comment l'organisation numérote ses réseaux : un bloc par site selon son numéro, un sous-réseau par VLAN selon son VID. Sans niveau de site, pour une installation à un seul site, les sous-réseaux de VLAN sont rangés par VID directement dans le bloc de l'organisation. Torsade s'en sert pour proposer des valeurs et signaler des écarts. Voir [norme](norme.md).

## Réservation DHCP

Adresse que le serveur DHCP donne toujours à la même machine, reconnue par sa MAC. Elle peut se trouver dans une plage DHCP. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## Rocade

Câble posé à demeure entre deux panneaux de brassage d'un même site, d'un bâtiment, d'un local ou d'une baie à l'autre, souvent en fibre. Chacun de ses liens joint l'arrière d'un port du premier panneau à l'arrière d'un port du second. Voir [câblage](cablage.md#les-rocades).

## Rôle

Droits d'un compte : `reader` consulte, `editor` consulte et modifie les données du réseau, `admin` fait tout, comptes et journal compris. Voir [premiers pas](premiers-pas.md).

## Schéma physique, schéma logique

Dessins d'un site générés depuis les données : le physique montre les équipements, leurs lieux, leurs liaisons et les panneaux de brassage que traverse leur câblage ; le logique, les sous-réseaux et les équipements qui y sont branchés. Voir [schémas](schemas.md).

## Stack

Plusieurs switchs reliés et administrés comme un seul : un nom, une configuration, une adresse d'administration. Dans Torsade, c'est un équipement à plusieurs membres. Voir [équipements et ports](equipements-et-ports.md).

## Statut

État d'un objet du réseau : prévu, actif ou retiré. Un objet prévu documente ce qui n'existe pas encore. Voir [notions](notions.md).

## Sous-réseau

Plage d'adresses IPv4 contiguë, notée en CIDR, porteuse d'un réseau local ou d'un lien. Son type (segment, point à point, loopback, tunnel, externe) fixe ses contraintes. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## Trunk

Mode d'un port qui transporte plusieurs VLAN étiquetés, et au plus un VLAN natif : typiquement entre deux switchs, ou vers un pare-feu. Voir [équipements et ports](equipements-et-ports.md).

## VID

Numéro d'un VLAN, de 1 à 4094. Deux sites peuvent réutiliser le même VID pour deux réseaux distincts. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## VLAN

Réseau local virtuel : un domaine de diffusion séparé des autres sur les mêmes switchs. Dans Torsade, un VLAN appartient à un site et porte au plus un sous-réseau. Voir [VLAN, sous-réseaux et adresses](vlan-sous-reseaux-adresses.md).

## VLAN voix

VLAN étiqueté d'un port en accès, destiné à un téléphone IP qui laisse passer le poste branché derrière lui sur le VLAN non étiqueté. Voir [équipements et ports](equipements-et-ports.md).
