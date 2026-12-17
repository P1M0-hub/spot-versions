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

// Relais des services dont la clé reste sur le serveur. L'appli demande r=status puis r=skitour ou r=windy.
$cles = require __DIR__ . '/config.php';

function repondre(int $code, array $corps): void
{
    http_response_code($code);
    echo json_encode($corps);
    exit;
}

// Recopie la réponse du service telle quelle (l'appli la lit comme un appel direct).
function relayer(string $url, string $entete): void
{
    $contexte = stream_context_create(['http' => [
        'header' => $entete, 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $corps = @file_get_contents($url, false, $contexte);
    if ($corps === false || !preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m)) {
        repondre(502, ['ok' => false, 'erreur' => 'service injoignable']);
    }
    http_response_code((int) $m[1]);
    echo $corps;
    exit;
}

// Garde les seuls paramètres attendus, et seulement s'ils sont du texte.
function parametres(array $permis): string
{
    return http_build_query(array_filter(array_intersect_key($_GET, array_flip($permis)), 'is_string'));
}

header('Content-Type: application/json; charset=utf-8');
$r = $_GET['r'] ?? '';

if ($r === 'status') {
    repondre(200, ['ok' => true, 'features' => array_keys(array_filter(
        ['skitour' => $cles['skitour'], 'webcams' => $cles['windy'], 'outings' => true]
    ))]);
}

if ($r === 'skitour' && $cles['skitour'] !== '') {
    $chemin = $_GET['path'] ?? '';
    // Uniquement les deux chemins utilisés par l'appli.
    if (!is_string($chemin) || !preg_match('#^/(sorties|sortie/\d+)$#D', $chemin)) {
        repondre(400, ['ok' => false, 'erreur' => 'chemin refusé']);
    }
    relayer('https://skitour.fr/api' . $chemin . '?' . parametres(['j', 'c', 'l']), 'cle: ' . $cles['skitour']);
}

if ($r === 'windy' && $cles['windy'] !== '') {
    $zone = $_GET['bbox'] ?? '';
    if (!is_string($zone) || !preg_match('#^-?[\d.]+(,-?[\d.]+){3}$#D', $zone)) {
        repondre(400, ['ok' => false, 'erreur' => 'zone refusée']);
    }
    $requete = http_build_query(['bbox' => $zone, 'limit' => 50, 'include' => 'images,location', 'lang' => 'fr']);
    relayer('https://api.windy.com/webcams/api/v3/webcams?' . $requete, 'x-windy-api-key: ' . $cles['windy']);
}

// Sorties camptocamp : sans clé, mais le navigateur a besoin de passer par nous.
if ($r === 'c2c') {
    $chemin = $_GET['path'] ?? '';
    if (!is_string($chemin) || !preg_match('#^/(outings|partner-outings)$#D', $chemin)) {
        repondre(400, ['ok' => false, 'erreur' => 'chemin refusé']);
    }
    relayer('https://api.camptocamp.org' . $chemin . '?' . parametres(['act', 'bbox', 'date', 'limit', 'offset']),
        'User-Agent: Spot (spot.maxofficine.fr)');
}

if ($r !== '') {
    repondre(404, ['ok' => false, 'erreur' => 'fonction inconnue']);
}

echo json_encode(['ok' => true, 'base' => base()->query('SELECT VERSION()')->fetchColumn()]);
