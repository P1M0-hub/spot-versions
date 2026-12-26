"""Prépare la carte quotidienne de hauteur de neige des Alpes pour Spot.

Source : modèle ICON-CH1-EPS de MétéoSuisse (données ouvertes, CC BY 4.0).
Résultat : <dossier>/alpes.bin.gz, une ligne JSON puis trois plans d'octets
(ligne par ligne, du nord au sud) :
- hauteur de neige en cm, octet de poids fort ;
- octet de poids faible ;
- 1 en Suisse et au Liechtenstein, 0 ailleurs.

La ligne JSON donne aussi, pour chaque zone de bulletin d'avalanche, la hauteur
moyenne (cm) de 1000 à 2000 m et de 2000 à 3000 m (« tranches ») et l'indice de
skiabilité de 0 à 5 (« skiabilite », voir SKIABILITE). Près des stations du SLF
(CC BY 4.0), la hauteur est corrigée par leurs mesures.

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
from collections import Counter
from datetime import datetime, timedelta, timezone
from pathlib import Path

import eccodes
import numpy as np
from scipy.ndimage import gaussian_filter

STAC = "https://data.geo.admin.ch/api/stac/v1/search"
COLLECTION = "ch.meteoschweiz.ogd-forecasting-icon-ch1"
STATIONS = "https://measurement-api.slf.ch/public/api"
BULLETINS = "https://api.camptocamp.org/avalanche/days"
ICI = Path(__file__).parent

# Tranches d'altitude des moyennes par zone. Chaque pas de 250 m compte autant
# (voir zones.npz) : une zone surtout basse et une zone surtout haute restent
# comparables.
BAS, HAUT, PAS = 500, 3000, 250
TRANCHES = [(1000, 2000), (2000, 3000)]
# Moins de 12 cases (environ 12 km²) : la moyenne ne veut rien dire ; et un pas
# d'altitude compte à partir de 3 cases.
CASES_MIN, CASES_PAS = 12, 3

# Skiabilité : indice de 0 à 5 par tranche, selon le nombre de paliers (cm)
# atteints. Les paliers doublent de 1000 à 2000 m et triplent au-dessus.
SKIABILITE = [
    (500, 1000, (5, 10, 20, 30, 40)),
    (1000, 2000, (10, 20, 40, 60, 80)),
    (2000, 3000, (15, 30, 60, 90, 120)),
]

# Correction par les stations : portée en cases (environ 1 km) et en altitude
# (m), poids du modèle seul, qui efface la correction loin des stations, et cm
# ajoutés aux deux hauteurs pour que les faibles épaisseurs ne pèsent pas trop.
PORTEE, PORTEE_ALTITUDE = 12, 200
POIDS_MODELE = 0.5
MARGE = 5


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
    """Mesures du SLF : (latitude, longitude, altitude, cm).

    Stations automatiques, et relevés du matin des observateurs, qui couvrent
    les altitudes de 1000 à 2000 m. Liste vide si le SLF ne répond pas : la
    carte part alors sans correction.
    """
    limite = (maintenant - timedelta(days=2)).strftime("%Y-%m-%dT%H:%M:%SZ")
    out = []
    for reseau, mesures in (
        ("imis", "daily-snow?period_in_days=7"),
        ("study-plot", "measurements"),
    ):
        try:
            hauteurs = {
                m["station_code"]: m["HS"]
                for m in sorted(
                    json.loads(lire_url(f"{STATIONS}/{reseau}/{mesures}")),
                    key=lambda m: m["measure_date"],
                )
                if m["HS"] is not None and m["measure_date"] >= limite
            }
            out += [
                (s["lat"], s["lon"], s["elevation"], hauteurs[s["code"]])
                for s in json.loads(lire_url(f"{STATIONS}/{reseau}/stations"))
                if s.get("type", "SNOW_FLAT") == "SNOW_FLAT"
                and s["code"] in hauteurs
            ]
        except (OSError, ValueError, KeyError, TypeError) as e:
            print("Stations du SLF indisponibles :", reseau, e)
    return out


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


def neige_par_zone(cm, net, zones, etendue, stations, recales):
    """Neige corrigée (cm) de chaque zone par pas d'altitude, avec le nombre de
    cases, et les zones corrigées par des stations."""
    n, pas = len(zones["ids"]), (HAUT - BAS) // PAS
    case = zones["zone"].astype(int), zones["pas"].astype(int)
    neige = np.maximum(cm + net, 0).ravel()[zones["cases"]]
    nombre, somme = np.zeros((n, pas)), np.zeros((n, pas))
    np.add.at(nombre, case, 1)
    np.add.at(somme, case, neige)
    moyenne = somme / np.maximum(nombre, 1)

    facteurs, poids = corrections(
        cm, zones["altitude"], zones["centres"], etendue, stations
    )
    # Le bulletin suffit : pas de seconde correction par les stations suisses.
    bulletin = np.array([str(i) in recales for i in zones["ids"]])
    corrigee = np.maximum((moyenne + MARGE) * facteurs - MARGE, 0)
    moyenne = np.where(bulletin[:, None], moyenne, corrigee)
    # Mesurée : les stations comptent au moins autant que le modèle.
    proche = (poids >= POIDS_MODELE) & (nombre >= CASES_PAS)
    return moyenne, nombre, proche.any(1) & ~bulletin


def moyenne_de_tranche(moyenne, nombre, bas, haut):
    """Hauteur (cm entiers) de chaque zone, NaN sans assez de terrain."""
    pas = slice((bas - BAS) // PAS, (haut - BAS) // PAS)
    vu = nombre[:, pas] >= CASES_PAS
    valeur = np.where(vu, moyenne[:, pas], 0).sum(1) / np.maximum(vu.sum(1), 1)
    assez = (nombre[:, pas].sum(1) >= CASES_MIN) & vu.any(1)
    return np.where(assez, np.rint(valeur), np.nan)


def moyennes_par_zone(ids, moyenne, nombre):
    out = []
    for bas, haut in TRANCHES:
        valeur = moyenne_de_tranche(moyenne, nombre, bas, haut)
        out.append(
            {
                "bas": bas,
                "haut": haut,
                "zones": {
                    str(ids[i]): int(valeur[i])
                    for i in np.flatnonzero(np.isfinite(valeur))
                },
            }
        )
    return out


def skiabilite(ids, moyenne, nombre, mesurees, recales):
    """Indice de chaque zone : la moyenne des indices de ses tranches.

    Une tranche à 0 cm compte 0 ; une tranche sans terrain est ignorée. Par
    zone : indice (nul si aucune neige), origine de la hauteur, puis cm et
    indice de chaque tranche.
    """
    valeurs = [
        moyenne_de_tranche(moyenne, nombre, bas, haut) for bas, haut, _ in SKIABILITE
    ]
    zones = {}
    for i, nom in enumerate(map(str, ids)):
        cm = [int(v[i]) if np.isfinite(v[i]) else None for v in valeurs]
        indices = [
            None if c is None else sum(c >= p for p in paliers)
            for c, (_, _, paliers) in zip(cm, SKIABILITE, strict=True)
        ]
        connus = [k for k in indices if k is not None]
        if not connus:
            continue
        zones[nom] = {
            # Au plus proche ; à égalité, vers le bas.
            "indice": math.ceil(sum(connus) / len(connus) - 0.5) if any(cm) else None,
            "origine": "bulletin"
            if nom in recales
            else "stations"
            if mesurees[i]
            else "modele",
            "cm": cm,
            "indices": indices,
        }
    return {
        "tranches": [
            {"bas": bas, "haut": haut, "paliers": paliers}
            for bas, haut, paliers in SKIABILITE
        ],
        "zones": zones,
    }


def corrections(cm, altitude, centres, etendue, stations):
    """(facteur, poids des stations) par zone et par pas d'altitude."""
    h, l = cm.shape
    x0, y0, x1, y1 = etendue
    points = []
    for lat, lon, z, mesure in stations:
        x = (6378137 * math.radians(lon) - x0) / (x1 - x0) * l
        nord = 6378137 * math.log(math.tan(math.pi / 4 + math.radians(lat) / 2))
        y = (y1 - nord) / (y1 - y0) * h
        if not (0 <= x < l and 0 <= y < h):
            continue
        # Le modèle autour de la station, à la même altitude qu'elle.
        i, j = int(x), int(y)
        autour = slice(max(j - 6, 0), j + 7), slice(max(i - 6, 0), i + 7)
        pareil = abs(altitude[autour].astype(float) - z) < 150
        if pareil.sum() < 3:
            continue
        rapport = (mesure + MARGE) / (cm[autour][pareil].mean() + MARGE)
        points.append((x, y, z, math.log(min(4, max(1 / 4, rapport)))))
    pas = np.arange(BAS, HAUT, PAS) + PAS / 2
    if not points:
        vide = np.zeros((len(centres), len(pas)))
        return vide + 1, vide
    xs, ys, zs, ecarts = np.array(points).T
    loin = (xs - centres[:, :1]) ** 2 + (ys - centres[:, 1:]) ** 2
    plan = np.exp(-loin / (2 * PORTEE**2))
    haut = np.exp(-((zs[:, None] - pas) ** 2) / (2 * PORTEE_ALTITUDE**2))
    poids = plan @ haut
    return np.exp((plan * ecarts) @ haut / (poids + POIDS_MODELE)), poids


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
    ids = zones["ids"]
    moyenne, nombre, mesurees = neige_par_zone(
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
        "tranches": moyennes_par_zone(ids, moyenne, nombre),
        "skiabilite": skiabilite(ids, moyenne, nombre, mesurees, recales),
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
    ski = entete.pop("skiabilite")["zones"].values()
    for cle in ("indice", "origine"):
        print("Skiabilité,", cle, ":", dict(Counter(z[cle] for z in ski)))
    print(json.dumps(entete, ensure_ascii=False), len(donnees), "octets")


if __name__ == "__main__":
    main(sys.argv[1])
