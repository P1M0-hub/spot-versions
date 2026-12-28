<?php
/**
 * Serveur de Spot (version web) : relais et cache des sources que les
 * navigateurs ne peuvent pas appeler eux-mêmes.
 *
 *   index.php?r=status                  services disponibles (JSON)
 *   index.php?r=c2c&path=/partner-outings&act=…&bbox=…&date=…&limit=…&offset=…
 *   index.php?r=c2c&path=/waypoints&wtyp=…&bbox=…   |  path=/waypoints/12345  (refuges)
 *   index.php?r=skitour&path=/sorties&j=8&c=1&l=1000
 *   index.php?r=skitour&path=/sortie/12345
 *   index.php?r=windy&bbox=N,E,S,O
 *   index.php?r=slf&path=stations   |  index.php?r=slf&path=daily-snow&period_in_days=7
 *   index.php?r=ping&id=…&p=android&v=2.19.0   signal anonyme quotidien (comptage)
 *   index.php?r=sorties | sortie | suivi …     « Ma sortie » (voir sorties.php)
 *   index.php?r=maj | plantage          mises à jour de l'appli, plantages signalés (voir maj.php)
 *   index.php                           page de vérification de l'installation
 *
 * Ce n'est pas un relais ouvert : seuls ces points d'accès, avec ces
 * paramètres, sont transmis. Les clés restent dans config.php, sur le
 * serveur ; elles ne sont jamais envoyées au navigateur.
 */

declare(strict_types=1);

const SPOT_SERVER_VERSION = '1.0.0';

// ------------------------------------------------------------- Configuration

$config = array_merge(
    [
        'skitour_key' => '',
        'windy_key' => '',
        'db_dsn' => '',
        'db_user' => '',
        'db_password' => '',
        'data_dir' => __DIR__ . '/data',
        'allowed_origins' => [],
        'skitour_max_per_day' => 900,
    ],
    is_file(__DIR__ . '/config.php') ? (array) require __DIR__ . '/config.php' : []
);

/** Durées de cache (secondes). */
const TTL = [
    'c2c' => 900,             // sorties : 15 min
    'huts' => 86400,          // refuges : 24 h
    'skitour_feed' => 1800,   // flux Skitour : 30 min (quota 1000/jour)
    'skitour_one' => 86400,   // une sortie Skitour : 24 h
    'windy' => 300,           // webcams : 5 min (liens d'images à durée limitée)
    'slf_stations' => 86400,  // liste des stations SLF : 24 h
    'slf_daily' => 1800,      // mesures SLF : 30 min
];

/** En cas de panne d'une source, on sert la dernière réponse connue jusqu'à 2 jours. */
const STALE_MAX = 172800;

// ---------------------------------------------------------------------- Cache

final class Cache
{
    private ?PDO $db = null;
    public string $kind = 'aucun';
    public ?string $error = null;
    private string $dir;

    public function __construct(array $c)
    {
        $this->dir = rtrim((string) $c['data_dir'], '/\\');
        try {
            if ($c['db_dsn'] !== '') {
                $this->db = new PDO($c['db_dsn'], $c['db_user'], $c['db_password']);
                $this->kind = 'MySQL';
            } elseif (extension_loaded('pdo_sqlite')) {
                $this->ensureDir();
                $this->db = new PDO('sqlite:' . $this->dir . '/spot-cache.sqlite');
                $this->db->exec('PRAGMA journal_mode=WAL');
                $this->kind = 'SQLite';
            }
            if ($this->db) {
                $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $this->db->exec('CREATE TABLE IF NOT EXISTS spot_cache (
                    k VARCHAR(64) PRIMARY KEY,
                    status INTEGER NOT NULL,
                    body MEDIUMBLOB NOT NULL,
                    created INTEGER NOT NULL)');
                $this->db->exec('CREATE TABLE IF NOT EXISTS spot_counter (
                    k VARCHAR(64) PRIMARY KEY,
                    n INTEGER NOT NULL)');
            }
        } catch (Throwable $e) {
            $this->db = null;
            $this->error = $e->getMessage();
        }
        if (!$this->db) {
            try {
                $this->ensureDir();
                $this->kind = 'fichiers';
            } catch (Throwable $e) {
                $this->kind = 'aucun';
                $this->error = $e->getMessage();
            }
        }
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true)) {
            throw new RuntimeException("Dossier {$this->dir} impossible à créer");
        }
        if (!is_writable($this->dir)) {
            throw new RuntimeException("Dossier {$this->dir} non modifiable");
        }
        $ht = $this->dir . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
        }
    }

    /** @return array{0:int,1:string,2:int}|null statut, corps, âge (s) */
    public function get(string $key): ?array
    {
        $k = hash('sha256', $key);
        try {
            if ($this->db) {
                $s = $this->db->prepare('SELECT status, body, created FROM spot_cache WHERE k = ?');
                $s->execute([$k]);
                $r = $s->fetch(PDO::FETCH_NUM);
                return $r ? [(int) $r[0], (string) $r[1], time() - (int) $r[2]] : null;
            }
            if ($this->kind === 'fichiers') {
                $f = $this->dir . "/$k.cache";
                $raw = is_file($f) ? @file_get_contents($f) : false;
                if ($raw === false) return null;
                [$head, $body] = explode("\n", $raw, 2) + [1 => ''];
                return [(int) $head, $body, time() - (int) filemtime($f)];
            }
        } catch (Throwable $e) {
        }
        return null;
    }

    public function put(string $key, int $status, string $body): void
    {
        $k = hash('sha256', $key);
        try {
            if ($this->db) {
                $this->db->prepare('DELETE FROM spot_cache WHERE k = ?')->execute([$k]);
                $s = $this->db->prepare('INSERT INTO spot_cache (k, status, body, created) VALUES (?, ?, ?, ?)');
                $s->bindValue(1, $k);
                $s->bindValue(2, $status, PDO::PARAM_INT);
                $s->bindValue(3, $body, PDO::PARAM_LOB);
                $s->bindValue(4, time(), PDO::PARAM_INT);
                $s->execute();
                // Ménage de temps en temps : entrées de plus de 2 jours.
                if (random_int(1, 50) === 1) {
                    $this->db->prepare('DELETE FROM spot_cache WHERE created < ?')
                        ->execute([time() - STALE_MAX]);
                }
            } elseif ($this->kind === 'fichiers') {
                @file_put_contents($this->dir . "/$k.cache", "$status\n$body", LOCK_EX);
                if (random_int(1, 50) === 1) {
                    foreach (glob($this->dir . '/*.cache') ?: [] as $f) {
                        if (filemtime($f) < time() - STALE_MAX) @unlink($f);
                    }
                }
            }
        } catch (Throwable $e) {
        }
    }

    /** Ajoute 1 au compteur [key] et renvoie la nouvelle valeur. */
    public function count(string $key): int
    {
        try {
            if ($this->db) {
                $this->db->beginTransaction();
                $s = $this->db->prepare('SELECT n FROM spot_counter WHERE k = ?');
                $s->execute([$key]);
                $n = (int) $s->fetchColumn() + 1;
                $this->db->prepare('DELETE FROM spot_counter WHERE k = ?')->execute([$key]);
                $this->db->prepare('INSERT INTO spot_counter (k, n) VALUES (?, ?)')->execute([$key, $n]);
                $this->db->commit();
                return $n;
            }
            if ($this->kind === 'fichiers') {
                $f = $this->dir . '/' . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '.count';
                $h = fopen($f, 'c+');
                flock($h, LOCK_EX);
                $n = (int) stream_get_contents($h) + 1;
                ftruncate($h, 0);
                rewind($h);
                fwrite($h, (string) $n);
                flock($h, LOCK_UN);
                fclose($h);
                return $n;
            }
        } catch (Throwable $e) {
            if ($this->db && $this->db->inTransaction()) $this->db->rollBack();
        }
        return 0;
    }
}

// --------------------------------------------------------------------- Réseau

/** @return array{0:int,1:string} statut HTTP (0 = pas de réponse), corps */
function fetch_url(string $url, array $headers): array
{
    $headers[] = 'Accept: application/json';
    $headers[] = 'User-Agent: Spot/2 (version web, serveur PHP ' . SPOT_SERVER_VERSION . ')';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15, // 4 demandes à la fois au plus : ne pas les bloquer longtemps
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$body === false ? 0 : $status, $body === false ? '' : (string) $body];
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => implode("\r\n", $headers),
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $status = (int) $m[1];
    }
    return [$body === false ? 0 : $status, $body === false ? '' : $body];
}

// ------------------------------------------------------------------- Réponses

function send_json(int $status, string $body, string $cache = ''): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($cache !== '') header('X-Spot-Cache: ' . $cache);
    echo $body;
    exit;
}

function fail(int $status, string $message): never
{
    send_json($status, json_encode(['ERROR' => $message], JSON_UNESCAPED_UNICODE));
}

/**
 * Réponse de [url], gardée [ttl] secondes. Si la source ne répond pas, sert
 * la dernière réponse connue (moins de 2 jours).
 * [guard] est appelé juste avant un vrai appel à la source (quota).
 */
function cached(Cache $cache, string $url, array $headers, int $ttl, ?callable $guard = null): never
{
    $hit = $cache->get($url);
    if ($hit && $hit[2] < $ttl) send_json($hit[0], $hit[1], 'hit');
    if ($guard && !$guard()) {
        if ($hit && $hit[2] < STALE_MAX) send_json($hit[0], $hit[1], 'stale');
        fail(429, 'Quota journalier de la source atteint, réessayez demain');
    }
    [$status, $body] = fetch_url($url, $headers);
    // Skitour répond 200 avec {"ERROR": …} (clé invalide…) : jamais mis en cache.
    if ($status === 200 && !preg_match('/^\s*\{\s*"ERROR"/', $body)) {
        $cache->put($url, $status, $body);
        send_json(200, $body, 'miss');
    }
    if ($hit && $hit[2] < STALE_MAX) send_json($hit[0], $hit[1], 'stale');
    if ($status === 200) send_json(200, $body);
    if ($status === 0) fail(502, 'La source ne répond pas');
    // Erreurs « normales » (404…) : transmises telles quelles, sans cache.
    send_json($status >= 400 ? $status : 502, $body !== '' ? $body : '{}');
}

/** Paramètres autorisés de la requête, recopiés s'ils ont la bonne forme. */
function pick(array $allowed): array
{
    $out = [];
    foreach ($allowed as $name => $pattern) {
        if (!isset($_GET[$name])) continue;
        $v = (string) $_GET[$name];
        if (!preg_match($pattern, $v)) fail(400, "Paramètre $name invalide");
        $out[$name] = $v;
    }
    return $out;
}

const NUM_LIST = '/^-?\d+(\.\d+)?(,-?\d+(\.\d+)?){3}$/';

// -------------------------------------------------------------------- Accès

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array(rtrim($origin, '/'), array_map(fn($o) => rtrim((string) $o, '/'), (array) $config['allowed_origins']), true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET');
    header('Access-Control-Max-Age: 86400');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$features = [
    'outings' => true,
    'huts' => true,
    'skitour' => $config['skitour_key'] !== '',
    'webcams' => $config['windy_key'] !== '',
    'slf' => true,
];

$route = (string) ($_GET['r'] ?? '');
// Notre serveur : /api/ doit répondre "ok":true (contrôle après chaque mise à jour, sinon retour arrière).
if ($route === '') {
    $base = new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    send_json(200, json_encode(['ok' => true, 'base' => $base->query('SELECT VERSION()')->fetchColumn()]));
}

// Notre serveur : comptage anonyme des utilisateurs (voir utilisation.php).
// Ouvert à tous les sites (l'appli web peut être hébergée ailleurs) : rien n'est renvoyé d'utile.
if ($route === 'ping') {
    require_once __DIR__ . '/utilisation.php';
    header('Access-Control-Allow-Origin: *');
    try {
        $ok = utilisation_signal(
            utilisation_base($config),
            (string) ($_GET['id'] ?? ''),
            (string) ($_GET['p'] ?? ''),
            (string) ($_GET['v'] ?? '')
        );
    } catch (Throwable $e) {
        fail(503, 'Base indisponible');
    }
    $ok ? send_json(200, '{"ok":true}') : fail(400, 'Paramètres invalides');
}

// Notre serveur : « Ma sortie » (sorties publiées 7 jours, position en direct), voir sorties.php.
if (in_array($route, ['sorties', 'sortie', 'sortie_photo_voir', 'sortie_publier', 'sortie_modifier', 'sortie_photo',
    'sortie_retirer', 'sortie_signaler', 'suivi_creer', 'suivi_envoi', 'suivi'], true)) {
    require_once __DIR__ . '/sorties.php';
    sorties_route($route, $config);
}

$cache = new Cache($config);

switch ($route) {
    case 'status':
        send_json(200, json_encode([
            'ok' => true,
            'version' => SPOT_SERVER_VERSION,
            'features' => array_keys(array_filter($features)),
            'cache' => $cache->kind,
        ]));

    case 'c2c':
        $path = (string) ($_GET['path'] ?? '');
        if (preg_match('#^/waypoints/\d{1,9}$#', $path)) {
            cached($cache, 'https://api.camptocamp.org' . $path, [], TTL['huts']);
        }
        if ($path === '/waypoints') {
            $q = pick([
                'wtyp' => '/^[a-z_,]{1,60}$/',
                'bbox' => NUM_LIST,
                'limit' => '/^\d{1,3}$/',
                'offset' => '/^\d{1,5}$/',
            ]);
            if (!isset($q['bbox'])) fail(400, 'Paramètre bbox manquant');
            cached($cache, 'https://api.camptocamp.org/waypoints?' . http_build_query($q), [], TTL['huts']);
        }
        if (!in_array($path, ['/partner-outings', '/outings'], true)) fail(400, 'Chemin Camptocamp non autorisé');
        $q = pick([
            'act' => '/^[a-z_,]{1,60}$/',
            'bbox' => NUM_LIST,
            'date' => '/^\d{4}-\d\d-\d\d(,\d{4}-\d\d-\d\d)?$/',
            'limit' => '/^\d{1,3}$/',
            'offset' => '/^\d{1,5}$/',
            'pl' => '/^[a-z]{2}$/',
        ]);
        cached($cache, 'https://api.camptocamp.org' . $path . '?' . http_build_query($q), [], TTL['c2c']);

    case 'skitour':
        if (!$features['skitour']) fail(503, 'Clé Skitour absente de config.php');
        $path = (string) ($_GET['path'] ?? '');
        if ($path === '/sorties') {
            $q = pick(['j' => '/^\d{1,2}$/', 'c' => '/^[01]$/', 'l' => '/^\d{1,4}$/', 'm' => '/^\d{1,4}$/']);
            $ttl = TTL['skitour_feed'];
        } elseif (preg_match('#^/sortie/\d{1,9}$#', $path)) {
            $q = [];
            $ttl = TTL['skitour_one'];
        } else {
            fail(400, 'Chemin Skitour non autorisé');
        }
        $max = (int) $config['skitour_max_per_day'];
        cached(
            $cache,
            'https://skitour.fr/api' . $path . ($q ? '?' . http_build_query($q) : ''),
            ['cle: ' . $config['skitour_key']],
            $ttl,
            fn() => $cache->count('skitour-' . gmdate('Y-m-d')) <= $max
        );

    case 'windy':
        if (!$features['webcams']) fail(503, 'Clé Windy absente de config.php');
        $q = pick(['bbox' => NUM_LIST]);
        if (!isset($q['bbox'])) fail(400, 'Paramètre bbox manquant');
        $q += ['limit' => '50', 'include' => 'images,location,urls', 'lang' => 'fr'];
        cached(
            $cache,
            'https://api.windy.com/webcams/api/v3/webcams?' . http_build_query($q),
            ['x-windy-api-key: ' . $config['windy_key']],
            TTL['windy']
        );

    case 'slf':
        $path = (string) ($_GET['path'] ?? '');
        $base = 'https://measurement-api.slf.ch/public/api/imis/';
        if ($path === 'stations') {
            cached($cache, $base . 'stations', [], TTL['slf_stations']);
        }
        if ($path === 'daily-snow') {
            $q = pick(['period_in_days' => '/^\d{1,2}$/']);
            cached($cache, $base . 'daily-snow?' . http_build_query($q), [], TTL['slf_daily']);
        }
        fail(400, 'Chemin SLF non autorisé');

    // Notre serveur : mises à jour de l'appli et plantages signalés (voir maj.php).
    case 'maj':
        require_once __DIR__ . '/maj.php';
        maj_route($cache);

    // Notre serveur : messages et ouvertures programmés depuis /moderation (voir annonces.inc.php).
    case 'annonces':
        // Chaque chargement du site web passe ici : on le compte (jour seulement, anonyme).
        require_once __DIR__ . '/utilisation.php';
        utilisation_visite_web($config);
        require_once __DIR__ . '/annonces.inc.php';
        annonces_route($config);

    // Notre serveur : messages écrits depuis l'appli (voir contact.inc.php).
    case 'contact':
        require_once __DIR__ . '/contact.inc.php';
        contact_route($config);

    case 'plantage':
        require_once __DIR__ . '/maj.php';
        plantage_route($config);

    default:
        fail(404, 'Service inconnu');
}
