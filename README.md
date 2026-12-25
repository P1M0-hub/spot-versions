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

## La page d'administration (`/moderation`)

https://spot.maxofficine.fr/moderation : identifiant et mot de passe (voir `api/admin.inc.php`).

- Première connexion : identifiant `admin` et le mot `MODERATION_CLE` du `.env`. Ensuite, le mot de passe se change
  dans l'onglet Comptes et le mot du `.env` n'ouvre plus rien (ni `?cle=` dans l'adresse).
- Mot de passe admin perdu : écrire un nouveau mot (10 signes au moins) dans `ADMIN_SECOURS` du `.env`, relancer
  (`docker compose up -d`), se connecter avec `admin` et ce mot. Il ne sert qu'une fois ; vider ensuite `ADMIN_SECOURS`.
- Onglets : vidéos tuto (ordre, titre, dates, masquer, ajout), ouverture temporaire (image ou vidéo entre deux dates),
  messages (fenêtre à l'ouverture de l'appli), sorties (modération), comptes (+ journal), lien vers /stats.
- Les fichiers envoyés depuis la page vont dans le volume Docker `medias` : ils survivent aux mises à jour, mais
  ne sont pas dans la sauvegarde de nuit de la base.

## Les animations de l'accueil (`api/animations/`)

La liste `liste.json` servie aux téléphones est maintenant calculée par `api/animations-liste.php` : elle part de
`api/animations/liste.json` du dépôt, y ajoute les vidéos envoyées depuis `/moderation`, et applique l'ordre, les dates
et les vidéos masquées réglés là-bas. Ce qui suit reste valable pour les vidéos du dépôt.

L'appli Android lit `api/animations/liste.json` à chaque lancement, télécharge les vidéos de la liste et en joue une au hasard
à l'accueil. Sans vidéo, elle montre le logo seul.

- **Ajouter** : déposer la vidéo dans le dossier et l'inscrire dans la liste, avec sa taille exacte en octets.
- **Remplacer** : donner un nouveau nom (`partager-1.mp4` devient `partager-2.mp4`), sinon les téléphones gardent l'ancienne.
- **Retirer** : l'enlever de la liste, puis effacer le fichier. Les téléphones l'effacent au lancement suivant.
- L'ordre de la liste et les titres (`titre`) sont ceux du menu Paramètres > Tuto de l'appli.
- Format : MP4 (H.264), debout, sans son. Nom en minuscules, chiffres et tirets. 15 vidéos au plus, de 15 Mo au plus chacune
  (viser moins de 6 Mo : le disque du serveur est petit et les téléphones les reçoivent en données mobiles).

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

## Le relais (celui de Jérôme)

`api/index.php` vient de `spot-web-serveur.zip` (publication v2.15.0). Seule différence : `/api/` répond `{"ok":true,…}`
au lieu de la page de vérification, car le serveur s'en sert pour valider une mise à jour. Les réglages sont dans
`api/config.php`, qui lit le `.env` du serveur (`SKITOUR_CLE`, `WINDY_CLE`, base). Le cache est dans MariaDB.
Pour mettre à jour : remplacer `index.php` par le nouveau et reporter ce bloc « Notre serveur ».
