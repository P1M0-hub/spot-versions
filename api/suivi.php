<?php
/**
 * Page de suivi en direct : https://spot.maxofficine.fr/suivi?id=…
 * Le lien est envoyé par l'appli quand l'utilisateur partage sa position.
 * La page relit les positions chaque minute ; l'appli les envoie toutes les
 * 5 minutes. Le lien cesse de marcher 24 h après la fin de la sortie.
 */

declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');

$id = (string) ($_GET['id'] ?? '');
if (!preg_match('/^[0-9a-f]{16}$/', $id)) $id = '';
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Spot · sortie en direct</title>
<link rel="stylesheet" href="leaflet/leaflet.css">
<style>
  html, body { margin: 0; height: 100%; font-family: system-ui, sans-serif; background: #000; }
  #carte { position: absolute; inset: 0; }
  #bandeau { position: absolute; z-index: 1000; top: 10px; left: 50%; transform: translateX(-50%);
    background: rgba(0,0,0,.85); color: #fff; border-radius: 22px; padding: 8px 16px; font-size: 15px;
    display: flex; gap: 10px; align-items: center; white-space: nowrap; max-width: 94vw; overflow: hidden; }
  #rond { width: 14px; height: 14px; border-radius: 50%; background: #e53935; box-shadow: 0 0 8px 2px rgba(229,57,53,.7);
    animation: cl 1.2s ease-in-out infinite; flex: none; }
  #rond.fin { animation: none; background: #888; box-shadow: none; }
  @keyframes cl { 50% { opacity: .25; } }
  #etat b { color: #ff4d4a; letter-spacing: 1px; }
  #info { color: #bbb; }
  #pied { position: absolute; z-index: 1000; bottom: 18px; left: 50%; transform: translateX(-50%);
    background: rgba(0,0,0,.8); color: #ddd; border-radius: 10px; padding: 8px 12px; font-size: 13px; max-width: 90vw; text-align: center; }
  #pied a { color: #ffd400; }
</style>
</head>
<body>
<div id="carte"></div>
<div id="bandeau"><span id="rond"></span><span id="etat"><b>EN DIRECT</b></span><span id="info">Chargement…</span></div>
<div id="pied">Position envoyée par l'appli <a href="https://github.com/P1M0-hub/spot-versions">Spot</a> toutes les 5 minutes.
En cas d'urgence en montagne : <b>112</b>.</div>
<script src="leaflet/leaflet.js"></script>
<script>
const id = <?= json_encode($id) ?>;
const carte = L.map('carte', { zoomControl: false });
L.tileLayer('https://tile.opentopomap.org/{z}/{x}/{y}.png', {
  maxZoom: 17, attribution: '© OpenStreetMap, SRTM · © OpenTopoMap (CC-BY-SA)'
}).addTo(carte);
carte.setView([45.9, 6.5], 8);
const ligne = L.polyline([], { color: '#e53935', weight: 5 }).addTo(carte);
const depart = L.circleMarker([0, 0], { radius: 7, color: '#fff', weight: 3, fillColor: '#2e7d32', fillOpacity: 1 });
const ici = L.circleMarker([0, 0], { radius: 9, color: '#fff', weight: 3, fillColor: '#e53935', fillOpacity: 1 });
let cadre = false;
const etat = document.getElementById('etat'), info = document.getElementById('info'), rond = document.getElementById('rond');

function heure(t) { return new Date(t * 1000).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }); }
function depuis(t) {
  const m = Math.round((Date.now() / 1000 - t) / 60);
  return m < 1 ? 'à l\'instant' : m < 60 ? 'il y a ' + m + ' min' : 'il y a ' + Math.floor(m / 60) + ' h ' + String(m % 60).padStart(2, '0');
}

async function lire() {
  if (!id) { info.textContent = 'Lien incomplet.'; rond.className = 'fin'; return; }
  try {
    const r = await fetch('index.php?r=suivi&id=' + id, { cache: 'no-store' });
    const j = await r.json();
    if (!r.ok) { etat.textContent = ''; info.textContent = j.ERROR || 'Lien expiré.'; rond.className = 'fin'; return; }
    const pts = j.points.map(p => [p[0], p[1]]);
    ligne.setLatLngs(pts);
    if (pts.length) {
      depart.setLatLng(pts[0]).addTo(carte);
      ici.setLatLng(pts[pts.length - 1]).addTo(carte);
      if (!cadre) { carte.fitBounds(ligne.getBounds(), { padding: [40, 40], maxZoom: 15 }); cadre = true; }
    }
    const dernier = j.points.length ? j.points[j.points.length - 1][3] : 0;
    if (j.fin) {
      rond.className = 'fin';
      etat.innerHTML = 'Sortie terminée';
      info.textContent = 'à ' + heure(j.fin) + ' · lien valable jusqu\'à ' + heure(j.expire);
    } else {
      info.textContent = dernier
        ? 'Dernière position ' + heure(dernier) + ' (' + depuis(dernier) + ')'
        : 'En attente de la première position…';
    }
  } catch (e) {
    info.textContent = 'Connexion perdue, nouvel essai dans une minute.';
  }
}
lire();
setInterval(lire, 60000);
</script>
</body>
</html>
