<?php
// Point d'entrée de l'API : https://spot.maxofficine.fr/api/
// Connexion à la base : les réglages sont fournis par le serveur, ne jamais les écrire en dur.
function base(): PDO
{
    return new PDO(
        'mysql:host=' . getenv('DB_HOTE') . ';dbname=' . getenv('DB_NOM') . ';charset=utf8mb4',
        getenv('DB_UTILISATEUR'),
        getenv('DB_MOT_DE_PASSE'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => true, 'base' => base()->query('SELECT VERSION()')->fetchColumn()]);
