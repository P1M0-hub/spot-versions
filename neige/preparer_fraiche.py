"""Prépare la carte quotidienne de neige fraîche des Alpes pour Spot.

Source : modèles ICON-CH1-EPS et ICON-CH2-EPS de MétéoSuisse (CC BY 4.0).
Résultat : <dossier>/fraiche.bin.gz, une ligne JSON puis un plan d'octets par
jour (ligne par ligne, du nord au sud) : neige tombée ce jour-là en cm, 255 au
plus. Jours de minuit à minuit, heure suisse.

- aujourd'hui : CH1. MétéoSuisse ne garde que 24 h de calculs : les premières
  heures viennent du dernier calcul de la veille, le reste du plus récent ;
- 4 jours suivants : CH2 ;
- 2 jours passés : repris du fichier de la veille, donc la prévision du matin
  gardée, pas une mesure.
"""

import gzip
import json
import sys
import urllib.error
from datetime import datetime, time, timedelta, timezone
from pathlib import Path
from zoneinfo import ZoneInfo

import numpy as np
from preparer import ICI, STAC, hauteur_de_neige, lire_url

PRECEDENT = "https://raw.githubusercontent.com/P1M0-hub/spot-versions/neige/fraiche.bin.gz"
SUISSE = ZoneInfo("Europe/Zurich")
PASSES, SUIVANTS = 2, 4
# MétéoSuisse donne des mm d'eau. Règle courante : 1 cm de neige par mm ; la
# neige froide et légère en donne davantage.
CM_PAR_MM = 1.0


class Modele:
    def __init__(self, nom, pas, portee, grille):
        self.collection = f"ch.meteoschweiz.ogd-forecasting-icon-{nom}"
        self.pas, self.portee = pas, portee
        self.index, self.points = grille["index"], int(grille["points"])
        self._lus = {}

    def _lien(self, calcul, heures):
        reponse = json.loads(
            lire_url(
                STAC,
                {
                    "collections": [self.collection],
                    "forecast:reference_datetime": f"{calcul:%Y-%m-%dT%H:%M:%SZ}",
                    "forecast:variable": "SNOW_GSP",
                    "forecast:perturbed": False,
                    "forecast:horizon": f"P{heures // 24}DT{heures % 24:02d}H00M00S",
                    "limit": 1,
                },
            )
        )
        if not reponse["features"]:
            return None
        return next(iter(reponse["features"][0]["assets"].values()))["href"]

    def dernier(self, avant, jusque):
        """Calcul le plus récent lancé avant [avant] et qui va à [jusque]."""
        calcul = avant.replace(minute=0, second=0, microsecond=0)
        calcul -= timedelta(hours=calcul.hour % self.pas)
        for _ in range(24 // self.pas + 1):
            heures = int((jusque - calcul).total_seconds() // 3600)
            if heures <= self.portee and self._lien(calcul, heures):
                return calcul
            calcul -= timedelta(hours=self.pas)
        return None

    def cumul(self, calcul, instant):
        """Neige tombée (mm d'eau) du lancement du calcul à [instant]."""
        heures = int((instant - calcul).total_seconds() // 3600)
        if heures == 0:
            return np.zeros(self.index.shape)
        cle = (calcul, heures)
        if cle not in self._lus:
            lien = self._lien(calcul, heures)
            if not lien:
                raise SystemExit(f"Prévision absente : {calcul} + {heures} h")
            mm = hauteur_de_neige(lire_url(lien))
            if len(mm) != self.points:
                raise SystemExit("La grille de MétéoSuisse a changé")
            if not np.isfinite(mm).all() or mm.min() < -1 or mm.max() > 1000:
                raise SystemExit("Neige fraîche invalide")
            self._lus[cle] = mm[self.index]
        return self._lus[cle]

    def chute(self, calcul, debut, fin):
        return self.cumul(calcul, fin) - self.cumul(calcul, debut)


def bornes(jour):
    """Minuit à minuit, heure suisse, en UTC."""
    return tuple(
        datetime.combine(j, time(), SUISSE).astimezone(timezone.utc)
        for j in (jour, jour + timedelta(days=1))
    )


def aujourdhui(ch1, jour, maintenant):
    debut, fin = bornes(jour)
    recent = ch1.dernier(maintenant, fin)
    veille = ch1.dernier(debut, min(fin, recent) if recent else fin)
    if recent is None or recent <= debut:
        if veille is None:
            raise SystemExit("Aucune prévision ICON-CH1 pour aujourd'hui")
        return ch1.chute(veille, debut, fin)
    reste = ch1.cumul(recent, fin)
    if veille is None:
        print("Premières heures du jour absentes")
        return reste
    return ch1.chute(veille, debut, recent) + reste


def relire(donnees, taille):
    """Jours d'un fichier déjà publié : {date: plan d'octets}."""
    entete, corps = gzip.decompress(donnees).split(b"\n", 1)
    entete = json.loads(entete)
    h, l = taille
    if entete["version"] != 1 or (entete["hauteur"], entete["largeur"]) != taille:
        return {}
    n = h * l
    return {
        j: np.frombuffer(corps[k * n : (k + 1) * n], "uint8").reshape(h, l)
        for k, j in enumerate(entete["jours"])
    }


def fichier_precedent(taille):
    try:
        return relire(lire_url(PRECEDENT), taille)
    except urllib.error.HTTPError as e:
        # Premier jour : rien n'est encore publié.
        if e.code != 404:
            raise
        return {}


def composer(plans, etendue, calcul):
    h, l = next(iter(plans.values())).shape
    entete = {
        "version": 1,
        "largeur": l,
        "hauteur": h,
        "etendue": [round(float(v), 2) for v in etendue],
        "jours": sorted(plans),
        "calcul": f"{calcul:%Y-%m-%dT%H:%M:%SZ}",
        "source": "MétéoSuisse, ICON-CH1-EPS et ICON-CH2-EPS (CC BY 4.0)",
    }
    corps = b"".join(plans[j].astype("uint8").tobytes() for j in sorted(plans))
    ligne = json.dumps(entete, ensure_ascii=False).encode() + b"\n"
    return entete, gzip.compress(ligne + corps, 9, mtime=0)


def main(dossier):
    maintenant = datetime.now(timezone.utc)
    jour = maintenant.astimezone(SUISSE).date()
    grille = np.load(ICI / "grille.npz")
    ch1 = Modele("ch1", 3, 33, grille)
    ch2 = Modele("ch2", 6, 120, np.load(ICI / "grille_ch2.npz"))

    mm = {jour: aujourdhui(ch1, jour, maintenant)}
    calcul = None
    # Le tout dernier calcul peut ne pas aller au bout du dernier jour.
    for nombre in range(SUIVANTS, 0, -1):
        calcul = ch2.dernier(maintenant, bornes(jour + timedelta(days=nombre))[1])
        if calcul:
            break
    if not calcul:
        raise SystemExit("Aucune prévision ICON-CH2 récente")
    for n in range(1, nombre + 1):
        j = jour + timedelta(days=n)
        mm[j] = ch2.chute(calcul, *bornes(j))

    anciens = fichier_precedent(grille["index"].shape)
    plans = {
        j: anciens[j]
        for n in range(1, PASSES + 1)
        if (j := str(jour - timedelta(days=n))) in anciens
    }
    for j, v in mm.items():
        plans[str(j)] = np.clip(np.rint(v * CM_PAR_MM), 0, 255).astype("uint8")
    entete, donnees = composer(plans, grille["etendue"], calcul)
    sortie = Path(dossier)
    sortie.mkdir(parents=True, exist_ok=True)
    (sortie / "fraiche.bin.gz").write_bytes(donnees)
    print({j: int(p.max()) for j, p in plans.items()}, "cm au plus")
    print(json.dumps(entete, ensure_ascii=False), len(donnees), "octets")


if __name__ == "__main__":
    main(sys.argv[1])
