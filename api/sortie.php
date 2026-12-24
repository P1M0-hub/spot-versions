<?php
/**
 * Page publique d'une sortie publiée : https://spot.maxofficine.fr/sortie?id=…
 * L'auteur envoie ce lien à ses amis ; ils voient la fiche, la trace et les
 * photos sans rien installer. La page ne montre que ce qui est déjà publié
 * dans l'appli, et disparaît avec la sortie (7 jours, ou retrait avant).
 */

declare(strict_types=1);

require_once __DIR__ . '/sorties.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Content-Type-Options: nosniff');

const SITE = 'https://spot.maxofficine.fr';

function h(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** « 2026-12-24 » → « jeudi 24 décembre 2026 ». */
function date_fr(string $ymd): string
{
    $t = strtotime($ymd . ' 12:00');
    if ($t === false) return $ymd;
    $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    $mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    return $jours[(int) date('w', $t)] . ' ' . (int) date('j', $t) . ' ' . $mois[(int) date('n', $t) - 1] . ' ' . date('Y', $t);
}

$id = $_GET['id'] ?? '';
$id = is_string($id) && preg_match('/^[0-9a-f]{12}$/D', $id) ? $id : '';
$s = null;
$panne = false;
if ($id !== '') {
    try {
        $s = Sorties::ouvrir((array) require __DIR__ . '/config.php')->une($id);
    } catch (Throwable $e) {
        error_log('Page sortie : ' . $e->getMessage());
        $panne = true;
    }
}
if ($panne) http_response_code(503);
elseif ($s === null) http_response_code(404);

$nom = $s['nom'] ?? 'Sortie';
$faits = [];
$sections = [];
if ($s !== null) {
    if (isset($s['altitude_sommet'])) $faits[] = $s['altitude_sommet'] . ' m';
    if (isset($s['massif'])) $faits[] = $s['massif'];
    if (isset($s['denivele'])) $faits[] = 'D+ ' . $s['denivele'] . ' m';
    if (isset($s['orientation'])) $faits[] = 'Orientation ' . $s['orientation'];
    if (isset($s['diff_montee']) || isset($s['diff_descente'])) {
        $faits[] = 'Cotation ' . ($s['diff_montee'] ?? '?') . ' / ' . ($s['diff_descente'] ?? '?');
    }
    if (isset($s['heure_depart'])) {
        $sections['Horaires'] = $s['heure_depart'] . ' → ' . ($s['heure_arrivee'] ?? '?')
            . (isset($s['altitude_depart']) ? ' · départ ' . $s['altitude_depart'] . ' m' : '')
            . (isset($s['altitude_chaussage']) ? ' · chaussage ' . $s['altitude_chaussage'] . ' m' : '');
    }
    $neige = [];
    foreach ($s['neige'] ?? [] as $n) {
        $neige[] = implode(' · ', array_filter([
            $n['altitudes'] ?? '',
            $n['type'] ?? '',
            ($n['type'] ?? '') === 'Poudreuse' && isset($n['epaisseur']) ? $n['epaisseur'] . ' cm' : '',
        ], fn($t) => $t !== ''));
    }
    if ($neige) $sections['Neige'] = implode("\n", $neige);
    if (isset($s['avalanches'])) $sections['Avalanches observées'] = $s['avalanches'];
    if (isset($s['meteo_prevue'])) {
        $sections['Météo du jour, prévue par Spot'] = $s['meteo_prevue'] . (($s['meteo_juste'] ?? false) ? "\nSpot avait raison." : '');
    } elseif ($s['meteo_juste'] ?? false) {
        $sections['Météo'] = 'Spot avait raison.';
    }
    if (isset($s['meteo_commentaire'])) $sections['Commentaire sur la météo'] = $s['meteo_commentaire'];
    if (isset($s['commentaire'])) $sections['Commentaire'] = $s['commentaire'];
}
$photos = (int) ($s['photos'] ?? 0);
$trace = array_map(fn($p) => [$p[0], $p[1]], $s['trace'] ?? []);
$resume = $s === null ? '' : implode(' · ', array_merge([date_fr($s['date'])], $faits));
$expire = $s === null ? 0 : strtotime($s['publie']) + SORTIE_DUREE;
$photo = fn(int $n) => 'index.php?r=sortie_photo_voir&id=' . $id . '&n=' . $n;
$json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($nom) ?> · Spot</title>
<?php if ($s !== null): ?>
<meta property="og:type" content="article">
<meta property="og:site_name" content="Spot">
<meta property="og:locale" content="fr_FR">
<meta property="og:title" content="<?= h($nom) ?>">
<meta property="og:description" content="<?= h($resume) ?>">
<meta property="og:url" content="<?= SITE ?>/sortie?id=<?= $id ?>">
<?php if ($photos > 0): ?>
<meta property="og:image" content="<?= h(SITE . '/api/' . $photo(0)) ?>">
<?php endif; endif; ?>
<link rel="stylesheet" href="leaflet/leaflet.css">
<style>
  body { margin: 0; background: #000; color: #eee; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
  main { max-width: 760px; margin: 0 auto; padding: 18px 16px 40px; }
  .marque { font-size: 24px; font-weight: 900; color: #fff; text-decoration: none; }
  .marque span { color: #FFD400; }
  h1 { font-size: 27px; line-height: 1.2; margin: 14px 0 4px; overflow-wrap: anywhere; }
  .gris { color: #a8a8a8; font-size: 14px; margin: 0; }
  .faits { margin: 10px 0 14px; font-weight: 600; }
  #carte { height: 340px; border-radius: 12px; background: #151515; }
  h2 { font-size: 15px; margin: 20px 0 2px; color: #FFD400; }
  .texte { margin: 0; white-space: pre-line; overflow-wrap: anywhere; }
  .photos { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 8px; margin-top: 20px; }
  .photos img { width: 100%; height: 160px; object-fit: cover; border-radius: 10px; display: block; background: #151515; }
  .bouton { display: inline-block; margin: 26px 0 14px; background: #FFD400; color: #000; font-weight: 700;
    text-decoration: none; padding: 12px 20px; border-radius: 24px; }
</style>
</head>
<body>
<main>
<a class="marque" href="<?= SITE ?>/">Spot<span>.</span></a>
<?php if ($panne): ?>
<h1>Page indisponible pour l'instant</h1>
<p>Réessayez dans quelques minutes.</p>
<?php elseif ($s === null): ?>
<h1>Cette sortie n'est plus en ligne</h1>
<p>Une sortie publiée sur Spot est effacée au bout de 7 jours, ou plus tôt si son auteur la retire.</p>
<?php else: ?>
<h1><?= h($nom) ?></h1>
<p class="gris"><?= h(date_fr($s['date'])) ?> · <?= h($s['participants'] ?? 'Anonyme') ?></p>
<p class="faits"><?= h(implode(' · ', $faits)) ?></p>
<div id="carte"></div>
<?php foreach ($sections as $titre => $texte): ?>
<h2><?= h($titre) ?></h2>
<p class="texte"><?= h($texte) ?></p>
<?php endforeach; ?>
<?php if ($photos > 0): ?>
<div class="photos">
<?php for ($i = 0; $i < $photos; $i++): ?>
<a href="<?= h($photo($i)) ?>"><img src="<?= h($photo($i)) ?>" alt="Photo <?= $i + 1 ?> de la sortie" loading="lazy"></a>
<?php endfor; ?>
</div>
<?php endif; ?>
<?php endif; ?>
<a class="bouton" href="<?= SITE ?>/">Ouvrir Spot</a>
<p class="gris">Spot : cartes, neige, vent et sorties en montagne. Gratuit, sans compte.</p>
<?php if ($s !== null): ?>
<p class="gris">Sortie visible jusqu'au <?= h(date_fr(date('Y-m-d', $expire))) ?>. Licence CC BY-SA 4.0.
Les conditions changent vite : consultez le bulletin d'avalanche officiel avant de partir.</p>
<?php endif; ?>
</main>
<?php if ($s !== null): ?>
<script src="leaflet/leaflet.js"></script>
<script>
const trace = <?= json_encode($trace, $json) ?>;
const lieu = <?= json_encode([$s['lat'], $s['lon']], $json) ?>;
const carte = L.map('carte', { scrollWheelZoom: false });
L.tileLayer('https://tile.opentopomap.org/{z}/{x}/{y}.png', {
  maxZoom: 17, attribution: '© OpenStreetMap, SRTM · © OpenTopoMap (CC-BY-SA)'
}).addTo(carte);
if (trace.length > 1) {
  const ligne = L.polyline(trace, { color: '#e53935', weight: 5 }).addTo(carte);
  carte.fitBounds(ligne.getBounds(), { padding: [24, 24], maxZoom: 15 });
} else {
  carte.setView(lieu, 13);
}
L.circleMarker(lieu, { radius: 8, color: '#fff', weight: 3, fillColor: '#e53935', fillOpacity: 1 }).addTo(carte);
</script>
<?php endif; ?>
</body>
</html>
