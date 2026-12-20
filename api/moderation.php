<?php
/**
 * Modération des « Sorties Spot » : https://spot.maxofficine.fr/moderation?cle=…
 * Liste les sorties signalées, puis toutes les sorties publiées (chacune
 * peut être effacée : essais, sorties sans intérêt…).
 * Pour une sortie signalée Pour chacune : ignorer le signalement, retirer
 * la sortie, ou retirer et bloquer l'appareil qui l'a publiée (il ne pourra
 * plus publier ; ses autres sorties disparaissent aussi).
 * Mot d'accès : MODERATION_CLE du .env (sinon STATS_CLE). Les deux vides :
 * page fermée.
 */

declare(strict_types=1);

require_once __DIR__ . '/sorties.php';
$config = (array) require __DIR__ . '/config.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');

$cle = getenv('MODERATION_CLE') ?: (getenv('STATS_CLE') ?: '');
$donnee = (string) ($_POST['cle'] ?? $_GET['cle'] ?? '');
if ($cle === '' || !hash_equals($cle, $donnee)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo $cle === ''
        ? "Page fermée : renseignez MODERATION_CLE (ou STATS_CLE) dans le .env du serveur.\n"
        : "Page réservée : ajoutez ?cle=… à l'adresse.\n";
    exit;
}

try {
    $s = Sorties::ouvrir($config);
} catch (Throwable $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Base indisponible, réessayez dans un instant.\n";
    exit;
}

$fait = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $id = (string) ($_POST['id'] ?? '');
    switch ($_POST['action'] ?? '') {
        case 'ignorer': $s->ignorer($id); $fait = 'Signalement ignoré.'; break;
        case 'retirer': $s->retirer($id); $fait = 'Sortie effacée.'; break;
        case 'bloquer': $s->bloquer($id, (string) ($_POST['raison'] ?? '')); $fait = 'Sortie retirée et appareil bloqué.'; break;
        case 'debloquer': $s->debloquer((string) ($_POST['appareil'] ?? '')); $fait = 'Appareil débloqué.'; break;
    }
}

$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$bouton = fn(string $action, string $champ, string $valeur, string $texte, string $classe = '') =>
    '<form method="post"><input type="hidden" name="cle" value="' . $h($donnee) . '">'
    . '<input type="hidden" name="action" value="' . $action . '">'
    . '<input type="hidden" name="' . $champ . '" value="' . $h($valeur) . '">'
    . ($action === 'bloquer' ? '<input type="hidden" name="raison" value="Contenu signalé">' : '')
    . '<button class="' . $classe . '"'
    . ($action === 'retirer' || $action === 'bloquer' ? ' onclick="return confirm(\'Effacer cette sortie du serveur ?\')"' : '')
    . '>' . $texte . '</button></form>';
$liste = $s->signalements();
$bloques = $s->bloques();
$toutes = $s->liste();
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Spot · modération</title>
<style>
  body { background: #111; color: #eee; font-family: system-ui, sans-serif; margin: 0; padding: 20px; max-width: 900px; }
  h1 { font-size: 22px; } h2 { font-size: 17px; color: #ffd400; margin-top: 28px; }
  .carte { background: #1d1d1d; border-radius: 10px; padding: 14px; margin: 12px 0; }
  .motifs { color: #ccc; white-space: pre-line; border-left: 3px solid #e53935; padding-left: 10px; margin: 8px 0; }
  .fiche { color: #bbb; font-size: 14px; white-space: pre-line; }
  .photos img { height: 110px; border-radius: 6px; margin: 4px 4px 0 0; }
  .actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 10px; }
  form { margin: 0; } button { border: 0; border-radius: 6px; padding: 8px 12px; cursor: pointer; background: #333; color: #fff; }
  button.rouge { background: #b71c1c; } .ok { background: #1b5e20; padding: 8px 12px; border-radius: 6px; }
  .vide { color: #888; }
  body { background: #000; } .logo { font-weight: 800; letter-spacing: -0.5px; }
  .logo i { display: inline-block; width: 9px; height: 9px; border-radius: 50%; background: #e53935; margin-left: 2px; }
  .ligne { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 14px; }
  .ligne .info { color: #bbb; font-size: 14px; }
</style>
</head>
<body>
<h1><span class="logo">Spot<i></i></span> Sorties : modération</h1>
<?php if ($fait): ?><p class="ok"><?= $h($fait) ?></p><?php endif; ?>
<h2>Sorties signalées (<?= count($liste) ?>)</h2>
<?php if (!$liste): ?><p class="vide">Aucun signalement en attente.</p><?php endif; ?>
<?php foreach ($liste as $r):
    $f = (array) json_decode($r['fiche'], true); ?>
<div class="carte">
  <b><?= $h($f['nom'] ?? 'Sortie') ?></b> · <?= $h($r['date_sortie']) ?> · publiée le <?= date('d/m H:i', (int) $r['cree']) ?>
  · <?= (int) $r['n'] ?> signalement(s)
  <div class="motifs"><?= $h(trim((string) $r['motifs']) ?: '(sans motif)') ?></div>
  <div class="fiche"><?= $h(implode("\n", array_filter([
      isset($f['participants']) ? 'Participants : ' . $f['participants'] : '',
      $f['meteo_commentaire'] ?? '', $f['avalanches'] ?? '', $f['commentaire'] ?? '',
  ]))) ?></div>
  <div class="photos"><?php for ($i = 0; $i < (int) $r['photos']; $i++): ?><img src="index.php?r=sortie_photo_voir&id=<?= $h($r['id']) ?>&n=<?= $i ?>" alt=""><?php endfor; ?></div>
  <div class="actions">
    <?= $bouton('ignorer', 'id', $r['id'], 'Ignorer le signalement') ?>
    <?= $bouton('retirer', 'id', $r['id'], 'Retirer la sortie') ?>
    <?= $bouton('bloquer', 'id', $r['id'], 'Retirer et bloquer l\'appareil', 'rouge') ?>
  </div>
</div>
<?php endforeach; ?>
<h2>Toutes les sorties publiées (<?= count($toutes) ?>)</h2>
<?php if (!$toutes): ?><p class="vide">Aucune sortie publiée en ce moment.</p><?php endif; ?>
<?php foreach ($toutes as $t): ?>
<div class="carte ligne">
  <div><b><?= $h($t['nom'] ?? 'Sortie') ?></b>
    <div class="info"><?= $h(implode(' · ', array_filter([
        (string) $t['date'], $t['massif'] ?? '', isset($t['denivele']) ? $t['denivele'] . ' m' : '',
        'publiée le ' . date('d/m H:i', strtotime($t['publie'])),
        $t['photos'] ? $t['photos'] . ' photo(s)' : '', $t['trace'] ? 'avec trace' : 'sans trace',
    ]))) ?></div></div>
  <div class="actions" style="margin-top:0">
    <?= $bouton('retirer', 'id', $t['id'], 'Effacer', 'rouge') ?>
  </div>
</div>
<?php endforeach; ?>
<h2>Appareils bloqués (<?= count($bloques) ?>)</h2>
<?php if (!$bloques): ?><p class="vide">Aucun.</p><?php endif; ?>
<?php foreach ($bloques as $b): ?>
<div class="carte">Bloqué le <?= date('d/m/Y', (int) $b['cree']) ?> · <?= $h($b['raison']) ?> · n° <?= $h(substr($b['appareil'], 0, 10)) ?>…
  <div class="actions"><?= $bouton('debloquer', 'appareil', $b['appareil'], 'Débloquer') ?></div></div>
<?php endforeach; ?>
</body>
</html>
