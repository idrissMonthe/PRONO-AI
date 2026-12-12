"""Chronological holdout diagnostics grouped by competition and season."""
from __future__ import annotations

import argparse
import json
import sys
from collections import defaultdict
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

from app.core.market_specialists import MarketSpecialists
from app.core.poisson_regressor import MatchData
from app.core.training_validation import (
    _baseline_records,
    _fit_model,
    _forecast_records,
    _raw_model_records,
    _summarize,
)
from scripts.backtest_walkforward import load_dataset, to_training_rows


def grouped_report(
    matches: list[Any],
    rows: list[MatchData],
    holdout_start: int,
    min_group_size: int,
) -> dict[str, Any]:
    development_rows = rows[:holdout_start]
    holdout_rows = rows[holdout_start:]
    if len(development_rows) < 30 or len(holdout_rows) < 30:
        raise ValueError("Il faut au moins 30 matchs pour le développement et 30 pour le holdout.")

    model = _fit_model(development_rows, xi=0.0019, l2_reg=0.01, rho=-0.04)
    specialists = MarketSpecialists()
    specialists.fit(development_rows)
    hybrid = _forecast_records(model, specialists, holdout_rows)
    hybrid_pooled = _forecast_records(
        model, specialists, holdout_rows, competition_aware=False
    )
    dixon_coles = _raw_model_records(model, holdout_rows)
    dixon_coles_pooled = _raw_model_records(
        model, holdout_rows, competition_aware=False
    )
    empirical = _baseline_records(development_rows, holdout_rows, hybrid)

    variants = {
        "hybrid": hybrid,
        "hybrid_pooled": hybrid_pooled,
        "dixon_coles_only": dixon_coles,
        "dixon_coles_pooled": dixon_coles_pooled,
        "empirical_baseline": empirical,
    }
    buckets: dict[str, dict[str, dict[str, Any]]] = defaultdict(dict)
    for offset, match in enumerate(matches[holdout_start:]):
        competition = match.competition or "unknown"
        season = match.season or "unknown"
        bucket = buckets[competition].setdefault(season, {
            "sample_size": 0,
            "complete_xg_matches": 0,
            "home_xg_matches": 0,
            "away_xg_matches": 0,
            "variants": {name: [] for name in variants},
        })
        bucket["sample_size"] += 1
        bucket["home_xg_matches"] += int(match.home_xg is not None)
        bucket["away_xg_matches"] += int(match.away_xg is not None)
        bucket["complete_xg_matches"] += int(match.home_xg is not None and match.away_xg is not None)
        for name, forecasts in variants.items():
            bucket["variants"][name].append(forecasts[offset])

    by_competition: list[dict[str, Any]] = []
    all_rows: dict[str, list[Any]] = {name: [] for name in variants}
    all_sample = 0
    all_complete_xg = 0
    for competition, seasons in sorted(buckets.items()):
        season_reports: list[dict[str, Any]] = []
        competition_rows = {name: [] for name in variants}
        competition_sample = competition_xg = 0
        for season, values in sorted(seasons.items()):
            n = values["sample_size"]
            complete_xg = values["complete_xg_matches"]
            competition_sample += n
            competition_xg += complete_xg
            report = {
                "season": season,
                "sample_size": n,
                "xg_complete_matches": complete_xg,
                "xg_complete_coverage_pct": round(100 * complete_xg / n, 2) if n else None,
                "xg_home_coverage_pct": round(100 * values["home_xg_matches"] / n, 2) if n else None,
                "xg_away_coverage_pct": round(100 * values["away_xg_matches"] / n, 2) if n else None,
                "metrics": {},
                "interpretation": "échantillon réduit" if n < min_group_size else "échantillon exploitable",
            }
            for name, records in values["variants"].items():
                report["metrics"][name] = _summarize(records)
                competition_rows[name].extend(records)
            season_reports.append(report)

        competition_report = {
            "competition": competition,
            "sample_size": competition_sample,
            "xg_complete_matches": competition_xg,
            "xg_complete_coverage_pct": round(100 * competition_xg / competition_sample, 2),
            "metrics": {name: _summarize(records) for name, records in competition_rows.items()},
            "seasons": season_reports,
            "interpretation": "échantillon réduit" if competition_sample < min_group_size else "échantillon exploitable",
        }
        by_competition.append(competition_report)
        all_sample += competition_sample
        all_complete_xg += competition_xg
        for name, records in competition_rows.items():
            all_rows[name].extend(records)

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "total_matches": len(matches),
        "development_matches": holdout_start,
        "holdout_matches": len(matches) - holdout_start,
        "holdout_start_date": matches[holdout_start].match_date.isoformat(),
        "methodology": (
        "Chronological 80/20 split by match count, moving the cutoff to a whole kickoff date "
        "to prevent same-day leakage; the latest matches are held out. The model learns shrunk home/away scoring offsets "
        "from development rows only. The empirical baseline is separately shrunk per competition toward the pooled rate. "
        "Metrics are 1N2 log-loss, Brier, RPS and ECE. No match's own or future xG is used in the forecast."
        ),
        "competition_model": {
            "enabled": True,
            "offsets": model.competition_offsets,
            "match_counts": model.competition_match_counts,
            "shrinkage_prior_matches": 40,
            "offset_bounds_log_scale": [-0.35, 0.35],
        },
        "overall": {
            "sample_size": all_sample,
            "xg_complete_matches": all_complete_xg,
            "xg_complete_coverage_pct": round(100 * all_complete_xg / all_sample, 2),
            "metrics": {name: _summarize(records) for name, records in all_rows.items()},
        },
        "competitions": by_competition,
    }


def main() -> None:
    parser = argparse.ArgumentParser(description="Rapport walk-forward par championnat et saison.")
    parser.add_argument("--dataset", required=True, type=Path)
    parser.add_argument("--output", type=Path, default=ROOT / "data" / "league-season-report.json")
    parser.add_argument("--holdout-share", type=float, default=0.2)
    parser.add_argument("--min-group-size", type=int, default=30)
    args = parser.parse_args()
    if not 0.05 <= args.holdout_share <= 0.4:
        parser.error("--holdout-share doit être entre 0.05 et 0.4")

    matches = load_dataset(args.dataset)
    date_counts: dict[Any, int] = defaultdict(int)
    for match in matches:
        date_counts[match.match_date] += 1
    unique_dates = sorted(date_counts)
    target_development_size = int(len(matches) * (1 - args.holdout_share))
    cumulative = 0
    split_candidates: list[tuple[int, Any]] = []
    for date_index, day in enumerate(unique_dates[:-1]):
        cumulative += date_counts[day]
        split_candidates.append((cumulative, unique_dates[date_index + 1]))
    development_size, split_date = min(
        split_candidates,
        key=lambda item: abs(item[0] - target_development_size),
    )
    split_index = development_size
    reference_date = matches[-1].match_date
    rows = to_training_rows(matches, reference_date)
    report = grouped_report(matches, rows, split_index, args.min_group_size)

    output = args.output if args.output.is_absolute() else Path.cwd() / args.output
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    print(json.dumps({
        "report": str(output),
        "total_matches": report["total_matches"],
        "development_matches": report["development_matches"],
        "holdout_matches": report["holdout_matches"],
        "holdout_start_date": report["holdout_start_date"],
        "overall": report["overall"],
        "competitions": [
            {
                "competition": item["competition"],
                "sample_size": item["sample_size"],
                "xg_complete_coverage_pct": item["xg_complete_coverage_pct"],
                "hybrid_log_loss": item["metrics"]["hybrid"]["one_x_two"]["log_loss"],
                "hybrid_pooled_log_loss": item["metrics"]["hybrid_pooled"]["one_x_two"]["log_loss"],
                "dixon_coles_log_loss": item["metrics"]["dixon_coles_only"]["one_x_two"]["log_loss"],
                "dixon_coles_pooled_log_loss": item["metrics"]["dixon_coles_pooled"]["one_x_two"]["log_loss"],
                "baseline_log_loss": item["metrics"]["empirical_baseline"]["one_x_two"]["log_loss"],
                "interpretation": item["interpretation"],
            }
            for item in report["competitions"]
        ],
    }, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
