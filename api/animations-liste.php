<?php
/**
 * /api/animations/liste.json (le Caddyfile envoie cette adresse ici) :
 * vidéos tuto en ligne aujourd'hui, dans l'ordre réglé sur /moderation.
 * Même format qu'avant : {"animations":[{"fichier","octets","titre"}]}, plus
 * « ouverture » : l'ordre de passage à l'ouverture (voir tutos.inc.php).
 * Base indisponible : on sert la liste du dépôt telle quelle.
 */

declare(strict_types=1);

require_once __DIR__ . '/tutos.inc.php';
$config = (array) require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('Access-Control-Allow-Origin: *');
try {
    $db = new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $liste = (new Tutos($db))->pourAppli();
} catch (Throwable $e) {
    $liste = ['animations' => array_slice(Tutos::depot(), 0, TUTOS_MAX)];
}
echo json_encode($liste, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
