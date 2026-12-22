"""Test du workflow sur un serveur Temporal local, avec un echec retente.

Lancement (depuis la racine du depot) :
    python temporal/check.py

Les activites de test sont des doublures : aucun service reel n'est appele et
les dependances de l'application (numpy, scipy) ne sont pas necessaires.
La doublure de l'etape 3 leve une erreur au premier appel, puis repond :
le workflow doit malgre tout se terminer et l'activite doit compter 2 appels.
"""
from __future__ import annotations

try:
    import temporalio  # noqa: F401
except ImportError:
    # Lance hors du .venv : on se relance avec l'interpreteur du .venv du projet.
    import os
    import subprocess
    import sys
    from pathlib import Path

    _script = Path(__file__).resolve()
    _venv_python = _script.parents[1] / (
        os.path.join(".venv", "Scripts", "python.exe") if os.name == "nt" else os.path.join(".venv", "bin", "python")
    )
    if not _venv_python.exists():
        raise SystemExit(
            "temporalio est absent et le .venv du projet est introuvable : "
            "creez .venv puis installez ai-service/requirements.txt."
        )
    if os.name == "nt":
        raise SystemExit(subprocess.call([str(_venv_python), str(_script), *sys.argv[1:]]))
    os.execv(str(_venv_python), [str(_venv_python), str(_script), *sys.argv[1:]])

import asyncio
import math
from datetime import timedelta
from typing import Any, Dict

from temporalio import activity
from temporalio.testing import WorkflowEnvironment
from temporalio.worker import Worker

from workflows import TASK_QUEUE, PredictionSettlementWorkflow

CALLS = {"devig_bookmaker_odds": 0, "build_score_grid": 0, "extract_market_probabilities": 0, "settle_prediction": 0}

REQUEST = {
    "match_id": "check-1x2-001",
    "odds": [1.85, 3.40, 4.20],
    "method": "shin",
    "lambda_home": 1.65,
    "lambda_away": 1.05,
    "rho": -0.04,
    "outcome": "HOME",
}

GRID = [[0.08, 0.03], [0.12, 0.77]]


@activity.defn(name="devig_bookmaker_odds")
async def fake_devig_bookmaker_odds(payload: Dict[str, Any]) -> Dict[str, Any]:
    CALLS["devig_bookmaker_odds"] += 1
    return {
        "method": payload.get("method", "shin"),
        "input_odds": payload["odds"],
        "overround": 0.074,
        "true_probabilities": [0.52, 0.27, 0.21],
        "fair_odds": [1.9231, 3.7037, 4.7619],
    }


@activity.defn(name="build_score_grid")
async def fake_build_score_grid(payload: Dict[str, Any]) -> Dict[str, Any]:
    CALLS["build_score_grid"] += 1
    return {
        "match_id": payload.get("match_id"),
        "max_goals": 1,
        "truncated_mass": 0.0,
        "grid": GRID,
    }


@activity.defn(name="extract_market_probabilities")
async def fake_extract_market_probabilities(payload: Dict[str, Any]) -> Dict[str, Any]:
    CALLS["extract_market_probabilities"] += 1
    if CALLS["extract_market_probabilities"] == 1:
        raise RuntimeError("Panne simulee : service des marches indisponible au premier appel.")
    return {
        "match_id": payload.get("match_id"),
        "1N2": {
            "home": 0.5,
            "draw": 0.27,
            "away": 0.23,
            "fair_odds": {"home": 2.0, "draw": 3.704, "away": 4.348},
        },
        "double_chance": {"1X": 0.77, "X2": 0.5, "12": 0.73},
        "btts": {"yes": 0.62, "no": 0.38},
        "totals": {"over_2_5": 0.55, "under_2_5": 0.45},
        "top_scores": [{"score": "1-1", "p": 0.77}, {"score": "1-0", "p": 0.12}],
    }


@activity.defn(name="settle_prediction")
async def fake_settle_prediction(payload: Dict[str, Any]) -> Dict[str, Any]:
    CALLS["settle_prediction"] += 1
    outcome = str(payload["outcome"])

    def score(probabilities: Any) -> Dict[str, float]:
        p_home, p_draw, p_away = (float(value) for value in probabilities[:3])
        hit = {"HOME": p_home, "DRAW": p_draw, "AWAY": p_away}[outcome]
        o_home, o_draw, o_away = (
            (1.0, 0.0, 0.0) if outcome == "HOME" else ((0.0, 1.0, 0.0) if outcome == "DRAW" else (0.0, 0.0, 1.0))
        )
        return {
            "rps": round(0.5 * ((p_home - o_home) ** 2 + ((p_home + p_draw) - (o_home + o_draw)) ** 2), 6),
            "log_loss": round(-math.log(hit), 6),
            "brier": round((p_home - o_home) ** 2 + (p_draw - o_draw) ** 2 + (p_away - o_away) ** 2, 6),
        }

    model = score(payload["model_probabilities"])
    market = score(payload["market_probabilities"])
    return {
        "match_id": payload.get("match_id"),
        "outcome": outcome,
        "model": model,
        "market": market,
        "model_brier_better": bool(model["brier"] < market["brier"]),
    }


async def main() -> Dict[str, Any]:
    async with await WorkflowEnvironment.start_local(
        dev_server_download_version="v1.10.1",
        dev_server_startup_timeout=timedelta(minutes=1),
    ) as env:
        async with Worker(
            env.client,
            task_queue=TASK_QUEUE,
            workflows=[PredictionSettlementWorkflow],
            activities=[
                fake_devig_bookmaker_odds,
                fake_build_score_grid,
                fake_extract_market_probabilities,
                fake_settle_prediction,
            ],
        ):
            result = await env.client.execute_workflow(
                PredictionSettlementWorkflow.run,
                REQUEST,
                id="check-settlement-001",
                task_queue=TASK_QUEUE,
            )

    # Le workflow est termine : execute_workflow a rendu son resultat.
    assert result["match_id"] == "check-1x2-001", result
    assert result["market_1n2"]["home"] == 0.5, result
    assert result["fair_odds"] == [1.9231, 3.7037, 4.7619], result
    assert result["settlement"]["outcome"] == "HOME", result
    assert result["settlement"]["model"]["brier"] == 0.3758, result

    # L'etape 3 a echoue une fois puis a ete retentee avec succes.
    assert CALLS["extract_market_probabilities"] == 2, CALLS
    assert CALLS["devig_bookmaker_odds"] == 1, CALLS
    assert CALLS["build_score_grid"] == 1, CALLS
    assert CALLS["settle_prediction"] == 1, CALLS

    print("OK : workflow termine apres un echec retente a l'etape extract_market_probabilities.")
    print(f"Appels par activite : {CALLS}")
    print(f"Resultat : {result['settlement']}")
    return result


if __name__ == "__main__":
    asyncio.run(main())