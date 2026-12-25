<?php
/**
 * Vidéos tuto (animations de l'accueil et menu Paramètres > Tuto).
 *
 * Deux sources :
 *  - celles du dépôt : api/animations/ + api/animations/liste.json, gérées
 *    par demande de fusion comme avant (on n'y touche pas d'ici) ;
 *  - celles envoyées depuis la page d'administration : volume /medias/animations.
 * La page d'administration règle pour chacune l'ordre, le titre, une période
 * de passage (du … au …) et peut la masquer. Ces réglages sont dans la table
 * spot_tutos. Une vidéo du dépôt renommée (partager-1 → partager-2) reprend
 * les réglages de l'ancienne.
 *
 * Chaque vidéo a aussi un nombre de passages à l'ouverture (0 à 3, 1 par
 * défaut) : 0 la garde seulement dans le menu Tuto, 2 la fait revenir.
 *
 * L'appli lit /api/animations/liste.json, désormais calculé ici
 * (animations-liste.php) : seulement les vidéos en ligne aujourd'hui, dans
 * l'ordre choisi, 15 au plus. Les téléphones effacent celles qui sortent de
 * la liste et les retéléchargent quand elles y reviennent.
 */

declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/admin.inc.php';
require_once __DIR__ . '/medias.inc.php';

const TUTOS_MAX = 15;

final class Tutos
{
    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS spot_tutos (
            fichier VARCHAR(80) PRIMARY KEY,
            titre VARCHAR(120) NULL,
            rang INT NULL,
            debut DATE NULL,
            fin DATE NULL,
            masque TINYINT NOT NULL DEFAULT 0,
            envoye TINYINT NOT NULL DEFAULT 0,
            octets INT NOT NULL DEFAULT 0,
            efface TINYINT NOT NULL DEFAULT 0,
            cree INT NOT NULL DEFAULT 0
        )');
        // Nombre de passages à l'ouverture de Spot (0 : seulement dans le menu Tuto).
        $db->exec('ALTER TABLE spot_tutos ADD COLUMN IF NOT EXISTS passages TINYINT NULL');
    }

    private static function base(string $fichier): string
    {
        return (string) preg_replace('/(-\d+)?\.mp4$/', '', $fichier);
    }

    /** @return list<array{fichier:string,octets:int,titre:string}> liste du dépôt */
    public static function depot(): array
    {
        $j = json_decode((string) @file_get_contents(__DIR__ . '/animations/liste.json'), true);
        $r = [];
        foreach ((array) ($j['animations'] ?? []) as $a) {
            $f = (string) ($a['fichier'] ?? '');
            if (!preg_match('/^[a-z0-9][a-z0-9-]*\.mp4$/', $f) || !is_file(__DIR__ . '/animations/' . $f)) continue;
            $r[] = ['fichier' => $f, 'octets' => (int) ($a['octets'] ?? 0), 'titre' => (string) ($a['titre'] ?? $f)];
        }
        return $r;
    }

    /**
     * Toutes les vidéos, dans l'ordre : fichier, titre, titre_depot, octets,
     * rang, debut, fin, masque, envoye.
     */
    public function toutes(): array
    {
        $lignes = [];
        foreach ($this->db->query('SELECT * FROM spot_tutos WHERE efface = 0')->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $lignes[$l['fichier']] = $l;
        }
        $depot = self::depot();
        $dansDepot = array_column($depot, 'fichier', 'fichier');
        // Réglages d'une ancienne version qui n'est plus dans le dépôt, par nom de base.
        $orphelins = [];
        foreach ($lignes as $f => $l) {
            if (!$l['envoye'] && !isset($dansDepot[$f])) $orphelins[self::base($f)] = $l;
        }
        $r = [];
        foreach ($depot as $i => $a) {
            $l = $lignes[$a['fichier']] ?? $orphelins[self::base($a['fichier'])] ?? null;
            $r[] = [
                'fichier' => $a['fichier'],
                'titre' => ($l['titre'] ?? '') !== '' ? (string) $l['titre'] : $a['titre'],
                'titre_depot' => $a['titre'],
                'octets' => $a['octets'],
                'rang' => $l && $l['rang'] !== null ? (int) $l['rang'] : ($i + 1) * 10 - 5,
                'debut' => $l['debut'] ?? null,
                'fin' => $l['fin'] ?? null,
                'masque' => (bool) ($l['masque'] ?? false),
                'passages' => isset($l['passages']) ? (int) $l['passages'] : 1,
                'envoye' => false,
            ];
        }
        $dir = medias_dossier('animations');
        foreach ($lignes as $f => $l) {
            if (!$l['envoye'] || isset($dansDepot[$f]) || !is_file("$dir/$f")) continue;
            $r[] = [
                'fichier' => $f,
                'titre' => (string) $l['titre'],
                'titre_depot' => '',
                'octets' => (int) $l['octets'],
                'rang' => $l['rang'] !== null ? (int) $l['rang'] : 100000,
                'debut' => $l['debut'],
                'fin' => $l['fin'],
                'masque' => (bool) $l['masque'],
                'passages' => isset($l['passages']) ? (int) $l['passages'] : 1,
                'envoye' => true,
            ];
        }
        usort($r, fn($a, $b) => [$a['rang'], $a['fichier']] <=> [$b['rang'], $b['fichier']]);
        return $r;
    }

    /**
     * Liste servie à l'appli (format de liste.json) :
     *  - animations : vidéos en ligne, dans l'ordre (menu Tuto) ;
     *  - ouverture : ordre de passage à l'ouverture de Spot, une par lancement
     *    (appli 2.25 et plus). Chaque vidéo y figure autant de fois que son
     *    nombre de passages : un premier tour dans l'ordre, puis les passages
     *    en plus, dans l'ordre aussi.
     */
    public function pourAppli(): array
    {
        $r = [];
        $tours = [];
        foreach ($this->toutes() as $t) {
            if (admin_etat($t['masque'], $t['debut'], $t['fin'])[0] !== 'enligne') continue;
            if ($t['octets'] <= 0 || $t['octets'] > MEDIA_VIDEO_MAX) continue;
            $r[] = ['fichier' => $t['fichier'], 'octets' => $t['octets'], 'titre' => $t['titre']];
            for ($k = 0; $k < $t['passages']; $k++) $tours[$k][] = $t['fichier'];
            if (count($r) >= TUTOS_MAX) break;
        }
        ksort($tours);
        return ['ouverture' => array_merge([], ...$tours), 'animations' => $r];
    }

    private function ecrire(string $fichier, array $champs): void
    {
        $cols = array_keys($champs);
        $sql = 'INSERT INTO spot_tutos (fichier, ' . implode(', ', $cols) . ', cree) VALUES (?, '
            . implode(', ', array_fill(0, count($cols), '?')) . ', ?) ON DUPLICATE KEY UPDATE '
            . implode(', ', array_map(fn($c) => "$c = VALUES($c)", $cols));
        $this->db->prepare($sql)->execute([$fichier, ...array_values($champs), time()]);
    }

    /** Monte ([$sens] = -1) ou descend (+1) une vidéo. Renumérote tout : 10, 20, 30… */
    public function deplacer(string $fichier, int $sens): void
    {
        $noms = array_column($this->toutes(), 'fichier');
        $i = array_search($fichier, $noms, true);
        $j = $i === false ? -1 : $i + $sens;
        if ($j < 0 || $j >= count($noms)) return;
        [$noms[$i], $noms[$j]] = [$noms[$j], $noms[$i]];
        $this->ordonner($noms);
    }

    /** @param list<string> $noms */
    public function ordonner(array $noms): void
    {
        $toutes = array_column($this->toutes(), null, 'fichier');
        foreach (array_values($noms) as $k => $f) {
            if (!isset($toutes[$f])) continue;
            $t = $toutes[$f];
            // Les réglages hérités d'une ancienne version sont recopiés au passage.
            $this->ecrire($f, [
                'rang' => ($k + 1) * 10,
                'titre' => $t['titre'] !== $t['titre_depot'] ? $t['titre'] : null,
                'debut' => $t['debut'], 'fin' => $t['fin'], 'masque' => (int) $t['masque'],
                'envoye' => (int) $t['envoye'], 'octets' => $t['octets'], 'passages' => $t['passages'],
            ]);
        }
    }

    public function regler(string $fichier, string $titre, ?string $debut, ?string $fin, bool $masque, int $passages = 1): bool
    {
        $t = array_column($this->toutes(), null, 'fichier')[$fichier] ?? null;
        if (!$t) return false;
        $titre = trim($titre);
        if (!$t['envoye'] && ($titre === '' || $titre === $t['titre_depot'])) $titre = null;
        $this->ecrire($fichier, [
            'titre' => $titre ?? ($t['envoye'] ? $t['titre'] : null),
            'rang' => $t['rang'], 'debut' => $debut, 'fin' => $fin, 'masque' => (int) $masque,
            'envoye' => (int) $t['envoye'], 'octets' => $t['octets'], 'passages' => max(0, min(3, $passages)),
        ]);
        return true;
    }

    /** Range un fichier déjà vérifié. Renvoie son nom. */
    public function ajouter(string $tmp, string $titre, int $octets, ?string $debut, ?string $fin): string
    {
        $dir = medias_dossier('animations');
        $pris = function (string $n) use ($dir): bool {
            if (is_file(__DIR__ . "/animations/$n") || is_file("$dir/$n")) return true;
            $s = $this->db->prepare('SELECT 1 FROM spot_tutos WHERE fichier = ?');
            $s->execute([$n]);
            return (bool) $s->fetchColumn();
        };
        $nom = medias_nom_libre($titre, 'mp4', $pris);
        if (!move_uploaded_file($tmp, "$dir/$nom")) throw new RuntimeException('Rangement impossible.');
        @chmod("$dir/$nom", 0644);
        $rang = max([0, ...array_column($this->toutes(), 'rang')]) + 10;
        $this->ecrire($nom, [
            'titre' => trim($titre) ?: $nom, 'rang' => $rang, 'debut' => $debut, 'fin' => $fin,
            'masque' => 0, 'envoye' => 1, 'octets' => $octets,
        ]);
        return $nom;
    }

    /** Efface une vidéo envoyée d'ici (celles du dépôt peuvent seulement être masquées). */
    public function effacer(string $fichier): bool
    {
        $s = $this->db->prepare('SELECT envoye FROM spot_tutos WHERE fichier = ? AND efface = 0');
        $s->execute([$fichier]);
        if ((int) $s->fetchColumn() !== 1) return false;
        @unlink(medias_dossier('animations') . '/' . basename($fichier));
        // Le nom reste réservé : un téléphone qui garde l'ancienne vidéo ne la confondra pas avec une nouvelle.
        $this->db->prepare('UPDATE spot_tutos SET efface = 1 WHERE fichier = ?')->execute([$fichier]);
        return true;
    }
}
