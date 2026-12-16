# Consignes pour l'assistant (Claude) qui travaille sur cette branche

Tu modifies le serveur de Spot. **Ce que tu fusionnes dans `serveur` s'exécute en production dans la minute.** Lis `README.md` d'abord.

- Travaille sur une branche à part ; ne pousse jamais directement sur `serveur` ; ouvre une demande de fusion et attends qu'un humain la relise.
- Ne mets **aucun secret** (dépôt public) : pas de mot de passe, jeton, clé, adresse interne, ni `.env`. Les réglages se lisent avec `getenv()`.
- Ne modifie que ce que le serveur applique : `docker-compose.yml`, `Caddyfile`, `php/`, `api/`. N'ajoute rien d'autre qui ait un effet.
- Interdit dans `docker-compose.yml` : `privileged`, `network_mode`, `pid`, `cap_add`, `devices`, `docker.sock`, volumes hors du projet, nouveaux ports publiés.
  Garde les noms `web`, `spot-php`, `spot-db` et la ligne `ports` du service `web`.
- Épingle les versions d'images ; n'ajoute pas de dépendance lourde (disque limité, mémoire 700 Mo).
- Toute modification de base doit être rejouable et sans perte (`IF NOT EXISTS`, ajout de colonnes seulement). N'efface jamais de données.
- Avant de proposer : `cp .env.example .env && docker compose up --build`, puis vérifie `http://localhost:8080/api/` (réponse JSON `{"ok":true,...}`).
  `/api/` doit toujours répondre 200 : c'est le contrôle du serveur, un échec déclenche un retour arrière.
- Écris le résumé de la modification en français, en phrases simples : Jérôme et Benjamin relisent sans être développeurs de métier.
