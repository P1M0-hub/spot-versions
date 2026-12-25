<?php
/**
 * Fichiers envoyés depuis la page d'administration : vidéos tuto ajoutées,
 * images et animations d'ouverture.
 *
 * Ils sont rangés dans le volume Docker « medias » (/medias), pas dans api/ :
 * un redéploiement recopie api/ mais ne touche jamais au volume.
 *   /medias/animations/   vidéos tuto ajoutées  → /api/animations/<nom>
 *   /medias/accueil/      ouvertures temporaires → /api/medias/accueil/<nom>
 *
 * Contrôles d'une vidéo (sans ffmpeg, en lisant l'en-tête MP4) : H.264 en
 * 4:2:0 sur 8 bits (yuv420p), seul format lu par tous les Android ; une
 * vidéo en 4:4:4 ou 10 bits est refusée. 15 Mo au plus (limite de l'appli).
 */

declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

const MEDIAS_DIR = '/medias';
const MEDIA_VIDEO_MAX = 15 * 1000 * 1000;
const MEDIA_VIDEO_CONSEIL = 6 * 1000 * 1000;
const MEDIA_IMAGE_MAX = 3 * 1000 * 1000;
/** Sous ce seuil d'espace libre restant après l'envoi, on refuse (le serveur s'arrête sous 800 Mo). */
const MEDIAS_DISQUE_MIN = 1200 * 1000 * 1000;

function medias_dossier(string $sous): string
{
    $d = (getenv('SPOT_MEDIAS') ?: MEDIAS_DIR) . '/' . $sous;
    if (!is_dir($d)) @mkdir($d, 0775, true);
    return $d;
}

/** Nom de fichier sûr et libre : « Le météogramme » → « le-meteogramme-1.mp4 ». */
function medias_nom_libre(string $titre, string $ext, callable $pris): string
{
    $base = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $titre) ?: '');
    $base = trim(preg_replace('/[^a-z0-9]+/', '-', $base), '-');
    $base = substr($base, 0, 40) ?: 'media';
    if (!preg_match('/^[a-z0-9]/', $base)) $base = 'm-' . $base;
    for ($n = 1; ; $n++) {
        $nom = "$base-$n.$ext";
        if (!$pris($nom)) return $nom;
    }
}

/**
 * Vérifie un fichier envoyé (champ de formulaire). Renvoie
 * ['erreur' => '…'] ou ['type' => 'video'|'image', 'ext', 'octets', 'largeur', 'hauteur', 'avert' => [...]].
 */
function medias_verifier_envoi(array $f, bool $imageAcceptee): array
{
    $code = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) return ['erreur' => 'Fichier trop lourd (15 Mo au plus).'];
    if ($code !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) return ['erreur' => 'Aucun fichier reçu.'];
    $chemin = (string) $f['tmp_name'];
    $octets = (int) filesize($chemin);
    if (disk_free_space(medias_dossier('')) - $octets < MEDIAS_DISQUE_MIN) {
        return ['erreur' => 'Le disque du serveur est presque plein : envoi refusé. Retirez d\'abord des vidéos.'];
    }

    $debut = (string) file_get_contents($chemin, false, null, 0, 16);
    if (substr($debut, 4, 4) === 'ftyp') {
        $v = mp4_examiner($chemin);
        if (isset($v['erreur'])) return $v;
        if ($octets > MEDIA_VIDEO_MAX) return ['erreur' => 'Vidéo trop lourde : ' . medias_mo($octets) . ' (15 Mo au plus).'];
        if ($octets > MEDIA_VIDEO_CONSEIL) $v['avert'][] = 'Vidéo de ' . medias_mo($octets) . ' : visez moins de 6 Mo, les téléphones la reçoivent en données mobiles.';
        return $v + ['type' => 'video', 'ext' => 'mp4', 'octets' => $octets];
    }
    if (!$imageAcceptee) return ['erreur' => 'Ce n\'est pas une vidéo MP4.'];
    $i = @getimagesize($chemin);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$i || !isset($types[$i[2]])) return ['erreur' => 'Format non reconnu : envoyez une vidéo MP4 ou une image JPEG, PNG ou WebP.'];
    if ($octets > MEDIA_IMAGE_MAX) return ['erreur' => 'Image trop lourde : ' . medias_mo($octets) . ' (3 Mo au plus).'];
    $avert = [];
    if ($i[0] > $i[1]) $avert[] = 'Image en largeur : sur le téléphone, elle sera recadrée en hauteur.';
    return ['type' => 'image', 'ext' => $types[$i[2]], 'octets' => $octets, 'largeur' => $i[0], 'hauteur' => $i[1], 'avert' => $avert];
}

function medias_mo(int $octets): string
{
    return number_format($octets / 1e6, 1, ',', ' ') . ' Mo';
}

/**
 * Lit l'en-tête d'un MP4. Renvoie ['erreur' => '…'] ou
 * ['largeur', 'hauteur', 'duree', 'avert' => [...]].
 */
function mp4_examiner(string $chemin): array
{
    $fh = fopen($chemin, 'rb');
    if (!$fh) return ['erreur' => 'Fichier illisible.'];
    $taille = filesize($chemin);
    $moov = null;
    $mdatAvant = false;
    $pos = 0;
    while ($pos + 8 <= $taille) {
        fseek($fh, $pos);
        $h = fread($fh, 16);
        if (strlen($h) < 8) break;
        $long = unpack('N', substr($h, 0, 4))[1];
        $type = substr($h, 4, 4);
        $entete = 8;
        if ($long === 1) {
            $long = (int) unpack('J', substr($h, 8, 8))[1];
            $entete = 16;
        } elseif ($long === 0) {
            $long = $taille - $pos;
        }
        if ($long < $entete) return ['erreur' => 'Fichier MP4 abîmé.'];
        if ($type === 'mdat' && $moov === null) $mdatAvant = true;
        if ($type === 'moov') {
            if ($long > 8_000_000) return ['erreur' => 'En-tête MP4 trop gros.'];
            fseek($fh, $pos + $entete);
            $moov = (string) fread($fh, $long - $entete);
        }
        $pos += $long;
    }
    fclose($fh);
    if ($moov === null) return ['erreur' => 'Fichier MP4 incomplet (pas d\'en-tête « moov »).'];

    $avert = [];
    $duree = 0.0;
    if ($mvhd = mp4_boite($moov, ['mvhd'])) {
        $v = ord($mvhd[0]);
        [$ech, $d] = $v === 1
            ? [unpack('N', substr($mvhd, 20, 4))[1], unpack('J', substr($mvhd, 24, 8))[1]]
            : [unpack('N', substr($mvhd, 12, 4))[1], unpack('N', substr($mvhd, 16, 4))[1]];
        if ($ech > 0) $duree = $d / $ech;
    }
    $videos = 0;
    $son = false;
    $info = null;
    foreach (mp4_enfants($moov) as [$type, $trak]) {
        if ($type !== 'trak') continue;
        $hdlr = mp4_boite($trak, ['mdia', 'hdlr']);
        $genre = $hdlr !== null ? substr($hdlr, 8, 4) : '';
        if ($genre === 'soun') $son = true;
        if ($genre !== 'vide') continue;
        $videos++;
        $stsd = mp4_boite($trak, ['mdia', 'minf', 'stbl', 'stsd']);
        if ($stsd === null || strlen($stsd) < 16) return ['erreur' => 'Piste vidéo illisible.'];
        $entree = mp4_enfants(substr($stsd, 8))[0] ?? null;
        if ($entree === null) return ['erreur' => 'Piste vidéo illisible.'];
        [$codec, $corps] = $entree;
        if ($codec !== 'avc1' && $codec !== 'avc3') {
            $nom = ['hvc1' => 'H.265', 'hev1' => 'H.265', 'av01' => 'AV1', 'vp09' => 'VP9', 'mp4v' => 'MPEG-4'][$codec] ?? $codec;
            return ['erreur' => "Codec vidéo $nom refusé : il faut du H.264 (dans HandBrake ou ffmpeg : H.264, yuv420p)."];
        }
        $largeur = unpack('n', substr($corps, 24, 2))[1];
        $hauteur = unpack('n', substr($corps, 26, 2))[1];
        $avcc = null;
        foreach (mp4_enfants(substr($corps, 78)) as [$t, $c]) if ($t === 'avcC') $avcc = $c;
        if ($avcc === null || strlen($avcc) < 8) return ['erreur' => 'Réglages H.264 introuvables.'];
        [$chroma, $bits] = avc_format($avcc);
        if ($chroma !== 1) {
            $f = [0 => '4:0:0 (noir et blanc)', 2 => '4:2:2', 3 => '4:4:4'][$chroma] ?? '?';
            return ['erreur' => "Couleurs en $f : beaucoup d'Android ne lisent pas ce format. Réencodez en yuv420p (ffmpeg : -pix_fmt yuv420p)."];
        }
        if ($bits !== 8) return ['erreur' => "Vidéo en $bits bits : réencodez en 8 bits (yuv420p)."];
        $info = ['largeur' => $largeur, 'hauteur' => $hauteur];
    }
    if ($videos === 0 || $info === null) return ['erreur' => 'Aucune piste vidéo.'];
    if ($videos > 1) return ['erreur' => 'Plusieurs pistes vidéo : une seule attendue.'];
    if ($info['largeur'] > $info['hauteur']) return ['erreur' => "Vidéo en largeur ({$info['largeur']}×{$info['hauteur']}) : elle doit être en hauteur, comme l'écran du téléphone."];
    if ($son) $avert[] = 'La vidéo contient du son : il ne sera pas joué (autant l\'enlever pour l\'alléger).';
    if ($mdatAvant) $avert[] = 'En-tête en fin de fichier : la lecture sans téléchargement préalable sera plus lente (ffmpeg : -movflags +faststart).';
    return $info + ['duree' => $duree, 'avert' => $avert];
}

/** @return list<array{0:string,1:string}> boîtes MP4 contenues dans [$d] */
function mp4_enfants(string $d): array
{
    $r = [];
    $p = 0;
    $n = strlen($d);
    while ($p + 8 <= $n) {
        $long = unpack('N', substr($d, $p, 4))[1];
        $type = substr($d, $p + 4, 4);
        $e = 8;
        if ($long === 1 && $p + 16 <= $n) {
            $long = (int) unpack('J', substr($d, $p + 8, 8))[1];
            $e = 16;
        } elseif ($long === 0) {
            $long = $n - $p;
        }
        if ($long < $e || $p + $long > $n) break;
        $r[] = [$type, substr($d, $p + $e, $long - $e)];
        $p += $long;
    }
    return $r;
}

/** Contenu de la boîte au bout du [$chemin], ou null. */
function mp4_boite(string $d, array $chemin): ?string
{
    foreach ($chemin as $nom) {
        $trouve = null;
        foreach (mp4_enfants($d) as [$t, $c]) {
            if ($t === $nom) {
                $trouve = $c;
                break;
            }
        }
        if ($trouve === null) return null;
        $d = $trouve;
    }
    return $d;
}

/**
 * Format des couleurs d'un flux H.264 d'après son avcC : [chroma_format_idc, bits].
 * Profils Baseline/Main/Extended : toujours 4:2:0 sur 8 bits. Sinon on lit le SPS.
 */
function avc_format(string $avcc): array
{
    $profil = ord($avcc[1]);
    if (!in_array($profil, [100, 110, 122, 244, 44, 83, 86, 118, 128, 138, 139, 134, 135], true)) return [1, 8];
    $nb = ord($avcc[5]) & 0x1f;
    if ($nb < 1 || strlen($avcc) < 8) return [-1, 0];
    $long = unpack('n', substr($avcc, 6, 2))[1];
    $sps = substr($avcc, 8, $long);
    // Retire les octets anti-émulation (00 00 03).
    $sps = preg_replace('/\x00\x00\x03/', "\x00\x00", $sps);
    $bitsLus = new AvcBits(substr($sps, 4)); // en-tête NAL + profil + contraintes + niveau
    $bitsLus->ue(); // seq_parameter_set_id
    $chroma = $bitsLus->ue();
    if ($chroma === 3) $bitsLus->u1();
    $profondeur = $bitsLus->ue() + 8;
    return [$chroma, $profondeur];
}

final class AvcBits
{
    private int $p = 0;

    public function __construct(private string $d)
    {
    }

    public function u1(): int
    {
        $o = intdiv($this->p, 8);
        if ($o >= strlen($this->d)) return 0;
        $b = (ord($this->d[$o]) >> (7 - $this->p % 8)) & 1;
        $this->p++;
        return $b;
    }

    public function ue(): int
    {
        $z = 0;
        while ($this->u1() === 0 && $z < 32) $z++;
        $v = 0;
        for ($i = 0; $i < $z; $i++) $v = ($v << 1) | $this->u1();
        return (1 << $z) - 1 + $v;
    }
}
