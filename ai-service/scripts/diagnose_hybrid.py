"""Diagnostic du mélange Dixon-Coles / spécialistes / Elo / forme.

Le backtest principal compare des variantes complètes. Ce script ouvre le
mélange : il mesure chaque composant seul, puis des ablations et une grille de
poids. Le choix se fait uniquement sur la fenêtre de validation ; le holdout
n'est lu qu'une fois, à la fin, pour confirmer ou infirmer le diagnostic.

Aucun modèle servi n'est modifié ni promu.

Exemple :
    ./venv/Scripts/python.exe -m scripts.diagnose_hybrid \
        --dataset data/diagnostic-dataset.json \
        --aliases scripts/championship-team-aliases.json
"""
from __future__ import annotations

import argparse
import json
import math
import sys
from collections import defaultdict
from datetime import date
from pathlib import Path
from typing import Any, Dict, Iterable, List, Sequence, Tuple

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import numpy as np

from app.core.dixon_coles import compute_score_matrix, reconcile_score_matrices
from app.core.elo import EloEngine
from app.core.market_specialists import MarketSpecialists
from app.core.metrics import diebold_mariano_test
from app.core.poisson_regressor import DixonColesModel
from app.core.training_validation import SPECIALIST_WEIGHTS, _matrix_records
from scripts.backtest_championship_xg import canonicalize, split_at_date_boundary
from scripts.backtest_walkforward import BacktestMatch, load_dataset, to_training_rows

COMPETITION = "ELC"
OUTCOMES = {"HOME": 0, "DRAW": 1, "AWAY": 2}


def points(home_goals: int, away_goals: int) -> Tuple[float, float]:
    if home_goals > away_goals:
        return 3.0, 0.0
    if home_goals < away_goals:
        return 0.0, 3.0
    return 1.0, 1.0


def outcome_of(match: BacktestMatch) -> int:
    if match.home_goals > match.away_goals:
        return 0
    return 2 if match.home_goals < match.away_goals else 1


def seed_state(history: Sequence[BacktestMatch], elo: EloEngine):
    ratings: Dict[str, float] = {}
    form: Dict[str, List[float]] = {}
    for match in history:
        update_state(match, ratings, form, elo)
    return ratings, form


def update_state(match: BacktestMatch, ratings: Dict[str, float], form: Dict[str, List[float]], elo: EloEngine) -> None:
    ratings[match.home_team], ratings[match.away_team] = elo.update_ratings(
        ratings.get(match.home_team, elo.default_elo),
        ratings.get(match.away_team, elo.default_elo),
        match.home_goals,
        match.away_goals,
    )
    home_points, away_points = points(match.home_goals, match.away_goals)
    form.setdefault(match.home_team, []).append(home_points)
    form.setdefault(match.away_team, []).append(away_points)
    form[match.home_team] = form[match.home_team][-5:]
    form[match.away_team] = form[match.away_team][-5:]


def elo_and_form(elo: EloEngine, ratings, form, home: str, away: str) -> Tuple[List[float], List[float]]:
    elo_prob = elo.predict_1n2(
        ratings.get(home, elo.default_elo),
        ratings.get(away, elo.default_elo),
    )
    form_delta = float(np.clip(
        np.mean(form.get(home, [1.0])) / 3.0 - np.mean(form.get(away, [1.0])) / 3.0,
        -1.0,
        1.0,
    ))
    form_home = float(np.clip(0.33 + 0.18 * form_delta, 0.10, 0.70))
    form_away = float(np.clip(0.33 - 0.18 * form_delta, 0.10, 0.70))
    form_draw = max(0.0, 1.0 - form_home - form_away)
    total = form_home + form_draw + form_away
    return (
        [float(elo_prob["home"]), float(elo_prob["draw"]), float(elo_prob["away"])],
        [form_home / total, form_draw / total, form_away / total],
    )


def probabilities(matrix: np.ndarray, match: BacktestMatch) -> List[float]:
    from app.core.poisson_regressor import MatchData

    record, _ = _matrix_records(matrix, MatchData(
        home_team=match.home_team,
        away_team=match.away_team,
        home_goals=match.home_goals,
        away_goals=match.away_goals,
        days_ago=0.0,
        is_neutral=False,
        competition=match.competition,
    ))[0]
    total = record["p_home"] + record["p_draw"] + record["p_away"]
    return [record["p_home"] / total, record["p_draw"] / total, record["p_away"] / total]


def collect_components(history: Sequence[BacktestMatch], window: Sequence[BacktestMatch]) -> List[Dict[str, Any]]:
    as_of = window[0].match_date
    training_rows = to_training_rows(history, as_of)
    model = DixonColesModel(xi=0.0019, l2_reg=0.01, rho=-0.04).fit(training_rows)
    model.competition_offsets.clear()
    specialists = MarketSpecialists()
    specialists.fit(training_rows)
    elo = EloEngine(k_factor=20.0, default_home_adv=65.0)
    ratings, form = seed_state(history, elo)

    by_date: Dict[date, List[BacktestMatch]] = defaultdict(list)
    for match in window:
        by_date[match.match_date].append(match)

    rows: List[Dict[str, Any]] = []
    for kickoff in sorted(by_date):
        day = sorted(by_date[kickoff], key=lambda item: (item.home_team, item.away_team))
        for match in day:
            lambda_home, lambda_away, _ = model.predict_lambdas(
                match.home_team, match.away_team, competition=None
            )
            dc_matrix, _, _ = compute_score_matrix(lambda_home, lambda_away, model.rho)
            specialist_matrix = specialists.predict(dc_matrix, match.home_team, match.away_team)
            reconciled = reconcile_score_matrices(dc_matrix, specialist_matrix, SPECIALIST_WEIGHTS)
            structural_matrix = 0.55 * dc_matrix + 0.45 * reconciled
            structural_matrix = structural_matrix / max(float(structural_matrix.sum()), 1e-12)
            elo_probs, form_probs = elo_and_form(elo, ratings, form, match.home_team, match.away_team)

            structural_probs = probabilities(structural_matrix, match)
            rows.append({
                "date": match.match_date.isoformat(),
                "competition": match.competition,
                "season": match.season,
                "outcome": outcome_of(match),
                "dc": probabilities(dc_matrix, match),
                "structural": structural_probs,
                "elo": elo_probs,
                "form": form_probs,
                "hybrid": normalize([
                    0.65 * structural_probs[0] + 0.25 * elo_probs[0] + 0.10 * form_probs[0],
                    0.65 * structural_probs[1] + 0.25 * elo_probs[1] + 0.10 * form_probs[1],
                    0.65 * structural_probs[2] + 0.25 * elo_probs[2] + 0.10 * form_probs[2],
                ]),
            })
        for match in day:
            update_state(match, ratings, form, elo)
    return rows


def normalize(row: Iterable[float]) -> List[float]:
    values = [max(1e-9, float(value)) for value in row]
    total = sum(values)
    return [value / total for value in values]


def blend(rows: Sequence[Dict[str, Any]], a: float, b: float, c: float) -> List[List[float]]:
    return [
        normalize([
            a * row["structural"][index] + b * row["elo"][index] + c * row["form"][index]
            for index in (0, 1, 2)
        ])
        for row in rows
    ]


def per_match_losses(rows: Sequence[Dict[str, Any]], predictions: Sequence[Sequence[float]]) -> List[float]:
    return [
        -math.log(max(prediction[row["outcome"]], 1e-12))
        for row, prediction in zip(rows, predictions)
    ]


def log_loss(rows: Sequence[Dict[str, Any]], predictions: Sequence[Sequence[float]]) -> float | None:
    if not rows:
        return None
    return float(np.mean([
        -math.log(max(prediction[row["outcome"]], 1e-12))
        for row, prediction in zip(rows, predictions)
    ]))


def brier(rows: Sequence[Dict[str, Any]], predictions: Sequence[Sequence[float]]) -> float | None:
    if not rows:
        return None
    total = 0.0
    for row, prediction in zip(rows, predictions):
        target = [0.0, 0.0, 0.0]
        target[row["outcome"]] = 1.0
        total += sum((prediction[index] - target[index]) ** 2 for index in (0, 1, 2))
    return total / len(rows)


def ece_draw(rows: Sequence[Dict[str, Any]], predictions: Sequence[Sequence[float]]) -> float | None:
    """ECE de la classe nulle : le mélange est-il trop ou pas assez sûr en X ?"""
    if not rows:
        return None
    bins: Dict[int, List[Tuple[float, int]]] = defaultdict(list)
    for row, prediction in zip(rows, predictions):
        probability = prediction[1]
        bins[min(9, int(probability * 10))].append((probability, int(row["outcome"] == 1)))
    total = len(rows)
    return sum(
        (len(bucket) / total) * abs(
            float(np.mean([item[0] for item in bucket])) - float(np.mean([item[1] for item in bucket]))
        )
        for bucket in bins.values()
    )


def accuracy(rows: Sequence[Dict[str, Any]], predictions: Sequence[Sequence[float]]) -> float | None:
    if not rows:
        return None
    hits = sum(int(int(np.argmax(prediction)) == row["outcome"]) for row, prediction in zip(rows, predictions))
    return hits / len(rows)


def evaluate(rows: Sequence[Dict[str, Any]], predictions: Sequence[Sequence[float]], label: str) -> Dict[str, Any]:
    return {
        "variant": label,
        "sample_size": len(rows),
        "log_loss": round(value, 6) if (value := log_loss(rows, predictions)) is not None else None,
        "brier": round(value, 6) if (value := brier(rows, predictions)) is not None else None,
        "ece_draw": round(value, 6) if (value := ece_draw(rows, predictions)) is not None else None,
        "accuracy": round(value, 4) if (value := accuracy(rows, predictions)) is not None else None,
    }


def draw_rate(rows: Sequence[Dict[str, Any]], predictions: Sequence[Sequence[float]]) -> Dict[str, float]:
    actual = float(np.mean([int(row["outcome"] == 1) for row in rows])) if rows else 0.0
    predicted = float(np.mean([prediction[1] for prediction in predictions])) if rows else 0.0
    return {"actual": round(actual, 4), "predicted": round(predicted, 4)}


def components_report(rows: Sequence[Dict[str, Any]]) -> Dict[str, Any]:
    elc = [row for row in rows if row["competition"] == COMPETITION]
    report: Dict[str, Any] = {"ELC": {}, "global": {}}
    for scope, subset in (("ELC", elc), ("global", rows)):
        report[scope] = {
            "sample_size": len(subset),
            "dc": evaluate(subset, [row["dc"] for row in subset], "dc"),
            "structural": evaluate(subset, [row["structural"] for row in subset], "structural"),
            "elo": evaluate(subset, [row["elo"] for row in subset], "elo"),
            "form": evaluate(subset, [row["form"] for row in subset], "form"),
            "hybrid": evaluate(subset, [row["hybrid"] for row in subset], "hybrid"),
            "draw_rate": {
                "hybrid": draw_rate(subset, [row["hybrid"] for row in subset]),
                "elo": draw_rate(subset, [row["elo"] for row in subset]),
                "structural": draw_rate(subset, [row["structural"] for row in subset]),
            },
        }
    return report


def grid_search(rows: Sequence[Dict[str, Any]], elc: Sequence[Dict[str, Any]]) -> List[Dict[str, Any]]:
    results = []
    for a in (0.0, 0.25, 0.4, 0.5, 0.65, 0.8):
        for c in (0.0, 0.1, 0.2):
            b = round(1.0 - a - c, 6)
            if b < 0:
                continue
            elc_predictions = blend(elc, a, b, c)
            results.append({
                "structural": a,
                "elo": b,
                "form": c,
                "validation_elc_log_loss": round(log_loss(elc, elc_predictions), 6),
                "validation_global_log_loss": round(log_loss(rows, blend(rows, a, b, c)), 6),
            })
    return sorted(results, key=lambda item: item["validation_elc_log_loss"])


def run(args: argparse.Namespace) -> Dict[str, Any]:
    matches = load_dataset(Path(args.dataset))
    canonicalisation: Dict[str, Any] = {"duplicate_fixtures_removed": 0}
    aliases = json.loads(Path(args.aliases).read_text(encoding="utf-8")) if args.aliases else {}
    alias_map = {
        pair["merge"]: pair["keep"]
        for pair in aliases.get("verified_pairs", [])
        if pair.get("merge") and pair.get("keep")
    }
    matches, canonicalisation = canonicalize(matches, alias_map, True)

    development_end = split_at_date_boundary(matches, int(round(len(matches) * 0.8)))
    development, test = matches[:development_end], matches[development_end:]
    training_end = split_at_date_boundary(development, int(round(len(development) * 0.8)))
    train, validation = development[:training_end], development[training_end:]

    validation_rows = collect_components(train, validation)
    test_rows = collect_components(development, test)
    validation_elc = [row for row in validation_rows if row["competition"] == COMPETITION]
    test_elc = [row for row in test_rows if row["competition"] == COMPETITION]

    grid = grid_search(validation_rows, validation_elc)
    best = grid[0]
    chosen_predictions = blend(test_rows, best["structural"], best["elo"], best["form"])
    chosen_elc_predictions = blend(test_elc, best["structural"], best["elo"], best["form"])

    diebold_mariano: Dict[str, Any] = {}
    for scope, subset in (("ELC", test_elc), ("global", test_rows)):
        hybrid_losses = per_match_losses(subset, [row["hybrid"] for row in subset])
        elo_losses = per_match_losses(subset, [row["elo"] for row in subset])
        chosen_losses = per_match_losses(subset, blend(subset, best["structural"], best["elo"], best["form"]))
        diebold_mariano[scope] = {
            "hybrid_vs_elo": diebold_mariano_test(elo_losses, hybrid_losses),
            "selected_vs_hybrid": diebold_mariano_test(hybrid_losses, chosen_losses),
            "selected_vs_elo": diebold_mariano_test(elo_losses, chosen_losses),
            "mean_delta_selected_minus_hybrid": round(float(np.mean(chosen_losses) - np.mean(hybrid_losses)), 6),
            "mean_delta_selected_minus_elo": round(float(np.mean(chosen_losses) - np.mean(elo_losses)), 6),
        }

    by_competition = {}
    for code in sorted({row["competition"] for row in test_rows}):
        subset = [row for row in test_rows if row["competition"] == code]
        by_competition[code] = {
            "sample_size": len(subset),
            "hybrid": round(log_loss(subset, [row["hybrid"] for row in subset]), 6),
            "elo": round(log_loss(subset, [row["elo"] for row in subset]), 6),
            "structural": round(log_loss(subset, [row["structural"] for row in subset]), 6),
        }

    return {
        "dataset": {
            "matches": len(matches),
            "canonicalisation": canonicalisation,
            "validation_matches": len(validation_rows),
            "validation_elc_matches": len(validation_elc),
            "test_matches": len(test_rows),
            "test_elc_matches": len(test_elc),
            "validation_start": validation[0].match_date.isoformat(),
            "test_start": test[0].match_date.isoformat(),
            "test_end": test[-1].match_date.isoformat(),
        },
        "validation": {
            "components": components_report(validation_rows),
            "grid": grid,
            "selected_blend": best,
        },
        "test": {
            "components": components_report(test_rows),
            "selected_blend": evaluate(test_rows, chosen_predictions, "selected_blend"),
            "selected_blend_elc": evaluate(test_elc, chosen_elc_predictions, "selected_blend_elc"),
            "diebold_mariano": diebold_mariano,
            "by_competition": by_competition,
        },
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="Diagnostic du mélange hybride Dixon-Coles / Elo / forme.")
    parser.add_argument("--dataset", type=Path, default=ROOT / "data" / "diagnostic-dataset.json")
    parser.add_argument("--aliases", type=Path, default=ROOT / "scripts" / "championship-team-aliases.json")
    parser.add_argument("--output", type=Path, default=ROOT / "data" / "hybrid-diagnostic.json")
    args = parser.parse_args()

    report = run(args)
    output = args.output if args.output.is_absolute() else ROOT / args.output
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")

    print(json.dumps({
        "dataset": report["dataset"],
        "validation_components": report["validation"]["components"],
        "validation_top_blends": report["validation"]["grid"][:6],
        "test_components": report["test"]["components"],
        "test_selected_blend": report["test"]["selected_blend"],
        "test_selected_blend_elc": report["test"]["selected_blend_elc"],
        "test_diebold_mariano": report["test"]["diebold_mariano"],
        "test_by_competition": {
            code: values
            for code, values in report["test"]["by_competition"].items()
            if code in ("ELC", "PL", "PD", "SA", "BL1", "FL1")
        },
    }, ensure_ascii=False, indent=2))
    print(f"\nRapport écrit : {output}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
