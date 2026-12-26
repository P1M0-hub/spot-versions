"""Prépare la carte quotidienne de hauteur de neige des Alpes pour Spot.

Source : modèle ICON-CH1-EPS de MétéoSuisse (données ouvertes, CC BY 4.0).
Résultat : <dossier>/alpes.bin.gz, une ligne JSON puis trois plans d'octets
(ligne par ligne, du nord au sud) :
- hauteur de neige en cm, octet de poids fort ;
- octet de poids faible ;
- 1 en Suisse et au Liechtenstein, 0 ailleurs.

La ligne JSON donne aussi, pour chaque zone de bulletin d'avalanche, la hauteur
moyenne (cm) de 1000 à 2000 m et de 2000 à 3000 m (« tranches »). Près des
stations du SLF (CC BY 4.0), elle est corrigée par leurs mesures.

En France, le modèle met souvent beaucoup trop peu de neige : la carte et les
moyennes sont recalées sur les épaisseurs des bulletins de Météo-France
(licence ouverte 2.0, lus chez Camptocamp).
"""

import gzip
import json
import math
import re
import sys
import time
import urllib.error
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path

import eccodes
import numpy as np
from scipy.ndimage import gaussian_filter

STAC = "https://data.geo.admin.ch/api/stac/v1/search"
COLLECTION = "ch.meteoschweiz.ogd-forecasting-icon-ch1"
STATIONS = "https://measurement-api.slf.ch/public/api/imis"
BULLETINS = "https://api.camptocamp.org/avalanche/days"
ICI = Path(__file__).parent

# Tranches d'altitude des moyennes par zone. Chaque pas de 250 m compte autant
# (voir zones.npz) : une zone surtout basse et une zone surtout haute restent
# comparables.
BAS, PAS = 1000, 250
TRANCHES = [(1000, 2000), (2000, 3000)]
# Moins de 12 cases (environ 12 km²) : la moyenne ne veut rien dire ; et un pas
# d'altitude compte à partir de 3 cases.
CASES_MIN, CASES_PAS = 12, 3

# Correction par les stations : portée en cases (environ 1 km) et poids du
# modèle seul, qui efface la correction loin des stations.
PORTEE = 12
POIDS_MODELE = 0.5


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
        except OSError as e:
            refuse = isinstance(e, urllib.error.HTTPError) and 400 <= e.code < 429
            if refuse or essai == 3:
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


def lire_stations(maintenant):
    """Stations du SLF au-dessus de 1800 m : (latitude, longitude, cm).

    Liste vide si le SLF ne répond pas : la carte part alors sans correction.
    """
    try:
        mesures = json.loads(lire_url(f"{STATIONS}/daily-snow?period_in_days=7"))
        stations = json.loads(lire_url(f"{STATIONS}/stations"))
        limite = (maintenant - timedelta(days=2)).strftime("%Y-%m-%dT%H:%M:%SZ")
        hauteurs = {
            m["station_code"]: m["HS"]
            for m in sorted(mesures, key=lambda m: m["measure_date"])
            if m["HS"] is not None and m["measure_date"] >= limite
        }
        return [
            (s["lat"], s["lon"], hauteurs[s["code"]])
            for s in stations
            if s["type"] == "SNOW_FLAT"
            and s["elevation"] >= 1800
            and s["code"] in hauteurs
        ]
    except (OSError, ValueError, KeyError, TypeError) as e:
        print("Stations du SLF indisponibles :", e)
        return []


def lire_bulletins(maintenant):
    """Épaisseurs des massifs français : {numéro: [(altitude, cm), ...]}.

    Moyenne des versants nord et sud ; le premier point est la limite de
    l'enneigement (0 cm), à défaut 250 m sous la première altitude. Vide
    hors saison ou si le service ne répond pas : le modèle reste tel quel.
    """
    profils = {}
    for age in range(3):
        jour = (maintenant - timedelta(days=age)).strftime("%Y-%m-%d")
        try:
            lignes = json.loads(
                lire_url(f"{BULLETINS}?date={jour}&include=snow&regions=FR")
            )["days"]
            for ligne in lignes:
                massif = int(ligne["region"][3:])
                profil = profil_du_bulletin(ligne.get("snow") or {})
                if profil and massif not in profils:
                    profils[massif] = profil
        except (OSError, ValueError, KeyError, TypeError) as e:
            print("Bulletins français indisponibles :", jour, e)
    return profils


def profil_du_bulletin(neige):
    def moyenne(d):
        v = [d[k] for k in ("north", "south") if d.get(k) is not None]
        return sum(v) / len(v) if v else None

    niveaux = sorted(
        (n["elevation"], cm)
        for n in neige.get("depth") or []
        if (cm := moyenne(n)) is not None and 0 <= cm < 1500
    )
    if len(niveaux) < 2:
        return None
    limite = moyenne(neige.get("limit") or {})
    bas = niveaux[0][0]
    if limite is None or limite >= bas:
        limite = bas - 250
    return [(limite, 0.0), *niveaux]


def ecarts_des_bulletins(cm, zones, profils):
    """Cm à ajouter au modèle : (pour les moyennes par zone, pour la carte).

    Dans chaque massif, l'écart entre bulletin et modèle à chaque altitude du
    bulletin, interpolé entre elles et constant au-dessus ; pas de neige sous
    la limite. Sur la carte, les massifs se fondent entre eux, et avec le
    modèle hors de France.
    """
    massifs, altitude = zones["massifs"], zones["altitude"].astype(float)
    net, somme = np.zeros(cm.shape), np.zeros(cm.shape)
    for numero, profil in profils.items():
        dans = massifs == numero
        points = []
        for z, epaisseur in profil:
            autour = dans & (abs(altitude - z) < 125)
            if autour.sum() >= 5:
                points.append((z, epaisseur - cm[autour].mean()))
        if not points:
            continue
        ecart = np.interp(altitude, *zip(*points))
        ecart = np.where(altitude < profil[0][0], -cm, ecart)
        net[dans] = ecart[dans]
        somme += gaussian_filter(dans.astype(float), 4, truncate=4) * ecart
    return net, somme


def moyennes_par_zone(cm, net, zones, etendue, stations, recales):
    """Hauteur moyenne (cm) de chaque zone, par tranche, corrigée."""
    facteurs = corrections(cm, zones["centres"], etendue, stations)
    # Le bulletin suffit : pas de seconde correction par les stations suisses.
    bulletin = np.array([str(i) in recales for i in zones["ids"]])
    facteurs[bulletin] = 1
    n = len(zones["ids"])
    case = zones["zone"].astype(int), zones["pas"].astype(int)
    neige = np.maximum(cm + net, 0).ravel()[zones["cases"]]
    nombre, somme = np.zeros((n, 8)), np.zeros((n, 8))
    np.add.at(nombre, case, 1)
    np.add.at(somme, case, neige)
    out = []
    for bas, haut in TRANCHES:
        pas = slice((bas - BAS) // PAS, (haut - BAS) // PAS)
        compte, vu = nombre[:, pas], nombre[:, pas] >= CASES_PAS
        moyenne = np.where(vu, somme[:, pas] / np.maximum(compte, 1), 0)
        valeur = moyenne.sum(1) / np.maximum(vu.sum(1), 1) * facteurs
        assez = (compte.sum(1) >= CASES_MIN) & vu.any(1)
        out.append(
            {
                "bas": bas,
                "haut": haut,
                "zones": {
                    str(zones["ids"][i]): round(float(valeur[i]))
                    for i in np.flatnonzero(assez)
                },
            }
        )
    return out


def corrections(cm, centres, etendue, stations):
    """Facteur de chaque zone, d'après les stations proches."""
    h, l = cm.shape
    x0, y0, x1, y1 = etendue
    xs, ys, ecarts = [], [], []
    for lat, lon, mesure in stations:
        x = (6378137 * math.radians(lon) - x0) / (x1 - x0) * l
        nord = 6378137 * math.log(math.tan(math.pi / 4 + math.radians(lat) / 2))
        y = (y1 - nord) / (y1 - y0) * h
        if not (0 <= x < l and 0 <= y < h):
            continue
        modele = float(cm[int(y), int(x)])
        if modele < 10:
            continue
        xs.append(x)
        ys.append(y)
        ecarts.append(math.log(min(3, max(1 / 3, mesure / modele))))
    xs, ys, ecarts = np.array(xs), np.array(ys), np.array(ecarts)
    out = np.ones(len(centres))
    if len(xs):
        for i, (cx, cy) in enumerate(centres):
            poids = np.exp(-((xs - cx) ** 2 + (ys - cy) ** 2) / (2 * PORTEE**2))
            out[i] = math.exp((poids * ecarts).sum() / (poids.sum() + POIDS_MODELE))
    return out


def composer(
    metres, grille, zones, stations, profils, valable, calcul, reglages
):
    if len(metres) != int(grille["points"]):
        raise SystemExit("La grille d'ICON-CH1 a changé : refaire grille.npz")
    cm = metres[grille["index"]] * 100
    if not np.isfinite(cm).all() or cm.min() < -1 or cm.max() < 1:
        raise SystemExit("Hauteurs de neige invalides")
    cm = np.maximum(cm, 0)
    net, fondu = ecarts_des_bulletins(cm, zones, profils)
    recales = {f"FR-{n:02d}" for n in profils}
    tranches = moyennes_par_zone(
        cm, net, zones, grille["etendue"], stations, recales
    )
    cm = np.clip(np.rint(cm + fondu), 0, 65535).astype("uint16")
    h, l = cm.shape
    entete = {
        "version": 1,
        "largeur": l,
        "hauteur": h,
        "etendue": [round(float(v), 2) for v in grille["etendue"]],
        "valable": valable.strftime("%Y-%m-%dT%H:%M:%SZ"),
        "calcul": calcul.strftime("%Y-%m-%dT%H:%M:%SZ"),
        "source": "MétéoSuisse, ICON-CH1-EPS (CC BY 4.0)",
        "tranches": tranches,
        "stations": len(stations),
        "bulletins": sorted(recales),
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
    maintenant = datetime.now(timezone.utc)
    url, calcul, valable = chercher(maintenant)
    print("Fichier :", re.sub(r"\?.*", "", url))
    entete, donnees = composer(
        hauteur_de_neige(lire_url(url)),
        np.load(ICI / "grille.npz"),
        np.load(ICI / "zones.npz"),
        lire_stations(maintenant),
        lire_bulletins(maintenant),
        valable,
        calcul,
        json.loads((ICI / "reglages.json").read_text()),
    )
    sortie = Path(dossier)
    sortie.mkdir(parents=True, exist_ok=True)
    (sortie / "alpes.bin.gz").write_bytes(donnees)
    for t in entete.pop("tranches"):
        v = t["zones"].values()
        print(t["bas"], "à", t["haut"], "m :", len(v), "zones,", min(v), "à", max(v), "cm")
    print(json.dumps(entete, ensure_ascii=False), len(donnees), "octets")


if __name__ == "__main__":
    main(sys.argv[1])
