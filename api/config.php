<?php
// Clés des services externes. Les valeurs sont dans le .env du serveur, jamais dans ce dépôt (public).
return [
    'skitour' => getenv('SKITOUR_CLE') ?: '',
    'windy' => getenv('WINDY_CLE') ?: '',
];
