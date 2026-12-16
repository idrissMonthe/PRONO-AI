"""Construit un jeu de données 1N2 pour le backtest du projet.

Source : StatsBomb Open Data (tirs) + football-data.co.uk (cotes, résultats).
Le xG vient du modèle d'arbres, calculé hors échantillon par 5 plis de matchs.

Sortie : un JSON lisible par `scripts.backtest_walkforward`.
"""
from __future__ import annotations

import argparse
import json
from pathlib import Path

from scripts.test_xg_1n2 import (
    align_teams,
    build_shots,
    load_matches,
    load_odds,
    market_probabilities,
    out_of_fold_xg,
)

ROOT = Path(__file__).resolve().parents[1]
ON_TARGET = {"Goal", "Saved", "Saved to Post"}


def main() -> None:
    parser = argparse.ArgumentParser(description="Construit le jeu de données 1N2 de la Premier League 2015/2016.")
    parser.add_argument("--max-matches", type=int, default=380)
    parser.add_argument("--output", type=Path, default=ROOT / "data" / "pl-1516-dataset.json")
    parser.add_argument("--cache", type=Path, default=ROOT / "data" / "statsbomb-open")
    parser.add_argument("--odds", type=Path, default=ROOT / "data" / "statsbomb-open" / "E0-1516.csv")
    args = parser.parse_args()

    matches = load_matches(args.cache)[: args.max_matches]
    shots = build_shots(matches, args.cache)
    print(f"Tirs : {len(shots)}", flush=True)
    shots_xg = out_of_fold_xg(shots)

    per_match: dict[int, dict[str, dict[str, float]]] = {}
    for shot, value in zip(shots, shots_xg):
        side = "home" if shot["is_home"] else "away"
        bucket = per_match.setdefault(shot["match_id"], {"home": {}, "away": {}})[side]
        bucket["xg"] = bucket.get("xg", 0.0) + float(value)
        bucket["shots"] = bucket.get("shots", 0.0) + 1.0
        bucket["sot"] = bucket.get("sot", 0.0) + (1.0 if shot.get("on_target") else 0.0)

    teams = {match["home_team"]["home_team_name"] for match in matches}
    teams |= {match["away_team"]["away_team_name"] for match in matches}
    odds_rows = load_odds(args.odds)
    mapping = align_teams(teams, {row["home"] for row in odds_rows} | {row["away"] for row in odds_rows})

    rows = []
    for match in matches:
        match_id = match["match_id"]
        stats = per_match.get(match_id)
        if not stats:
            continue
        home = mapping[match["home_team"]["home_team_name"]]
        away = mapping[match["away_team"]["away_team_name"]]
        odds = next((row for row in odds_rows if row["home"] == home and row["away"] == away), None)
        if odds is None:
            continue
        market = market_probabilities(odds["odds"])
        rows.append({
            "date": match["match_date"],
            "home_team": home,
            "away_team": away,
            "home_goals": odds["home_goals"],
            "away_goals": odds["away_goals"],
            "home_xg": round(stats["home"].get("xg", 0.0), 4),
            "away_xg": round(stats["away"].get("xg", 0.0), 4),
            "home_shots": int(stats["home"].get("shots", 0)),
            "away_shots": int(stats["away"].get("shots", 0)),
            "home_shots_on_target": int(stats["home"].get("sot", 0)),
            "away_shots_on_target": int(stats["away"].get("sot", 0)),
            "competition": "PL",
            "season": "2015-2016",
            "market_home": round(market[0], 6),
            "market_draw": round(market[1], 6),
            "market_away": round(market[2], 6),
            "market_odds_kind": "pinnacle_closing",
        })

    rows.sort(key=lambda row: (row["date"], row["home_team"]))
    payload = {
        "source": "StatsBomb Open Data + football-data.co.uk (licence non commerciale)",
        "xg_method": "HistGradientBoosting, 5 plis par match",
        "matches": rows,
    }
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(payload, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print(f"Matchs écrits : {len(rows)} -> {args.output}")


if __name__ == "__main__":
    main()
