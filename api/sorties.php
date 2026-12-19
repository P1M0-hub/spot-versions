<?php
/**
 * « Ma sortie » : sorties publiées 7 jours et partage de position en direct.
 *
 * Ce que le serveur garde, et combien de temps :
 * - une sortie publiée (fiche, trace, photos) : 7 jours, puis effacée ;
 * - une position partagée en direct : jusqu'à 24 h après la fin de la
 *   sortie (3 jours au plus), puis effacée ;
 * - un signalement : effacé avec la sortie ;
 * - un appareil bloqué : l'empreinte (SHA-256) de son numéro tiré au hasard.
 *
 * Aucun compte, aucune adresse IP, aucun nom (sauf les participants si
 * l'auteur les écrit). L'appli envoie un numéro d'appareil tiré au hasard ;
 * le serveur n'en garde que l'empreinte, pour bloquer un appareil qui publie
 * des contenus inappropriés.
 *
 * Points d'accès (index.php?r=…) :
 *   sorties                      GET  liste des sorties publiées (7 jours)
 *   sortie&id=…                  GET  une sortie, avec sa trace
 *   sortie_photo_voir&id=…&n=…   GET  une photo (JPEG)
 *   sortie_publier               POST {appareil, fiche, trace?} → {id, jeton}
 *   sortie_modifier              POST {id, jeton, fiche}
 *   sortie_photo&id=…&jeton=…&n=… POST corps = JPEG
 *   sortie_retirer               POST {id, jeton}
 *   sortie_signaler              POST {id, motif, appareil?}
 *   suivi_creer                  POST {appareil} → {id, jeton}
 *   suivi_envoi                  POST {id, jeton, points, fin}
 *   suivi&id=…                   GET  positions partagées
 */

declare(strict_types=1);

const SORTIE_DUREE = 7 * 86400;
const SUIVI_APRES_FIN = 86400;
const SUIVI_MAX = 3 * 86400;
const SORTIES_PAR_JOUR = 10;
const PHOTOS_MAX = 6;
const PHOTO_OCTETS_MAX = 1500000;
const TRACE_POINTS_MAX = 3001;
const SUIVI_POINTS_MAX = 20000;

final class Sorties
{
    public function __construct(public PDO $db)
    {
    }

    public static function ouvrir(array $config): self
    {
        $db = new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        // Tables créées si besoin : rejouable, sans perte.
        $db->exec('CREATE TABLE IF NOT EXISTS spot_sorties (
            id CHAR(12) PRIMARY KEY,
            jeton CHAR(64) NOT NULL,
            appareil CHAR(64) NOT NULL,
            cree INT NOT NULL,
            date_sortie DATE NOT NULL,
            lat DOUBLE NOT NULL,
            lon DOUBLE NOT NULL,
            fiche MEDIUMTEXT NOT NULL,
            trace MEDIUMTEXT NULL,
            photos TINYINT NOT NULL DEFAULT 0,
            KEY cree (cree),
            KEY appareil (appareil)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS spot_sorties_photos (
            sortie CHAR(12) NOT NULL,
            n TINYINT NOT NULL,
            jpeg MEDIUMBLOB NOT NULL,
            PRIMARY KEY (sortie, n)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS spot_signalements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sortie CHAR(12) NOT NULL,
            motif VARCHAR(500) NOT NULL,
            cree INT NOT NULL,
            KEY sortie (sortie)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS spot_bloques (
            appareil CHAR(64) PRIMARY KEY,
            cree INT NOT NULL,
            raison VARCHAR(200) NOT NULL DEFAULT \'\'
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS spot_suivis (
            id CHAR(16) PRIMARY KEY,
            jeton CHAR(64) NOT NULL,
            appareil CHAR(64) NOT NULL,
            cree INT NOT NULL,
            maj INT NOT NULL,
            fin INT NULL,
            points MEDIUMTEXT NOT NULL,
            KEY maj (maj)
        )');
        $s = new self($db);
        $s->menage();
        return $s;
    }

    /** Efface tout ce qui a dépassé sa durée de vie. */
    public function menage(): void
    {
        $limite = time() - SORTIE_DUREE;
        $this->db->prepare('DELETE FROM spot_sorties_photos WHERE sortie IN (SELECT id FROM spot_sorties WHERE cree < ?)')->execute([$limite]);
        $this->db->prepare('DELETE FROM spot_signalements WHERE sortie IN (SELECT id FROM spot_sorties WHERE cree < ?)')->execute([$limite]);
        $this->db->prepare('DELETE FROM spot_sorties WHERE cree < ?')->execute([$limite]);
        $t = time();
        $this->db->prepare('DELETE FROM spot_suivis WHERE (fin IS NOT NULL AND fin < ?) OR maj < ? OR cree < ?')
            ->execute([$t - SUIVI_APRES_FIN, $t - SUIVI_APRES_FIN, $t - SUIVI_MAX]);
    }

    // ------------------------------------------------------------ Outils

    public static function hasard(int $octets): string
    {
        return bin2hex(random_bytes($octets));
    }

    public static function appareil(mixed $id): string
    {
        $id = (string) $id;
        if (!preg_match('/^[0-9a-f]{32}$/', $id)) throw new InvalidArgumentException('Numéro d\'appareil invalide');
        return hash('sha256', $id);
    }

    public function bloque(string $appareilH): bool
    {
        $s = $this->db->prepare('SELECT 1 FROM spot_bloques WHERE appareil = ?');
        $s->execute([$appareilH]);
        return (bool) $s->fetchColumn();
    }

    /** Texte nettoyé : coupé à [max] caractères, sans caractères de contrôle. */
    public static function texte(mixed $v, int $max): ?string
    {
        if (!is_string($v)) return null;
        $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '');
        if ($v === '') return null;
        return mb_substr($v, 0, $max);
    }

    public static function entier(mixed $v, int $min, int $max): ?int
    {
        if (!is_int($v) && !(is_float($v) && floor($v) == $v)) return null;
        $v = (int) $v;
        return $v < $min || $v > $max ? null : $v;
    }

    /** Fiche reçue de l'appli : seuls les champs connus, de la bonne forme. */
    public static function fiche(mixed $f): array
    {
        if (!is_array($f)) throw new InvalidArgumentException('Fiche manquante');
        $cot = '/^(F|PD|AD|D|TD)[+-]?$/';
        $out = [
            'date' => is_string($f['date'] ?? null) && preg_match('/^\d{4}-\d\d-\d\d$/', $f['date']) ? $f['date'] : null,
            'nom' => self::texte($f['nom'] ?? null, 120) ?? 'Sortie',
            'participants' => self::texte($f['participants'] ?? null, 200),
            'massif' => self::texte($f['massif'] ?? null, 80),
            'altitude_sommet' => self::entier($f['altitude_sommet'] ?? null, 0, 9000),
            'denivele' => self::entier($f['denivele'] ?? null, 0, 9000),
            'altitude_depart' => self::entier($f['altitude_depart'] ?? null, 0, 9000),
            'altitude_chaussage' => self::entier($f['altitude_chaussage'] ?? null, 0, 9000),
            'orientation' => in_array($f['orientation'] ?? null, ['N', 'NE', 'E', 'SE', 'S', 'SO', 'O', 'NO'], true) ? $f['orientation'] : null,
            'diff_montee' => is_string($f['diff_montee'] ?? null) && preg_match($cot, $f['diff_montee']) ? $f['diff_montee'] : null,
            'diff_descente' => is_string($f['diff_descente'] ?? null) && preg_match($cot, $f['diff_descente']) ? $f['diff_descente'] : null,
            'heure_depart' => self::texte($f['heure_depart'] ?? null, 5),
            'heure_arrivee' => self::texte($f['heure_arrivee'] ?? null, 5),
            'meteo_prevue' => self::texte($f['meteo_prevue'] ?? null, 200),
            'meteo_juste' => ($f['meteo_juste'] ?? false) === true,
            'meteo_commentaire' => self::texte($f['meteo_commentaire'] ?? null, 2000),
            'avalanches' => self::texte($f['avalanches'] ?? null, 2000),
            'commentaire' => self::texte($f['commentaire'] ?? null, 5000),
            'neige' => [],
            'sommet' => null,
        ];
        foreach (array_slice(is_array($f['neige'] ?? null) ? $f['neige'] : [], 0, 10) as $n) {
            if (!is_array($n)) continue;
            $type = self::texte($n['type'] ?? null, 30);
            if ($type === null) continue;
            $out['neige'][] = [
                'altitudes' => self::texte($n['altitudes'] ?? null, 40) ?? '',
                'type' => $type,
                'epaisseur' => self::entier($n['epaisseur'] ?? null, 0, 500),
            ];
        }
        $s = $f['sommet'] ?? null;
        if (is_array($s) && count($s) === 2 && is_numeric($s[0]) && is_numeric($s[1])
            && abs((float) $s[0]) <= 90 && abs((float) $s[1]) <= 180) {
            $out['sommet'] = [round((float) $s[0], 5), round((float) $s[1], 5)];
        }
        if ($out['date'] === null) throw new InvalidArgumentException('Date invalide');
        return array_filter($out, fn($v) => $v !== null && $v !== []);
    }

    /** Trace reçue : [[lat, lon, altitude|null, secondes], …]. */
    public static function trace(mixed $t, int $max): array
    {
        if (!is_array($t)) return [];
        if (count($t) > $max) throw new InvalidArgumentException('Trace trop longue');
        $out = [];
        foreach ($t as $p) {
            if (!is_array($p) || count($p) < 2 || !is_numeric($p[0]) || !is_numeric($p[1])) continue;
            $lat = (float) $p[0];
            $lon = (float) $p[1];
            if (abs($lat) > 90 || abs($lon) > 180) continue;
            $out[] = [
                round($lat, 5),
                round($lon, 5),
                isset($p[2]) && is_numeric($p[2]) ? (int) $p[2] : null,
                isset($p[3]) && is_numeric($p[3]) ? (int) $p[3] : 0,
            ];
        }
        return $out;
    }

    /** Où placer la sortie : le sommet choisi, sinon le point le plus haut. */
    public static function position(array $fiche, array $trace): ?array
    {
        if (isset($fiche['sommet'])) return $fiche['sommet'];
        if (!$trace) return null;
        $haut = $trace[0];
        foreach ($trace as $p) {
            if ($p[2] !== null && ($haut[2] === null || $p[2] > $haut[2])) $haut = $p;
        }
        return [$haut[0], $haut[1]];
    }

    /** @return array{0:array,1:string} sortie et code secret vérifiés */
    public function verifier(mixed $id, mixed $jeton): array
    {
        $id = (string) $id;
        if (!preg_match('/^[0-9a-f]{12}$/', $id)) throw new InvalidArgumentException('Sortie inconnue');
        $s = $this->db->prepare('SELECT * FROM spot_sorties WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if (!$r || !hash_equals($r['jeton'], hash('sha256', (string) $jeton))) {
            throw new InvalidArgumentException('Sortie inconnue ou code invalide');
        }
        return [$r, $id];
    }

    // ------------------------------------------------------ Publication

    public function publier(array $corps): array
    {
        $app = self::appareil($corps['appareil'] ?? '');
        if ($this->bloque($app)) throw new DomainException('Cet appareil ne peut plus publier sur Spot.');
        $n = $this->db->prepare('SELECT COUNT(*) FROM spot_sorties WHERE appareil = ? AND cree > ?');
        $n->execute([$app, time() - 86400]);
        if ((int) $n->fetchColumn() >= SORTIES_PAR_JOUR) throw new DomainException('Trop de publications aujourd\'hui, réessayez demain.');
        $fiche = self::fiche($corps['fiche'] ?? null);
        $trace = self::trace($corps['trace'] ?? [], TRACE_POINTS_MAX);
        $pos = self::position($fiche, $trace);
        if ($pos === null) throw new InvalidArgumentException('Ni trace ni sommet : impossible de placer la sortie');
        $id = self::hasard(6);
        $jeton = self::hasard(16);
        $this->db->prepare('INSERT INTO spot_sorties (id, jeton, appareil, cree, date_sortie, lat, lon, fiche, trace)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $id, hash('sha256', $jeton), $app, time(), $fiche['date'], $pos[0], $pos[1],
            json_encode($fiche, JSON_UNESCAPED_UNICODE), $trace ? json_encode($trace) : null,
        ]);
        return ['id' => $id, 'jeton' => $jeton, 'expire' => time() + SORTIE_DUREE];
    }

    public function modifier(array $corps): void
    {
        [$r, $id] = $this->verifier($corps['id'] ?? '', $corps['jeton'] ?? '');
        $fiche = self::fiche($corps['fiche'] ?? null);
        $trace = $r['trace'] ? (array) json_decode($r['trace'], true) : [];
        $pos = self::position($fiche, $trace) ?? [(float) $r['lat'], (float) $r['lon']];
        $this->db->prepare('UPDATE spot_sorties SET fiche = ?, date_sortie = ?, lat = ?, lon = ? WHERE id = ?')
            ->execute([json_encode($fiche, JSON_UNESCAPED_UNICODE), $fiche['date'], $pos[0], $pos[1], $id]);
    }

    public function photo(string $id, string $jeton, int $n, string $jpeg): void
    {
        [, $id] = $this->verifier($id, $jeton);
        if ($n < 0 || $n >= PHOTOS_MAX) throw new InvalidArgumentException('Photo en trop');
        if (strlen($jpeg) > PHOTO_OCTETS_MAX) throw new InvalidArgumentException('Photo trop lourde');
        if (strncmp($jpeg, "\xFF\xD8\xFF", 3) !== 0) throw new InvalidArgumentException('Ce n\'est pas une photo JPEG');
        $this->db->prepare('DELETE FROM spot_sorties_photos WHERE sortie = ? AND n = ?')->execute([$id, $n]);
        $s = $this->db->prepare('INSERT INTO spot_sorties_photos (sortie, n, jpeg) VALUES (?, ?, ?)');
        $s->bindValue(1, $id);
        $s->bindValue(2, $n, PDO::PARAM_INT);
        $s->bindValue(3, $jpeg, PDO::PARAM_LOB);
        $s->execute();
        $this->db->prepare('UPDATE spot_sorties SET photos = (SELECT COUNT(*) FROM spot_sorties_photos WHERE sortie = ?) WHERE id = ?')
            ->execute([$id, $id]);
    }

    public function retirer(string $id): void
    {
        foreach (['spot_sorties_photos' => 'sortie', 'spot_signalements' => 'sortie', 'spot_sorties' => 'id'] as $t => $c) {
            $this->db->prepare("DELETE FROM $t WHERE $c = ?")->execute([$id]);
        }
    }

    public function signaler(array $corps): void
    {
        $id = (string) ($corps['id'] ?? '');
        $s = $this->db->prepare('SELECT 1 FROM spot_sorties WHERE id = ?');
        $s->execute([$id]);
        if (!$s->fetchColumn()) throw new InvalidArgumentException('Sortie inconnue');
        $n = $this->db->prepare('SELECT COUNT(*) FROM spot_signalements WHERE sortie = ?');
        $n->execute([$id]);
        if ((int) $n->fetchColumn() >= 50) return;
        $this->db->prepare('INSERT INTO spot_signalements (sortie, motif, cree) VALUES (?, ?, ?)')
            ->execute([$id, self::texte($corps['motif'] ?? null, 500) ?? '', time()]);
    }

    // ----------------------------------------------------------- Lecture

    private static function resume(array $r): array
    {
        $f = (array) json_decode($r['fiche'], true);
        return [
            'id' => $r['id'],
            'date' => $r['date_sortie'],
            'publie' => date('c', (int) $r['cree']),
            'lat' => (float) $r['lat'],
            'lon' => (float) $r['lon'],
            'photos' => (int) $r['photos'],
            'trace' => $r['trace'] !== null,
        ] + array_intersect_key($f, array_flip(['nom', 'altitude_sommet', 'massif', 'denivele', 'orientation', 'diff_montee', 'diff_descente']));
    }

    public function liste(): array
    {
        $s = $this->db->prepare('SELECT id, date_sortie, cree, lat, lon, photos, fiche, trace IS NOT NULL AS a_trace
            FROM spot_sorties WHERE cree >= ? ORDER BY date_sortie DESC, cree DESC LIMIT 2000');
        $s->execute([time() - SORTIE_DUREE]);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['trace'] = $r['a_trace'] ? '' : null;
            $out[] = self::resume($r);
        }
        return $out;
    }

    public function une(string $id): ?array
    {
        $s = $this->db->prepare('SELECT * FROM spot_sorties WHERE id = ? AND cree >= ?');
        $s->execute([$id, time() - SORTIE_DUREE]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $f = (array) json_decode($r['fiche'], true);
        // La trace complète remplace l'indicateur « trace » du résumé.
        return ['trace' => $r['trace'] ? json_decode($r['trace'], true) : []] + self::resume($r) + $f;
    }

    public function voirPhoto(string $id, int $n): ?string
    {
        $s = $this->db->prepare('SELECT jpeg FROM spot_sorties_photos WHERE sortie = ? AND n = ?');
        $s->execute([$id, $n]);
        $j = $s->fetchColumn();
        return $j === false ? null : (string) $j;
    }

    // ------------------------------------------------- Suivi en direct

    public function suiviCreer(array $corps): array
    {
        $app = self::appareil($corps['appareil'] ?? '');
        $n = $this->db->prepare('SELECT COUNT(*) FROM spot_suivis WHERE appareil = ? AND cree > ?');
        $n->execute([$app, time() - 86400]);
        if ((int) $n->fetchColumn() >= 10) throw new DomainException('Trop de partages aujourd\'hui, réessayez demain.');
        $id = self::hasard(8);
        $jeton = self::hasard(16);
        $this->db->prepare('INSERT INTO spot_suivis (id, jeton, appareil, cree, maj, points) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, hash('sha256', $jeton), $app, time(), time(), '[]']);
        return ['id' => $id, 'jeton' => $jeton];
    }

    public function suiviEnvoi(array $corps): void
    {
        $id = (string) ($corps['id'] ?? '');
        if (!preg_match('/^[0-9a-f]{16}$/', $id)) throw new InvalidArgumentException('Partage inconnu');
        $this->db->beginTransaction();
        try {
            $s = $this->db->prepare('SELECT jeton, points, fin FROM spot_suivis WHERE id = ? FOR UPDATE');
            $s->execute([$id]);
            $r = $s->fetch(PDO::FETCH_ASSOC);
            if (!$r || !hash_equals($r['jeton'], hash('sha256', (string) ($corps['jeton'] ?? '')))) {
                throw new InvalidArgumentException('Partage inconnu ou terminé');
            }
            $pts = (array) json_decode($r['points'], true);
            $neufs = self::trace($corps['points'] ?? [], 5000);
            $pts = array_merge($pts, $neufs);
            if (count($pts) > SUIVI_POINTS_MAX) {
                // Trop long : on garde un point sur deux des plus anciens.
                $moitie = intdiv(count($pts), 2);
                $pts = array_merge(array_values(array_filter(array_slice($pts, 0, $moitie), fn($k) => $k % 2 === 0, ARRAY_FILTER_USE_KEY)), array_slice($pts, $moitie));
            }
            $fin = ($corps['fin'] ?? false) === true ? time() : ($r['fin'] !== null ? (int) $r['fin'] : null);
            $this->db->prepare('UPDATE spot_suivis SET points = ?, maj = ?, fin = ? WHERE id = ?')
                ->execute([json_encode($pts), time(), $fin, $id]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function suivi(string $id): ?array
    {
        $s = $this->db->prepare('SELECT cree, maj, fin, points FROM spot_suivis WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return [
            'debut' => (int) $r['cree'],
            'maj' => (int) $r['maj'],
            'fin' => $r['fin'] === null ? null : (int) $r['fin'],
            'expire' => min((int) $r['cree'] + SUIVI_MAX, ($r['fin'] === null ? (int) $r['maj'] : (int) $r['fin']) + SUIVI_APRES_FIN),
            'points' => json_decode($r['points'], true),
        ];
    }

    // -------------------------------------------------------- Modération

    public function signalements(): array
    {
        $s = $this->db->query('SELECT s.id, s.date_sortie, s.cree, s.fiche, s.photos, s.appareil,
                COUNT(g.id) AS n, GROUP_CONCAT(g.motif SEPARATOR \'\n\') AS motifs
            FROM spot_signalements g JOIN spot_sorties s ON s.id = g.sortie
            GROUP BY s.id, s.date_sortie, s.cree, s.fiche, s.photos, s.appareil ORDER BY MAX(g.cree) DESC');
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    public function bloquer(string $id, string $raison): void
    {
        $s = $this->db->prepare('SELECT appareil FROM spot_sorties WHERE id = ?');
        $s->execute([$id]);
        $app = $s->fetchColumn();
        if ($app === false) return;
        $this->db->prepare('INSERT IGNORE INTO spot_bloques (appareil, cree, raison) VALUES (?, ?, ?)')
            ->execute([$app, time(), mb_substr($raison, 0, 200)]);
        // Toutes les sorties de cet appareil disparaissent.
        $s = $this->db->prepare('SELECT id FROM spot_sorties WHERE appareil = ?');
        $s->execute([$app]);
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $autre) $this->retirer((string) $autre);
    }

    public function ignorer(string $id): void
    {
        $this->db->prepare('DELETE FROM spot_signalements WHERE sortie = ?')->execute([$id]);
    }

    public function bloques(): array
    {
        return $this->db->query('SELECT appareil, cree, raison FROM spot_bloques ORDER BY cree DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function debloquer(string $appareilH): void
    {
        $this->db->prepare('DELETE FROM spot_bloques WHERE appareil = ?')->execute([$appareilH]);
    }
}

/** Corps JSON de la requête (l'appli l'envoie en text/plain : pas de pré-vol CORS). */
function sorties_corps(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 2000000);
    $j = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($j)) fail(400, 'Corps JSON attendu');
    return $j;
}

/** Traite les routes de « Ma sortie ». Ne revient pas. */
function sorties_route(string $route, array $config): never
{
    // Données publiques : lisibles depuis n'importe quel site (version web).
    header('Access-Control-Allow-Origin: *');
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    try {
        $s = Sorties::ouvrir($config);
    } catch (Throwable $e) {
        fail(503, 'Base indisponible');
    }
    try {
        switch ($route) {
            case 'sorties':
                send_json(200, json_encode(['sorties' => $s->liste()], JSON_UNESCAPED_UNICODE));
            case 'sortie':
                $r = $s->une((string) ($_GET['id'] ?? ''));
                $r ? send_json(200, json_encode($r, JSON_UNESCAPED_UNICODE)) : fail(404, 'Sortie inconnue ou effacée');
            case 'sortie_photo_voir':
                $jpeg = $s->voirPhoto((string) ($_GET['id'] ?? ''), (int) ($_GET['n'] ?? -1));
                if ($jpeg === null) fail(404, 'Photo inconnue');
                header('Content-Type: image/jpeg');
                header('Cache-Control: public, max-age=86400');
                echo $jpeg;
                exit;
            case 'suivi':
                $r = $s->suivi((string) ($_GET['id'] ?? ''));
                $r ? send_json(200, json_encode($r)) : fail(404, 'Ce lien n\'est plus valable : la sortie est terminée depuis plus de 24 h.');
        }
        if (!$post) fail(405, 'POST attendu');
        switch ($route) {
            case 'sortie_publier':
                send_json(200, json_encode($s->publier(sorties_corps())));
            case 'sortie_modifier':
                $s->modifier(sorties_corps());
                send_json(200, '{"ok":true}');
            case 'sortie_photo':
                $jpeg = file_get_contents('php://input', false, null, 0, PHOTO_OCTETS_MAX + 1);
                $s->photo((string) ($_GET['id'] ?? ''), (string) ($_GET['jeton'] ?? ''), (int) ($_GET['n'] ?? -1), $jpeg === false ? '' : $jpeg);
                send_json(200, '{"ok":true}');
            case 'sortie_retirer':
                $c = sorties_corps();
                [, $id] = $s->verifier($c['id'] ?? '', $c['jeton'] ?? '');
                $s->retirer($id);
                send_json(200, '{"ok":true}');
            case 'sortie_signaler':
                $s->signaler(sorties_corps());
                send_json(200, '{"ok":true}');
            case 'suivi_creer':
                send_json(200, json_encode($s->suiviCreer(sorties_corps())));
            case 'suivi_envoi':
                $s->suiviEnvoi(sorties_corps());
                send_json(200, '{"ok":true}');
        }
    } catch (DomainException $e) {
        fail(403, $e->getMessage());
    } catch (InvalidArgumentException $e) {
        fail(400, $e->getMessage());
    } catch (Throwable $e) {
        error_log('Ma sortie : ' . $e->getMessage());
        fail(500, 'Erreur du serveur');
    }
    fail(404, 'Service inconnu');
}
