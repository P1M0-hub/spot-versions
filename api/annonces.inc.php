<?php
/**
 * Annonces envoyées aux téléphones depuis la page d'administration :
 *  - messages : fenêtre affichée une seule fois à l'ouverture de Spot,
 *    entre deux dates ;
 *  - ouvertures : image ou animation jouée à l'ouverture à la place de la
 *    vidéo tuto habituelle, entre deux dates (fichiers dans /medias/accueil).
 *
 *   index.php?r=annonces   GET → {"messages":[…], "ouvertures":[…]}
 *
 * La réponse contient aussi les annonces à venir : l'appli télécharge une
 * ouverture à l'avance et décide elle-même avec la date du téléphone, même
 * sans réseau. Les annonces terminées, masquées ou effacées n'y sont plus.
 * Il faut une version de l'appli qui lit cette adresse (2.25 ou plus).
 */

declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/medias.inc.php';

const ANNONCES_URL_MEDIAS = 'https://spot.maxofficine.fr/api/medias/accueil/';

final class Annonces
{
    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS spot_annonces (
            id INT AUTO_INCREMENT PRIMARY KEY,
            genre VARCHAR(12) NOT NULL,
            titre VARCHAR(120) NOT NULL DEFAULT \'\',
            texte TEXT NULL,
            lien VARCHAR(300) NULL,
            fichier VARCHAR(80) NULL,
            media VARCHAR(8) NULL,
            octets INT NOT NULL DEFAULT 0,
            duree INT NOT NULL DEFAULT 0,
            debut DATE NULL,
            fin DATE NULL,
            masque TINYINT NOT NULL DEFAULT 0,
            efface TINYINT NOT NULL DEFAULT 0,
            cree INT NOT NULL,
            auteur VARCHAR(40) NOT NULL DEFAULT \'\',
            KEY genre (genre)
        )');
    }

    /** @return list<array> annonces d'un genre, les plus récentes d'abord */
    public function liste(string $genre): array
    {
        $s = $this->db->prepare('SELECT * FROM spot_annonces WHERE genre = ? AND efface = 0 ORDER BY id DESC');
        $s->execute([$genre]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    public function une(int $id): ?array
    {
        $s = $this->db->prepare('SELECT * FROM spot_annonces WHERE id = ? AND efface = 0');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function creerMessage(string $titre, string $texte, ?string $lien, ?string $debut, ?string $fin, string $auteur): int
    {
        $this->db->prepare('INSERT INTO spot_annonces (genre, titre, texte, lien, debut, fin, cree, auteur) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(['message', $titre, $texte, $lien, $debut, $fin, time(), $auteur]);
        return (int) $this->db->lastInsertId();
    }

    public function modifierMessage(int $id, string $titre, string $texte, ?string $lien, ?string $debut, ?string $fin, bool $masque): void
    {
        $this->db->prepare("UPDATE spot_annonces SET titre = ?, texte = ?, lien = ?, debut = ?, fin = ?, masque = ? WHERE id = ? AND genre = 'message'")
            ->execute([$titre, $texte, $lien, $debut, $fin, (int) $masque, $id]);
    }

    /** Range un fichier déjà vérifié comme ouverture. */
    public function creerOuverture(string $tmp, array $v, string $titre, int $duree, string $debut, string $fin, string $auteur): int
    {
        $dir = medias_dossier('accueil');
        $nom = medias_nom_libre($titre !== '' ? $titre : 'ouverture', $v['ext'], function (string $n) use ($dir): bool {
            if (is_file("$dir/$n")) return true;
            $s = $this->db->prepare('SELECT 1 FROM spot_annonces WHERE fichier = ?');
            $s->execute([$n]);
            return (bool) $s->fetchColumn();
        });
        if (!move_uploaded_file($tmp, "$dir/$nom")) throw new RuntimeException('Rangement impossible.');
        @chmod("$dir/$nom", 0644);
        $this->db->prepare('INSERT INTO spot_annonces (genre, titre, fichier, media, octets, duree, debut, fin, cree, auteur) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(['ouverture', $titre, $nom, $v['type'], $v['octets'], $duree, $debut, $fin, time(), $auteur]);
        return (int) $this->db->lastInsertId();
    }

    public function modifierOuverture(int $id, string $titre, int $duree, string $debut, string $fin, bool $masque): void
    {
        $this->db->prepare("UPDATE spot_annonces SET titre = ?, duree = ?, debut = ?, fin = ?, masque = ? WHERE id = ? AND genre = 'ouverture'")
            ->execute([$titre, $duree, $debut, $fin, (int) $masque, $id]);
    }

    public function effacer(int $id): void
    {
        $a = $this->une($id);
        if (!$a) return;
        if ($a['fichier']) @unlink(medias_dossier('accueil') . '/' . basename((string) $a['fichier']));
        $this->db->prepare('UPDATE spot_annonces SET efface = 1 WHERE id = ?')->execute([$id]);
    }

    /** Réponse pour l'appli : en cours et à venir. */
    public function pourAppli(): array
    {
        $auj = date('Y-m-d');
        $garder = fn(array $a) => !$a['masque'] && ($a['fin'] === null || $a['fin'] >= $auj);
        $messages = [];
        foreach (array_reverse($this->liste('message')) as $a) {
            if (!$garder($a)) continue;
            $messages[] = array_filter([
                'id' => (int) $a['id'], 'titre' => $a['titre'], 'texte' => (string) $a['texte'],
                'lien' => $a['lien'], 'debut' => $a['debut'], 'fin' => $a['fin'],
            ], fn($v) => $v !== null && $v !== '');
        }
        $ouvertures = [];
        $dir = medias_dossier('accueil');
        foreach (array_reverse($this->liste('ouverture')) as $a) {
            if (!$garder($a) || !is_file($dir . '/' . $a['fichier'])) continue;
            $ouvertures[] = [
                'id' => (int) $a['id'], 'type' => $a['media'], 'fichier' => $a['fichier'],
                'url' => ANNONCES_URL_MEDIAS . $a['fichier'], 'octets' => (int) $a['octets'],
                'duree' => (int) $a['duree'], 'debut' => $a['debut'], 'fin' => $a['fin'],
            ];
        }
        return ['messages' => array_slice($messages, -20), 'ouvertures' => array_slice($ouvertures, -5)];
    }
}

/** Route publique ?r=annonces. Ne revient pas. */
function annonces_route(array $config): never
{
    try {
        $db = new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $r = (new Annonces($db))->pourAppli();
    } catch (Throwable $e) {
        fail(503, 'Base indisponible');
    }
    header('Access-Control-Allow-Origin: *');
    send_json(200, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
