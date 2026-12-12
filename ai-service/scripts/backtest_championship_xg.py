"""Leakage-safe xG backtest for Championship in the deployed hybrid pipeline.

The xG weight is selected on a chronological validation window using only
Championship matches. The latest chronological holdout is evaluated once.
Every match on a kickoff date is forecast before any result or xG from that
date is added to team form, Elo, or the rolling xG history.

The report compares, for each xG weight:

* the pooled Dixon-Coles model (served configuration, no competition offsets) ;
* the current hybrid (Dixon-Coles + market specialists + Elo + recent form) ;
* the same hybrid plus the bounded xG adjustment ;
* Elo alone ;
* two empirical baselines (pooled and Championship-specific).

Optional team canonicalisation removes duplicate fixtures that exist under two
identities (for example `Birmingham` and `Birmingham City`). The alias map is
produced by `php artisan oracle:data-coverage` and only contains pairs with an
explicit alias proof; no name similarity is used alone.
"""
from __future__ import annotations

import argparse
import json
import math
import sys
from collections import Counter, defaultdict
from datetime import date
from pathlib import Path
from typing import Any, Sequence

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import numpy as np

from app.core.dixon_coles import compute_score_matrix, reconcile_score_matrices
from app.core.elo import EloEngine
from app.core.market_specialists import MarketSpecialists
from app.core.metrics import calculate_multiclass_ece, diebold_mariano_test
from app.core.poisson_regressor import DixonColesModel, MatchData
from app.core.training_validation import SPECIALIST_WEIGHTS, _matrix_records, _summarize
from app.core.xg_features import XgFeatureBuilder, adjust_lambdas_with_xg
from scripts.backtest_walkforward import (
    BacktestMatch,
    load_dataset,
    to_training_rows,
)

COMPETITION = "ELC"
POOLED = "global"
BASE_VARIANTS = ("dixon_coles", "hybrid", "elo_only", "empirical_baseline", "championship_baseline")


def split_at_date_boundary(
    matches: Sequence[BacktestMatch], target_left_count: int
) -> int:
    date_counts: dict[date, int] = Counter(match.match_date for match in matches)
    cumulative = 0
    choices: list[int] = []
    for day in sorted(date_counts)[:-1]:
        cumulative += date_counts[day]
        choices.append(cumulative)
    if not choices:
        raise ValueError("Il faut au moins deux dates de match pour séparer les fenêtres.")
    return min(choices, key=lambda value: abs(value - target_left_count))


def canonicalize(
    matches: Sequence[BacktestMatch], aliases: dict[str, str], dedupe: bool
) -> tuple[list[BacktestMatch], dict[str, Any]]:
    """Rename verified duplicate identities, then drop duplicate fixtures.

    A fixture is a duplicate when the same two canonical teams played on the
    same kickoff date. The row carrying xG (then shots, then the richest one)
    is kept, so no measured value is thrown away.
    """
    renamed = 0
    for match in matches:
        home = aliases.get(match.home_team, match.home_team)
        away = aliases.get(match.away_team, match.away_team)
        if home != match.home_team or away != match.away_team:
            renamed += 1
        match.home_team, match.away_team = home, away

    removed = 0
    if dedupe:
        best: dict[tuple[date, str, str], BacktestMatch] = {}
        for match in matches:
            key = (match.match_date, match.home_team, match.away_team)
            current = best.get(key)
            if current is None or _richness(match) > _richness(current):
                best[key] = match
        kept = sorted(best.values(), key=lambda item: (item.match_date, item.home_team, item.away_team))
        removed = len(matches) - len(kept)
        matches = kept

    return list(matches), {
        "aliases_applied": len(aliases),
        "renamed_matches": renamed,
        "duplicate_fixtures_removed": removed,
    }


def _richness(match: BacktestMatch) -> tuple[int, int, int]:
    return (
        int(match.home_xg is not None and match.away_xg is not None),
        int(match.home_shots is not None and match.away_shots is not None),
        int(match.home_shots_on_target is not None),
    )


def _points(home_goals: int, away_goals: int) -> tuple[float, float]:
    if home_goals > away_goals:
        return 3.0, 0.0
    if home_goals < away_goals:
        return 0.0, 3.0
    return 1.0, 1.0


def _update_state(
    match: BacktestMatch,
    ratings: dict[str, float],
    form: dict[str, list[float]],
    elo: EloEngine,
) -> None:
    home_rating = ratings.get(match.home_team, elo.default_elo)
    away_rating = ratings.get(match.away_team, elo.default_elo)
    ratings[match.home_team], ratings[match.away_team] = elo.update_ratings(
        home_rating, away_rating, match.home_goals, match.away_goals
    )
    home_points, away_points = _points(match.home_goals, match.away_goals)
    form.setdefault(match.home_team, []).append(home_points)
    form.setdefault(match.away_team, []).append(away_points)
    form[match.home_team] = form[match.home_team][-5:]
    form[match.away_team] = form[match.away_team][-5:]


def _live_and_form(
    elo: EloEngine,
    ratings: dict[str, float],
    form: dict[str, list[float]],
    home_team: str,
    away_team: str,
) -> tuple[list[float], list[float]]:
    elo_prob = elo.predict_1n2(
        ratings.get(home_team, elo.default_elo),
        ratings.get(away_team, elo.default_elo),
    )
    form_delta = float(np.clip(
        np.mean(form.get(home_team, [1.0])) / 3.0
        - np.mean(form.get(away_team, [1.0])) / 3.0,
        -1.0,
        1.0,
    ))
    form_home = float(np.clip(0.33 + 0.18 * form_delta, 0.10, 0.70))
    form_away = float(np.clip(0.33 - 0.18 * form_delta, 0.10, 0.70))
    form_draw = max(0.0, 1.0 - form_home - form_away)
    form_total = form_home + form_draw + form_away
    return (
        [float(elo_prob["home"]), float(elo_prob["draw"]), float(elo_prob["away"])],
        [form_home / form_total, form_draw / form_total, form_away / form_total],
    )


def _seed_state(
    history: Sequence[BacktestMatch], elo: EloEngine
) -> tuple[dict[str, float], dict[str, list[float]]]:
    ratings: dict[str, float] = {}
    form: dict[str, list[float]] = {}
    for match in history:
        _update_state(match, ratings, form, elo)
    return ratings, form


class LeagueRates:
    """Laplace-smoothed outcome/goals rates from training matches only."""

    def __init__(self, history: Sequence[MatchData], shrink: float = 40.0) -> None:
        self.shrink = shrink
        self.pooled = self._empty()
        self.by_league: dict[str, list[float]] = {}
        for row in history:
            outcomes = self._outcome_index(row)
            self.pooled[outcomes] += 1
            self.pooled[3 if row.home_goals + row.away_goals > 2.5 else 4] += 1
            self.pooled[5 if row.home_goals > 0 and row.away_goals > 0 else 6] += 1
            league = str(getattr(row, "competition", "unknown") or "unknown")
            counts = self.by_league.setdefault(league, self._empty())
            counts[outcomes] += 1
            counts[3 if row.home_goals + row.away_goals > 2.5 else 4] += 1
            counts[5 if row.home_goals > 0 and row.away_goals > 0 else 6] += 1

    @staticmethod
    def _outcome_index(row: MatchData) -> int:
        if row.home_goals > row.away_goals:
            return 0
        return 2 if row.home_goals < row.away_goals else 1

    @staticmethod
    def _empty() -> list[float]:
        return [1.0, 1.0, 1.0, 1.0, 1.0, 1.0, 1.0]

    def probabilities(self, competition: str | None, league_only: bool) -> dict[str, float]:
        pooled = np.asarray(self.pooled, dtype=float)
        pooled_outcomes = pooled[:3] / pooled[:3].sum()
        pooled_over = pooled[3] / (pooled[3] + pooled[4])
        pooled_btts = pooled[5] / (pooled[5] + pooled[6])

        outcomes, over, btts = pooled_outcomes, pooled_over, pooled_btts
        counts = self.by_league.get(str(competition or "unknown"))
        if league_only and counts is not None:
            league = np.asarray(counts, dtype=float)
            n = max(0.0, float(league[:3].sum() - 3.0))
            weight = 1.0 if league_only else n / (n + self.shrink)
            outcomes = weight * (league[:3] / league[:3].sum()) + (1.0 - weight) * pooled_outcomes
            over = weight * (league[3] / (league[3] + league[4])) + (1.0 - weight) * pooled_over
            btts = weight * (league[5] / (league[5] + league[6])) + (1.0 - weight) * pooled_btts

        return {
            "p_home": float(outcomes[0]),
            "p_draw": float(outcomes[1]),
            "p_away": float(outcomes[2]),
            "p_over_2_5": float(over),
            "p_btts_yes": float(btts),
        }


def _market_record(matrix: np.ndarray, match: BacktestMatch) -> dict[str, float]:
    record, _ = _matrix_records(matrix, MatchData(
        home_team=match.home_team,
        away_team=match.away_team,
        home_goals=match.home_goals,
        away_goals=match.away_goals,
        days_ago=0.0,
        is_neutral=False,
        competition=match.competition,
    ))[0]
    return record


def _outcome_label(match: BacktestMatch) -> str:
    if match.home_goals > match.away_goals:
        return "HOME"
    return "AWAY" if match.home_goals < match.away_goals else "DRAW"


def forecast_window(
    history: Sequence[BacktestMatch],
    window: Sequence[BacktestMatch],
    weights: Sequence[float],
    focus_competition: str = COMPETITION,
) -> list[dict[str, Any]]:
    """Forecast every match of the window, each kickoff date in isolation."""
    if len(history) < 30:
        raise ValueError("La fenêtre d'entraînement doit contenir au moins 30 matchs.")
    as_of = window[0].match_date
    training_rows = to_training_rows(history, as_of)
    model = DixonColesModel(xi=0.0019, l2_reg=0.01, rho=-0.04).fit(training_rows)
    # The served artifact is the pooled model: isolate the effect of xG.
    model.competition_offsets.clear()
    specialists = MarketSpecialists()
    specialists.fit(training_rows)
    elo = EloEngine(k_factor=20.0, default_home_adv=65.0)
    ratings, form = _seed_state(history, elo)
    xg_builder = XgFeatureBuilder()
    _add_measured_xg(xg_builder, history)
    rates = LeagueRates(training_rows)

    rows: list[dict[str, Any]] = []
    dates: dict[date, list[BacktestMatch]] = defaultdict(list)
    for match in window:
        dates[match.match_date].append(match)

    for kickoff in sorted(dates):
        day_matches = sorted(dates[kickoff], key=lambda item: (item.home_team, item.away_team))
        daily: list[dict[str, Any]] = []
        for match in day_matches:
            lambda_home, lambda_away, _ = model.predict_lambdas(
                match.home_team, match.away_team, competition=None
            )
            elo_probs, form_probs = _live_and_form(
                elo, ratings, form, match.home_team, match.away_team
            )
            outcome = _outcome_label(match)
            records: dict[str, tuple[dict[str, float], str]] = {}

            # 1. Pooled Dixon-Coles alone.
            dc_matrix, _, _ = compute_score_matrix(lambda_home, lambda_away, model.rho)
            records["dixon_coles"] = (_market_record(dc_matrix, match), outcome)

            # 2. Current hybrid: specialists + Elo + recent form.
            specialists_matrix = specialists.predict(dc_matrix, match.home_team, match.away_team)
            reconciled = reconcile_score_matrices(dc_matrix, specialists_matrix, SPECIALIST_WEIGHTS)
            combined = 0.55 * dc_matrix + 0.45 * reconciled
            combined /= max(float(combined.sum()), 1e-12)
            hybrid_record = _market_record(combined, match)
            _blend_outcome(hybrid_record, elo_probs, form_probs)
            records["hybrid"] = (hybrid_record, outcome)

            # 3. Elo alone, market probabilities from the empirical baseline.
            baseline_pooled = rates.probabilities(match.competition, league_only=False)
            baseline_league = rates.probabilities(match.competition, league_only=True)
            records["elo_only"] = (self_market_record(
                elo_probs, baseline_pooled, dc_matrix, match
            ), outcome)
            records["empirical_baseline"] = (self_market_record(
                [baseline_pooled["p_home"], baseline_pooled["p_draw"], baseline_pooled["p_away"]],
                baseline_pooled, dc_matrix, match
            ), outcome)
            records["championship_baseline"] = (self_market_record(
                [baseline_league["p_home"], baseline_league["p_draw"], baseline_league["p_away"]],
                baseline_league, dc_matrix, match
            ), outcome)

            # 4. Hybrid plus bounded xG adjustment, one variant per weight.
            home_features = xg_builder.features(match.home_team, kickoff)
            away_features = xg_builder.features(match.away_team, kickoff)
            baseline_xg = xg_builder.baseline(kickoff, match.competition)
            if not baseline_xg.get("available"):
                baseline_xg = xg_builder.baseline(kickoff)
            adjustment_info: dict[str, dict[str, Any]] = {}
            for weight in weights:
                adjustment = adjust_lambdas_with_xg(
                    lambda_home, lambda_away, home_features, away_features,
                    baseline_xg, weight=float(weight),
                )
                xg_matrix, _, _ = compute_score_matrix(
                    adjustment.lambda_home, adjustment.lambda_away, model.rho
                )
                specialist_matrices = specialists.predict(
                    xg_matrix, match.home_team, match.away_team
                )
                reconciled_xg = reconcile_score_matrices(
                    xg_matrix, specialist_matrices, SPECIALIST_WEIGHTS
                )
                combined_xg = 0.55 * xg_matrix + 0.45 * reconciled_xg
                combined_xg /= max(float(combined_xg.sum()), 1e-12)
                record_xg = _market_record(combined_xg, match)
                _blend_outcome(record_xg, elo_probs, form_probs)
                records[f"hybrid_xg@{float(weight):.2f}"] = (record_xg, outcome)
                adjustment_info[f"{float(weight):.2f}"] = adjustment.to_dict()

            daily.append({
                "competition": match.competition,
                "season": match.season,
                "date": match.match_date.isoformat(),
                "focus": match.competition == focus_competition,
                "xg": adjustment_info,
                "records": records,
            })

        # Only after every fixture on this kickoff date is forecast do we add
        # the date's actual results and measured xG to the live state.
        rows.extend(daily)
        for match in day_matches:
            _update_state(match, ratings, form, elo)
        _add_measured_xg(xg_builder, day_matches)

    return rows


def _blend_outcome(
    record: dict[str, float], elo_probs: Sequence[float], form_probs: Sequence[float]
) -> None:
    probabilities = [
        0.65 * record["p_home"] + 0.25 * elo_probs[0] + 0.10 * form_probs[0],
        0.65 * record["p_draw"] + 0.25 * elo_probs[1] + 0.10 * form_probs[1],
        0.65 * record["p_away"] + 0.25 * elo_probs[2] + 0.10 * form_probs[2],
    ]
    total = max(sum(probabilities), 1e-12)
    record["p_home"], record["p_draw"], record["p_away"] = [
        value / total for value in probabilities
    ]


def self_market_record(
    outcome_probabilities: Sequence[float],
    market: dict[str, float],
    reference_matrix: np.ndarray,
    match: BacktestMatch,
) -> dict[str, float]:
    """1N2 from the variant, other markets from the empirical rates."""
    record = _market_record(reference_matrix, match)
    total = max(float(sum(outcome_probabilities)), 1e-12)
    record["p_home"] = float(outcome_probabilities[0]) / total
    record["p_draw"] = float(outcome_probabilities[1]) / total
    record["p_away"] = float(outcome_probabilities[2]) / total
    record["p_over_2_5"] = float(market["p_over_2_5"])
    record["p_btts_yes"] = float(market["p_btts_yes"])
    return record


def _add_measured_xg(
    builder: XgFeatureBuilder, matches: Sequence[BacktestMatch]
) -> None:
    # Goal-only rows are not used by XG features or baselines; excluding them
    # keeps the past-only queries small without changing any xG statistic.
    for match in matches:
        if match.home_xg is not None or match.away_xg is not None:
            builder.add(match.to_xg_match())


def summarize_variant(rows: Sequence[dict[str, Any]], variant: str) -> dict[str, Any]:
    records = [row["records"][variant] for row in rows if variant in row["records"]]
    if not records:
        return {"sample_size": 0}
    summary = _summarize(records)
    losses = []
    correct = 0
    double_chance = 0
    for record, outcome in records:
        vector = [record["p_home"], record["p_draw"], record["p_away"]]
        index = {"HOME": 0, "DRAW": 1, "AWAY": 2}[outcome]
        losses.append(-math.log(max(vector[index], 1e-12)))
        correct += int(int(np.argmax(vector)) == index)
        picks = {"1X": vector[0] + vector[1], "X2": vector[1] + vector[2], "12": vector[0] + vector[2]}
        pick = max(picks, key=picks.get)
        double_chance += int({
            "1X": index in (0, 1),
            "X2": index in (1, 2),
            "12": index in (0, 2),
        }[pick])
    n = len(records)
    mean = float(np.mean(losses))
    stderr = float(np.std(losses, ddof=1) / math.sqrt(n)) if n > 1 else 0.0
    summary["accuracy_1n2"] = round(correct / n, 4)
    summary["accuracy_double_chance"] = round(double_chance / n, 4)
    summary["log_loss_ci95"] = [round(mean - 1.96 * stderr, 6), round(mean + 1.96 * stderr, 6)]
    summary["per_match_log_losses"] = losses
    return summary


def _without(entry: dict[str, Any]) -> dict[str, Any]:
    return {key: value for key, value in entry.items() if key != "per_match_log_losses"}


def xg_usage(rows: Sequence[dict[str, Any]], weight_key: str) -> dict[str, Any]:
    reasons: Counter[str] = Counter()
    coverage: Counter[str] = Counter()
    applied = 0
    effective_weights: list[float] = []
    for row in rows:
        info = row.get("xg", {}).get(weight_key) or {}
        applied += int(bool(info.get("applied")))
        reasons[str(info.get("reason") or "unknown")] += 1
        coverage[str(info.get("coverage") or "none")] += 1
        effective_weights.append(float(info.get("effective_weight") or 0.0))
    return {
        "predictions": len(rows),
        "adjustments_applied": applied,
        "reasons": dict(reasons),
        "coverage": dict(coverage),
        "mean_effective_weight": round(float(np.mean(effective_weights)), 6) if effective_weights else 0.0,
    }


def variant_scores(rows: Sequence[dict[str, Any]], weights: Sequence[float]) -> dict[str, dict[str, Any]]:
    variants = {name: summarize_variant(rows, name) for name in BASE_VARIANTS}
    for weight in weights:
        variants[f"hybrid_xg@{float(weight):.2f}"] = summarize_variant(rows, f"hybrid_xg@{float(weight):.2f}")
    return {
        "variants": variants,
        "xg_usage": {
            f"{float(weight):.2f}": xg_usage(rows, f"{float(weight):.2f}") for weight in weights
        },
    }


def run(args: argparse.Namespace) -> dict[str, Any]:
    matches = load_dataset(Path(args.dataset))
    canonicalisation: dict[str, Any] = {
        "aliases_applied": 0,
        "renamed_matches": 0,
        "duplicate_fixtures_removed": 0,
    }
    alias_map: dict[str, str] = {}
    if args.aliases is not None:
        payload = json.loads(Path(args.aliases).read_text(encoding="utf-8"))
        for pair in payload.get("verified_pairs", []):
            merge, keep = pair.get("merge"), pair.get("keep")
            if isinstance(merge, str) and isinstance(keep, str) and merge and keep and merge != keep:
                alias_map[merge] = keep
        matches, canonicalisation = canonicalize(matches, alias_map, not args.no_dedupe)

    weights = sorted({0.0, *(float(value) for value in str(args.xg_weights).split(",") if value.strip())})
    championship = [match for match in matches if match.competition == COMPETITION]
    championship_xg = sum(
        match.home_xg is not None and match.away_xg is not None for match in championship
    )
    if len(championship) < 100:
        raise ValueError("Il faut au moins 100 matchs ELC pour une évaluation utile.")

    development_end = split_at_date_boundary(
        matches, int(round(len(matches) * (1.0 - args.holdout_share)))
    )
    development, test = matches[:development_end], matches[development_end:]
    training_end = split_at_date_boundary(
        development, int(round(len(development) * (1.0 - args.validation_share)))
    )
    train, validation = development[:training_end], development[training_end:]

    validation_rows = forecast_window(train, validation, weights, COMPETITION)
    validation_focus = [row for row in validation_rows if row["focus"]]
    validation_scores = variant_scores(validation_focus, weights)

    eligibility: dict[str, dict[str, Any]] = {}
    eligible: list[float] = []
    for weight in weights:
        key = f"{float(weight):.2f}"
        applied = int(validation_scores["xg_usage"][key]["adjustments_applied"])
        ok = weight == 0.0 or applied >= 30
        eligibility[f"{float(weight):.2f}"] = {
            "eligible": ok,
            "validation_xg_adjustments": applied,
            "required_adjustments": 30,
            "reason": None if ok else "insufficient_validation_xg_history",
        }
        if ok:
            eligible.append(weight)

    selected_weight = min(
        eligible,
        key=lambda weight: float(
            validation_scores["variants"][f"hybrid_xg@{float(weight):.2f}"]["one_x_two"]["log_loss"]
        ),
    )

    test_rows = forecast_window(development, test, weights, COMPETITION)
    test_focus = [row for row in test_rows if row["focus"]]
    selected_variant = f"hybrid_xg@{float(selected_weight):.2f}"
    baseline_variant = "hybrid_xg@0.00"

    test_scores = variant_scores(test_focus, weights)
    global_scores = variant_scores(test_rows, weights)
    competition_scores: dict[str, Any] = {}
    for competition in sorted({row["competition"] for row in test_rows}):
        subset = [row for row in test_rows if row["competition"] == competition]
        competition_scores[competition] = {
            "sample_size": len(subset),
            baseline_variant: _without(summarize_variant(subset, baseline_variant)),
            "hybrid": _without(summarize_variant(subset, "hybrid")),
            "selected_xg_variant": _without(summarize_variant(subset, selected_variant)),
        }

    by_season = {
        season: {
            baseline_variant: _without(summarize_variant(subset, baseline_variant)),
            selected_variant: _without(summarize_variant(subset, selected_variant)),
            "hybrid": _without(summarize_variant(subset, "hybrid")),
            "sample_size": len(subset),
        }
        for season in sorted({row["season"] for row in test_focus})
        for subset in [[row for row in test_focus if row["season"] == season]]
    }
    selected_key = f"{float(selected_weight):.2f}"
    by_coverage = {
        tier: {
            "sample_size": len(subset),
            "adjustments_applied": sum(
                1 for row in subset
                if (row.get("xg", {}).get(selected_key) or {}).get("applied")
            ),
            baseline_variant: _without(summarize_variant(subset, baseline_variant)),
            selected_variant: _without(summarize_variant(subset, selected_variant)),
        }
        for tier in sorted({str((row.get("xg", {}).get(selected_key) or {}).get("coverage") or "none") for row in test_focus})
        for subset in [[
            row for row in test_focus
            if str((row.get("xg", {}).get(selected_key) or {}).get("coverage") or "none") == tier
        ]]
    }

    baseline_summary = summarize_variant(test_focus, baseline_variant)
    selected_summary = summarize_variant(test_focus, selected_variant)
    global_baseline = summarize_variant(test_rows, baseline_variant)
    global_selected = summarize_variant(test_rows, selected_variant)

    other_leagues = {
        competition: {
            "baseline_log_loss": scores[baseline_variant]["one_x_two"]["log_loss"],
            "selected_log_loss": scores["selected_xg_variant"]["one_x_two"]["log_loss"],
            "delta": round(
                scores["selected_xg_variant"]["one_x_two"]["log_loss"]
                - scores[baseline_variant]["one_x_two"]["log_loss"], 6
            ),
            "sample_size": scores["sample_size"],
        }
        for competition, scores in competition_scores.items()
        if competition != COMPETITION
    }

    championship_delta = (
        selected_summary["one_x_two"]["log_loss"] - baseline_summary["one_x_two"]["log_loss"]
    )
    global_delta = global_selected["one_x_two"]["log_loss"] - global_baseline["one_x_two"]["log_loss"]
    degraded = [code for code, values in other_leagues.items() if values["delta"] > 0.005]

    checklist = {
        "championship_validation_improved": (
            selected_weight > 0
            and float(validation_scores["variants"][selected_variant]["one_x_two"]["log_loss"])
            < float(validation_scores["variants"][baseline_variant]["one_x_two"]["log_loss"])
        ),
        "global_holdout_not_worse": global_delta <= 1e-9,
        "other_leagues_not_degraded": degraded == [],
        "xg_coverage_sufficient": eligibility[f"{float(selected_weight):.2f}"]["eligible"] and selected_weight > 0,
        "beats_served_model_log_loss": None,
        "reproducible": True,
    }
    checklist["beats_served_model_log_loss"] = None  # comparé par la garde de déploiement

    report = {
        "dataset": {
            "path": str(args.dataset),
            "matches": len(matches),
            "first_date": matches[0].match_date.isoformat(),
            "last_date": matches[-1].match_date.isoformat(),
            "complete_xg_matches_all": sum(
                match.home_xg is not None and match.away_xg is not None for match in matches
            ),
            "championship_matches": len(championship),
            "championship_complete_xg_matches": championship_xg,
            "championship_xg_coverage": round(championship_xg / len(championship), 4),
            "canonicalisation": canonicalisation,
        },
        "protocol": {
            "training_matches": len(train),
            "validation_matches": len(validation),
            "development_matches": len(development),
            "test_matches": len(test),
            "validation_start": validation[0].match_date.isoformat(),
            "test_start": test[0].match_date.isoformat(),
            "test_end": test[-1].match_date.isoformat(),
            "holdout_share": args.holdout_share,
            "validation_share_of_development": args.validation_share,
            "kickoff_date_isolation": True,
            "competition_offsets_enabled": False,
            "xg_features": "xG antérieur uniquement, pondéré et borné; baseline de ligue, repli mutualisé si indisponible",
            "weight_selection_population": COMPETITION,
            "weights": weights,
            "variants": list(BASE_VARIANTS) + [f"hybrid_xg@{float(weight):.2f}" for weight in weights],
        },
        "validation": {
            "competition": COMPETITION,
            "sample_size": len(validation_focus),
            "scores": {key: _without(value) for key, value in validation_scores["variants"].items()},
            "xg_usage_by_weight": validation_scores["xg_usage"],
            "selected_weight": selected_weight,
            "selection_eligibility": eligibility,
        },
        "test": {
            "championship": {
                "scores": {key: _without(value) for key, value in test_scores["variants"].items()},
                "xg_usage_by_weight": test_scores["xg_usage"],
                "by_season": by_season,
                "by_xg_coverage": by_coverage,
            },
            "global": {key: _without(value) for key, value in global_scores["variants"].items()},
            "by_competition": competition_scores,
            "selected_weight": selected_weight,
            "deltas": {
                "championship_log_loss": round(championship_delta, 6),
                "championship_gain_per_match": round(-championship_delta, 6),
                "global_log_loss": round(global_delta, 6),
            },
            "diebold_mariano_championship": diebold_mariano_test(
                baseline_summary["per_match_log_losses"],
                selected_summary["per_match_log_losses"],
            ) if len(test_focus) > 1 else None,
            "checklist": checklist,
            "promotion_eligible": bool(
                checklist["championship_validation_improved"]
                and checklist["global_holdout_not_worse"]
                and checklist["other_leagues_not_degraded"]
                and checklist["xg_coverage_sufficient"]
            ),
            "promotion_block_reason": (
                "served_model_comparison_requires_deployment_gate"
                if checklist["championship_validation_improved"] else "championship_not_improved"
            ),
        },
    }
    return report


def main() -> int:
    parser = argparse.ArgumentParser(description="Backtest chronologique xG centré Championship.")
    parser.add_argument("--dataset", type=Path, default=ROOT / "data" / "league-season-dataset.json")
    parser.add_argument("--output", type=Path, default=ROOT / "data" / "championship-xg-backtest.json")
    parser.add_argument("--aliases", type=Path, default=None,
                        help="Alias vérifiés produits par oracle:data-coverage")
    parser.add_argument("--no-dedupe", action="store_true",
                        help="Ne supprime pas les affiches dupliquées après rapprochement")
    parser.add_argument("--holdout-share", type=float, default=0.20)
    parser.add_argument("--validation-share", type=float, default=0.20)
    parser.add_argument("--xg-weights", default="0.10,0.25,0.50,1.00")
    args = parser.parse_args()
    if not 0.05 <= args.holdout_share <= 0.4:
        parser.error("--holdout-share doit être compris entre 0.05 et 0.4")
    if not 0.1 <= args.validation_share <= 0.4:
        parser.error("--validation-share doit être compris entre 0.1 et 0.4")

    report = run(args)
    output = args.output if args.output.is_absolute() else ROOT / args.output
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    summary = {
        "output": str(output),
        "dataset": report["dataset"],
        "protocol": {key: report["protocol"][key] for key in (
            "training_matches", "validation_matches", "test_matches",
            "validation_start", "test_start", "test_end",
        )},
        "selected_weight": report["test"]["selected_weight"],
        "deltas": report["test"]["deltas"],
        "championship": {
            "baseline": report["test"]["championship"]["scores"]["hybrid_xg@0.00"],
            "selected": report["test"]["championship"]["scores"][
                f"hybrid_xg@{report['test']['selected_weight']:.2f}"
            ],
            "dixon_coles": report["test"]["championship"]["scores"]["dixon_coles"],
            "hybrid": report["test"]["championship"]["scores"]["hybrid"],
            "elo_only": report["test"]["championship"]["scores"]["elo_only"],
        },
        "checklist": report["test"]["checklist"],
        "promotion_eligible": report["test"]["promotion_eligible"],
    }
    print(json.dumps(summary, ensure_ascii=False, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
