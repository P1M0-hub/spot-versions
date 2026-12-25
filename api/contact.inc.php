<?php
/**
 * Messages envoyés depuis l'appli (Paramètres > Contact > Écrire à l'équipe Spot).
 *
 *   index.php?r=contact   POST {"texte":"…","contact":"…"?,"v":"2.25.0","p":"android"}
 *
 * Lus dans la page d'administration (onglet « Reçus »). L'adresse IP n'est
 * pas gardée en clair : seulement une empreinte, pour limiter les envois
 * (3 en 10 minutes et 10 par jour depuis une même adresse, 300 par jour en
 * tout). Les messages de plus d'un an sont effacés.
 */

declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

const CONTACT_TEXTE_MAX = 2000;
const CONTACT_CONTACT_MAX = 200;

final class Contacts
{
    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS spot_contact (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cree INT NOT NULL,
            texte TEXT NOT NULL,
            contact VARCHAR(200) NULL,
            version VARCHAR(20) NOT NULL DEFAULT \'\',
            plateforme VARCHAR(20) NOT NULL DEFAULT \'\',
            adresse CHAR(64) NOT NULL,
            lu TINYINT NOT NULL DEFAULT 0,
            KEY cree (cree),
            KEY adresse (adresse, cree)
        )');
    }

    private function compter(string $sql, array $args): int
    {
        $s = $this->db->prepare($sql);
        $s->execute($args);
        return (int) $s->fetchColumn();
    }

    /** Vrai si cet envoi dépasse une limite. */
    public function tropDEnvois(string $adresse): bool
    {
        $t = time();
        return $this->compter('SELECT COUNT(*) FROM spot_contact WHERE adresse = ? AND cree > ?', [$adresse, $t - 600]) >= 3
            || $this->compter('SELECT COUNT(*) FROM spot_contact WHERE adresse = ? AND cree > ?', [$adresse, $t - 86400]) >= 10
            || $this->compter('SELECT COUNT(*) FROM spot_contact WHERE cree > ?', [$t - 86400]) >= 300;
    }

    public function recevoir(string $texte, ?string $contact, string $version, string $plateforme, string $adresse): void
    {
        $this->db->prepare('INSERT INTO spot_contact (cree, texte, contact, version, plateforme, adresse) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([time(), $texte, $contact, $version, $plateforme, $adresse]);
        $this->db->prepare('DELETE FROM spot_contact WHERE cree < ?')->execute([time() - 366 * 86400]);
    }

    /** @return list<array> les plus récents d'abord */
    public function liste(int $n = 200): array
    {
        return $this->db->query('SELECT id, cree, texte, contact, version, plateforme, lu FROM spot_contact ORDER BY id DESC LIMIT ' . max(1, $n))
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function nonLus(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM spot_contact WHERE lu = 0')->fetchColumn();
    }

    public function marquer(int $id, bool $lu): void
    {
        $this->db->prepare('UPDATE spot_contact SET lu = ? WHERE id = ?')->execute([(int) $lu, $id]);
    }

    public function effacer(int $id): void
    {
        $this->db->prepare('DELETE FROM spot_contact WHERE id = ?')->execute([$id]);
    }
}

/** Route publique ?r=contact. Ne revient pas. */
function contact_route(array $config): never
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type');
    $methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($methode === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    if ($methode !== 'POST') fail(405, 'POST attendu');
    $corps = (string) file_get_contents('php://input', false, null, 0, 20000);
    $j = json_decode($corps, true);
    if (!is_array($j)) fail(400, 'JSON attendu');
    $texte = trim((string) ($j['texte'] ?? ''));
    $contact = trim((string) ($j['contact'] ?? ''));
    if (mb_strlen($texte) < 3 || mb_strlen($texte) > CONTACT_TEXTE_MAX) fail(400, 'Message vide ou trop long');
    if (mb_strlen($contact) > CONTACT_CONTACT_MAX) fail(400, 'Contact trop long');
    $version = (string) ($j['v'] ?? '');
    if (!preg_match('/^\d{1,3}(\.\d{1,4}){0,3}$/', $version)) $version = '';
    $plateforme = preg_replace('/[^a-z]/', '', strtolower((string) ($j['p'] ?? ''))) ?: '';
    $xff = array_filter(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
    $adresse = hash('sha256', 'spot-contact|' . ($xff ? end($xff) : (string) ($_SERVER['REMOTE_ADDR'] ?? '')));
    try {
        $db = new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $c = new Contacts($db);
        if ($c->tropDEnvois($adresse)) fail(429, 'Trop de messages, réessayez plus tard');
        $c->recevoir($texte, $contact !== '' ? $contact : null, $version, substr($plateforme, 0, 20), $adresse);
    } catch (PDOException $e) {
        fail(503, 'Base indisponible');
    }
    send_json(200, '{"ok":true}');
}
