"""Activites Temporal du reglement d'un pronostic 1X2 (service Python ai-service).

Chaque activite enveloppe une fonction existante de ai-service et se contente
de lui passer des dictionnaires JSON. Les imports de l'application sont faits
dans le corps des fonctions : check.py charge ce module sans numpy ni scipy.
Les charges utiles ne contiennent aucun secret (ni cle, ni jeton, ni hash).
"""
from __future__ import annotations

import math
import sys
from pathlib import Path
from typing import Any, Dict

from temporalio import activity

AI_SERVICE_DIR = Path(__file__).resolve().parents[1] / "ai-service"


def _ai_service_on_path() -> None:
    """Rend ``app.core.*`` importable depuis la racine du depot."""
    path = str(AI_SERVICE_DIR)
    if path not in sys.path:
        sys.path.insert(0, path)


@activity.defn
def devig_bookmaker_odds(payload: Dict[str, Any]) -> Dict[str, Any]:
    """Etape 1 : retire la marge du bookmaker de la cote 1X2.

    Fonction existante : app.core.devig.devig_odds.
    """
    _ai_service_on_path()
    from app.core.devig import devig_odds

    return devig_odds(list(payload["odds"]), payload.get("method", "shin"))


@activity.defn
def build_score_grid(payload: Dict[str, Any]) -> Dict[str, Any]:
    """Etape 2 : construit la grille de scores Dixon-Coles.

    Fonction existante : app.core.dixon_coles.compute_score_matrix.
    """
    _ai_service_on_path()
    from app.core.dixon_coles import compute_score_matrix

    matrix, residual_mass, max_goals = compute_score_matrix(
        float(payload["lambda_home"]),
        float(payload["lambda_away"]),
        float(payload.get("rho", 0.0)),
    )
    return {
        "match_id": payload.get("match_id"),
        "max_goals": int(max_goals),
        "truncated_mass": float(residual_mass),
        "grid": [[float(cell) for cell in row] for row in matrix],
    }


@activity.defn
def extract_market_probabilities(payload: Dict[str, Any]) -> Dict[str, Any]:
    """Etape 3 : lit les marches publies depuis la grille de scores.

    Fonction existante : app.core.dixon_coles.extract_match_markets_from_matrix.
    """
    _ai_service_on_path()
    import numpy as np
    from app.core.dixon_coles import extract_match_markets_from_matrix

    grid = np.asarray(payload["grid"], dtype=float)
    markets = extract_match_markets_from_matrix(grid)
    return {
        "match_id": payload.get("match_id"),
        "1N2": markets["1N2"],
        "double_chance": markets["double_chance"],
        "btts": markets["btts"],
        "totals": markets["totals"],
        "top_scores": markets["top_scores"],
    }


@activity.defn
def settle_prediction(payload: Dict[str, Any]) -> Dict[str, Any]:
    """Etape 4 : note le pronostic du modele et la cote du marche sur le resultat.

    Fonctions existantes : app.core.metrics.calculate_rps, calculate_log_loss,
    calculate_brier_multiclass.
    """
    _ai_service_on_path()
    from app.core.metrics import (
        calculate_brier_multiclass,
        calculate_log_loss,
        calculate_rps,
    )

    outcome = str(payload["outcome"])

    def score(probabilities: Any) -> Dict[str, float]:
        p_home, p_draw, p_away = (float(value) for value in probabilities[:3])
        return {
            "rps": round(calculate_rps(p_home, p_draw, p_away, outcome), 6),
            "log_loss": round(calculate_log_loss(p_home, p_draw, p_away, outcome), 6),
            "brier": round(calculate_brier_multiclass(p_home, p_draw, p_away, outcome), 6),
        }

    model = score(payload["model_probabilities"])
    market = score(payload["market_probabilities"])
    return {
        "match_id": payload.get("match_id"),
        "outcome": outcome,
        "model": model,
        "market": market,
        "model_brier_better": bool(
            math.isfinite(model["brier"])
            and math.isfinite(market["brier"])
            and model["brier"] < market["brier"]
        ),
    }