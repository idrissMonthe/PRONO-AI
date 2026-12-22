"""Choisit les poids du 1N2 publié par validation chronologique.

Le prédicteur de production combine quatre sources avec des constantes figées :

    0.65 * Dixon-Coles (spécialistes mélangés à 45 %)
  + 0.25 * Elo
  + 0.10 * forme
  puis le marché (100 % pour PD, 25 % par défaut, 60 % si historique mince)

Aucune de ces valeurs n'a été mesurée : le payload d'entraînement ne contient
pas de cotes historiques. Ce script les remplace par un choix mesuré :

* mêmes fenêtres expansives que `backtest_walkforward.py` : un modèle n'est
  entraîné que sur des matchs strictement antérieurs ;
* tous les matchs d'une même journée sont prédits avant l'ajout de leurs
  résultats à l'historique ;
* les poids sont choisis sur la fenêtre de validation, jamais sur le test ;
* le test est noté une seule fois, avec le test de Diebold-Mariano contre les
  constantes de production ;
* une variante par compétition est aussi mesurée, mais reste un rapport tant
  qu'aucun gain significatif n'est établi.

Deux modes :

* ``blend`` : poids Dixon-Coles / Elo / forme, poids des spécialistes, poids du
  marché (étape 1 et 3) ;
* ``dc`` : hyperparamètres Dixon-Coles (décroissance ``xi`` et régularisation
  L2) par compétition (étape 2). ``rho`` est estimé par le modèle, pas réglé.

Usage
-----
    python -m scripts.tune_blend_weights \
        --dataset /app/data/backtest-dataset.json \
        --mode blend \
        --output-json /app/data/blend-tuning.json \
        --output-md ../docs/backtests/blend-tuning.md
"""

from __future__ import annotations

import argparse
import json
import math
import sys
from collections import defaultdict
from dataclasses import dataclass
from datetime import date, datetime, timezone
from pathlib import Path
from typing import Dict, List, Optional, Sequence, Tuple

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import numpy as np

from app.core.dixon_coles import (
    compute_score_matrix,
    extract_match_markets_from_matrix,
    reconcile_score_matrices,
)
from app.core.elo import EloEngine
from app.core.market_weight import (
    DEFAULT_MARKET_WEIGHT,
    MARKET_WEIGHT_BY_COMPETITION,
    SPARSE_MARKET_WEIGHT,
    market_weight_for,
)
from app.core.market_specialists import MarketSpecialists
from app.core.metrics import diebold_mariano_test
from app.core.poisson_regressor import DixonColesModel
from scripts.backtest_walkforward import BacktestMatch, load_dataset, to_training_rows

# Constantes réellement servies par `app/main.py`. Elles restent la référence :
# le tuner ne les remplace pas, il mesure si un autre choix gagne.
PRODUCTION_BLEND = {"structural": 0.65, "elo": 0.25, "form": 0.10}
PRODUCTION_SPECIALIST_WEIGHT = 0.45
PRODUCTION_RECONCILIATION = {"outcome": 0.15, "goals": 0.15, "btts": 0.10, "exact_score": 0.05}
PRODUCTION_MARKET_WEIGHT = DEFAULT_MARKET_WEIGHT
PRODUCTION_SPARSE_MARKET_WEIGHT = SPARSE_MARKET_WEIGHT
PRODUCTION_DC = {"xi": 0.0019, "l2_reg": 0.01, "rho": -0.04}
OUTCOME_INDEX = {"HOME": 0, "DRAW": 1, "AWAY": 2}

ELO_K_FACTOR = 20.0
ELO_HOME_ADVANTAGE = 65.0
ELO_DEFAULT = 1500.0


@dataclass
class BlendRow:
    index: int
    match_date: date
    competition: str
    outcome: str
    structural: np.ndarray
    specialist: np.ndarray
    elo: np.ndarray
    form: np.ndarray
    market: Optional[np.ndarray]
    sparse: bool

    @property
    def outcome_index(self) -> int:
        return OUTCOME_INDEX[self.outcome]


def one_x_two(matrix: np.ndarray) -> np.ndarray:
    markets = extract_match_markets_from_matrix(matrix)["1N2"]
    row = np.array([markets["home"], markets["draw"], markets["away"]], dtype=float)
    return row / float(row.sum())


def _normalize(row: Sequence[float]) -> np.ndarray:
    values = np.clip(np.asarray(row, dtype=float), 1e-12, 1.0)
    return values / float(values.sum())


def blend_grid(step: float) -> List[Tuple[float, float, float]]:
    """Poids (structurel, Elo, forme) qui somment à 1."""
    values = [round(step * index, 6) for index in range(int(round(1.0 / step)) + 1)]
    grid: List[Tuple[float, float, float]] = []
    for structural in values:
        for elo in values:
            form = round(1.0 - structural - elo, 6)
            if form < -1e-9:
                break
            grid.append((structural, elo, max(0.0, form)))
    return grid


def parse_floats(values: str) -> List[float]:
    return [float(value) for value in str(values).split(",") if value.strip()]


def elo_row(ratings: Dict[str, float], match: BacktestMatch, engine: EloEngine) -> np.ndarray:
    probabilities = engine.predict_1n2(
        ratings.get(match.home_team, engine.default_elo),
        ratings.get(match.away_team, engine.default_elo),
        False,
    )
    return _normalize([probabilities["home"], probabilities["draw"], probabilities["away"]])


def form_row(form: Dict[str, List[float]], match: BacktestMatch) -> np.ndarray:
    """Même mapping que le prédicteur de production."""
    home_form = float(np.mean(form.get(match.home_team, [1.0]))) / 3.0
    away_form = float(np.mean(form.get(match.away_team, [1.0]))) / 3.0
    delta = float(np.clip(home_form - away_form, -1.0, 1.0))
    home = float(np.clip(0.33 + 0.18 * delta, 0.10, 0.70))
    away = float(np.clip(0.33 - 0.18 * delta, 0.10, 0.70))
    draw = max(0.0, 1.0 - home - away)
    return _normalize([home, draw, away])


def update_elo_and_form(
    ratings: Dict[str, float],
    form: Dict[str, List[float]],
    match: BacktestMatch,
    engine: EloEngine,
) -> None:
    new_home, new_away = engine.update_ratings(
        ratings.get(match.home_team, engine.default_elo),
        ratings.get(match.away_team, engine.default_elo),
        match.home_goals,
        match.away_goals,
        is_neutral=False,
    )
    ratings[match.home_team] = new_home
    ratings[match.away_team] = new_away
    home_points = 3.0 if match.home_goals > match.away_goals else (1.0 if match.home_goals == match.away_goals else 0.0)
    away_points = 3.0 if match.away_goals > match.home_goals else (1.0 if match.home_goals == match.away_goals else 0.0)
    form.setdefault(match.home_team, []).append(home_points)
    form.setdefault(match.away_team, []).append(away_points)
    form[match.home_team] = form[match.home_team][-5:]
    form[match.away_team] = form[match.away_team][-5:]


def build_blend_rows(
    matches: Sequence[BacktestMatch],
    min_train: int,
    refit_every: int,
) -> List[BlendRow]:
    """Prédit chaque journée avant d'ajouter ses résultats à l'historique."""
    engine = EloEngine(k_factor=ELO_K_FACTOR, default_home_adv=ELO_HOME_ADVANTAGE, default_elo=ELO_DEFAULT)
    ratings: Dict[str, float] = {}
    form: Dict[str, List[float]] = {}
    model: Optional[DixonColesModel] = None
    specialists: Optional[MarketSpecialists] = None
    rows: List[BlendRow] = []
    next_refit_index = min_train

    start = 0
    while start < len(matches):
        end = start + 1
        while end < len(matches) and matches[end].match_date == matches[start].match_date:
            end += 1

        match_date = matches[start].match_date
        if start >= min_train and (model is None or start >= next_refit_index):
            history = matches[:start]
            candidate = DixonColesModel(**PRODUCTION_DC)
            try:
                candidate.fit(to_training_rows(history, match_date))
                fitted_specialists = MarketSpecialists()
                fitted_specialists.fit(to_training_rows(history, match_date))
            except (RuntimeError, ValueError, FloatingPointError):
                candidate = None
                fitted_specialists = None
            if candidate is not None and fitted_specialists is not None:
                model, specialists = candidate, fitted_specialists
            next_refit_index = start + refit_every

        if start >= min_train and model is not None and specialists is not None:
            counts = model.team_match_counts
            for index in range(start, end):
                match = matches[index]
                lambda_home, lambda_away, _ = model.predict_lambdas(
                    match.home_team, match.away_team, competition=match.competition
                )
                base_matrix, _, _ = compute_score_matrix(lambda_home, lambda_away, model.rho)
                specialist_matrices = specialists.predict(base_matrix, match.home_team, match.away_team)
                reconciled = reconcile_score_matrices(
                    base_matrix, specialist_matrices, PRODUCTION_RECONCILIATION
                )
                rows.append(
                    BlendRow(
                        index=index,
                        match_date=match.match_date,
                        competition=match.competition,
                        outcome=outcome_label(match),
                        structural=one_x_two(base_matrix),
                        specialist=one_x_two(0.55 * base_matrix + 0.45 * reconciled),
                        elo=elo_row(ratings, match, engine),
                        form=form_row(form, match),
                        market=(
                            np.asarray(match.market_probabilities, dtype=float)
                            if match.market_probabilities is not None
                            else None
                        ),
                        sparse=(
                            counts.get(match.home_team, 0) < 5
                            or counts.get(match.away_team, 0) < 5
                        ),
                    )
                )

        for index in range(start, end):
            update_elo_and_form(ratings, form, matches[index], engine)
        start = end

    return rows


def date_boundary_index(matches: Sequence[BacktestMatch], target_index: int) -> int:
    """Snap a split index backward so a kickoff date is never split in two."""
    while (
        0 < target_index < len(matches)
        and matches[target_index].match_date == matches[target_index - 1].match_date
    ):
        target_index -= 1
    return target_index


def outcome_label(match: BacktestMatch) -> str:
    if match.home_goals > match.away_goals:
        return "HOME"
    if match.home_goals == match.away_goals:
        return "DRAW"
    return "AWAY"


def blend_losses(
    rows: Sequence[BlendRow],
    blend: Tuple[float, float, float],
    specialist_weight: float,
    market_weight: float,
    available_only: bool = True,
) -> List[float]:
    """Log loss par match pour un jeu de poids.

    ``available_only`` restreint aux lignes qui ont une cote 1N2 : c'est le seul
    sous-ensemble où le poids de marché peut être comparé.
    """
    losses: List[float] = []
    for row in rows:
        if row.market is None:
            if available_only:
                continue
            probability = _published_probability(row, blend, specialist_weight, 0.0)
        else:
            probability = _published_probability(row, blend, specialist_weight, market_weight)
        losses.append(-math.log(max(1e-12, float(probability[row.outcome_index]))))
    return losses


def _published_probability(
    row: BlendRow,
    blend: Tuple[float, float, float],
    specialist_weight: float,
    market_weight: float,
) -> np.ndarray:
    structural = _normalize(row.structural)
    if specialist_weight > 0:
        structural = _normalize(
            (1.0 - specialist_weight) * structural + specialist_weight * row.specialist
        )
    combined = _normalize(
        blend[0] * structural + blend[1] * row.elo + blend[2] * row.form
    )
    if row.market is not None and market_weight > 0:
        combined = _normalize((1.0 - market_weight) * combined + market_weight * row.market)
    return combined


def production_losses(rows: Sequence[BlendRow], available_only: bool = True) -> List[float]:
    losses: List[float] = []
    for row in rows:
        market_weight = 0.0
        if row.market is not None:
            market_weight = market_weight_for(row.competition, row.sparse)
        if row.market is None and available_only:
            continue
        probability = _published_probability(
            row,
            (PRODUCTION_BLEND["structural"], PRODUCTION_BLEND["elo"], PRODUCTION_BLEND["form"]),
            PRODUCTION_SPECIALIST_WEIGHT,
            market_weight,
        )
        losses.append(-math.log(max(1e-12, float(probability[row.outcome_index]))))
    return losses


def production_score(rows: Sequence[BlendRow]) -> Dict[str, object]:
    """Score des constantes servies, avec la règle de marché du service."""
    losses = production_losses(rows)
    if not losses:
        return {"sample_size": 0}
    return {
        "sample_size": len(losses),
        "log_loss": round(float(np.mean(losses)), 6),
        "rule": "PD: 100 %; sinon 25 % (60 % si historique mince)",
        "per_match_log_losses": [round(float(value), 6) for value in losses],
    }


def search_weights(
    rows: Sequence[BlendRow],
    blends: Sequence[Tuple[float, float, float]],
    specialist_weights: Sequence[float],
    market_weights: Sequence[float],
) -> Dict[str, object]:
    """Choisit les poids qui minimisent la log loss de validation."""
    candidates = [row for row in rows if row.market is not None]
    if not candidates:
        return {"sample_size": 0, "weights": None}
    outcomes = np.array([row.outcome_index for row in candidates], dtype=np.int64)

    best: Optional[Tuple[float, Dict[str, float], np.ndarray]] = None
    market = np.array([row.market for row in candidates], dtype=float)
    elo = np.array([row.elo for row in candidates], dtype=float)
    form = np.array([row.form for row in candidates], dtype=float)
    structural_by_weight = {
        specialist_weight: np.array(
            [
                _normalize(
                    (1.0 - specialist_weight) * row.structural + specialist_weight * row.specialist
                )
                for row in candidates
            ],
            dtype=float,
        )
        for specialist_weight in specialist_weights
    }
    for blend in blends:
        for specialist_weight in specialist_weights:
            structural = structural_by_weight[specialist_weight]
            model = np.clip(
                blend[0] * structural + blend[1] * elo + blend[2] * form, 1e-12, 1.0
            )
            model = model / model.sum(axis=1, keepdims=True)
            for market_weight in market_weights:
                combined = (1.0 - market_weight) * model + market_weight * market
                combined = np.clip(combined, 1e-12, 1.0)
                combined = combined / combined.sum(axis=1, keepdims=True)
                losses = -np.log(combined[np.arange(len(candidates)), outcomes])
                mean_loss = float(losses.mean())
                if best is None or mean_loss < best[0]:
                    best = (
                        mean_loss,
                        {
                            "structural": blend[0],
                            "elo": blend[1],
                            "form": blend[2],
                            "specialist": specialist_weight,
                            "market": market_weight,
                        },
                        losses,
                    )

    assert best is not None
    return {
        "sample_size": len(candidates),
        "log_loss": round(best[0], 6),
        "weights": best[1],
        "per_match_log_losses": [round(float(value), 6) for value in best[2]],
    }


def build_market_curve(
    validation_rows: Sequence[BlendRow],
    test_rows: Sequence[BlendRow],
    blends: Sequence[Tuple[float, float, float]],
    specialist_weights: Sequence[float],
    market_weights: Sequence[float],
) -> Dict[str, object]:
    """Log loss de test pour chaque poids de marché de la grille.

    Pour chaque poids, le meilleur mélange est choisi sur la validation, puis
    noté une fois sur le test. Sert à localiser l'optimum, y compris au-delà de
    la valeur active du service. Aucun poids n'est appliqué.
    """
    production = production_score(test_rows)
    entries: List[Dict[str, object]] = []
    for market_weight in market_weights:
        selection = search_weights(
            validation_rows, blends, specialist_weights, [market_weight]
        )
        weights = selection.get("weights")
        if not isinstance(weights, dict):
            continue
        test = score_weights(test_rows, weights)
        dm = None
        if test.get("sample_size") and production.get("sample_size"):
            dm = diebold_mariano_test(
                production["per_match_log_losses"],  # type: ignore[index]
                test["per_match_log_losses"],  # type: ignore[index]
            )
        entries.append(
            {
                "market_weight": market_weight,
                "weights": weights,
                "validation": {
                    "log_loss": selection["log_loss"],
                    "sample_size": selection["sample_size"],
                },
                "test": {
                    "log_loss": test["log_loss"],
                    "sample_size": test["sample_size"],
                },
                "delta_log_loss": round(
                    float(test.get("log_loss", 0.0)) - float(production.get("log_loss", 0.0)),
                    6,
                ),
                "diebold_mariano_vs_production": dm,
            }
        )
    return {
        "production": {
            "log_loss": production.get("log_loss"),
            "sample_size": production.get("sample_size"),
        },
        "entries": entries,
    }


def score_weights(
    rows: Sequence[BlendRow],
    weights: Dict[str, float],
) -> Dict[str, object]:
    losses = blend_losses(
        rows,
        (weights["structural"], weights["elo"], weights["form"]),
        weights["specialist"],
        weights["market"],
    )
    if not losses:
        return {"sample_size": 0}
    return {
        "sample_size": len(losses),
        "log_loss": round(float(np.mean(losses)), 6),
        "per_match_log_losses": [round(value, 6) for value in losses],
    }


def run_blend(args: argparse.Namespace, matches: Sequence[BacktestMatch]) -> Dict[str, object]:
    with_market = [match for match in matches if match.market_probabilities is not None]
    if len(with_market) < 100:
        raise RuntimeError(
            "Moins de 100 matchs ont une cote 1N2 complète : le réglage des poids est impossible."
        )
    market_with_xg = [
        match for match in with_market if match.home_xg is not None and match.away_xg is not None
    ]

    min_train = max(30, min(int(args.min_train), len(matches) - 20))
    validation_end = min(
        len(matches) - 10,
        min_train + max(10, int(round((len(matches) - min_train) * float(args.validation_share)))),
    )
    validation_end = date_boundary_index(matches, validation_end)

    all_rows = build_blend_rows(matches, min_train, int(args.refit_every))
    validation_rows = [row for row in all_rows if row.index < validation_end]
    test_rows = [row for row in all_rows if row.index >= validation_end]

    blends = blend_grid(float(args.step))
    selection = search_weights(
        validation_rows,
        blends,
        parse_floats(args.specialist_weights),
        parse_floats(args.market_weights),
    )
    weights = selection.get("weights")
    if not isinstance(weights, dict):
        raise RuntimeError("Aucune validation exploitable : le jeu de données est trop petit.")

    test_selected = score_weights(test_rows, weights)
    test_production = {
        "weights": {
            "structural": PRODUCTION_BLEND["structural"],
            "elo": PRODUCTION_BLEND["elo"],
            "form": PRODUCTION_BLEND["form"],
            "specialist": PRODUCTION_SPECIALIST_WEIGHT,
            "market": PRODUCTION_MARKET_WEIGHT,
            "market_by_competition": MARKET_WEIGHT_BY_COMPETITION,
        },
        "sparse_market_weight": PRODUCTION_SPARSE_MARKET_WEIGHT,
        **production_score(test_rows),
    }

    per_competition: Dict[str, object] = {}
    for competition in sorted({row.competition for row in validation_rows}):
        comp_validation = [row for row in validation_rows if row.competition == competition]
        if len([row for row in comp_validation if row.market is not None]) < int(args.min_competition_sample):
            continue
        comp_test = [row for row in test_rows if row.competition == competition]
        if len([row for row in comp_test if row.market is not None]) < 20:
            continue
        comp_selection = search_weights(
            comp_validation,
            blends,
            parse_floats(args.specialist_weights),
            parse_floats(args.market_weights),
        )
        comp_weights = comp_selection.get("weights")
        if not isinstance(comp_weights, dict):
            continue
        selected_score = score_weights(comp_test, comp_weights)
        comp_production_score = production_score(comp_test)
        dm = None
        if selected_score.get("sample_size") and comp_production_score.get("sample_size"):
            dm = diebold_mariano_test(
                comp_production_score["per_match_log_losses"],  # type: ignore[index]
                selected_score["per_match_log_losses"],  # type: ignore[index]
            )
        per_competition[competition] = {
            "selected_weights": comp_weights,
            "validation": {key: value for key, value in comp_selection.items() if key != "per_match_log_losses"},
            "test_selected": {key: value for key, value in selected_score.items() if key != "per_match_log_losses"},
            "test_production": {
                key: value for key, value in comp_production_score.items() if key != "per_match_log_losses"
            },
            "delta_log_loss": round(
                float(selected_score.get("log_loss", 0.0))
                - float(comp_production_score.get("log_loss", 0.0)),
                6,
            ),
            "diebold_mariano_vs_production": dm,
        }

    market_curve = None
    if getattr(args, "market_curve", False):
        market_curve = build_market_curve(
            validation_rows,
            test_rows,
            blends,
            parse_floats(args.specialist_weights),
            parse_floats(args.market_weights),
        )

    dm_global = None
    if test_selected.get("sample_size") and test_production.get("sample_size"):
        dm_global = diebold_mariano_test(
            test_production["per_match_log_losses"],  # type: ignore[index]
            test_selected["per_match_log_losses"],  # type: ignore[index]
        )

    return {
        "mode": "blend",
        "dataset": {
            "matches": len(matches),
            "matches_with_market": len(with_market),
            "first_date": matches[0].match_date.isoformat(),
            "last_date": matches[-1].match_date.isoformat(),
            "market_first_date": with_market[0].match_date.isoformat(),
            "market_last_date": with_market[-1].match_date.isoformat(),
            "market_with_xg": len(market_with_xg),
            "market_odds_kinds": sorted(
                {match.market_odds_kind for match in with_market if match.market_odds_kind}
            ),
            "competitions": sorted({match.competition for match in matches}),
        },
        "protocol": {
            "min_train": min_train,
            "validation_matches": len(validation_rows),
            "test_matches": len(test_rows),
            "validation_start": validation_rows[0].match_date.isoformat() if validation_rows else None,
            "validation_end": validation_rows[-1].match_date.isoformat() if validation_rows else None,
            "test_start": test_rows[0].match_date.isoformat() if test_rows else None,
            "test_end": test_rows[-1].match_date.isoformat() if test_rows else None,
            "refit_every": int(args.refit_every),
            "market_subset_only": True,
            "same_day_leakage": "prevented: predict each date before applying its results",
            "calibration": "Optional live Platt calibration is not included in this offline backtest.",
            "specialist_weights": parse_floats(args.specialist_weights),
            "market_weights": parse_floats(args.market_weights),
            "blend_step": float(args.step),
        },
        "selected": {
            "validation": {key: value for key, value in selection.items() if key != "per_match_log_losses"},
            "weights": weights,
        },
        "test": {
            "selected": {key: value for key, value in test_selected.items() if key != "per_match_log_losses"},
            "production": {key: value for key, value in test_production.items() if key != "per_match_log_losses"},
            "delta_log_loss": round(
                float(test_selected.get("log_loss", 0.0)) - float(test_production.get("log_loss", 0.0)), 6
            ),
            "diebold_mariano_vs_production": dm_global,
        },
        "market_curve": market_curve,
        "per_competition": per_competition,
        "production_constants": {
            "blend": PRODUCTION_BLEND,
            "specialist_weight": PRODUCTION_SPECIALIST_WEIGHT,
            "market_weight": PRODUCTION_MARKET_WEIGHT,
            "sparse_market_weight": PRODUCTION_SPARSE_MARKET_WEIGHT,
            "market_weight_by_competition": MARKET_WEIGHT_BY_COMPETITION,
        },
    }


def run_compare(args: argparse.Namespace, matches: Sequence[BacktestMatch]) -> Dict[str, object]:
    """Note des poids fixes contre la production, sans nouvelle sélection."""
    values = parse_floats(args.weights)
    if len(values) != 5:
        raise ValueError("--weights attend 5 valeurs : structurel, Elo, forme, spécialistes, marché.")
    weights = {
        "structural": values[0],
        "elo": values[1],
        "form": values[2],
        "specialist": values[3],
        "market": values[4],
    }

    min_train = max(30, min(int(args.min_train), len(matches) - 20))
    rows = build_blend_rows(matches, min_train, int(args.refit_every))
    market_rows = [row for row in rows if row.market is not None]
    if len(market_rows) < 100:
        raise RuntimeError(
            f"Seulement {len(market_rows)} prédictions avec une cote 1N2 : la comparaison est trop faible."
        )

    candidate = score_weights(market_rows, weights)
    production = production_score(market_rows)
    dm = diebold_mariano_test(
        production["per_match_log_losses"],  # type: ignore[index]
        candidate["per_match_log_losses"],  # type: ignore[index]
    )

    return {
        "mode": "compare",
        "dataset": {
            "matches": len(matches),
            "matches_with_market": len([m for m in matches if m.market_probabilities is not None]),
            "scored_predictions": candidate["sample_size"],
            "first_date": matches[0].match_date.isoformat(),
            "last_date": matches[-1].match_date.isoformat(),
            "market_odds_kinds": sorted(
                {m.market_odds_kind for m in matches if m.market_odds_kind is not None}
            ),
        },
        "protocol": {
            "min_train": min_train,
            "refit_every": int(args.refit_every),
            "weights": weights,
            "note": "Poids fixes, sans sélection.",
        },
        "candidate": {key: value for key, value in candidate.items() if key != "per_match_log_losses"},
        "production": {key: value for key, value in production.items() if key != "per_match_log_losses"},
        "delta_log_loss": round(
            float(candidate.get("log_loss", 0.0)) - float(production.get("log_loss", 0.0)), 6
        ),
        "diebold_mariano_vs_production": dm,
        "per_competition": {},
    }


def _dc_log_loss(model: DixonColesModel, match: BacktestMatch) -> float:
    lambda_home, lambda_away, _ = model.predict_lambdas(
        match.home_team, match.away_team, competition=match.competition
    )
    matrix, _, _ = compute_score_matrix(lambda_home, lambda_away, model.rho)
    probability = one_x_two(matrix)[OUTCOME_INDEX[outcome_label(match)]]
    return float(-math.log(max(1e-12, probability)))


def run_dc(args: argparse.Namespace, matches: Sequence[BacktestMatch]) -> Dict[str, object]:
    by_competition: Dict[str, List[BacktestMatch]] = defaultdict(list)
    for match in matches:
        by_competition[match.competition].append(match)

    # Grille volontairement courte : chacun de ces modèles est réentraîné sur
    # l'historique complet à chaque bloc. Une grille plus large mesure surtout
    # du bruit sur ces échantillons.
    grid = [
        {"xi": xi, "l2_reg": l2_reg}
        for xi in (0.001, 0.0019, 0.0035)
        for l2_reg in (0.01, 0.05)
    ]
    report: Dict[str, object] = {}
    for competition, competition_matches in sorted(by_competition.items()):
        ordered = sorted(competition_matches, key=lambda item: (item.match_date, item.home_team, item.away_team))
        if len(ordered) < int(args.dc_min_matches):
            continue

        val_start = int(len(ordered) * 0.6)
        test_start = int(len(ordered) * 0.8)
        if test_start - val_start < 20:
            continue

        validation_losses: Dict[int, List[float]] = {index: [] for index in range(len(grid))}
        test_losses: Dict[int, List[float]] = {index: [] for index in range(len(grid))}
        base_index = grid.index({"xi": PRODUCTION_DC["xi"], "l2_reg": PRODUCTION_DC["l2_reg"]})

        for block_start in range(val_start, len(ordered), int(args.dc_refit_every)):
            block = ordered[block_start : block_start + int(args.dc_refit_every)]
            if not block:
                continue
            history = ordered[:block_start]
            if len(history) < int(args.dc_min_matches) // 2:
                continue
            training_rows = to_training_rows(history, block[0].match_date)
            for index, combo in enumerate(grid):
                model = DixonColesModel(xi=combo["xi"], l2_reg=combo["l2_reg"], rho=PRODUCTION_DC["rho"])
                try:
                    model.fit(training_rows)
                except (RuntimeError, ValueError, FloatingPointError):
                    continue
                for match in block:
                    try:
                        loss = _dc_log_loss(model, match)
                    except (ValueError, RuntimeError, FloatingPointError):
                        continue
                    target = test_losses if block_start >= test_start else validation_losses
                    target[index].append(loss)

        eligible = {
            index: values for index, values in validation_losses.items() if len(values) >= 20
        }
        if not eligible:
            continue
        best_index = min(eligible, key=lambda index: float(np.mean(eligible[index])))
        best_test = test_losses.get(best_index, [])
        base_test = test_losses.get(base_index, [])
        dm = None
        if len(best_test) >= 20 and len(base_test) >= 20:
            dm = diebold_mariano_test(base_test, best_test)
        report[competition] = {
            "matches": len(ordered),
            "validation_matches": len(eligible[best_index]),
            "test_matches": len(best_test),
            "selected": grid[best_index],
            "validation_log_loss": round(float(np.mean(eligible[best_index])), 6),
            "production_validation_log_loss": round(float(np.mean(validation_losses[base_index])), 6)
            if validation_losses[base_index]
            else None,
            "test_log_loss": round(float(np.mean(best_test)), 6) if best_test else None,
            "production_test_log_loss": round(float(np.mean(base_test)), 6) if base_test else None,
            "delta_log_loss": round(float(np.mean(best_test)) - float(np.mean(base_test)), 6)
            if best_test and base_test
            else None,
            "diebold_mariano_vs_production": dm,
            "grid": {
                f"xi={grid[index]['xi']},l2={grid[index]['l2_reg']}": {
                    "validation": round(float(np.mean(values)), 6) if values else None,
                    "test": len(test_losses.get(index, [])),
                }
                for index, values in validation_losses.items()
                if values
            },
        }

    return {
        "mode": "dc",
        "dataset": {
            "matches": len(matches),
            "first_date": matches[0].match_date.isoformat(),
            "last_date": matches[-1].match_date.isoformat(),
        },
        "protocol": {
            "validation_share": 0.6,
            "test_share": 0.2,
            "refit_every": int(args.dc_refit_every),
            "min_matches_per_competition": int(args.dc_min_matches),
            "grid": grid,
            "production": PRODUCTION_DC,
        },
        "per_competition": report,
    }


def render_markdown(report: Dict[str, object]) -> str:
    generated = datetime.now(timezone.utc).isoformat()
    lines = [
        "# Réglage mesuré du mélange 1N2 et de Dixon-Coles",
        "",
        f"Généré le {generated} par `ai-service/scripts/tune_blend_weights.py`.",
        "",
        "Aucun poids n'est activé par ce rapport. Il mesure des choix sur une",
        "fenêtre de validation chronologique, puis les note une fois sur le test.",
        "",
    ]
    if report.get("mode") == "compare":
        dataset = report["dataset"]  # type: ignore[index]
        protocol = report["protocol"]  # type: ignore[index]
        candidate = report["candidate"]  # type: ignore[index]
        production = report["production"]  # type: ignore[index]
        dm = report.get("diebold_mariano_vs_production") or {}
        lines += [
            "## Comparaison à poids fixes",
            "",
            f"- Matchs : {dataset['matches']} ({dataset['first_date']} → {dataset['last_date']}).",
            f"- Prédictions avec cote 1N2 : {dataset['scored_predictions']}.",
            f"- Type de cote : {', '.join(dataset['market_odds_kinds']) or 'inconnu'}.",
            f"- Poids testés : {protocol['weights']}.",
            "",
            "| Modèle | Log loss | Échantillon |",
            "| --- | --- | --- |",
            f"| Production (PD 100 %, sinon 25 %, 60 % si historique mince) | {production['log_loss']} | {production['sample_size']} |",
            f"| Poids fixes | {candidate['log_loss']} | {candidate['sample_size']} |",
            "",
            f"Δ log loss : **{report['delta_log_loss']}**.",
            f"Diebold-Mariano : statistique {dm.get('dm_statistic')}, p = {dm.get('p_value')}.",
            "",
            "Aucune sélection n'est faite sur ces matchs : les poids viennent d'une autre",
            "mesure. L'échantillon reste petit, donc le test est peu puissant.",
            "",
        ]
    elif report.get("mode") == "blend":
        dataset = report["dataset"]  # type: ignore[index]
        protocol = report["protocol"]  # type: ignore[index]
        selected = report["selected"]  # type: ignore[index]
        test = report["test"]  # type: ignore[index]
        lines += [
            "## Protocole",
            "",
            f"- Matchs : {dataset['matches']} ({dataset['first_date']} → {dataset['last_date']}).",
            f"- Matchs avec cote 1N2 complète : {dataset['matches_with_market']}.",
            f"- Cotes disponibles : {dataset['market_first_date']} → {dataset['market_last_date']} ; matchs avec cote et xG : {dataset['market_with_xg']}.",
            f"- Type de cote : {', '.join(dataset['market_odds_kinds']) or 'inconnu'} ; dernière série complète pré-match strictement avant le coup d'envoi.",
            f"- Entraînement initial : {protocol['min_train']} ; validation : {protocol['validation_matches']} ; test : {protocol['test_matches']}.",
            f"- Validation : {protocol['validation_start']} → {protocol['validation_end']} ; test : {protocol['test_start']} → {protocol['test_end']}.",
            f"- Réentraînement tous les {protocol['refit_every']} matchs, uniquement sur le passé.",
            "- Chaque journée est prédite avant que ses résultats ne mettent à jour le modèle, Elo ou la forme ; la frontière validation/test respecte aussi les journées.",
            "",
            "## Poids retenus sur la validation",
            "",
            "| Poids | Valeur |",
            "| --- | --- |",
        ]
        for key, value in selected["weights"].items():  # type: ignore[union-attr]
            lines.append(f"| {key} | {value} |")
        lines += [
            "",
            f"Log loss de validation : **{selected['validation']['log_loss']}** "
            f"sur {selected['validation']['sample_size']} matchs.",
            "",
            "## Fenêtre de test",
            "",
            "| Modèle | Log loss | Échantillon |",
            "| --- | --- | --- |",
            f"| Production (PD 100 %, sinon 25 %, 60 % si historique mince) | {test['production']['log_loss']} | {test['production']['sample_size']} |",
            f"| Poids choisis | {test['selected']['log_loss']} | {test['selected']['sample_size']} |",
            "",
            f"Δ log loss (choisi − production) : **{test['delta_log_loss']}**.",
            "",
        ]
        dm = test.get("diebold_mariano_vs_production")
        if isinstance(dm, dict):
            p_value = dm.get("p_value")
            p_text = (
                "p < 0.0001"
                if isinstance(p_value, (int, float)) and p_value < 1e-4
                else f"p = {p_value}"
            )
            lines.append(
                f"Diebold-Mariano : statistique {dm.get('dm_statistic')}, {p_text}."
            )
            lines.append("")
        market_curve = report.get("market_curve") or {}
        curve_entries = market_curve.get("entries") or []
        if curve_entries:
            lines += [
                "## Courbe du poids de marché",
                "",
                "Même découpe : pour chaque poids de la grille, le meilleur mélange est",
                "choisi sur la validation, puis noté une fois sur le test.",
                "",
                "| Poids marché | Log loss validation | Log loss test | Δ test vs production | Test p |",
                "| --- | --- | --- | --- | --- |",
            ]
            for entry in curve_entries:
                dm_curve = entry.get("diebold_mariano_vs_production") or {}
                lines.append(
                    f"| {entry['market_weight']} | {entry['validation']['log_loss']} | "
                    f"{entry['test']['log_loss']} | {entry['delta_log_loss']:+} | "
                    f"{dm_curve.get('p_value', '—')} |"
                )
            lines.append("")
        per_competition = report.get("per_competition") or {}
        if per_competition:
            lines += [
                "## Poids par compétition (mesure, non activés)",
                "",
                "| Compétition | Poids choisis | Δ log loss | Test p | Échantillon test |",
                "| --- | --- | --- | --- | --- |",
            ]
            for competition, entry in per_competition.items():  # type: ignore[union-attr]
                weights = entry["selected_weights"]
                dm_competition = entry.get("diebold_mariano_vs_production") or {}
                lines.append(
                    f"| {competition} | DC {weights['structural']} / Elo {weights['elo']} / "
                    f"forme {weights['form']} / spé. {weights['specialist']} / marché {weights['market']} | "
                    f"{entry['delta_log_loss']:+} | {dm_competition.get('p_value', '—')} | "
                    f"{entry['test_selected']['sample_size']} |"
                )
            lines.append("")
        lines += [
            "## Limites",
            "",
            "- Seuls les matchs avec une cote 1N2 complète sont notés : sans cote, le poids de marché ne peut pas être comparé.",
            "- Le test reste unique et chronologique ; un gain non significatif doit rester inactif.",
            "- La calibration Platt optionnelle de l'API n'est pas appliquée ici.",
            "- Le mélange est noté avant la reprojection sur les buts attendus : l'écart attendu est faible, mais non mesuré ici.",
            "",
        ]
    else:
        dataset = report["dataset"]  # type: ignore[index]
        protocol = report["protocol"]  # type: ignore[index]
        lines += [
            "## Protocole",
            "",
            f"- Matchs : {dataset['matches']} ({dataset['first_date']} → {dataset['last_date']}).",
            f"- Validation : 60 % de l'historique de chaque ligue ; test : les 20 % suivants.",
            f"- Réentraînement tous les {protocol['refit_every']} matchs.",
            "",
            "## Résultats par compétition",
            "",
            "| Compétition | Réglage choisi | Log loss test | Production | Δ | Test p |",
            "| --- | --- | --- | --- | --- | --- |",
        ]
        for competition, entry in sorted((report.get("per_competition") or {}).items()):  # type: ignore[union-attr]
            dm = entry.get("diebold_mariano_vs_production") or {}
            delta = entry['delta_log_loss']
            delta_text = f"{delta:+.4f}" if delta is not None else "—"
            lines.append(
                f"| {competition} | xi={entry['selected']['xi']}, L2={entry['selected']['l2_reg']} | "
                f"{entry['test_log_loss']} | {entry['production_test_log_loss']} | "
                f"{delta_text} | {dm.get('p_value', '—')} |"
            )
        lines.append("")
        lines += [
            "## Limites",
            "",
            "- `rho` est estimé par le modèle ; il n'est pas réglé ici.",
            "- Les réglages par ligue ne sont pas appliqués au modèle servi : ce rapport les mesure seulement.",
            "- Un gain non significatif doit rester inactif.",
            "",
        ]
    return "\n".join(lines)


def main() -> int:
    parser = argparse.ArgumentParser(description="Réglage mesuré du 1N2 publié.")
    parser.add_argument("--dataset", required=True)
    parser.add_argument("--mode", choices=("blend", "dc", "both", "compare"), default="blend")
    parser.add_argument("--weights", default="0.6,0.4,0,0,0.9", help="Mode compare : structurel, Elo, forme, spécialistes, marché.")
    parser.add_argument("--output-json", default="storage/tmp/blend-tuning.json")
    parser.add_argument("--output-md", default="../docs/backtests/blend-tuning.md")
    parser.add_argument("--min-train", type=int, default=300)
    parser.add_argument("--refit-every", type=int, default=100)
    parser.add_argument("--validation-share", type=float, default=0.5)
    parser.add_argument("--step", type=float, default=0.05)
    parser.add_argument("--specialist-weights", default="0,0.15,0.30,0.45,0.60")
    parser.add_argument("--market-weights", default="0,0.15,0.25,0.40,0.60")
    parser.add_argument(
        "--market-curve",
        action="store_true",
        help="Mode blend : note chaque poids de marché de la grille, sans nouvelle sélection finale.",
    )
    parser.add_argument("--min-competition-sample", type=int, default=60)
    parser.add_argument("--dc-min-matches", type=int, default=500)
    parser.add_argument("--dc-refit-every", type=int, default=100)
    parser.add_argument("--render-only", action="store_true", help="Réécrit le Markdown depuis le JSON existant, sans recalcul.")
    args = parser.parse_args()

    if args.render_only:
        report = json.loads(Path(args.output_json).read_text(encoding="utf-8"))
        output_md = Path(args.output_md)
        output_md.parent.mkdir(parents=True, exist_ok=True)
        output_md.write_text(render_markdown(report), encoding="utf-8")
        print(f"md={output_md}")
        return 0

    matches = load_dataset(Path(args.dataset))
    report: Dict[str, object] = {}
    if args.mode == "compare":
        report = run_compare(args, matches)
    elif args.mode in ("blend", "both"):
        report = run_blend(args, matches)
    if args.mode in ("dc", "both"):
        dc_report = run_dc(args, matches)
        if args.mode == "both":
            report["dc"] = dc_report
        else:
            report = dc_report

    output_json = Path(args.output_json)
    output_md = Path(args.output_md)
    output_json.parent.mkdir(parents=True, exist_ok=True)
    output_md.parent.mkdir(parents=True, exist_ok=True)
    output_json.write_text(json.dumps(report, indent=2, ensure_ascii=False), encoding="utf-8")
    output_md.write_text(render_markdown(report), encoding="utf-8")
    print(f"json={output_json} md={output_md}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
