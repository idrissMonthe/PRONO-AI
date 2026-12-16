"""Compare un modèle xG simple aux xG StatsBomb sur les mêmes tirs.

Pourquoi ce script existe : `soccer_xg` (PyPI 0.0.1, 2020) impose
`numpy<2`, `pandas<2`, `scikit-learn<0.23`, `xgboost<2` et son dépôt GitHub
a disparu (404). Il ne peut pas cohabiter avec la pile de ce service
(numpy>=2, pandas>=2.2, scikit-learn>=1.7) sans la casser. Ce script mesure
donc la même question avec les outils déjà installés : un modèle logistique
à partir des coordonnées et du type de tir, comparé aux xG fournis par
StatsBomb pour les mêmes tirs.

Il ne touche pas au modèle 1N2. Un xG ne prouve rien sur les probabilités
1N2 tant qu'on ne mesure pas la perte logarithmique sur des matchs cotés.

Source des données : StatsBomb Open Data (licence non commerciale).
https://github.com/statsbomb/open-data
"""
from __future__ import annotations

import argparse
import json
import math
import time
import urllib.error
import urllib.request
from pathlib import Path

import numpy as np
from sklearn.ensemble import HistGradientBoostingClassifier
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import brier_score_loss, log_loss
from sklearn.pipeline import make_pipeline
from sklearn.preprocessing import StandardScaler

ROOT = Path(__file__).resolve().parents[1]
BASE = "https://raw.githubusercontent.com/statsbomb/open-data/master/data"
GOAL_HALF_WIDTH = 3.66  # mètres
PITCH_LENGTH = 120.0
PITCH_WIDTH = 80.0

BODY_PARTS = ("Head", "Left Foot", "Right Foot", "Other")
TECHNIQUES = ("Normal", "Volley", "Half Volley", "Lob", "Backheel", "Diving Header", "Overhead Kick")
SHOT_TYPES = ("Open Play", "Free Kick", "Corner", "Penalty", "Kick Off")


def fetch_json(url: str, cache: Path, attempts: int = 3) -> object:
    if cache.is_file():
        return json.loads(cache.read_text(encoding="utf-8"))

    last_error: Exception | None = None
    for attempt in range(1, attempts + 1):
        try:
            request = urllib.request.Request(url, headers={"User-Agent": "PRONO-IA/1.0"})
            with urllib.request.urlopen(request, timeout=90) as response:
                payload = json.loads(response.read().decode("utf-8"))
            cache.parent.mkdir(parents=True, exist_ok=True)
            cache.write_text(json.dumps(payload), encoding="utf-8")
            return payload
        except Exception as exception:  # réseau instable, DNS, 5xx
            last_error = exception
            print(f"  ! {url} (tentative {attempt}/{attempts}) : {exception}", flush=True)
            time.sleep(2 * attempt)

    raise RuntimeError(f"Téléchargement impossible : {url} ({last_error})")


def _cross(origin: tuple[float, float], a: tuple[float, float], b: tuple[float, float]) -> float:
    return (a[0] - origin[0]) * (b[1] - origin[1]) - (a[1] - origin[1]) * (b[0] - origin[0])


def inside_cone(point: tuple[float, float], apex: tuple[float, float]) -> bool:
    """Vrai si le point est dans le triangle formé par le tir et les deux poteaux."""
    if point[0] < apex[0]:
        return False

    post_low = (PITCH_LENGTH, PITCH_WIDTH / 2 - GOAL_HALF_WIDTH)
    post_high = (PITCH_LENGTH, PITCH_WIDTH / 2 + GOAL_HALF_WIDTH)
    edges = (
        _cross(apex, post_low, point),
        _cross(post_low, post_high, point),
        _cross(post_high, apex, point),
    )

    return not (any(edge < 0 for edge in edges) and any(edge > 0 for edge in edges))


def freeze_features(shot: dict) -> list[float]:
    """Contexte défensif : gardien et défenseurs au moment du tir."""
    location = shot.get("location") or [90.0, 40.0]
    apex = (float(location[0]), float(location[1]))
    frame = (shot.get("shot") or {}).get("freeze_frame") or []

    defenders = [item for item in frame if not item.get("teammate")]
    total = float(len(defenders))
    in_cone = 0
    nearest = 30.0
    for item in defenders:
        point = item.get("location") or []
        if len(point) < 2:
            continue
        px, py = float(point[0]), float(point[1])
        nearest = min(nearest, math.hypot(px - apex[0], py - apex[1]))
        if inside_cone((px, py), apex):
            in_cone += 1

    # Le gardien est le défenseur le plus proche de son propre but.
    goalkeeper = max(defenders, key=lambda item: (item.get("location") or [0])[0], default={})
    gk = goalkeeper.get("location") or [114.0, 40.0]
    gk_x, gk_y = float(gk[0]), float(gk[1])

    return [
        total,
        float(in_cone),
        nearest,
        math.hypot(PITCH_LENGTH - gk_x, PITCH_WIDTH / 2 - gk_y),
        abs(gk_y - PITCH_WIDTH / 2),
        gk_x,
    ]


def shot_features(shot: dict) -> list[float] | None:
    location = shot.get("location")
    if not isinstance(location, list) or len(location) < 2:
        return None

    x, y = float(location[0]), float(location[1])
    dx = max(0.01, PITCH_LENGTH - x)
    dy = abs(PITCH_WIDTH / 2 - y)
    distance = math.hypot(dx, dy)
    # Angle sous lequel le but est vu depuis le point de tir.
    angle = math.atan2(GOAL_HALF_WIDTH * dx, max(0.01, dx * dx + dy * dy - GOAL_HALF_WIDTH**2))

    payload = shot.get("shot", {})
    body = str(payload.get("body_part", {}).get("name", "Other"))
    technique = str(payload.get("technique", {}).get("name", "Normal"))
    shot_type = str(payload.get("type", {}).get("name", "Open Play"))

    features = [distance, angle, 1.0 / max(1.0, distance)]
    features.extend(1.0 if body == value else 0.0 for value in BODY_PARTS)
    features.extend(1.0 if technique == value else 0.0 for value in TECHNIQUES)
    features.extend(1.0 if shot_type == value else 0.0 for value in SHOT_TYPES)
    features.append(1.0 if payload.get("first_time") else 0.0)
    features.append(1.0 if shot.get("under_pressure") else 0.0)
    features.extend(freeze_features(shot))
    return features


def collect(competition: int, season: int, max_matches: int, cache_root: Path) -> list[dict]:
    matches = fetch_json(
        f"{BASE}/matches/{competition}/{season}.json",
        cache_root / "matches" / f"{competition}-{season}.json",
    )
    assert isinstance(matches, list)
    matches.sort(key=lambda item: (item.get("match_date", ""), item["match_id"]))
    selected = matches[-max_matches:]

    rows: list[dict] = []
    for index, match in enumerate(selected, start=1):
        events = fetch_json(
            f"{BASE}/events/{match['match_id']}.json",
            cache_root / "events" / f"{match['match_id']}.json",
        )
        assert isinstance(events, list)
        shots = [event for event in events if event.get("type", {}).get("name") == "Shot"]
        kept = 0
        for shot in shots:
            features = shot_features(shot)
            payload = shot.get("shot", {})
            reference = payload.get("statsbomb_xg")
            if features is None or reference is None:
                continue
            rows.append({
                "match_id": match["match_id"],
                "date": match.get("match_date", ""),
                "features": features,
                "reference": float(reference),
                "goal": 1 if payload.get("outcome", {}).get("name") == "Goal" else 0,
            })
            kept += 1
        print(f"[{index}/{len(selected)}] {match.get('match_date')} : {kept} tirs", flush=True)

    return rows


def metrics(predictions: np.ndarray, goals: np.ndarray) -> dict:
    clipped = np.clip(predictions, 1e-6, 1 - 1e-6)
    return {
        "shots": int(goals.size),
        "goals": int(goals.sum()),
        "log_loss": round(float(log_loss(goals, clipped)), 5),
        "brier": round(float(brier_score_loss(goals, clipped)), 5),
        "mean_xg": round(float(clipped.mean()), 5),
    }


def main() -> None:
    parser = argparse.ArgumentParser(description="Compare un xG logistique aux xG StatsBomb.")
    parser.add_argument("--competition", type=int, default=9, help="ID StatsBomb (9 = Bundesliga)")
    parser.add_argument("--season", type=int, default=27, help="ID StatsBomb (27 = 2015/2016)")
    parser.add_argument("--max-matches", type=int, default=16)
    parser.add_argument("--output", type=Path, default=ROOT / "data" / "xg-comparison.json")
    parser.add_argument("--cache", type=Path, default=ROOT / "data" / "statsbomb-open")
    args = parser.parse_args()

    rows = collect(args.competition, args.season, args.max_matches, args.cache)
    if len(rows) < 100:
        raise SystemExit(f"Trop peu de tirs ({len(rows)}) : augmente --max-matches.")

    dates = sorted({row["date"] for row in rows})
    cutoff = dates[max(1, int(len(dates) * 0.7) - 1)]
    train = [row for row in rows if row["date"] <= cutoff]
    test = [row for row in rows if row["date"] > cutoff]
    if not test:
        raise SystemExit("Pas de tirs de test : élargis la fenêtre.")

    x_train = np.array([row["features"] for row in train], dtype=float)
    y_train = np.array([row["goal"] for row in train], dtype=int)
    x_test = np.array([row["features"] for row in test], dtype=float)
    y_test = np.array([row["goal"] for row in test], dtype=int)

    model = make_pipeline(
        StandardScaler(),
        LogisticRegression(C=0.5, max_iter=2000),
    )
    model.fit(x_train, y_train)
    prediction = model.predict_proba(x_test)[:, 1]

    # Arbres de gradient : le modèle récent qui remplace soccer_xg.
    # 402 tirs d'entraînement : profondeur faible et feuilles larges pour éviter le sur-apprentissage.
    gbm = HistGradientBoostingClassifier(
        max_depth=3,
        learning_rate=0.05,
        max_iter=150,
        min_samples_leaf=25,
        l2_regularization=1.0,
        early_stopping=False,
        random_state=42,
    )
    gbm.fit(x_train, y_train)
    gbm_prediction = gbm.predict_proba(x_test)[:, 1]

    reference = np.array([row["reference"] for row in test], dtype=float)
    baseline = np.full(y_test.shape, y_train.mean())

    result = {
        "source": "StatsBomb Open Data (non commercial)",
        "competition_id": args.competition,
        "season_id": args.season,
        "matches": len({row["match_id"] for row in rows}),
        "train_shots": len(train),
        "test_shots": len(test),
        "cutoff": cutoff,
        "logistic_model": metrics(prediction, y_test),
        "gradient_boosting_model": metrics(gbm_prediction, y_test),
        "statsbomb_xg": metrics(reference, y_test),
        "constant_baseline": metrics(baseline, y_test),
        "note": "Mesure la qualité du xG, pas la perte 1N2. Aucun poids du modèle n'est modifié.",
    }

    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    print()
    print(f"{'Source':<20}{'Log loss':>10}{'Brier':>9}{'xG moyen':>10}")
    for name, key in (("Logistique", "logistic_model"), ("Arbres", "gradient_boosting_model"), ("StatsBomb", "statsbomb_xg"), ("Constante", "constant_baseline")):
        values = result[key]
        print(f"{name:<20}{values['log_loss']:>10.4f}{values['brier']:>9.4f}{values['mean_xg']:>10.3f}")
    print()
    print(f"Tirs : {len(train)} entraînement, {len(test)} test ({int(y_test.sum())} buts).")
    print(f"Rapport : {args.output}")


if __name__ == "__main__":
    main()
