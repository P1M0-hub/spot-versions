"""Prépare les zones des bulletins d'avalanche (à refaire si leurs contours changent).

Usage : construire_zones.py horizontal_constants_icon-ch1-eps.grib2 contours/ fr.json zones-appli.json.gz
Dépendances : eccodes numpy scipy rasterio shapely>=2.1 pyproj

contours/ contient les fichiers <code>_micro-regions.geojson.json de
https://regions.avalanches.org/micro-regions/ (même liste que dans l'appli,
lib/src/snow.dart). fr.json : noms français des zones, de
https://regions.avalanches.org/micro-regions_names/fr.json.

- zones.npz : les cases de la carte entre 500 et 3000 m (altitude du
  modèle), leur zone et leur pas d'altitude, et le centre de chaque zone ; lu
  chaque matin par preparer.py. Avec aussi le numéro du massif français
  (FR-xx) de chaque case et l'altitude du modèle dans les zones et autour ;
- zones-appli.json.gz : noms et contours simplifiés, à copier dans l'appli
  (assets/neige/zones.json.gz). Les deux vont ensemble : mêmes identifiants.
"""

import gzip
import json
import sys
from datetime import date
from pathlib import Path

import numpy as np
import shapely
from construire_grille import lire
from pyproj import Transformer
from rasterio.features import rasterize
from rasterio.transform import from_bounds
from scipy.ndimage import binary_dilation

BAS, HAUT, PAS = 500, 3000, 250
# Écart toléré sur les contours, en mètres Mercator.
PRECISION = 250


def lire_zones(dossier, jour):
    projeter = Transformer.from_crs(4326, 3857, always_xy=True).transform
    zones = {}
    for fichier in sorted(Path(dossier).glob("*.json")):
        for f in json.loads(fichier.read_text())["features"]:
            p = f["properties"]
            if (p.get("end_date") or "9999") < jour or (p.get("start_date") or "") > jour:
                continue
            forme = shapely.from_geojson(json.dumps(f["geometry"]))
            zones[p["id"]] = shapely.make_valid(
                shapely.transform(forme, projeter, interleaved=False)
            )
    return zones


def contours(formes):
    """Contours simplifiés sans trou entre voisines, en degrés."""
    simples = shapely.coverage_simplify(formes, PRECISION)
    versdegres = Transformer.from_crs(3857, 4326, always_xy=True).transform
    out = []
    for forme in simples:
        polygones = []
        for p in shapely.get_parts(forme):
            if p.geom_type != "Polygon" or p.area < 2e6:
                continue
            anneaux = []
            for r in (p.exterior, *p.interiors):
                lon, lat = versdegres(*np.array(r.coords)[:-1].T)
                points = np.rint(np.c_[lat, lon] * 1e4).astype(int)
                # Différences entre points : le fichier se compresse mieux.
                anneaux.append(np.diff(points, axis=0, prepend=0).ravel().tolist())
            polygones.append(anneaux)
        out.append(polygones)
    return out


def main(constantes, dossier, noms, sortie):
    noms = json.loads(Path(noms).read_text())
    grille = np.load(Path(__file__).with_name("grille.npz"))
    index, etendue = grille["index"], grille["etendue"]
    h, l = index.shape
    altitude = lire(constantes, {"HSURF", "h"})
    altitude = next(iter(altitude.values()))[index]

    zones = lire_zones(dossier, date.today().isoformat())
    carte = rasterize(
        [(f, i + 1) for i, f in enumerate(zones.values())],
        out_shape=(h, l),
        transform=from_bounds(*etendue, l, h),
        dtype="int32",
    )
    bande = (altitude >= BAS) & (altitude < HAUT)
    ids, centres, cases, rangs, gardees = [], [], [], [], []
    for i, (nom, forme) in enumerate(zones.items()):
        dans = carte == i + 1
        # Hors de la carte (Pyrénées, Corse).
        if not dans.any():
            continue
        gardees.append((nom, forme))
        k = np.flatnonzero(dans & bande)
        if not len(k):
            continue
        ys, xs = np.nonzero(dans)
        rangs.append(np.full(len(k), len(ids)))
        ids.append(nom)
        centres.append((xs.mean(), ys.mean()))
        cases.append(k)
    massifs = np.zeros((h, l), "uint8")
    for i, nom in enumerate(zones):
        if nom.startswith("FR-"):
            massifs[carte == i + 1] = int(nom[3:])
    # La correction s'efface à 20 cases de la France au plus.
    autour = binary_dilation(massifs > 0, iterations=20) | (carte > 0)
    cases = np.concatenate(cases)
    np.savez_compressed(
        Path(__file__).with_name("zones.npz"),
        ids=np.array(ids),
        centres=np.array(centres, dtype="float32"),
        cases=cases.astype("uint32"),
        zone=np.concatenate(rangs).astype("uint16"),
        massifs=massifs,
        altitude=np.where(autour, np.rint(altitude), 0).astype("int16"),
        pas=((altitude.ravel()[cases] - BAS) // PAS).astype("uint8"),
    )
    formes = contours([f for _, f in gardees])
    donnees = json.dumps(
        {i: [noms.get(i, i), f] for (i, _), f in zip(gardees, formes, strict=True)},
        ensure_ascii=False,
        separators=(",", ":"),
    )
    Path(sortie).write_bytes(gzip.compress(donnees.encode(), 9, mtime=0))
    print(len(gardees), "zones,", len(ids), "avec du terrain entre 500 et 3000 m")


if __name__ == "__main__":
    main(*sys.argv[1:])
