<?php
/**
 * /api/animations/liste.json (le Caddyfile envoie cette adresse ici) :
 * vidéos tuto en ligne aujourd'hui, dans l'ordre réglé sur /moderation.
 * Même format qu'avant : {"animations":[{"fichier","octets","titre"}]}.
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
// Ordre de passage à l'ouverture du dépôt (« ouverture »), s'il existe : gardé,
// sans les vidéos qui ne sont pas servies aujourd'hui.
$depot = json_decode((string) @file_get_contents(__DIR__ . '/animations/liste.json'), true);
if (is_array($depot['ouverture'] ?? null)) {
    $servies = array_column($liste['animations'], 'fichier', 'fichier');
    $liste = ['ouverture' => array_values(array_filter($depot['ouverture'], fn($f) => is_string($f) && isset($servies[$f])))] + $liste;
}
echo json_encode($liste, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
