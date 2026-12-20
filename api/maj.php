<?php
/**
 * Mises à jour de l'appli Android et plantages signalés.
 *
 *   index.php?r=maj        dernière version publiée + version minimale (JSON)
 *   index.php?r=plantage   POST {"p":"android","v":"2.21.0","m":"message"}
 *
 * « maj » : l'appli demandait jusqu'ici directement à GitHub, qui limite à
 * 60 demandes par heure et par adresse internet (souvent partagée sur le
 * réseau mobile). Ici, le serveur demande à GitHub au plus toutes les
 * 10 minutes et garde la réponse ; si GitHub ne répond pas, il sert la
 * dernière connue. La version minimale vient de mise-a-jour.php.
 *
 * « plantage » : l'appli envoie l'erreur qui l'a arrêtée (sans identifiant,
 * ni adresse IP, ni position). Les erreurs identiques sont regroupées par
 * jour et par version, avec un compteur. Affichage : page /stats.
 */

declare(strict_types=1);

const MAJ_DEPOT = 'P1M0-hub/spot-versions';
const MAJ_TTL = 600;
const PLANTAGE_MESSAGE_MAX = 2000;

function maj_route(Cache $cache): never
{
    $reglages = is_file(__DIR__ . '/mise-a-jour.php') ? (array) require __DIR__ . '/mise-a-jour.php' : [];
    $minimale = (string) ($reglages['version_minimale'] ?? '');
    if (!preg_match('/^\d{1,3}(\.\d{1,4}){0,3}$/', $minimale)) $minimale = '';

    $url = 'https://api.github.com/repos/' . MAJ_DEPOT . '/releases/latest';
    $hit = $cache->get($url);
    $body = null;
    if ($hit && $hit[2] < MAJ_TTL) {
        $body = $hit[1];
    } else {
        [$status, $b] = fetch_url($url, ['Accept: application/vnd.github+json']);
        if ($status === 200 && is_array(json_decode($b, true))) {
            $cache->put($url, 200, $b);
            $body = $b;
        } elseif ($hit && $hit[2] < STALE_MAX) {
            $body = $hit[1];
        }
    }
    $rel = $body !== null ? (array) json_decode($body, true) : [];
    $apk = '';
    foreach ((array) ($rel['assets'] ?? []) as $a) {
        $nom = strtolower((string) ($a['name'] ?? ''));
        if (str_ends_with($nom, '.apk')) {
            $apk = (string) ($a['browser_download_url'] ?? '');
            break;
        }
    }
    $version = ltrim((string) ($rel['tag_name'] ?? ''), 'vV');
    if ($version === '' || $apk === '') fail(502, 'Dernière version inconnue');
    send_json(200, json_encode([
        'version' => $version,
        'apk' => $apk,
        'notes' => trim((string) ($rel['body'] ?? '')),
        'minimale' => $minimale,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Connexion à la base, et création de la table si elle n'existe pas (rejouable, sans perte). */
function plantage_base(array $config): PDO
{
    $db = new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $db->exec("CREATE TABLE IF NOT EXISTS spot_plantages (
        jour DATE NOT NULL,
        plateforme VARCHAR(16) NOT NULL,
        version VARCHAR(20) NOT NULL,
        empreinte CHAR(64) NOT NULL,
        message TEXT NOT NULL,
        nombre INT NOT NULL DEFAULT 1,
        PRIMARY KEY (jour, plateforme, version, empreinte)
    )");
    return $db;
}

function plantage_route(array $config): never
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') fail(405, 'POST attendu');
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 16384), true);
    if (!is_array($in)) fail(400, 'JSON attendu');
    $p = (string) ($in['p'] ?? '');
    $v = (string) ($in['v'] ?? '');
    $m = trim((string) ($in['m'] ?? ''));
    if (!in_array($p, ['android', 'web', 'windows', 'linux', 'macos', 'ios'], true)) fail(400, 'Plateforme invalide');
    if (!preg_match('/^\d{1,3}(\.\d{1,4}){0,3}$/', $v)) fail(400, 'Version invalide');
    if ($m === '') fail(400, 'Message vide');
    $m = mb_substr($m, 0, PLANTAGE_MESSAGE_MAX);
    try {
        $db = plantage_base($config);
        $jour = (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format('Y-m-d');
        $db->prepare('INSERT INTO spot_plantages (jour, plateforme, version, empreinte, message) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE nombre = nombre + 1')
            ->execute([$jour, $p, $v, hash('sha256', $m), $m]);
    } catch (Throwable $e) {
        fail(503, 'Base indisponible');
    }
    send_json(200, '{"ok":true}');
}

/** Plantages des [jours] derniers jours, les plus fréquents d'abord. */
function plantage_liste(PDO $db, int $jours = 14): array
{
    $depuis = (new DateTimeImmutable('today', new DateTimeZone('Europe/Paris')))
        ->modify('-' . ($jours - 1) . ' days')->format('Y-m-d');
    $s = $db->prepare('SELECT plateforme, version, message, SUM(nombre) n, MAX(jour) dernier
        FROM spot_plantages WHERE jour >= ? GROUP BY plateforme, version, empreinte, message
        ORDER BY dernier DESC, n DESC LIMIT 50');
    $s->execute([$depuis]);
    return array_map(fn($r) => [
        'plateforme' => $r[0], 'version' => $r[1], 'message' => $r[2], 'nombre' => (int) $r[3], 'dernier' => $r[4],
    ], $s->fetchAll(PDO::FETCH_NUM));
}
