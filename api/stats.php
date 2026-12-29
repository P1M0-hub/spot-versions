<?php
/**
 * Page des statistiques d'utilisation de Spot : https://spot.maxofficine.fr/stats
 * Seulement des totaux anonymes (voir utilisation.php).
 * Page publique. Pour un compte connecté à /moderation, elle montre aussi le
 * texte complet des plantages. Tant que le compte admin n'existe pas,
 * ?cle=… (STATS_CLE, sinon MODERATION_CLE) le montre aussi.
 * Ajouter &format=json pour obtenir les chiffres bruts.
 */

declare(strict_types=1);

require_once __DIR__ . '/utilisation.php';
require_once __DIR__ . '/maj.php';
require_once __DIR__ . '/admin.inc.php';
$config = (array) require __DIR__ . '/config.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

// La page est publique. Le détail des plantages (texte de l'erreur) ne
// s'affiche qu'une fois connecté à /moderation : il peut contenir une position
// ou un texte saisi, et n'importe qui peut envoyer un faux rapport.
// Ancien accès par ?cle=… : seulement tant que le compte admin n'existe pas.
$detail = admin_session($config) !== null;
if (!$detail && isset($_GET['cle'])) {
    $cle = getenv('STATS_CLE') ?: (getenv('MODERATION_CLE') ?: '');
    try {
        $sansAdmin = !Comptes::ouvrir($config)->adminExiste();
    } catch (Throwable $e) {
        $sansAdmin = false;
    }
    $detail = $sansAdmin && $cle !== '' && hash_equals($cle, (string) $_GET['cle']);
}

/** Nom du type d'erreur seulement (« StateError », « RangeError »…), sans son texte. */
function plantage_type(string $message): string
{
    if (str_starts_with($message, 'Démarrage interrompu')) return 'Démarrage interrompu';
    return preg_match('/^\s*([A-Z][A-Za-z0-9_]*(?:Error|Exception))\b/', $message, $m) ? $m[1] : 'Autre erreur';
}

try {
    $st = utilisation_stats(utilisation_base($config));
    $st['plantages_14_jours'] = plantage_liste(plantage_base($config));
    if (!$detail) {
        foreach ($st['plantages_14_jours'] as &$c) $c['message'] = plantage_type($c['message']);
        unset($c);
    }
} catch (Throwable $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Base indisponible, réessayez dans un instant.\n";
    exit;
}

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($st, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
$mois = ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
$date = function (string $iso) use ($mois) {
    [$a, $m, $j] = array_map('intval', explode('-', $iso));
    return $j . ' ' . $mois[$m];
};

/** Histogramme SVG : $series = [[nom, couleur, valeurs[]], …] empilées, $labels sous l'axe. */
function barres(array $labels, array $series, int $hauteur = 180, int $tousLes = 1): string
{
    $n = count($labels);
    $totaux = array_fill(0, $n, 0);
    foreach ($series as [, , $v]) foreach (array_values($v) as $i => $x) $totaux[$i] += $x;
    $max = max(1, ...$totaux);
    // graduation ronde
    $pas = 1;
    foreach ([1, 2, 5, 10, 20, 50, 100, 200, 500, 1000, 2000, 5000] as $p) { $pas = $p; if ($max / $p <= 5) break; }
    $haut = (int) (ceil($max / $pas) * $pas);
    // Beaucoup de colonnes (par jour) : 20 px chacune, à taille réelle, et on fait
    // défiler de côté sur téléphone ; sinon le graphique prend la largeur de la page.
    $g = 34; $bas = 22; $haut_libre = 18;
    $large = $n > 20;
    $L = $large ? $g + 20 * $n : 420; // 420 : presque à taille réelle sur téléphone, textes lisibles
    $w = ($L - $g) / $n;
    $y = fn($v) => $haut_libre + ($hauteur - $haut_libre) * (1 - $v / $haut);
    $taille = $large ? " width='$L' height='" . ($hauteur + $bas) . "' class='fixe'" : '';
    $svg = "<svg viewBox='0 0 $L " . ($hauteur + $bas) . "'$taille role='img'>";
    for ($t = 0; $t <= $haut; $t += $pas) {
        $yy = round($y($t), 1);
        $svg .= "<line x1='$g' x2='$L' y1='$yy' y2='$yy' class='grille'/><text x='" . ($g - 6) . "' y='" . ($yy + 4) . "' class='axe' text-anchor='end'>$t</text>";
    }
    for ($i = 0; $i < $n; $i++) {
        $x = round($g + $i * $w + $w * 0.15, 1);
        $bw = round(max(1, $w * 0.7), 1);
        $base = 0;
        $info = [];
        foreach ($series as [$nom, $coul, $v]) {
            $val = array_values($v)[$i];
            $info[] = "$nom : $val";
            if ($val <= 0) continue;
            $y1 = round($y($base + $val), 1);
            $hh = round($y($base) - $y($base + $val), 1);
            $svg .= "<rect x='$x' y='$y1' width='$bw' height='$hh' fill='$coul'><title>" . htmlspecialchars($labels[$i] . ' : ' . implode(', ', $info)) . "</title></rect>";
            $base += $val;
        }
        // valeur du jour, au-dessus de la colonne
        if ($totaux[$i] > 0) {
            $svg .= "<text x='" . round($x + $bw / 2, 1) . "' y='" . round($y($totaux[$i]) - 4, 1) . "' class='valeur' text-anchor='middle'>" . $totaux[$i] . "</text>";
        }
        if (($n - 1 - $i) % $tousLes === 0) {
            $fin = $i === $n - 1;
            $svg .= "<text x='" . round($fin ? $x + $bw : $x + $bw / 2, 1) . "' y='" . ($hauteur + 16) . "' class='axe' text-anchor='" . ($fin ? 'end' : 'middle') . "'>" . htmlspecialchars($labels[$i]) . "</text>";
        }
    }
    $svg .= '</svg>';
    return $large ? "<div class='defile'>$svg</div>" : $svg;
}

// Graphiques par jour : les 7 derniers jours (le JSON garde les 60).
$jours = array_slice($st['jours'], -7, null, true);
$joursSemaine = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
$lj = array_map(fn($d) => $joursSemaine[(int) date('w', strtotime($d))] . ' ' . (int) substr($d, 8), array_keys($jours));
$graphJours = barres($lj, [
    ['Android', '#FFD400', array_column($jours, 'android')],
    ['Web', '#FF8A00', array_column($jours, 'web')],
    ['Autre', '#9E9E9E', array_column($jours, 'autre')],
], 180, 1);
$graphInstallations = barres($lj, [['Installations', '#7FD18B', array_column($jours, 'nouveaux_android')]], 120, 1);
$graphVisites = barres($lj, [['Chargements', '#FF8A00', array_column($jours, 'visites_web')]], 150, 1);
$graphVisiteurs = barres($lj, [['Visiteurs', '#FF8A00', array_column($jours, 'web')]], 120, 1);
$graphUtilisateursAppli = barres($lj, [['Utilisateurs', '#FFD400', array_column($jours, 'android')]], 150, 1);
$graphSemaines = barres(
    array_map(fn($d) => $date($d), array_keys($st['semaines'])),
    [['Utilisateurs', '#FFD400', array_values($st['semaines'])]],
    160,
    2
);
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Spot · utilisation</title>
<style>
  body { margin: 0; background: #000; color: #eee; font: 15px/1.45 system-ui, -apple-system, "Segoe UI", sans-serif; }
  main { max-width: 760px; margin: 0 auto; padding: 24px 16px 48px; }
  h1 { font-size: 30px; font-weight: 900; margin: 0 0 4px; }
  h1 span { color: #FFD400; }
  h2 { font-size: 17px; margin: 32px 0 8px; }
  .sous { color: #9e9e9e; margin: 0 0 20px; }
  .tuiles { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
  .tuile { background: #151515; border-radius: 12px; padding: 12px 14px; }
  .tuile b { display: block; font-size: 30px; font-weight: 800; color: #FFD400; font-variant-numeric: tabular-nums; }
  .tuile small { color: #aaa; }
  svg { width: 100%; height: auto; display: block; }
  svg:not(.fixe) { max-width: 560px; }
  svg.fixe { width: auto; max-width: none; }
  .defile { overflow-x: auto; -webkit-overflow-scrolling: touch; }
  .valeur { fill: #ddd; font-size: 12px; font-weight: 600; }
  .grille { stroke: #2a2a2a; stroke-width: 1; }
  .axe { fill: #888; font-size: 11px; }
  .legende { display: flex; gap: 16px; color: #bbb; font-size: 13px; margin: 4px 0 6px; }
  .legende i { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 6px; }
  table { border-collapse: collapse; width: 100%; }
  td, th { text-align: left; padding: 6px 8px; border-bottom: 1px solid #222; }
  td:last-child, th:last-child { text-align: right; font-variant-numeric: tabular-nums; }
  th { color: #999; font-weight: 600; }
  td.erreur { text-align: left; font-size: 13px; }
  td.erreur summary { cursor: pointer; }
  td.erreur pre { white-space: pre-wrap; word-break: break-all; color: #bbb; font-size: 11px; margin: 6px 0 0; }
  .note { color: #888; font-size: 13px; margin-top: 32px; }
  @media (max-width: 560px) { .tuiles { grid-template-columns: repeat(2, 1fr); } }
</style>
</head>
<body>
<main>
  <h1>Spot<span>.</span> utilisation</h1>
  <p class="sous">Utilisateurs distincts (un téléphone ou un navigateur = un utilisateur)<?= $st['premier_jour'] ? ', comptés depuis le ' . $h($date($st['premier_jour'])) . ' ' . substr($st['premier_jour'], 0, 4) : '' ?>.</p>

  <div class="tuiles">
    <div class="tuile"><b><?= $st['aujourdhui'] ?></b><small>aujourd'hui</small></div>
    <div class="tuile"><b><?= $st['sept_jours'] ?></b><small>7 derniers jours</small></div>
    <div class="tuile"><b><?= $st['trente_jours'] ?></b><small>30 derniers jours</small></div>
    <div class="tuile"><b><?= $st['total'] ?></b><small>depuis le début</small></div>
  </div>

  <p class="sous" style="margin-top:24px">Graphiques par jour : les 7 derniers jours.</p>

  <h2>1. Installations de l'appli par jour</h2>
  <p class="sous">Téléphones Android qui envoient leur tout premier signal ce jour-là (depuis Spot 2.19). Une réinstallation compte comme une nouvelle installation.</p>
  <?= $graphInstallations ?>

  <h2>2. Consultations du site web par jour</h2>
  <p class="sous">Chargements de la page de Spot dans un navigateur (site en version 2.25 ou plus, comptés depuis cette mise à jour de la page).</p>
  <?= $graphVisites ?>
  <p class="sous" style="margin-top:14px">Visiteurs distincts du site (un navigateur = un visiteur) :</p>
  <?= $graphVisiteurs ?>

  <h2>3. Utilisateurs de l'appli par jour</h2>
  <p class="sous">Téléphones Android qui ont ouvert Spot ce jour-là (un signal par jour et par téléphone).</p>
  <?= $graphUtilisateursAppli ?>

  <h2>Tous les utilisateurs par jour</h2>
  <div class="legende"><span><i style="background:#FFD400"></i>Android</span><span><i style="background:#FF8A00"></i>Web</span><span><i style="background:#9E9E9E"></i>Autre</span></div>
  <?= $graphJours ?>

  <h2>Par semaine, 12 dernières semaines</h2>
  <p class="sous">Date du lundi de chaque semaine.</p>
  <?= $graphSemaines ?>

  <h2>Versions utilisées (7 derniers jours)</h2>
  <?php if (!$st['versions_7_jours']): ?>
    <p class="sous">Aucun signal reçu ces 7 derniers jours.</p>
  <?php else: ?>
  <table>
    <tr><th>Plateforme</th><th>Version</th><th>Utilisateurs</th></tr>
    <?php foreach ($st['versions_7_jours'] as $v): ?>
    <tr><td><?= $h(ucfirst($v['plateforme'])) ?></td><td><?= $h($v['version']) ?></td><td><?= $v['utilisateurs'] ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>

  <h2>Plantages signalés (14 derniers jours)</h2>
  <?php if (!$st['plantages_14_jours']): ?>
    <p class="sous">Aucun plantage signalé.</p>
  <?php else: ?>
  <table>
    <tr><th>Dernier jour</th><th>Version</th><th>Erreur</th><th>Fois</th></tr>
    <?php foreach ($st['plantages_14_jours'] as $c): ?>
    <tr><td><?= $h($date($c['dernier'])) ?></td><td><?= $h(ucfirst($c['plateforme']) . ' ' . $c['version']) ?></td>
      <td class="erreur"><?php if ($detail): ?><details><summary><?= $h(mb_strimwidth(strtok($c['message'], "\n"), 0, 90, '…')) ?></summary><pre><?= $h($c['message']) ?></pre></details><?php else: ?><?= $h($c['message']) ?><?php endif; ?></td><td><?= $c['nombre'] ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>

  <p class="note">Comptage anonyme : l'appli envoie au plus un signal par jour, avec un numéro tiré au hasard à l'installation,
  sa plateforme et sa version. Le serveur ne garde ni adresse IP, ni position, ni heure. Seules les versions de Spot
  qui envoient ce signal (2.19 et suivantes) sont comptées.</p>
</main>
<script>
  // Les jours les plus récents sont à droite : on s'y place d'emblée.
  document.querySelectorAll('.defile').forEach(d => { d.scrollLeft = d.scrollWidth; });
</script>
</body>
</html>
