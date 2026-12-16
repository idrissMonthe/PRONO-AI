"""Teste si un xG d'arbres améliore la perte 1N2.

Ligue et saison choisies : Bundesliga 2015/2016.
- Les tirs viennent de StatsBomb Open Data (licence non commerciale).
- Les cotes et les résultats viennent de football-data.co.uk (D1.csv).
Les deux sources couvrent les 306 matchs de la saison.

Protocole :
1. Un xG d'arbres est calculé hors échantillon : 5 plis par match.
2. Deux notes Elo suivent la saison : l'une sur les buts, l'autre sur le xG.
3. Un modèle logistique prévoit 1N2 avec les cotes du marché, puis avec ou sans
   les notes xG. La comparaison porte sur les 30 % derniers matchs.

Le script n'écrit rien en base et ne change aucun poids du modèle actif.

Usage :
    python -m scripts.test_xg_1n2 --download-only --max-matches 306
    python -m scripts.test_xg_1n2 --max-matches 306
"""
from __future__ import annotations

import argparse
import csv
import difflib
import json
import math
import os
import re
import unicodedata
import urllib.request
from pathlib import Path

import numpy as np
from sklearn.ensemble import HistGradientBoostingClassifier
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, log_loss
from sklearn.model_selection import GroupKFold

ROOT = Path(__file__).resolve().parents[1]
BASE = "https://raw.githubusercontent.com/statsbomb/open-data/master/data"
ODDS_URL = "https://www.football-data.co.uk/mmz4281/1516/E0.csv"
COMPETITION = 2
SEASON = 27

# Noms football-data.co.uk -> noms StatsBomb (Premier League 2015/2016).
ALIASES = {
    "Man United": "Manchester United",
    "Man City": "Manchester City",
    "Newcastle": "Newcastle United",
    "Tottenham": "Tottenham Hotspur",
    "West Brom": "West Bromwich Albion",
    "West Ham": "West Ham United",
    "Leicester": "Leicester City",
    "Norwich": "Norwich City",
    "Stoke": "Stoke City",
    "Swansea": "Swansea City",
}
TEAM_NAMES = (
    "Arsenal", "Aston Villa", "Bournemouth", "Chelsea", "Crystal Palace", "Everton",
    "Leicester City", "Liverpool", "Manchester City", "Manchester United", "Newcastle United",
    "Norwich City", "Southampton", "Stoke City", "Sunderland", "Swansea City",
    "Tottenham Hotspur", "Watford", "West Bromwich Albion", "West Ham United",
)
GOAL_HALF_WIDTH = 3.66
PITCH_LENGTH = 120.0
PITCH_WIDTH = 80.0

BODY_PARTS = ("Head", "Left Foot", "Right Foot", "Other")
TECHNIQUES = ("Normal", "Volley", "Half Volley", "Lob", "Backheel", "Diving Header", "Overhead Kick")
SHOT_TYPES = ("Open Play", "Free Kick", "Corner", "Penalty", "Kick Off")


def fetch(url: str, path: Path, attempts: int = 4) -> bytes:
    if path.is_file() and path.stat().st_size > 0:
        return path.read_bytes()

    last: Exception | None = None
    for attempt in range(1, attempts + 1):
        try:
            request = urllib.request.Request(url, headers={"User-Agent": "PRONO-IA/1.0"})
            with urllib.request.urlopen(request, timeout=120) as response:
                body = response.read()
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(body)
            return body
        except Exception as exception:  # réseau instable
            last = exception
            print(f"  ! {url} tentative {attempt}/{attempts} : {exception}", flush=True)

    raise RuntimeError(f"Téléchargement impossible : {url} ({last})")


def load_matches(cache: Path) -> list[dict]:
    payload = json.loads(fetch(f"{BASE}/matches/{COMPETITION}/{SEASON}.json", cache / f"matches-{COMPETITION}-{SEASON}.json"))
    payload.sort(key=lambda item: (item["match_date"], item["match_id"]))
    return payload


def download_events(matches: list[dict], cache: Path, workers: int = 8) -> None:
    from concurrent.futures import ThreadPoolExecutor

    done = 0
    tasks = [match for match in matches if not (cache / "events" / f"{match['match_id']}.json").is_file()]
    done = len(matches) - len(tasks)
    print(f"  {done} déjà en cache, {len(tasks)} à télécharger", flush=True)

    def work(match: dict) -> None:
        fetch(f"{BASE}/events/{match['match_id']}.json", cache / "events" / f"{match['match_id']}.json")

    with ThreadPoolExecutor(max_workers=workers) as pool:
        for _ in pool.map(work, tasks):
            done += 1
            if done % 20 == 0 or done == len(matches):
                print(f"  {done}/{len(matches)} matchs", flush=True)


def normalise(name: str) -> str:
    text = unicodedata.normalize("NFKD", name).encode("ascii", "ignore").decode()
    text = text.lower().replace("'", " ")
    tokens = [token for token in re.split(r"[^a-z0-9]+", text) if token]
    noise = {"fc", "sv", "vfl", "vfb", "tsg", "fsv", "sc", "1899", "04", "05", "98", "96", "1", "borussia"}
    kept = [token for token in tokens if token not in noise]
    return " ".join(kept) or text


def align_teams(statsbomb: set[str], football_data: set[str]) -> dict[str, str]:
    mapping: dict[str, str] = {}
    for name in statsbomb:
        if name in football_data:
            mapping[name] = name
            continue
        if name in ALIASES.values():
            mapping[name] = next(key for key, value in ALIASES.items() if value == name)
            continue
        key = normalise(name)
        best = max(football_data, key=lambda candidate: difflib.SequenceMatcher(None, key, normalise(candidate)).ratio())
        mapping[name] = best
    return mapping


def inside_cone(point: tuple[float, float], apex: tuple[float, float]) -> bool:
    if point[0] < apex[0]:
        return False

    def cross(o: tuple[float, float], a: tuple[float, float], b: tuple[float, float]) -> float:
        return (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0])

    low = (PITCH_LENGTH, PITCH_WIDTH / 2 - GOAL_HALF_WIDTH)
    high = (PITCH_LENGTH, PITCH_WIDTH / 2 + GOAL_HALF_WIDTH)
    edges = (cross(apex, low, point), cross(low, high, point), cross(high, apex, point))
    return not (any(edge < 0 for edge in edges) and any(edge > 0 for edge in edges))


def shot_features(shot: dict) -> list[float] | None:
    location = shot.get("location")
    if not isinstance(location, list) or len(location) < 2:
        return None

    x, y = float(location[0]), float(location[1])
    dx = max(0.01, PITCH_LENGTH - x)
    dy = abs(PITCH_WIDTH / 2 - y)
    distance = math.hypot(dx, dy)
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

    frame = payload.get("freeze_frame") or []
    defenders = [item for item in frame if not item.get("teammate")]
    in_cone = 0
    nearest = 30.0
    for item in defenders:
        point = item.get("location") or []
        if len(point) < 2:
            continue
        px, py = float(point[0]), float(point[1])
        nearest = min(nearest, math.hypot(px - x, py - y))
        if inside_cone((px, py), (x, y)):
            in_cone += 1
    goalkeeper = max(defenders, key=lambda item: (item.get("location") or [0])[0], default={})
    gk = goalkeeper.get("location") or [114.0, 40.0]

    features.extend([
        float(len(defenders)),
        float(in_cone),
        nearest,
        math.hypot(PITCH_LENGTH - float(gk[0]), PITCH_WIDTH / 2 - float(gk[1])),
        abs(float(gk[1]) - PITCH_WIDTH / 2),
        float(gk[0]),
    ])
    return features


def build_shots(matches: list[dict], cache: Path) -> list[dict]:
    shots: list[dict] = []
    for match in matches:
        events = json.loads((cache / "events" / f"{match['match_id']}.json").read_text(encoding="utf-8"))
        home_id = match["home_team"]["home_team_id"]
        for event in events:
            if event.get("type", {}).get("name") != "Shot":
                continue
            features = shot_features(event)
            payload = event.get("shot", {})
            if features is None or payload.get("statsbomb_xg") is None:
                continue
            shots.append({
                "match_id": match["match_id"],
                "team_id": event.get("team", {}).get("id"),
                "is_home": event.get("team", {}).get("id") == home_id,
                "features": features,
                "goal": 1 if payload.get("outcome", {}).get("name") == "Goal" else 0,
                "on_target": payload.get("outcome", {}).get("name") in {"Goal", "Saved", "Saved to Post"},
            })
    return shots


def out_of_fold_xg(shots: list[dict]) -> np.ndarray:
    x = np.array([shot["features"] for shot in shots], dtype=float)
    y = np.array([shot["goal"] for shot in shots], dtype=int)
    groups = np.array([shot["match_id"] for shot in shots])
    prediction = np.zeros(len(shots))
    folds = GroupKFold(n_splits=5)

    for train_index, test_index in folds.split(x, y, groups):
        model = HistGradientBoostingClassifier(
            max_depth=3,
            learning_rate=0.05,
            max_iter=150,
            min_samples_leaf=25,
            l2_regularization=1.0,
            early_stopping=False,
            random_state=42,
        )
        model.fit(x[train_index], y[train_index])
        prediction[test_index] = model.predict_proba(x[test_index])[:, 1]

    return prediction


def load_odds(path: Path) -> list[dict]:
    rows: list[dict] = []
    with path.open(encoding="utf-8-sig", newline="") as handle:
        for row in csv.DictReader(handle):
            if not row.get("HomeTeam"):
                continue
            home_odds = row.get("PSH") or row.get("B365H")
            draw_odds = row.get("PSD") or row.get("B365D")
            away_odds = row.get("PSA") or row.get("B365A")
            if not (home_odds and draw_odds and away_odds):
                continue
            rows.append({
                "date": row["Date"],
                "home": row["HomeTeam"],
                "away": row["AwayTeam"],
                "home_goals": int(row["FTHG"]),
                "away_goals": int(row["FTAG"]),
                "odds": [float(home_odds), float(draw_odds), float(away_odds)],
            })
    return rows


def market_probabilities(odds: list[float]) -> list[float]:
    inverse = [1.0 / value for value in odds]
    total = sum(inverse)
    return [value / total for value in inverse]


def elo_sequence(results: list[dict], key: str, k: float = 20.0, home_advantage: float = 60.0) -> list[float]:
    ratings: dict[str, float] = {}
    differences: list[float] = []

    for row in results:
        home = row["home"]
        away = row["away"]
        home_rating = ratings.get(home, 1500.0)
        away_rating = ratings.get(away, 1500.0)
        expected = 1.0 / (1.0 + 10 ** (-((home_rating + home_advantage) - away_rating) / 400.0))
        differences.append((home_rating + home_advantage) - away_rating)

        if key == "goals":
            score = 1.0 if row["home_goals"] > row["away_goals"] else (0.5 if row["home_goals"] == row["away_goals"] else 0.0)
        else:
            score = 1.0 / (1.0 + math.exp(-(row["home_xg"] - row["away_xg"])))

        delta = k * (score - expected)
        ratings[home] = home_rating + delta
        ratings[away] = away_rating - delta

    return differences


def evaluate(probabilities: np.ndarray, labels: np.ndarray) -> dict:
    clipped = np.clip(probabilities, 1e-9, 1.0)
    clipped /= clipped.sum(axis=1, keepdims=True)
    predicted = clipped.argmax(axis=1)
    return {
        "matches": int(labels.size),
        "log_loss": round(float(log_loss(labels, clipped, labels=[0, 1, 2])), 5),
        "accuracy": round(float(accuracy_score(labels, predicted)), 4),
        "brier": round(float(np.mean(np.sum((clipped - np.eye(3)[labels]) ** 2, axis=1))), 5),
    }


def clear_cache(cache: Path) -> None:
    """Supprime les fichiers StatsBomb téléchargés. Garde le rapport et les cotes."""
    removed = 0
    freed = 0
    for path in list(cache.glob("events/*.json")) + list(cache.glob("matches-*.json")):
        freed += path.stat().st_size
        path.unlink()
        removed += 1

    if (cache / "events").is_dir() and not any((cache / "events").iterdir()):
        (cache / "events").rmdir()

    print(f"Cache StatsBomb supprimé : {removed} fichiers, {freed / 1024 / 1024:.0f} Mo libérés.", flush=True)


def describe_cache(cache: Path) -> str:
    files = list(cache.glob("**/*"))
    total = sum(path.stat().st_size for path in files if path.is_file())
    names = sorted(path.name for path in files if path.is_file())
    return f"Reste dans {cache} : {len(names)} fichiers, {total / 1024 / 1024:.1f} Mo ({', '.join(names[:6]) or 'vide'})"


def main() -> None:
    parser = argparse.ArgumentParser(description="Teste l'apport du xG d'arbres à la perte 1N2.")
    parser.add_argument("--max-matches", type=int, default=306)
    parser.add_argument("--download-only", action="store_true")
    parser.add_argument("--clear-cache", action="store_true", help="Supprime le cache StatsBomb après la mesure.")
    parser.add_argument("--cache", type=Path, default=ROOT / "data" / "statsbomb-open")
    parser.add_argument("--odds", type=Path, default=ROOT / "data" / "statsbomb-open" / "E0-1516.csv")
    parser.add_argument("--output", type=Path, default=ROOT / "data" / "xg-1n2-test.json")
    args = parser.parse_args()

    cache: Path = args.cache
    matches = load_matches(cache)[: args.max_matches]
    download_events(matches, cache)
    fetch(ODDS_URL, args.odds)

    if args.download_only:
        print(f"Téléchargement terminé : {len(matches)} matchs.")
        print("Cache gardé : --clear-cache demande une mesure complète.")
        return

    shots = build_shots(matches, cache)
    print(f"Tirs : {len(shots)}", flush=True)
    shots_xg = out_of_fold_xg(shots)

    xg_by_match: dict[int, dict[str, float]] = {}
    for shot, value in zip(shots, shots_xg):
        bucket = xg_by_match.setdefault(shot["match_id"], {"home": 0.0, "away": 0.0})
        bucket["home" if shot["is_home"] else "away"] += float(value)

    statsbomb_teams = {match[side]["home_team_name"] if side == "home_team" else match[side]["away_team_name"] for match in matches for side in ("home_team", "away_team")}
    odds_rows = load_odds(args.odds)
    football_teams = {row["home"] for row in odds_rows} | {row["away"] for row in odds_rows}
    mapping = align_teams(statsbomb_teams, football_teams)

    results = []
    for match in matches:
        match_id = match["match_id"]
        if match_id not in xg_by_match:
            continue
        home = mapping[match["home_team"]["home_team_name"]]
        away = mapping[match["away_team"]["away_team_name"]]
        row = next((item for item in odds_rows if item["home"] == home and item["away"] == away), None)
        if row is None:
            continue
        results.append({
            "date": match["match_date"],
            "home": home,
            "away": away,
            "home_goals": row["home_goals"],
            "away_goals": row["away_goals"],
            "odds": row["odds"],
            "home_xg": xg_by_match[match_id]["home"],
            "away_xg": xg_by_match[match_id]["away"],
        })

    if len(results) < 100:
        raise SystemExit(f"Trop peu de matchs appariés : {len(results)}.")

    elo_goals = elo_sequence(results, "goals")
    elo_xg = elo_sequence(results, "xg")

    base = np.array([market_probabilities(row["odds"]) for row in results])
    labels = np.array([0 if row["home_goals"] > row["away_goals"] else (1 if row["home_goals"] == row["away_goals"] else 2) for row in results])

    market_logits = np.log(np.clip(base, 1e-9, 1.0))
    elo_feature = np.array(elo_goals, dtype=float).reshape(-1, 1) / 400.0
    xg_feature = np.array(elo_xg, dtype=float).reshape(-1, 1) / 400.0

    split = int(len(results) * 0.7)
    train = slice(0, split)
    test = slice(split, len(results))

    def fit(features: np.ndarray) -> tuple[np.ndarray, np.ndarray]:
        model = LogisticRegression(max_iter=3000)
        model.fit(features[train], labels[train])
        return model.predict_proba(features[test]), model.coef_

    market_only, _ = fit(market_logits)
    elo_only, _ = fit(elo_feature)
    elo_and_xg, _ = fit(np.hstack([elo_feature, xg_feature]))
    market_elo, _ = fit(np.hstack([market_logits, elo_feature]))
    market_xg, _ = fit(np.hstack([market_logits, xg_feature]))
    market_both, coefficients = fit(np.hstack([market_logits, elo_feature, xg_feature]))

    def bootstrap(left: np.ndarray, right: np.ndarray) -> list[float]:
        generator = np.random.default_rng(42)
        differences = []
        for _ in range(2000):
            indices = generator.integers(0, labels[test].size, labels[test].size)

            def loss(probabilities: np.ndarray) -> float:
                clipped = np.clip(probabilities[indices], 1e-9, 1.0)
                clipped = clipped / clipped.sum(axis=1, keepdims=True)
                return float(log_loss(labels[test][indices], clipped, labels=[0, 1, 2]))

            differences.append(loss(right) - loss(left))
        low, high = np.percentile(differences, [2.5, 97.5])
        return [round(float(low), 5), round(float(high), 5)]

    report = {
        "competition": "Premier League 2015/2016",
        "matches": len(results),
        "train_matches": split,
        "test_matches": len(results) - split,
        "shots": len(shots),
        "xg_method": "HistGradientBoosting, 5 plis par match (hors échantillon)",
        "market": evaluate(market_only, labels[test]),
        "market_plus_elo": evaluate(market_elo, labels[test]),
        "market_plus_xg": evaluate(market_xg, labels[test]),
        "market_plus_elo_plus_xg": evaluate(market_both, labels[test]),
        "elo_only": evaluate(elo_only, labels[test]),
        "elo_plus_xg": evaluate(elo_and_xg, labels[test]),
        "delta_log_loss_xg_vs_market": round(float(evaluate(market_xg, labels[test])["log_loss"] - evaluate(market_only, labels[test])["log_loss"]), 5),
        "delta_log_loss_xg_vs_market_ci95": bootstrap(market_only, market_xg),
        "delta_log_loss_xg_on_top_of_elo": round(float(evaluate(market_both, labels[test])["log_loss"] - evaluate(market_elo, labels[test])["log_loss"]), 5),
        "delta_log_loss_xg_on_top_of_elo_ci95": bootstrap(market_elo, market_both),
        "delta_log_loss_xg_without_market": round(float(evaluate(elo_and_xg, labels[test])["log_loss"] - evaluate(elo_only, labels[test])["log_loss"]), 5),
        "delta_log_loss_xg_without_market_ci95": bootstrap(elo_only, elo_and_xg),
        "xg_elo_coefficients": [round(float(value), 4) for value in coefficients[:, -1]],
        "xg_shot_log_loss": round(float(log_loss([shot["goal"] for shot in shots], np.clip(shots_xg, 1e-9, 1 - 1e-9), labels=[0, 1])), 5),
        "note": "Le xG est calculé hors échantillon par 5 plis. Aucun poids du modèle actif n'est modifié.",
    }

    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print(json.dumps(report, ensure_ascii=False, indent=2))

    if args.clear_cache:
        clear_cache(args.cache)

    print(describe_cache(args.cache), flush=True)


if __name__ == "__main__":
    main()
