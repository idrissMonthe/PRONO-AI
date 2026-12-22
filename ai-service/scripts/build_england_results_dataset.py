"""Construit le jeu de données des derniers championnats anglais.

Source : seanelvidge/England-football-results (CC BY 4.0),
`League_Results.csv`. Le fichier est filtré sur :
* les 15 dernières saisons (2012/2013 → 2026/2027 par défaut) ;
* les 4 divisions professionnelles (PL, ELC, EL1, EL2) ;
* les matchs non annulés (`Expunged = 0`).

Le JSON produit a le format attendu par `scripts/backtest_walkforward.py`.

Usage
-----
    python -m scripts.build_england_results_dataset \
        --csv /app/data/external/england-league-results.csv \
        --output /app/data/england-results-dataset.json \
        --seasons-back 15
"""

from __future__ import annotations

import argparse
import csv
import json
from collections import Counter
from pathlib import Path

DIVISIONS = {
    "Premier League": "PL",
    "Football League Championship": "ELC",
    "EFL Championship": "ELC",
    "Football League One": "EL1",
    "EFL League One": "EL1",
    "Football League Two": "EL2",
    "EFL League Two": "EL2",
}


def normalize_season(value: str) -> tuple[str, int]:
    start_text, _, end_text = value.strip().partition("/")
    start = int(start_text)
    end = int(end_text) if end_text else start + 1
    if len(end_text) == 2:
        end = (start // 100) * 100 + end
    return f"{start}-{end}", start


def build(csv_path: Path, seasons_back: int) -> dict:
    with csv_path.open(encoding="utf-8-sig", newline="") as handle:
        rows = list(csv.DictReader(handle))

    seasons = sorted({normalize_season(row["Season"])[1] for row in rows})
    selected = set(seasons[-seasons_back:])
    matches = []
    skipped_expunged = 0
    skipped_division = 0
    for row in rows:
        season, start = normalize_season(row["Season"])
        if start not in selected:
            continue
        if str(row.get("Expunged", "0")).strip() == "1":
            skipped_expunged += 1
            continue
        code = DIVISIONS.get(row["Division"].strip())
        if code is None:
            skipped_division += 1
            continue
        try:
            home_goals = int(row["hGoal"])
            away_goals = int(row["aGoal"])
        except (TypeError, ValueError):
            continue
        matches.append({
            "date": row["Date"].strip(),
            "season": season,
            "home_team": row["HomeTeam"].strip(),
            "away_team": row["AwayTeam"].strip(),
            "home_goals": home_goals,
            "away_goals": away_goals,
            "competition": code,
        })

    matches.sort(key=lambda item: (item["date"], item["home_team"], item["away_team"]))
    return {
        "source": "seanelvidge/England-football-results (CC BY 4.0)",
        "source_url": "https://github.com/seanelvidge/England-football-results",
        "seasons": sorted(f"{year}-{year + 1}" for year in selected),
        "skipped_expunged": skipped_expunged,
        "skipped_division": skipped_division,
        "counts": dict(Counter(match["competition"] for match in matches)),
        "matches": matches,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--csv", default="/app/data/external/england-league-results.csv")
    parser.add_argument("--output", default="/app/data/england-results-dataset.json")
    parser.add_argument("--seasons-back", type=int, default=15)
    args = parser.parse_args()

    payload = build(Path(args.csv), args.seasons_back)
    Path(args.output).write_text(json.dumps(payload, ensure_ascii=False), encoding="utf-8")
    print(
        f"seasons={payload['seasons'][0]}..{payload['seasons'][-1]} "
        f"matches={len(payload['matches'])} counts={payload['counts']} "
        f"expunged={payload['skipped_expunged']}"
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
