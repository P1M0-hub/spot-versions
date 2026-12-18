<?php
/**
 * Comptage anonyme des utilisateurs de Spot.
 *
 * L'appli tire au hasard, une fois pour toutes, un identifiant (32 caractères)
 * qui ne dit rien de la personne ni du téléphone. Une fois par jour au plus,
 * elle envoie : cet identifiant, la plateforme (android, web…) et sa version.
 * Le serveur ne garde que l'empreinte (SHA-256) de l'identifiant, le jour, la
 * plateforme et la version : ni adresse IP, ni position, ni heure précise.
 * Cela suffit pour compter les utilisateurs actifs par jour, par semaine et
 * par mois, et les nouveaux.
 */

declare(strict_types=1);

const UTILISATION_PLATEFORMES = ['android', 'web', 'windows', 'linux', 'macos', 'ios'];

/** Connexion à la base, et création de la table si elle n'existe pas (rejouable, sans perte). */
function utilisation_base(array $config): PDO
{
    $db = new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $db->exec("CREATE TABLE IF NOT EXISTS spot_utilisation (
        jour DATE NOT NULL,
        appareil CHAR(64) NOT NULL,
        plateforme VARCHAR(16) NOT NULL,
        version VARCHAR(20) NOT NULL,
        PRIMARY KEY (jour, appareil),
        KEY appareil (appareil)
    )");
    return $db;
}

function utilisation_aujourdhui(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format('Y-m-d');
}

/** Enregistre la visite du jour. Renvoie false si les paramètres sont invalides. */
function utilisation_signal(PDO $db, string $id, string $plateforme, string $version): bool
{
    if (!preg_match('/^[0-9a-f]{32}$/', $id)) return false;
    if (!in_array($plateforme, UTILISATION_PLATEFORMES, true)) return false;
    if (!preg_match('/^\d{1,3}(\.\d{1,4}){0,3}$/', $version)) return false;
    $s = $db->prepare('INSERT INTO spot_utilisation (jour, appareil, plateforme, version) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE plateforme = VALUES(plateforme), version = VALUES(version)');
    $s->execute([utilisation_aujourdhui(), hash('sha256', $id), $plateforme, $version]);
    return true;
}

/** Chiffres pour la page de statistiques. */
function utilisation_stats(PDO $db): array
{
    $tz = new DateTimeZone('Europe/Paris');
    $auj = new DateTimeImmutable('today', $tz);
    $depuis = fn(int $jours) => $auj->modify('-' . ($jours - 1) . ' days')->format('Y-m-d');
    $un = function (string $sql, array $p = []) use ($db) {
        $s = $db->prepare($sql);
        $s->execute($p);
        return (int) $s->fetchColumn();
    };
    $actifs = 'SELECT COUNT(DISTINCT appareil) FROM spot_utilisation WHERE jour >= ?';

    // Par jour, 60 derniers jours (jours sans visite compris), par plateforme.
    $jours = [];
    for ($i = 59; $i >= 0; $i--) {
        $jours[$auj->modify("-$i days")->format('Y-m-d')] = ['android' => 0, 'web' => 0, 'autre' => 0, 'nouveaux' => 0];
    }
    $s = $db->prepare('SELECT jour, plateforme, COUNT(*) FROM spot_utilisation WHERE jour >= ? GROUP BY jour, plateforme');
    $s->execute([$depuis(60)]);
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$j, $p, $n]) {
        $k = in_array($p, ['android', 'web'], true) ? $p : 'autre';
        if (isset($jours[$j])) $jours[$j][$k] += (int) $n;
    }
    $s = $db->prepare('SELECT premier, COUNT(*) FROM (SELECT MIN(jour) AS premier FROM spot_utilisation GROUP BY appareil) t
        WHERE premier >= ? GROUP BY premier');
    $s->execute([$depuis(60)]);
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$j, $n]) {
        if (isset($jours[$j])) $jours[$j]['nouveaux'] = (int) $n;
    }

    // Par semaine (lundi), 12 dernières semaines.
    $lundi = $auj->modify('monday this week');
    $semaines = [];
    for ($i = 11; $i >= 0; $i--) {
        $debut = $lundi->modify("-$i weeks");
        $semaines[$debut->format('Y-m-d')] = $un(
            'SELECT COUNT(DISTINCT appareil) FROM spot_utilisation WHERE jour >= ? AND jour < ?',
            [$debut->format('Y-m-d'), $debut->modify('+7 days')->format('Y-m-d')]
        );
    }

    $s = $db->prepare('SELECT plateforme, version, COUNT(DISTINCT appareil) n FROM spot_utilisation
        WHERE jour >= ? GROUP BY plateforme, version ORDER BY n DESC, version DESC');
    $s->execute([$depuis(7)]);
    $versions = array_map(
        fn($r) => ['plateforme' => $r[0], 'version' => $r[1], 'utilisateurs' => (int) $r[2]],
        $s->fetchAll(PDO::FETCH_NUM)
    );

    return [
        'aujourdhui' => $un($actifs, [$depuis(1)]),
        'sept_jours' => $un($actifs, [$depuis(7)]),
        'trente_jours' => $un($actifs, [$depuis(30)]),
        'total' => $un('SELECT COUNT(DISTINCT appareil) FROM spot_utilisation'),
        'premier_jour' => $db->query('SELECT MIN(jour) FROM spot_utilisation')->fetchColumn() ?: null,
        'jours' => $jours,
        'semaines' => $semaines,
        'versions_7_jours' => $versions,
    ];
}
