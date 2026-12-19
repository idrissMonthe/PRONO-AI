"""Chronological evaluation helpers for the training promotion gate."""
from __future__ import annotations

from datetime import datetime, timedelta
from typing import Dict, List, Optional, Sequence, Tuple

import numpy as np

from app.core.dixon_coles import (
    compute_score_matrix,
    extract_match_markets_from_matrix,
    reconcile_score_matrices,
)
from app.core.elo import EloEngine
from app.core.market_specialists import MarketSpecialists
from app.core.metrics import calculate_multiclass_ece, calculate_rps
from app.core.poisson_regressor import DixonColesModel, MatchData

FOLD_COUNT = 3
MIN_FOLD_MATCHES = 5
SPECIALIST_WEIGHTS = {"outcome": 0.15, "goals": 0.15, "btts": 0.10, "exact_score": 0.05}


def walk_forward_validation(
    matches: Sequence[MatchData],
    *,
    reference_time: datetime,
    xi: float,
    l2_reg: float,
    rho: float,
    incumbent_matches: Optional[Sequence[MatchData]] = None,
    incumbent_reference_time: Optional[datetime] = None,
    sparse_prior: float = 0.0,
) -> Dict[str, object]:
    """Evaluate deployed-style forecasts on expanding chronological folds."""
    chronological = sorted(matches, key=lambda row: row.days_ago, reverse=True)
    chronological_ages = sorted({row.days_ago for row in chronological}, reverse=True)
    initial_age_count = max(1, len(chronological_ages) // 2)
    remaining_ages = chronological_ages[initial_age_count:]
    age_windows = np.array_split(np.asarray(remaining_ages, dtype=float), FOLD_COUNT)
    windows = [
        [row for row in chronological if row.days_ago in set(window.tolist())]
        for window in age_windows
    ]
    initial_rows = [row for row in chronological if row.days_ago in set(chronological_ages[:initial_age_count])]
    if any(len(window) < MIN_FOLD_MATCHES for window in windows) or len(initial_rows) < 10:
        return {
            "available": False,
            "reason": "insufficient_rows_or_distinct_dates_for_three_chronological_folds",
            "required_match_count": 30,
            "required_distinct_dates": 30,
            "fold_count": 0,
            "folds": [],
            "aggregate": {},
            "competition_comparisons": {},
            "forecast_scope": {
                "validated_components": ["Dixon-Coles", "market specialists", "Elo", "recent form"],
                "excluded_components": ["xG adjustment", "match-specific bookmaker odds"],
            },
            "production_champion_comparison": {
                "available": False,
                "method": "incumbent history refit using only matches before each fold cutoff",
                "reason": "walk_forward_folds_unavailable",
            },
            "closing_odds_comparison": {
                "available": False,
                "reason": "training_payload_contains_no_historical_odds",
            },
        }

    folds: List[Dict[str, object]] = []
    collected: Dict[str, List[Tuple[Dict[str, float], str]]] = {
        name: [] for name in (
            "candidate", "candidate_pooled", "dixon_coles",
            "empirical_baseline", "production_champion",
        )
    }
    competition_scores: Dict[str, Dict[str, List[Tuple[Dict[str, float], str]]]] = {}
    incumbent_history_available = bool(incumbent_matches and incumbent_reference_time)
    incumbent_candidate_records: List[Tuple[Dict[str, float], str]] = []
    incumbent_folds: List[int] = []

    for fold_index, test_rows in enumerate(windows):
        first_test_time = reference_time - timedelta(days=max(row.days_ago for row in test_rows))
        test_ages = {row.days_ago for row in test_rows}
        oldest_test_age = max(test_ages)
        training_rows = [
            row for row in chronological
            if row.days_ago > oldest_test_age
        ]
        candidate = _fit_model(training_rows, xi, l2_reg, rho, sparse_prior)
        candidate_specialists = MarketSpecialists()
        candidate_specialists.fit(training_rows)
        candidate_records = _forecast_records(candidate, candidate_specialists, test_rows)
        pooled_records = _forecast_records(
            candidate, candidate_specialists, test_rows, competition_aware=False
        )
        baseline_records = _baseline_records(training_rows, test_rows, candidate_records)
        raw_records = _raw_model_records(candidate, test_rows)

        collected["candidate"].extend(candidate_records)
        collected["candidate_pooled"].extend(pooled_records)
        collected["empirical_baseline"].extend(baseline_records)
        collected["dixon_coles"].extend(raw_records)
        for row, aware, pooled in zip(test_rows, candidate_records, pooled_records):
            league = str(getattr(row, "competition", "unknown") or "unknown")
            if league == "unknown":
                continue
            grouped = competition_scores.setdefault(
                league, {"candidate": [], "candidate_pooled": []}
            )
            grouped["candidate"].append(aware)
            grouped["candidate_pooled"].append(pooled)
        fold_metrics: Dict[str, object] = {
            "candidate": _summarize(candidate_records),
            "dixon_coles": _summarize(raw_records),
            "empirical_baseline": _summarize(baseline_records),
        }

        incumbent_evaluated = False
        if incumbent_history_available:
            eligible_incumbent_rows = [
                MatchData(
                    row.home_team,
                    row.away_team,
                    row.home_goals,
                    row.away_goals,
                    max(0.0, (reference_time - (
                        incumbent_reference_time - timedelta(days=row.days_ago)
                    )).total_seconds() / 86400.0),
                    row.is_neutral,
                    row.competition,
                )
                for row in incumbent_matches or []
                if (
                    incumbent_reference_time - timedelta(days=row.days_ago)
                ).date() < first_test_time.date()
            ]
            # Un pli trop ancien pour l'historique du champion ne bloque plus
            # les suivants : il est simplement exclu de la comparaison appariée.
            if len(eligible_incumbent_rows) >= 5:
                incumbent = _fit_model(eligible_incumbent_rows, xi, l2_reg, rho, sparse_prior)
                incumbent_specialists = MarketSpecialists()
                incumbent_specialists.fit(eligible_incumbent_rows)
                incumbent_records = _forecast_records(incumbent, incumbent_specialists, test_rows)
                collected["production_champion"].extend(incumbent_records)
                incumbent_candidate_records.extend(candidate_records)
                incumbent_folds.append(fold_index + 1)
                fold_metrics["production_champion"] = _summarize(incumbent_records)
                incumbent_evaluated = True

        folds.append({
            "fold": fold_index + 1,
            "training_matches": len(training_rows),
            "holdout_matches": len(test_rows),
            "holdout_oldest_days_ago": round(max(row.days_ago for row in test_rows), 2),
            "holdout_newest_days_ago": round(min(row.days_ago for row in test_rows), 2),
            "incumbent_evaluated": incumbent_evaluated,
            "metrics": fold_metrics,
        })

    report: Dict[str, object] = {
        "available": True,
        "fold_count": len(folds),
        "folds": folds,
        "forecast_scope": {
            "validated_components": ["Dixon-Coles", "market specialists", "Elo", "recent form"],
            "excluded_components": ["xG adjustment", "match-specific bookmaker odds"],
        },
        "aggregate": {
            name: _summarize(records)
            for name, records in collected.items()
            if records
        },
        "competition_comparisons": {
            competition: {
                "sample_size": len(variants["candidate"]),
                "candidate": _summarize(variants["candidate"]),
                "candidate_pooled": _summarize(variants["candidate_pooled"]),
                "delta_log_loss": _paired_loss_delta(
                    variants["candidate"], variants["candidate_pooled"]
                )[0],
                "delta_stderr": _paired_loss_delta(
                    variants["candidate"], variants["candidate_pooled"]
                )[1],
            }
            for competition, variants in sorted(competition_scores.items())
        },
        "production_champion_comparison": {
            "available": bool(collected["production_champion"]),
            "folds": incumbent_folds,
            "sample_size": len(collected["production_champion"]),
            "candidate": (
                _summarize(incumbent_candidate_records)
                if incumbent_candidate_records else None
            ),
            "production_champion": (
                _summarize(collected["production_champion"])
                if collected["production_champion"] else None
            ),
            "delta_log_loss": (
                _paired_loss_delta(
                    incumbent_candidate_records, collected["production_champion"]
                )[0]
                if incumbent_candidate_records and collected["production_champion"]
                else None
            ),
            "delta_stderr": (
                _paired_loss_delta(
                    incumbent_candidate_records, collected["production_champion"]
                )[1]
                if incumbent_candidate_records and collected["production_champion"]
                else None
            ),
            "method": "incumbent history refit using only matches before each fold cutoff",
            "reason": None if collected["production_champion"] else (
                "incumbent_training_history_not_time_anchored_or_not_pre_cutoff"
            ),
        },
        "closing_odds_comparison": {
            "available": False,
            "reason": "training_payload_contains_no_historical_odds",
        },
    }
    return report


def _fit_model(
    rows: Sequence[MatchData],
    xi: float,
    l2_reg: float,
    rho: float,
    sparse_prior: float = 0.0,
) -> DixonColesModel:
    model = DixonColesModel(xi=xi, l2_reg=l2_reg, rho=rho, sparse_prior=sparse_prior)
    model.fit(list(rows))
    return model


def _forecast_records(
    model: DixonColesModel,
    specialists: MarketSpecialists,
    matches: Sequence[MatchData],
    *,
    competition_aware: bool = True,
) -> List[Tuple[Dict[str, float], str]]:
    records: List[Tuple[Dict[str, float], str]] = []
    elo_engine = EloEngine()
    ratings: Dict[str, float] = {}
    form: Dict[str, List[float]] = {}
    for row in sorted(model.training_matches, key=lambda item: item.days_ago, reverse=True):
        home_rating = ratings.get(row.home_team, elo_engine.default_elo)
        away_rating = ratings.get(row.away_team, elo_engine.default_elo)
        ratings[row.home_team], ratings[row.away_team] = elo_engine.update_ratings(
            home_rating, away_rating, row.home_goals, row.away_goals, row.is_neutral
        )
        form.setdefault(row.home_team, []).append(
            3.0 if row.home_goals > row.away_goals else (1.0 if row.home_goals == row.away_goals else 0.0)
        )
        form.setdefault(row.away_team, []).append(
            3.0 if row.away_goals > row.home_goals else (1.0 if row.home_goals == row.away_goals else 0.0)
        )
    form = {team: points[-5:] for team, points in form.items()}

    for match in matches:
        home, away, _ = model.predict_lambdas(
            match.home_team, match.away_team, match.is_neutral,
            competition=match.competition if competition_aware else None,
        )
        base, _, _ = compute_score_matrix(home, away, model.rho)
        specialist_matrices = specialists.predict(base, match.home_team, match.away_team)
        reconciled = reconcile_score_matrices(base, specialist_matrices, SPECIALIST_WEIGHTS)
        combined = 0.55 * base + 0.45 * reconciled
        combined /= max(float(combined.sum()), 1e-12)
        forecast = _matrix_records(combined, match)
        elo_probabilities = elo_engine.predict_1n2(
            ratings.get(match.home_team, elo_engine.default_elo),
            ratings.get(match.away_team, elo_engine.default_elo),
            match.is_neutral,
        )
        form_delta = float(np.clip(
            np.mean(form.get(match.home_team, [1.0])) / 3.0
            - np.mean(form.get(match.away_team, [1.0])) / 3.0,
            -1.0,
            1.0,
        ))
        form_home = float(np.clip(0.33 + 0.18 * form_delta, 0.10, 0.70))
        form_away = float(np.clip(0.33 - 0.18 * form_delta, 0.10, 0.70))
        form_draw = max(0.0, 1.0 - form_home - form_away)
        form_total = form_home + form_draw + form_away
        form_probabilities = [form_home / form_total, form_draw / form_total, form_away / form_total]
        structural = forecast[0][0]
        final_probabilities = [
            0.65 * structural["p_home"] + 0.25 * elo_probabilities["home"] + 0.10 * form_probabilities[0],
            0.65 * structural["p_draw"] + 0.25 * elo_probabilities["draw"] + 0.10 * form_probabilities[1],
            0.65 * structural["p_away"] + 0.25 * elo_probabilities["away"] + 0.10 * form_probabilities[2],
        ]
        total = sum(final_probabilities)
        structural["p_home"], structural["p_draw"], structural["p_away"] = [
            probability / total for probability in final_probabilities
        ]
        records.extend(forecast)
        home_rating = ratings.get(match.home_team, elo_engine.default_elo)
        away_rating = ratings.get(match.away_team, elo_engine.default_elo)
        ratings[match.home_team], ratings[match.away_team] = elo_engine.update_ratings(
            home_rating, away_rating, match.home_goals, match.away_goals, match.is_neutral
        )
        form.setdefault(match.home_team, []).append(
            3.0 if match.home_goals > match.away_goals else (1.0 if match.home_goals == match.away_goals else 0.0)
        )
        form.setdefault(match.away_team, []).append(
            3.0 if match.away_goals > match.home_goals else (1.0 if match.home_goals == match.away_goals else 0.0)
        )
        form[match.home_team] = form[match.home_team][-5:]
        form[match.away_team] = form[match.away_team][-5:]
    return records


def _raw_model_records(
    model: DixonColesModel,
    matches: Sequence[MatchData],
    *,
    competition_aware: bool = True,
) -> List[Tuple[Dict[str, float], str]]:
    records: List[Tuple[Dict[str, float], str]] = []
    for match in matches:
        home, away, _ = model.predict_lambdas(
            match.home_team, match.away_team, match.is_neutral,
            competition=match.competition if competition_aware else None,
        )
        matrix, _, _ = compute_score_matrix(home, away, model.rho)
        records.extend(_matrix_records(matrix, match))
    return records


def _matrix_records(
    matrix: np.ndarray, match: MatchData
) -> List[Tuple[Dict[str, float], str]]:
    markets = extract_match_markets_from_matrix(matrix)
    result = "HOME" if match.home_goals > match.away_goals else (
        "AWAY" if match.home_goals < match.away_goals else "DRAW"
    )
    total_over = float(sum(
        matrix[i, j]
        for i in range(matrix.shape[0])
        for j in range(matrix.shape[1])
        if i + j > 2.5
    ))
    btts_yes = float(matrix[1:, 1:].sum())
    exact = (
        float(matrix[match.home_goals, match.away_goals])
        if match.home_goals < matrix.shape[0] and match.away_goals < matrix.shape[1]
        else 0.0
    )
    probabilities = markets["1N2"]
    return [
        ({
            "p_home": float(probabilities["home"]),
            "p_draw": float(probabilities["draw"]),
            "p_away": float(probabilities["away"]),
            "p_over_2_5": total_over,
            "p_btts_yes": btts_yes,
            "p_exact_score": exact,
            "y_over_2_5": float(match.home_goals + match.away_goals > 2.5),
            "y_btts_yes": float(match.home_goals > 0 and match.away_goals > 0),
            "y_exact_score": True,
            "home_goals": float(match.home_goals),
            "away_goals": float(match.away_goals),
            "score_grid_size": float(matrix.shape[0]),
        }, result)
    ]


def _baseline_records(
    training: Sequence[MatchData],
    test: Sequence[MatchData],
    candidate_records: Sequence[Tuple[Dict[str, float], str]],
) -> List[Tuple[Dict[str, float], str]]:
    outcome_counts = np.ones(3, dtype=float)
    over_count = 1.0
    under_count = 1.0
    btts_count = 1.0
    no_btts_count = 1.0
    exact_counts: Dict[Tuple[int, int], float] = {}
    league_counts: Dict[str, np.ndarray] = {}
    grid_size = int(candidate_records[0][0]["score_grid_size"])
    for row in training:
        outcome_index = 0 if row.home_goals > row.away_goals else (
            2 if row.home_goals < row.away_goals else 1
        )
        outcome_counts[outcome_index] += 1
        if row.home_goals + row.away_goals > 2.5:
            over_count += 1
        else:
            under_count += 1
        if row.home_goals > 0 and row.away_goals > 0:
            btts_count += 1
        else:
            no_btts_count += 1
        score = (row.home_goals, row.away_goals)
        exact_counts[score] = exact_counts.get(score, 0.0) + 1.0
        league = str(getattr(row, "competition", "unknown") or "unknown")
        if league != "unknown":
            counts = league_counts.setdefault(league, np.ones(7, dtype=float))
            counts[outcome_index] += 1
            counts[3 if row.home_goals + row.away_goals > 2.5 else 4] += 1
            counts[5 if row.home_goals > 0 and row.away_goals > 0 else 6] += 1
    outcome_probabilities = outcome_counts / outcome_counts.sum()
    over_probability = over_count / (over_count + under_count)
    btts_probability = btts_count / (btts_count + no_btts_count)
    exact_denominator = len(training) + grid_size * grid_size
    result = []
    for index, (record, test_match) in enumerate(zip(candidate_records, test)):
        outcomes = outcome_probabilities.copy()
        over = over_probability
        btts = btts_probability
        league = str(getattr(test_match, "competition", "unknown") or "unknown")
        league_count = league_counts.get(league)
        if league_count is not None:
            n = max(0, int(league_count[:3].sum() - 3))
            shrink = n / (n + 40.0)
            league_outcomes = league_count[:3] / league_count[:3].sum()
            outcomes = shrink * league_outcomes + (1.0 - shrink) * outcome_probabilities
            league_over = league_count[3] / (league_count[3] + league_count[4])
            over = shrink * league_over + (1.0 - shrink) * over_probability
            league_btts = league_count[5] / (league_count[5] + league_count[6])
            btts = shrink * league_btts + (1.0 - shrink) * btts_probability
        result.append(({
            "p_home": float(outcomes[0]),
            "p_draw": float(outcomes[1]),
            "p_away": float(outcomes[2]),
            "p_over_2_5": float(over),
            "p_btts_yes": float(btts),
            "p_exact_score": (
                exact_counts.get(
                    (int(record[0]["home_goals"]), int(record[0]["away_goals"])), 0.0
                ) + 1.0
            ) / exact_denominator,
            "y_over_2_5": record[0]["y_over_2_5"],
            "y_btts_yes": record[0]["y_btts_yes"],
            "y_exact_score": record[0]["y_exact_score"],
            "home_goals": record[0]["home_goals"],
            "away_goals": record[0]["away_goals"],
            "score_grid_size": record[0]["score_grid_size"],
        }, record[1]))
    return result


def _paired_loss_delta(
    first: Sequence[Tuple[Dict[str, float], str]],
    second: Sequence[Tuple[Dict[str, float], str]],
) -> Tuple[float, float]:
    """Écart de log loss 1N2 apparié match par match (first - second)."""
    labels = {"HOME": 0, "DRAW": 1, "AWAY": 2}
    keys = ("p_home", "p_draw", "p_away")
    differences: List[float] = []
    for (row_a, outcome_a), (row_b, outcome_b) in zip(first, second):
        loss_a = -np.log(max(float(row_a[keys[labels[outcome_a]]]), 1e-12))
        loss_b = -np.log(max(float(row_b[keys[labels[outcome_b]]]), 1e-12))
        differences.append(loss_a - loss_b)
    values = np.asarray(differences, dtype=float)
    if values.size == 0:
        return 0.0, 0.0
    delta = float(values.mean())
    stderr = (
        float(values.std(ddof=1) / np.sqrt(values.size))
        if values.size > 1 else 0.0
    )
    return round(delta, 6), round(stderr, 6)


def _summarize(records: Sequence[Tuple[Dict[str, float], str]]) -> Dict[str, object]:
    outcomes = [outcome for _, outcome in records]
    vectors = [[row["p_home"], row["p_draw"], row["p_away"]] for row, _ in records]
    labels = {"HOME": 0, "DRAW": 1, "AWAY": 2}
    one_n_two_losses = np.asarray([
        -np.log(max(vector[labels[outcome]], 1e-12))
        for vector, outcome in zip(vectors, outcomes)
    ], dtype=float)
    one_n_two_log_loss = float(one_n_two_losses.mean())
    # Dispersion des pertes par match : elle donne l'erreur-type de la moyenne,
    # donc l'ampleur du bruit quand on compare deux mesures non appariées.
    one_n_two_log_loss_std = (
        float(one_n_two_losses.std(ddof=1)) if one_n_two_losses.size > 1 else 0.0
    )
    one_n_two_log_loss_stderr = one_n_two_log_loss_std / float(
        np.sqrt(max(one_n_two_losses.size, 1))
    )
    one_n_two_brier = float(np.mean([
        sum((probability - float(index == labels[outcome])) ** 2
            for index, probability in enumerate(vector))
        for vector, outcome in zip(vectors, outcomes)
    ]))
    rps = float(np.mean([
        calculate_rps(vector[0], vector[1], vector[2], outcome)
        for vector, outcome in zip(vectors, outcomes)
    ]))
    ece = calculate_multiclass_ece(vectors, outcomes, n_bins=10, adaptive=True)["global_ece"]
    over_losses = []
    over_briers = []
    btts_losses = []
    btts_briers = []
    exact_losses = []
    for row, _ in records:
        for probability_key, target_key, losses, briers in (
            ("p_over_2_5", "y_over_2_5", over_losses, over_briers),
            ("p_btts_yes", "y_btts_yes", btts_losses, btts_briers),
        ):
            probability = float(np.clip(row[probability_key], 1e-12, 1.0 - 1e-12))
            target = row[target_key]
            losses.append(-np.log(probability if target else 1.0 - probability))
            briers.append((probability - target) ** 2)
        exact_probability = max(float(row["p_exact_score"]), 1e-12)
        exact_losses.append(-np.log(exact_probability))
    return {
        "sample_size": len(records),
        "one_x_two": {
            "log_loss": round(one_n_two_log_loss, 6),
            "log_loss_std": round(one_n_two_log_loss_std, 6),
            "log_loss_stderr": round(one_n_two_log_loss_stderr, 6),
            "brier": round(one_n_two_brier, 6),
            "rps": round(rps, 6),
            "ece": round(float(ece), 6),
        },
        "over_2_5": {
            "log_loss": round(float(np.mean(over_losses)), 6),
            "brier": round(float(np.mean(over_briers)), 6),
        },
        "both_teams_to_score": {
            "log_loss": round(float(np.mean(btts_losses)), 6),
            "brier": round(float(np.mean(btts_briers)), 6),
        },
        "exact_score": {"log_loss": round(float(np.mean(exact_losses)), 6)},
    }
