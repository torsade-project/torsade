<!-- torsade/README.md -->

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="documentation/images/logo-dark.png">
    <img src="documentation/images/logo-light.png" alt="Torsade" width="300">
  </picture>
</p>

<h3 align="center">La documentation réseau des PME, auto-hébergée</h3>

<p align="center">
  VLAN, plan d'adressage, équipements, ports, prises murales et brassage dans une seule application web,<br>
  à la place des fichiers Excel et de ce que sait une seule personne.
</p>

<p align="center">
  <a href="documentation/administration/installation.md">Installation</a> ·
  <a href="documentation/administration/essai-machine-virtuelle.md">Essai en machine virtuelle</a> ·
  <a href="documentation/guide/premiers-pas.md">Guide</a> ·
  <a href="CHANGELOG.md">Changements</a> ·
  <a href="SECURITY.md">Sécurité</a> ·
  <a href="#in-english">In English</a>
</p>

<p align="center">
  <a href="https://github.com/torsade-project/torsade/releases/latest"><img alt="Version" src="https://img.shields.io/github/v/release/torsade-project/torsade?label=version"></a>
  <a href="https://github.com/torsade-project/torsade/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/torsade-project/torsade/actions/workflows/ci.yml/badge.svg?branch=main"></a>
  <a href="LICENSE"><img alt="Licence GPL-3.0-or-later" src="https://img.shields.io/badge/licence-GPL--3.0--or--later-blue"></a>
  <img alt="Debian 13" src="https://img.shields.io/badge/Debian-13-A81D33">
</p>

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="documentation/images/home-dark.png">
    <img src="documentation/images/home-light.png" alt="Accueil de Torsade : synthèse du réseau, sites et sous-réseaux les plus remplis" width="860">
  </picture>
</p>

## Pourquoi Torsade

Dans beaucoup de PME, le réseau est décrit par quelques fichiers Excel et par la mémoire d'une seule personne. Torsade rassemble au même endroit ce qui est déclaré : les VLAN et le plan d'adressage, les équipements et leurs ports, les liaisons, les prises murales, les panneaux et le brassage. Il en déduit les schémas, et signale chaque écart entre la norme de l'organisation et l'existant.

Il sert aussi à concevoir une infrastructure qui n'existe pas encore : chaque objet peut être prévu avant d'être actif.

Torsade n'est pas un outil de supervision : il ne scanne rien, ne collecte rien et ne se connecte à aucun équipement. Il ne stocke donc aucun identifiant d'équipement, et fonctionne sur un réseau d'administration isolé d'Internet, sans appel externe, police distante ni télémétrie.

## Fonctions

- **Plan d'adressage IPv4** : sites, VLAN, sous-réseaux typés, plages DHCP, fixes ou réservées, adresses IP, prochaine adresse libre, plan dessiné case par case.
- **Norme de l'organisation** : catalogue des VLAN, blocs d'adressage, règle d'adressage qui propose sous-réseaux, passerelles et plages, application de la norme à un site en une action.
- **Écarts** : tout décalage entre la norme et l'existant, ou entre deux objets déclarés, est signalé avec sa raison, sans jamais bloquer la saisie.
- **Lieux et équipements** : bâtiments, étages, locaux ; modèles d'équipement, stacks, façade de chaque équipement, ports, modes d'accès et trunk, agrégats.
- **Liaisons et câblage** : liaisons entre équipements, panneaux de brassage, prises murales, cordons, chemin complet d'une prise jusqu'au port et à son VLAN.
- **Schémas** physique et logique de chaque site, générés depuis les données, placés à la main si besoin, exportés en SVG et imprimables.
- **Recherche** depuis chaque page : adresse, préfixe, VLAN, adresse MAC, port ou nom.
- **Comptes** sans inscription publique, trois rôles, double authentification, journal de toutes les modifications.
- Interface en français, thèmes sombre et clair, utilisable sur un écran étroit.

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="documentation/images/physical-diagram-dark.png">
    <img src="documentation/images/physical-diagram-light.png" alt="Schéma physique d'un site : équipements, liaisons, panneaux de brassage, prises et écarts" width="860">
  </picture>
</p>

## Installer

Torsade s'installe sur une machine Debian 13 dédiée, par le script livré dans l'archive de chaque version, avec Nginx, PHP-FPM et MariaDB des dépôts de Debian. Le serveur n'a besoin ni de Composer, ni de Node.

- [Installation](documentation/administration/installation.md), puis [mise à jour](documentation/administration/mise-a-jour.md), [sauvegarde et restauration](documentation/administration/sauvegarde-restauration.md), [sécurité](documentation/administration/securite.md) et [exploitation](documentation/administration/exploitation.md)
- [Essai en machine virtuelle](documentation/administration/essai-machine-virtuelle.md), pour découvrir Torsade sans serveur dédié
- [Versions publiées](https://github.com/torsade-project/torsade/releases), avec leur empreinte ; leur provenance se vérifie par une attestation de GitHub (voir la [mise à jour](documentation/administration/mise-a-jour.md))

## État

En développement : Torsade n'est pas encore prêt pour la production. La version 0.20.0 est sa première version publique ; le numéro de version reste en `0.y.z` jusqu'à la première version utilisable en production. Vos retours sont les bienvenus dans les [tickets](https://github.com/torsade-project/torsade/issues).

## Documentation

- [Sommaire](documentation/README.md)
- [Guide des utilisateurs](documentation/guide/premiers-pas.md), organisé par tâche
- [Administration](documentation/administration/installation.md) : installation, mise à jour, sauvegarde, sécurité, exploitation
- [Développement](documentation/developpement.md) : installation locale, commandes, tests
- [Changements de chaque version](CHANGELOG.md)

## Contribuer

Pour signaler un problème, proposer une idée ou une modification, lisez [CONTRIBUTING.md](CONTRIBUTING.md). Une faille de sécurité ne se signale jamais dans un ticket public : la [politique de sécurité](SECURITY.md) dit comment la signaler en privé.

## Licence

Torsade est un logiciel libre : vous pouvez le redistribuer et le modifier selon les termes de la licence publique générale GNU (GNU GPL), version 3 ou toute version ultérieure (`GPL-3.0-or-later`), telle que publiée par la Free Software Foundation. Il est distribué dans l'espoir qu'il sera utile, mais sans aucune garantie, pas même la garantie implicite d'une valeur marchande ou d'une adéquation à un usage particulier. Le texte complet de la licence est dans [LICENSE](LICENSE).

Copyright (C) 2026 les contributeurs de Torsade

Le code source de chaque version publiée est dans ce dépôt, au tag de la version. À partir de la version 0.21.0, l'archive de chaque version contient aussi `THIRD-PARTY-LICENSES.txt`, avec la licence de chaque paquet que l'interface compilée embarque.

## In English

Torsade is a self-hosted web application that documents the network of a small or medium business: VLANs, IP addressing, devices, ports, links, wall jacks, patch panels and patching. It records the declared state of the network and draws its diagrams; it is not a monitoring tool and never connects to a device. Its interface and documentation are in French. It is free software under the GNU GPL, version 3 or later. Security issues: see [SECURITY.md](SECURITY.md).
