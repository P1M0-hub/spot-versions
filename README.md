# Spot : branche `serveur`

Cette branche contient **tout ce qui tourne sur le serveur** de Spot (https://spot.maxofficine.fr) : le Docker complet.
Le serveur la lit toute seul chaque minute et applique ce qui a changé. On ne se connecte jamais au serveur pour déployer.

    docker-compose.yml   les 3 services : web (Caddy), spot-php (PHP 8.4), spot-db (MariaDB 11.4)
    Caddyfile            le serveur web : /api/ → PHP, le reste → l'appli web
    php/                 l'image PHP (Dockerfile + réglages)
    api/                 le code de l'API (PHP)
    app/                 le projet Flutter : reste sur ton PC, jamais envoyé ici
    .env.example         les réglages pour ton PC

L'appli web (Flutter compilée) ne passe pas par cette branche : elle vient de la branche `gh-pages`, que le serveur recopie aussi.

## Travailler

1. Créer une branche depuis `serveur` (`git switch -c ma-modif`), modifier, tester sur son PC :

        cp .env.example .env
        docker compose up --build        # http://localhost:8080/api/

2. Pousser la branche, ouvrir une **demande de fusion vers `serveur`**. Une personne relit, puis fusionne.
   Seule la branche `serveur` est appliquée : aucune autre, jamais (les branches `claude/...` non plus).
3. Dans la minute qui suit la fusion, le serveur applique. Résultat dans `~/spot/journaux/deploiement.log` sur le serveur
   (Benjamin le voit aussi : un bip l'alerte en cas d'échec).

## Ce que le serveur applique, et ce qu'il refuse

- Il copie seulement : `docker-compose.yml`, `Caddyfile`, `php/`, `api/`. Le reste de la branche est ignoré.
- Il vérifie le fichier de composition avant de l'appliquer et **refuse** : `privileged`, `network_mode`, `pid`, `cap_add`,
  `devices`, `docker.sock`, des volumes hors du dossier du projet, des ports autres que celui du service `web`.
- Après la relance, il vérifie que `/api/` répond. Sinon il **revient tout seul à la version précédente** et le commit refusé
  n'est plus réappliqué (corriger, puis fusionner un nouveau commit).
- Le service web garde la ligne `ports: ["${PORT:-127.0.0.1:8080}:8080"]` : c'est par là qu'arrive spot.maxofficine.fr.
- Les services gardent leurs noms `web`, `spot-php`, `spot-db` : la sauvegarde de nuit de la base en dépend.

## Limites du serveur

- Petit serveur : mémoire plafonnée à 700 Mo, environ 2,5 Go de disque libres. Pas de compilation Flutter là-bas.
  Sous 800 Mo de disque libre, les conteneurs sont arrêtés.
- Docker sans root, au compte de Jérôme. Le PHP a accès à internet, mais pas au réseau interne de Benjamin.
- Images avec une version précise (pas de `latest`) ; pas de téléchargement de gros fichiers au build.

## La base de données

La base survit aux relances (volume `donnees`) et est sauvegardée chaque nuit. Donc toute modification de structure doit pouvoir
se rejouer sans rien perdre (`CREATE TABLE IF NOT EXISTS`, ajouts de colonnes seulement) : le serveur n'efface jamais le volume.

## Secrets

**Rien de secret dans ce dépôt, il est public** : ni mot de passe, ni clé d'API, ni jeton, ni `.env`. Les mots de passe du serveur sont
dans un `.env` qui n'existe que sur le serveur, et le code les lit par `getenv(...)` (voir `api/index.php`).

## Le relais Skitour et Windy

`api/index.php` annonce à l'appli (`?r=status`) les services qu'il relaie : `skitour`, `webcams` et `outings` (camptocamp, sans clé ;
l'appli web n'affiche le bouton des sorties que si `outings` est annoncé). Les clés sont lues par
`api/config.php` depuis `SKITOUR_CLE` et `WINDY_CLE`, présentes dans le `.env` du serveur. Sur ton PC, mets les tiennes dans
ton `.env` ; sans clé, Skitour et les webcams ne sont pas annoncés et l'appli s'en passe comme avant.
