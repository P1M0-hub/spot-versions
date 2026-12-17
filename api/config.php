<?php
// Réglages du relais. Les valeurs viennent du .env du serveur, jamais de ce dépôt (public).
return [
    'skitour_key' => getenv('SKITOUR_CLE') ?: '',
    'windy_key' => getenv('WINDY_CLE') ?: '',
    'db_dsn' => 'mysql:host=' . getenv('DB_HOTE') . ';dbname=' . getenv('DB_NOM') . ';charset=utf8mb4',
    'db_user' => getenv('DB_UTILISATEUR') ?: '',
    'db_password' => getenv('DB_MOT_DE_PASSE') ?: '',
];
