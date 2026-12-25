<?php
/**
 * Comptes et accès de la page d'administration (/moderation), mise en page commune.
 *
 * Tous les comptes ont les mêmes droits (vidéos, ouverture, messages,
 * sorties, statistiques, comptes). Seule exception : le compte principal
 * « admin » ne peut pas être supprimé, et lui seul change son mot de passe.
 * Chaque action est notée dans un journal (qui, quoi, quand).
 *
 * Première connexion : identifiant « admin » et le mot du .env
 * (MODERATION_CLE, sinon STATS_CLE). Le compte admin est alors créé avec ce
 * mot ; dès qu'il existe, le mot du .env n'ouvre plus rien (ni le
 * formulaire, ni les anciens liens …?cle=…). Changer le mot de passe dans
 * la page suffit donc à le remplacer.
 *
 * Mot de passe perdu : la personne qui gère le serveur écrit un nouveau mot
 * dans ADMIN_SECOURS (.env), relance le serveur, puis on se connecte avec
 * « admin » et ce mot : il devient le mot de passe admin. Un mot de secours
 * ne sert qu'une fois ; ensuite on peut vider ADMIN_SECOURS.
 *
 * Mots de passe hachés (password_hash). Connexion gardée 30 jours par un
 * cookie signé, illisible par la page, envoyé seulement en HTTPS et depuis
 * le site. Changer un mot de passe ou supprimer un compte déconnecte ce
 * compte partout. Chaque formulaire porte un jeton propre à la connexion.
 * 10 essais ratés en 15 minutes depuis une même adresse : refus pendant 15 minutes.
 */

declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

const ADMIN_COOKIE = 'spot_admin';
const ADMIN_DUREE = 30 * 86400;
const ADMIN_ESSAIS_MAX = 10;
const ADMIN_ESSAIS_FENETRE = 900;
const ADMIN_MOT_MIN = 10;

final class Comptes
{
    private static ?self $instance = null;
    private string $secret = '';
    /** Compte connecté : identifiant, role. */
    public ?array $moi = null;

    private function __construct(public readonly PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS spot_admin_comptes (
            identifiant VARCHAR(40) PRIMARY KEY,
            hash VARCHAR(255) NOT NULL,
            role VARCHAR(12) NOT NULL,
            version INT NOT NULL DEFAULT 1,
            cree INT NOT NULL
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS spot_admin_reglages (
            cle VARCHAR(40) PRIMARY KEY,
            valeur VARCHAR(255) NOT NULL
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS spot_admin_journal (
            id INT AUTO_INCREMENT PRIMARY KEY,
            quand INT NOT NULL,
            qui VARCHAR(40) NOT NULL,
            quoi VARCHAR(500) NOT NULL,
            KEY quand (quand)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS spot_admin_essais (
            adresse CHAR(64) PRIMARY KEY,
            echecs INT NOT NULL,
            depuis INT NOT NULL
        )');
        $this->secret = $this->reglage('secret') ?? '';
        if ($this->secret === '') {
            $db->prepare('INSERT IGNORE INTO spot_admin_reglages (cle, valeur) VALUES (?, ?)')
                ->execute(['secret', bin2hex(random_bytes(32))]);
            $this->secret = (string) $this->reglage('secret');
        }
    }

    public static function ouvrir(array $config): self
    {
        return self::$instance ??= new self(new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]));
    }

    public function reglage(string $cle): ?string
    {
        $s = $this->db->prepare('SELECT valeur FROM spot_admin_reglages WHERE cle = ?');
        $s->execute([$cle]);
        $v = $s->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    private function signe(string $quoi): string
    {
        return hash_hmac('sha256', $quoi, $this->secret);
    }

    public function compte(string $identifiant): ?array
    {
        $s = $this->db->prepare('SELECT identifiant, hash, role, version, cree FROM spot_admin_comptes WHERE identifiant = ?');
        $s->execute([$identifiant]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public function adminExiste(): bool
    {
        return $this->compte('admin') !== null;
    }

    /** @return list<array> */
    public function liste(): array
    {
        return $this->db->query('SELECT identifiant, role, cree FROM spot_admin_comptes ORDER BY role, identifiant')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Lit le cookie : renvoie le compte connecté, ou null. */
    public function session(): ?array
    {
        $c = (string) ($_COOKIE[ADMIN_COOKIE] ?? '');
        if (!preg_match('/^([a-z0-9._-]{2,40})\.(\d+)\.(\d{10})\.([0-9a-f]{64})$/', $c, $m)) return null;
        if ((int) $m[3] < time()) return null;
        if (!hash_equals($this->signe("session|$m[1]|$m[2]|$m[3]"), $m[4])) return null;
        $u = $this->compte($m[1]);
        if (!$u || (int) $u['version'] !== (int) $m[2]) return null;
        return $this->moi = ['identifiant' => $u['identifiant'], 'role' => $u['role']];
    }

    public function connecter(array $u): void
    {
        $expire = time() + ADMIN_DUREE;
        $base = $u['identifiant'] . '.' . $u['version'] . '.' . $expire;
        admin_poser_cookie($base . '.' . $this->signe("session|{$u['identifiant']}|{$u['version']}|$expire"), $expire);
    }

    public function jeton(): string
    {
        return $this->signe('formulaire|' . (string) ($_COOKIE[ADMIN_COOKIE] ?? ''));
    }

    /**
     * Vérifie identifiant + mot. Gère la première connexion (mot du .env)
     * et le mot de secours. Renvoie le compte, ou null.
     */
    public function verifier(string $identifiant, string $mot): ?array
    {
        if ($identifiant === 'admin') {
            $secours = (string) (getenv('ADMIN_SECOURS') ?: '');
            if (strlen($secours) >= ADMIN_MOT_MIN && hash_equals($secours, $mot)) {
                $empreinte = hash('sha256', 'secours|' . $secours);
                if ($this->reglage('secours_utilise') !== $empreinte) {
                    $this->definirAdmin($mot);
                    $this->db->prepare('REPLACE INTO spot_admin_reglages (cle, valeur) VALUES (?, ?)')
                        ->execute(['secours_utilise', $empreinte]);
                    return $this->compte('admin');
                }
            }
            if (!$this->adminExiste()) {
                $premier = admin_mot_env();
                if ($premier !== '' && hash_equals($premier, $mot)) {
                    $this->definirAdmin($mot);
                    return $this->compte('admin');
                }
                return null;
            }
        }
        $u = $this->compte($identifiant);
        if (!$u) {
            password_verify($mot, '$2y$10$abcdefghijklmnopqrstuuJ3E1w9Qy2m0b7m3rZsZx0Q8d5a6b7c8'); // même durée
            return null;
        }
        if (!password_verify($mot, $u['hash'])) return null;
        if (password_needs_rehash($u['hash'], PASSWORD_DEFAULT)) {
            $this->db->prepare('UPDATE spot_admin_comptes SET hash = ? WHERE identifiant = ?')
                ->execute([password_hash($mot, PASSWORD_DEFAULT), $identifiant]);
        }
        return $u;
    }

    private function definirAdmin(string $mot): void
    {
        if ($this->adminExiste()) {
            $this->changerMot('admin', $mot);
        } else {
            $this->db->prepare('INSERT INTO spot_admin_comptes (identifiant, hash, role, version, cree) VALUES (?, ?, ?, 1, ?)')
                ->execute(['admin', password_hash($mot, PASSWORD_DEFAULT), 'admin', time()]);
        }
    }

    /** Nouveau mot : les autres connexions de ce compte sont fermées. */
    public function changerMot(string $identifiant, string $mot): void
    {
        $this->db->prepare('UPDATE spot_admin_comptes SET hash = ?, version = version + 1 WHERE identifiant = ?')
            ->execute([password_hash($mot, PASSWORD_DEFAULT), $identifiant]);
    }

    public function creer(string $identifiant, string $mot): void
    {
        $this->db->prepare('INSERT INTO spot_admin_comptes (identifiant, hash, role, version, cree) VALUES (?, ?, ?, 1, ?)')
            ->execute([$identifiant, password_hash($mot, PASSWORD_DEFAULT), 'moderateur', time()]);
    }

    public function supprimer(string $identifiant): void
    {
        $this->db->prepare("DELETE FROM spot_admin_comptes WHERE identifiant = ? AND role <> 'admin'")->execute([$identifiant]);
    }

    /** Note une action du compte connecté. */
    public function noter(string $quoi): void
    {
        $this->db->prepare('INSERT INTO spot_admin_journal (quand, qui, quoi) VALUES (?, ?, ?)')
            ->execute([time(), $this->moi['identifiant'] ?? '?', mb_substr($quoi, 0, 500)]);
    }

    /** @return list<array> les dernières actions */
    public function journal(int $n = 60): array
    {
        return $this->db->query('SELECT quand, qui, quoi FROM spot_admin_journal ORDER BY id DESC LIMIT ' . max(1, $n))
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function echecs(string $adresse): int
    {
        $s = $this->db->prepare('SELECT echecs, depuis FROM spot_admin_essais WHERE adresse = ?');
        $s->execute([$adresse]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if (!$r || (int) $r['depuis'] < time() - ADMIN_ESSAIS_FENETRE) return 0;
        return (int) $r['echecs'];
    }

    public function noterEchec(string $adresse): void
    {
        $n = $this->echecs($adresse);
        $s = $this->db->prepare('SELECT depuis FROM spot_admin_essais WHERE adresse = ?');
        $s->execute([$adresse]);
        $depuis = $n === 0 ? time() : (int) $s->fetchColumn();
        $this->db->prepare('REPLACE INTO spot_admin_essais (adresse, echecs, depuis) VALUES (?, ?, ?)')
            ->execute([$adresse, $n + 1, $depuis]);
    }

    public function effacerEchecs(string $adresse): void
    {
        $this->db->prepare('DELETE FROM spot_admin_essais WHERE adresse = ?')->execute([$adresse]);
    }
}

/** Mot de la première connexion (.env). */
function admin_mot_env(): string
{
    return (string) (getenv('MODERATION_CLE') ?: (getenv('STATS_CLE') ?: ''));
}

function admin_local(): bool
{
    $hote = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    return (bool) preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $hote);
}

function admin_poser_cookie(string $valeur, int $expire): void
{
    setcookie(ADMIN_COOKIE, $valeur, [
        'expires' => $expire,
        'path' => '/api/',
        'secure' => !admin_local(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

/** Adresse du visiteur, telle que la voit le relais devant le serveur (dernière ajoutée). */
function admin_adresse(): string
{
    $xff = array_filter(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
    $ip = $xff ? end($xff) : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return hash('sha256', 'spot|' . $ip);
}

function admin_entetes_securite(): void
{
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: frame-ancestors 'none'");
}

/**
 * Compte connecté, sans rien afficher (pour stats.php). Null si personne
 * ou si la base ne répond pas.
 */
function admin_session(array $config): ?array
{
    try {
        return Comptes::ouvrir($config)->session();
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Exige une connexion. Sans connexion valable : affiche le formulaire (ou le
 * traite) et s'arrête. Renvoie le compte connecté.
 */
function admin_exiger(array $config): array
{
    admin_entetes_securite();
    try {
        $c = Comptes::ouvrir($config);
    } catch (Throwable $e) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Base indisponible, réessayez dans un instant.\n";
        exit;
    }

    $methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $moi = $c->session();
    if ($moi) {
        if (isset($_GET['cle'])) {
            header('Location: moderation.php', true, 303);
            exit;
        }
        if ($methode === 'POST') {
            if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                header('Location: moderation.php?vue=' . urlencode((string) ($_GET['vue'] ?? '')) . '&erreur='
                    . urlencode('Fichier trop lourd : 15 Mo au plus.'), true, 303);
                exit;
            }
            if (!hash_equals($c->jeton(), (string) ($_POST['jeton'] ?? ''))) {
                http_response_code(400);
                header('Content-Type: text/plain; charset=utf-8');
                echo "Formulaire périmé : rechargez la page.\n";
                exit;
            }
            if (($_POST['action'] ?? '') === 'deconnexion') {
                admin_poser_cookie('', 1);
                header('Location: moderation.php', true, 303);
                exit;
            }
        }
        return $moi;
    }

    if (!$c->adminExiste() && admin_mot_env() === '' && (string) (getenv('ADMIN_SECOURS') ?: '') === '') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Page fermée : renseignez MODERATION_CLE dans le .env du serveur pour la première connexion.\n";
        exit;
    }

    $identifiant = null;
    $mot = '';
    if ($methode === 'POST' && ($_POST['action'] ?? '') === 'connexion') {
        $identifiant = strtolower(trim((string) ($_POST['identifiant'] ?? '')));
        $mot = (string) ($_POST['mot'] ?? '');
    } elseif (isset($_GET['cle']) && !$c->adminExiste()) {
        // Ancien lien …?cle=… : seulement tant que le compte admin n'existe pas.
        $identifiant = 'admin';
        $mot = (string) $_GET['cle'];
    }

    $erreur = '';
    if ($identifiant !== null) {
        $adresse = admin_adresse();
        if ($c->echecs($adresse) >= ADMIN_ESSAIS_MAX) {
            $erreur = 'Trop d\'essais ratés : réessayez dans 15 minutes.';
        } elseif ($u = $c->verifier($identifiant, $mot)) {
            $c->effacerEchecs($adresse);
            $c->connecter($u);
            header('Location: moderation.php', true, 303);
            exit;
        } else {
            $c->noterEchec($adresse);
            sleep(1);
            $erreur = 'Identifiant ou mot de passe incorrect.';
        }
    }

    http_response_code($erreur ? 403 : 200);
    admin_entete('Connexion', null);
    ?>
<form method="post" action="moderation.php" class="carte connexion">
  <input type="hidden" name="action" value="connexion">
  <label>Identifiant<br><input name="identifiant" autocomplete="username" autocapitalize="none" required
    value="<?= admin_h($identifiant ?? '') ?>"></label>
  <label>Mot de passe<br><input type="password" name="mot" autocomplete="current-password" required></label>
  <button class="jaune">Entrer</button>
  <?php if ($erreur): ?><p class="erreur"><?= admin_h($erreur) ?></p><?php endif; ?>
  <p class="aide">Le navigateur reste connecté 30 jours.</p>
</form>
<?php
    admin_pied();
    exit;
}

function admin_h(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES);
}

/** Champs cachés communs à tous les formulaires (jeton + action). */
function admin_champs(string $action, array $autres = []): string
{
    $s = '<input type="hidden" name="jeton" value="' . Comptes::ouvrir([])->jeton() . '">'
        . '<input type="hidden" name="action" value="' . admin_h($action) . '">';
    foreach ($autres as $k => $v) $s .= '<input type="hidden" name="' . admin_h($k) . '" value="' . admin_h($v) . '">';
    return $s;
}

function admin_onglets(): array
{
    return [
        'tutos' => 'Vidéos tuto',
        'ouverture' => 'Ouverture',
        'messages' => 'Messages',
        'recus' => 'Reçus',
        'sorties' => 'Sorties',
        'comptes' => 'Comptes',
    ];
}

/** En-tête HTML et menu. [$moi] null : page de connexion, sans menu. */
function admin_entete(string $titre, ?array $moi, string $vue = '', array $badges = []): void
{
    header('Content-Type: text/html; charset=utf-8');
    ?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Spot · <?= admin_h($titre) ?></title>
<style>
  body { background: #000; color: #eee; font-family: system-ui, sans-serif; margin: 0 auto; padding: 16px; max-width: 900px; }
  h1 { font-size: 22px; margin: 4px 0 12px; } h2 { font-size: 17px; color: #ffd400; margin-top: 26px; }
  a { color: #ffd400; }
  .logo { font-weight: 800; letter-spacing: -0.5px; }
  .logo i { display: inline-block; width: 9px; height: 9px; border-radius: 50%; background: #e53935; margin-left: 2px; }
  nav { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 10px; align-items: center; }
  nav a { background: #1d1d1d; color: #eee; text-decoration: none; padding: 8px 12px; border-radius: 18px; font-size: 14px; }
  nav a.actif { background: #ffd400; color: #000; font-weight: 600; }
  nav .badge { background: #e53935; color: #fff; border-radius: 9px; padding: 0 6px; margin-left: 4px; font-size: 12px; }
  nav form { margin-left: auto; display: flex; align-items: center; gap: 6px; color: #888; font-size: 13px; }
  nav form button { background: transparent; color: #999; padding: 8px 4px; text-decoration: underline; }
  .carte { background: #1d1d1d; border-radius: 10px; padding: 14px; margin: 12px 0; }
  .motifs { color: #ccc; white-space: pre-line; border-left: 3px solid #e53935; padding-left: 10px; margin: 8px 0; }
  .fiche { color: #bbb; font-size: 14px; white-space: pre-line; }
  .photos img { height: 110px; border-radius: 6px; margin: 4px 4px 0 0; }
  .actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 10px; align-items: center; }
  form { margin: 0; }
  button { border: 0; border-radius: 6px; padding: 8px 12px; cursor: pointer; background: #333; color: #fff; font-size: 14px; }
  button.rouge { background: #b71c1c; } button.jaune { background: #ffd400; color: #000; font-weight: 600; }
  button:disabled { opacity: .35; cursor: default; }
  input, textarea, select { background: #111; color: #eee; border: 1px solid #444; border-radius: 6px; padding: 7px; font-size: 14px; max-width: 100%; box-sizing: border-box; }
  input[type=file] { border: 0; padding: 4px 0; }
  textarea { width: 100%; min-height: 80px; font-family: inherit; }
  label { font-size: 13px; color: #bbb; display: inline-block; }
  .ok { background: #1b5e20; padding: 8px 12px; border-radius: 6px; }
  .erreur { background: #5c1010; padding: 8px 12px; border-radius: 6px; white-space: pre-line; }
  .avert { color: #ffb74d; font-size: 13px; white-space: pre-line; }
  .vide, .aide { color: #888; font-size: 14px; }
  .ligne { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 14px; flex-wrap: wrap; }
  .info { color: #bbb; font-size: 14px; }
  .etat { display: inline-block; font-size: 12px; padding: 2px 8px; border-radius: 9px; background: #333; }
  .etat.enligne { background: #1b5e20; } .etat.programme { background: #0d47a1; } .etat.fini, .etat.masque { background: #444; color: #aaa; }
  .grille { display: flex; gap: 10px; flex-wrap: wrap; align-items: end; margin-top: 8px; }
  .apercu { max-height: 180px; max-width: 100%; border-radius: 6px; background: #000; }
  .connexion { max-width: 360px; } .connexion label { display: block; margin-bottom: 10px; } .connexion input { width: 100%; margin-top: 4px; }
</style>
</head>
<body>
<h1><span class="logo">Spot<i></i></span> <?= admin_h($titre) ?></h1>
<?php if ($moi !== null): ?>
<nav>
  <?php foreach (admin_onglets() as $k => $t): ?>
  <a href="moderation.php?vue=<?= $k ?>" class="<?= $vue === $k ? 'actif' : '' ?>"><?= admin_h($t) ?><?php
      if (!empty($badges[$k])): ?><span class="badge"><?= (int) $badges[$k] ?></span><?php endif; ?></a>
  <?php endforeach; ?>
  <a href="stats.php">Statistiques ↗</a>
  <form method="post" action="moderation.php"><?= admin_h($moi['identifiant']) ?> · <?= admin_champs('deconnexion') ?><button>se déconnecter</button></form>
</nav>
<?php endif;
}

function admin_pied(): void
{
    echo "</body>\n</html>\n";
}

/** Date « 2026-12-25 » valable, sinon null. */
function admin_date(mixed $v): ?string
{
    $v = trim((string) $v);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return null;
    [$a, $m, $j] = array_map('intval', explode('-', $v));
    return checkdate($m, $j, $a) ? $v : null;
}

/** « 25/12/2026 » pour l'affichage. */
function admin_date_fr(?string $v): string
{
    return $v ? date('d/m/Y', strtotime($v)) : '';
}

/** État d'un élément programmé : [code, texte]. */
function admin_etat(bool $masque, ?string $debut, ?string $fin): array
{
    $auj = date('Y-m-d');
    if ($masque) return ['masque', 'Masqué'];
    if ($debut !== null && $debut > $auj) return ['programme', 'Programmé à partir du ' . admin_date_fr($debut)];
    if ($fin !== null && $fin < $auj) return ['fini', 'Terminé le ' . admin_date_fr($fin)];
    return ['enligne', $fin ? 'En ligne jusqu\'au ' . admin_date_fr($fin) : 'En ligne'];
}
