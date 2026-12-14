# CI du plugin GLPI

Le dépôt de travail est [wanpulse/glpi-plugin](https://bitbucket.org/wanpulse/glpi-plugin).
Utiliser uniquement Bitbucket pour les push et les pull requests. L’historique de
`master`, y compris celui des branches fusionnées, devient public sur
[GitHub](https://github.com/wanpulse-sas/glpi_provconnect).

## Validation

Chaque push sur une branche qui contient la CI vérifie la syntaxe du plugin sous PHP 7.4
et 8.3, la cohérence des métadonnées et le fonctionnement du miroir Git.
La première étape détermine le profil à partir des fichiers du commit et
le transmet aux étapes suivantes via `GLPI_PROFILE`.

- Pour la version historique 0.0.1 à quatre fichiers, sans Composer, `tests/`
  ni `tools/`, Bitbucket ignore les étapes
  d’intégration GLPI et de création du paquet. La CI ne démarre aucun service Docker.
  La synchronisation de `master` reste possible.
- Pour le projet complet, la CI exécute Composer, l’audit, le lint, les tests
  PHP, la vérification des traductions et la matrice
  GLPI avec MariaDB, Docker Compose et PowerShell. L’absence d’un prérequis
  fait échouer la validation.

Pour le projet complet, l’étape **Build plugin package** s’exécute en parallèle
des contrôles. Elle construit le TAR.GZ, vérifie son empreinte et son contenu,
puis conserve l’archive, son empreinte et le SHA du commit dans `dist/`.
Un paquet peut donc exister même si un contrôle échoue. La synchronisation
et la publication exigent la réussite de toutes les étapes applicables.
Deux builds peuvent porter la même version. Identifier chaque artefact par son
pipeline et son commit.

## SonarQube

À l’ouverture d’une PR et à chaque nouveau push sur sa branche source,
le pipeline de PR analyse uniquement `provconnect/` dans le projet privé
`glpi-plugin`. Les tests et le packaging restent dans le pipeline de branche.
Les variables de workspace `SONAR_HOST_URL` et `SONAR_TOKEN` (sécurisée)
fournissent l’accès à SonarQube.

Sur `master`, l’analyse met à jour la référence après les contrôles du plugin,
avant la synchronisation GitHub. Les deux analyses attendent le résultat de la
Quality Gate. Une PR et sa branche ont donc deux résultats distincts à vérifier.

## Synchronisation

Après succès sur `master`, l’étape de déploiement vérifie que le commit est
toujours en tête de Bitbucket. Elle pousse ce seul SHA vers `refs/heads/master`
sur GitHub sans forçage, sans autre branche et sans tag. Si le SHA est déjà
présent, elle vérifie simplement la référence. Un historique divergent bloque le push.

En cas d’erreur temporaire, relancer uniquement l’étape en échec depuis Bitbucket.
Elle ne consomme aucun artefact. Si `master` a avancé, utiliser le pipeline du
nouveau commit. En cas de divergence, comparer les historiques et réintégrer
les éventuels changements par une PR Bitbucket. Ne jamais forcer le miroir.

## Accès de publication

- Réserver le déploiement Bitbucket `Production` à `master` avant d’y placer une clé.
  Protéger les modifications du pipeline et des scripts par revue.
- Installer l’App dédiée **WanPulse GLPI Releases** de l’organisation uniquement
  sur `wanpulse-sas/glpi_provconnect`
  avec Contents en écriture et Workflows en écriture pour les changements dans
  `.github/workflows/`. Autoriser l’App à pousser sur la branche protégée.
- Configurer `GITHUB_APP_CLIENT_ID` et la variable sécurisée
  `GITHUB_APP_PRIVATE_KEY_BASE64` dans cet environnement. Utiliser le PEM complet
  en base64 sur une ligne. Ne configurer aucun jeton personnel.
- Chaque étape crée un jeton limité au dépôt GLPI et le révoque en fin d’utilisation.

## Publier une version

1. Préparer la version dans `setup.php`, le XML Marketplace et le changelog.
   Vérifier le lien de téléchargement de l’archive et les notes destinées au public.
2. Attendre la synchronisation du commit de `master` après validation.
3. Depuis Bitbucket, lancer explicitement `publish-glpi-release` sur ce même
   `master` et saisir `RELEASE_VERSION` au format `X.Y.Z`.
4. Le pipeline valide à nouveau le commit, contrôle son paquet, crée le tag,
   prépare un brouillon, vérifie les empreintes des fichiers envoyés et publie
   la release. Il refuse toute version déjà taguée ou présente dans les releases.

Une interruption peut laisser un tag ou un brouillon. Vérifier le SHA, les
empreintes et l’état de publication avant intervention. Ne jamais remplacer une
archive distribuée sous le même numéro.
