<!-- torsade/CONTRIBUTING.md -->

# Contribuer à Torsade

Merci de votre intérêt pour Torsade. Cette page dit comment signaler un problème, proposer une idée ou proposer une modification.

## Signaler un problème ou proposer une idée

Ouvrez un ticket depuis l'un des deux modèles, « Signaler un problème » ou « Proposer une idée » : <https://github.com/torsade-project/torsade/issues/new/choose>.

N'y mettez aucune donnée réelle ni aucun secret, ni dans le texte, ni dans les captures d'écran ou les pièces jointes : noms, adresses IP, nom d'hôte de l'application, adresses mail des comptes, contenu de `.env`, clés et jetons. Les données de la démonstration suffisent presque toujours à décrire un problème.

## Une faille de sécurité

Une faille ne se signale jamais en public, ni par un ticket, ni par une pull request : tout le monde pourrait la lire avant qu'elle soit corrigée. La [politique de sécurité](SECURITY.md) dit comment la signaler en privé.

## Ce que Torsade ne fait pas

Torsade documente l'état déclaré du réseau, celui que ses utilisateurs saisissent. Ce n'est pas un outil de supervision : il ne scanne rien, ne collecte rien et ne se connecte à aucun équipement.

La découverte automatique du réseau et l'import de fichiers Excel sont hors du périmètre actuel.

## Proposer une modification

Travaillez sur une branche, puis ouvrez une pull request vers `main`. La CI d'une pull request venue d'un fork ne démarre qu'après l'approbation d'un mainteneur.

Les conventions et les vérifications à lancer avant de proposer une modification sont dans la section [Contribuer](documentation/developpement.md#contribuer) de la page de développement, qui décrit aussi l'installation locale et les tests.

## Licence des contributions

Une contribution est reçue sous la licence de Torsade, la licence publique générale GNU, version 3 ou toute version ultérieure (`GPL-3.0-or-later`), sans cession de droits : aucun accord de contributeur n'est demandé.

## In English

Report a problem or suggest an idea through the issue templates, without any real data or secret. Never report a vulnerability in public: see [SECURITY.md](SECURITY.md). Torsade documents the declared state of a network; it is not a monitoring tool, and automatic discovery and the import of Excel files are out of its current scope. To propose a change, open a pull request from a branch to `main`; the CI of a pull request from a fork starts once a maintainer approves it. The conventions are in [documentation/developpement.md](documentation/developpement.md#contribuer), in French. Contributions are received under the GPL, version 3 or later (`GPL-3.0-or-later`), without any assignment of rights.
