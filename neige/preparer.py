"""Prépare la carte quotidienne de hauteur de neige des Alpes pour Spot.

Source : modèle ICON-CH1-EPS de MétéoSuisse (données ouvertes, CC BY 4.0).
Résultat : <dossier>/alpes.bin.gz, une ligne JSON puis trois plans d'octets
(ligne par ligne, du nord au sud) :
- hauteur de neige en cm, octet de poids fort ;
- octet de poids faible ;
- 1 en Suisse et au Liechtenstein, 0 ailleurs.
"""

import gzip
import json
import re
import sys
import time
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path

import eccodes
import numpy as np

STAC = "https://data.geo.admin.ch/api/stac/v1/search"
COLLECTION = "ch.meteoschweiz.ogd-forecasting-icon-ch1"
ICI = Path(__file__).parent


def lire_url(url, corps=None):
    demande = urllib.request.Request(
        url,
        data=json.dumps(corps).encode() if corps else None,
        headers={"Content-Type": "application/json"} if corps else {},
    )
    for essai in range(4):
        try:
            with urllib.request.urlopen(demande, timeout=60) as r:
                return r.read()
        except OSError:
            if essai == 3:
                raise
            time.sleep(5 * 2**essai)


def chercher(maintenant):
    """Prévision la plus récente, valable à l'heure la plus proche."""
    pleine = maintenant.replace(minute=0, second=0, microsecond=0)
    calcul = pleine - timedelta(hours=pleine.hour % 3)
    for _ in range(8):
        echeance = int((pleine - calcul).total_seconds() // 3600)
        reponse = json.loads(
            lire_url(
                STAC,
                {
                    "collections": [COLLECTION],
                    "forecast:reference_datetime": calcul.strftime(
                        "%Y-%m-%dT%H:%M:%SZ"
                    ),
                    "forecast:variable": "H_SNOW",
                    "forecast:perturbed": False,
                    "forecast:horizon": f"P0DT{echeance:02d}H00M00S",
                    "limit": 1,
                },
            )
        )
        if reponse["features"]:
            fichiers = reponse["features"][0]["assets"].values()
            return next(iter(fichiers))["href"], calcul, pleine
        calcul -= timedelta(hours=3)
    raise SystemExit("Aucune prévision ICON-CH1 récente")


def hauteur_de_neige(grib):
    m = eccodes.codes_new_from_message(grib)
    try:
        return eccodes.codes_get_values(m)
    finally:
        eccodes.codes_release(m)


def composer(metres, grille, valable, calcul, reglages):
    if len(metres) != int(grille["points"]):
        raise SystemExit("La grille d'ICON-CH1 a changé : refaire grille.npz")
    cm = metres[grille["index"]] * 100
    if not np.isfinite(cm).all() or cm.min() < -1 or cm.max() < 1:
        raise SystemExit("Hauteurs de neige invalides")
    cm = np.clip(np.rint(cm), 0, 65535).astype("uint16")
    h, l = cm.shape
    entete = {
        "version": 1,
        "largeur": l,
        "hauteur": h,
        "etendue": [round(float(v), 2) for v in grille["etendue"]],
        "valable": valable.strftime("%Y-%m-%dT%H:%M:%SZ"),
        "calcul": calcul.strftime("%Y-%m-%dT%H:%M:%SZ"),
        "source": "MétéoSuisse, ICON-CH1-EPS (CC BY 4.0)",
        **reglages,
    }
    corps = b"".join(
        (
            (cm >> 8).astype("uint8").tobytes(),
            (cm & 255).astype("uint8").tobytes(),
            grille["suisse"].astype("uint8").tobytes(),
        )
    )
    ligne = json.dumps(entete, ensure_ascii=False).encode() + b"\n"
    return entete, gzip.compress(ligne + corps, 9, mtime=0)


def main(dossier):
    url, calcul, valable = chercher(datetime.now(timezone.utc))
    print("Fichier :", re.sub(r"\?.*", "", url))
    entete, donnees = composer(
        hauteur_de_neige(lire_url(url)),
        np.load(ICI / "grille.npz"),
        valable,
        calcul,
        json.loads((ICI / "reglages.json").read_text()),
    )
    sortie = Path(dossier)
    sortie.mkdir(parents=True, exist_ok=True)
    (sortie / "alpes.bin.gz").write_bytes(donnees)
    print(json.dumps(entete, ensure_ascii=False), len(donnees), "octets")


if __name__ == "__main__":
    main(sys.argv[1])
