"""Prépare grille.npz (à refaire seulement si MétéoSuisse change sa grille).

Usage : construire_grille.py horizontal_constants_icon-ch1-eps.grib2 swissBOUNDARIES3D.gpkg
Dépendances : eccodes numpy scipy shapely pyproj

- index : pour chaque case de la carte (Web Mercator, environ 1 km), le point
  d'ICON-CH1 le plus proche ;
- suisse : cases en Suisse ou au Liechtenstein (contours swisstopo).
"""

import json
import math
import sqlite3
import sys
from pathlib import Path

import eccodes
import numpy as np
import shapely
from pyproj import Transformer
from scipy.spatial import cKDTree

OUEST, EST, SUD, NORD = 4.8, 16.8, 43.4, 48.6
RAYON = 6378137.0
LARGEUR = 960


def mercator(lat, lon):
    return (
        RAYON * math.radians(lon),
        RAYON * math.log(math.tan(math.pi / 4 + math.radians(lat) / 2)),
    )


def lire(fichier, noms):
    out = {}
    with open(fichier, "rb") as f:
        while (m := eccodes.codes_grib_new_from_file(f)) is not None:
            nom = eccodes.codes_get(m, "shortName")
            if nom in noms:
                out[nom] = eccodes.codes_get_values(m)
            eccodes.codes_release(m)
    return out


def main(constantes, frontieres):
    x0, y0 = mercator(SUD, OUEST)
    x1, y1 = mercator(NORD, EST)
    pas = (x1 - x0) / LARGEUR
    hauteur = round((y1 - y0) / pas)
    y0 = y1 - hauteur * pas
    x = x0 + (np.arange(LARGEUR) + 0.5) * pas
    y = y1 - (np.arange(hauteur) + 0.5) * pas
    lon = np.degrees(x / RAYON)
    lat = np.degrees(2 * np.arctan(np.exp(y / RAYON)) - np.pi / 2)
    glon, glat = np.meshgrid(lon, lat)

    c = lire(constantes, {"tlat", "tlon"})
    k = math.cos(math.radians(46))
    arbre = cKDTree(np.c_[c["tlat"], c["tlon"] * k])
    _, index = arbre.query(np.c_[glat.ravel(), glon.ravel() * k])

    base = sqlite3.connect(frontieres)
    formes = []
    for icc, g in base.execute("select icc, geom from tlm_landesgebiet"):
        if icc not in ("CH", "LI"):
            continue
        # GeoPackage : en-tête de 8 octets et enveloppe avant le WKB.
        envel = [0, 32, 48, 48, 64][(g[3] >> 1) & 7]
        formes.append(shapely.force_2d(shapely.from_wkb(g[8 + envel :])))
    pays = shapely.union_all(formes)
    e, n = Transformer.from_crs(4326, 2056, always_xy=True).transform(
        glon.ravel(), glat.ravel()
    )
    shapely.prepare(pays)
    suisse = shapely.contains_xy(pays, e, n).reshape(hauteur, LARGEUR)

    np.savez_compressed(
        Path(__file__).with_name("grille.npz"),
        index=index.reshape(hauteur, LARGEUR).astype("uint32"),
        suisse=suisse,
        etendue=np.array([x0, y0, x1, y1]),
        points=len(c["tlat"]),
    )
    print(json.dumps({"taille": [LARGEUR, hauteur], "suisse": int(suisse.sum())}))


if __name__ == "__main__":
    main(*sys.argv[1:])
