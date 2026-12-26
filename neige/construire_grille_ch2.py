"""Prépare grille_ch2.npz (à refaire seulement si MétéoSuisse change sa grille).

Usage : construire_grille_ch2.py horizontal_constants_icon-ch2-eps.grib2
Dépendances : eccodes numpy scipy shapely pyproj

Pour chaque case de grille.npz, le point d'ICON-CH2 le plus proche.
"""

import math
import sys
from pathlib import Path

import numpy as np
from construire_grille import RAYON, lire
from scipy.spatial import cKDTree


def main(constantes):
    grille = np.load(Path(__file__).with_name("grille.npz"))
    h, l = grille["index"].shape
    x0, y0, x1, y1 = grille["etendue"]
    x = x0 + (np.arange(l) + 0.5) * (x1 - x0) / l
    y = y1 - (np.arange(h) + 0.5) * (y1 - y0) / h
    lon, lat = np.meshgrid(
        np.degrees(x / RAYON),
        np.degrees(2 * np.arctan(np.exp(y / RAYON)) - np.pi / 2),
    )
    c = lire(constantes, {"tlat", "tlon"})
    k = math.cos(math.radians(46))
    _, index = cKDTree(np.c_[c["tlat"], c["tlon"] * k]).query(
        np.c_[lat.ravel(), lon.ravel() * k]
    )
    np.savez_compressed(
        Path(__file__).with_name("grille_ch2.npz"),
        index=index.reshape(h, l).astype("uint32"),
        points=len(c["tlat"]),
    )


if __name__ == "__main__":
    main(*sys.argv[1:])
