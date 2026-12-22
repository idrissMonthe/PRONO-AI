"""Workflow Temporal : de la cote bookmaker au reglement d'un pronostic 1X2.

Le code du workflow reste deterministe : aucun reseau, aucun fichier, aucune
base. Chaque etape est une activite (activities.py) qui appelle le code
existant du service Python ai-service.
"""
from __future__ import annotations

from datetime import timedelta
from typing import Any, Dict

from temporalio import workflow
from temporalio.common import RetryPolicy

with workflow.unsafe.imports_passed_through():
    import activities

# File d'attente unique partagee par le worker, le starter et le test.
TASK_QUEUE = "pronostia-settlement"

# Un pas qui echoue est retente jusqu'a 5 fois avant de faire echouer le workflow.
ACTIVITY_RETRY_POLICY = RetryPolicy(maximum_attempts=5)

# Delais tres au-dessus du temps reel de chaque fonction (moins d'une seconde) :
# le pas le plus lent (devig Shin, recherche de racine) a droit a 30 secondes.
REAL_ACTIVITY_TIMEOUT = timedelta(seconds=30)


@workflow.defn
class PredictionSettlementWorkflow:
    """Enchaine les 4 activites du reglement d'un pronostic 1X2."""

    @workflow.run
    async def run(self, request: Dict[str, Any]) -> Dict[str, Any]:
        match_id = request.get("match_id")

        # 1. Cote bookmaker -> probabilites hors marge.
        fair_line = await workflow.execute_activity(
            activities.devig_bookmaker_odds,
            {
                "odds": request["odds"],
                "method": request.get("method", "shin"),
            },
            start_to_close_timeout=REAL_ACTIVITY_TIMEOUT,
            retry_policy=ACTIVITY_RETRY_POLICY,
        )

        # 2. Buts attendus -> grille de scores Dixon-Coles.
        score_grid = await workflow.execute_activity(
            activities.build_score_grid,
            {
                "match_id": match_id,
                "lambda_home": request["lambda_home"],
                "lambda_away": request["lambda_away"],
                "rho": request.get("rho", -0.04),
            },
            start_to_close_timeout=REAL_ACTIVITY_TIMEOUT,
            retry_policy=ACTIVITY_RETRY_POLICY,
        )

        # 3. Grille -> probabilites des marches (1N2, BTTS, totaux).
        market_probabilities = await workflow.execute_activity(
            activities.extract_market_probabilities,
            {
                "match_id": match_id,
                "grid": score_grid["grid"],
            },
            start_to_close_timeout=REAL_ACTIVITY_TIMEOUT,
            retry_policy=ACTIVITY_RETRY_POLICY,
        )

        one_x_two = market_probabilities["1N2"]

        # 4. Resultat final -> note du modele et note du marche.
        settlement = await workflow.execute_activity(
            activities.settle_prediction,
            {
                "match_id": match_id,
                "outcome": request["outcome"],
                "model_probabilities": [
                    one_x_two["home"],
                    one_x_two["draw"],
                    one_x_two["away"],
                ],
                "market_probabilities": fair_line["true_probabilities"],
            },
            start_to_close_timeout=REAL_ACTIVITY_TIMEOUT,
            retry_policy=ACTIVITY_RETRY_POLICY,
        )

        return {
            "match_id": match_id,
            "fair_odds": fair_line["fair_odds"],
            "market_1n2": one_x_two,
            "double_chance": market_probabilities["double_chance"],
            "btts": market_probabilities["btts"],
            "settlement": settlement,
        }