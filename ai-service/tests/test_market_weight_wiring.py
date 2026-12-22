"""Câblage du poids du marché par compétition dans `app.main.predict`.

PD est la seule compétition retenue par la mesure walk-forward : son 1N2
publié vaut les probabilités du marché. Les autres compétitions gardent la
règle de production (25 %, ou 60 % avec un historique d'équipe trop court).
"""

import numpy as np
import pytest

from app.core.poisson_regressor import DixonColesModel
from app.schemas import PredictRequest
import app.main as prediction_api


def _model(team_counts: int) -> DixonColesModel:
    model = DixonColesModel()
    model.teams = ["Home FC", "Away FC"]
    model.team_indices = {team: index for index, team in enumerate(model.teams)}
    model.mu = np.log(1.4)
    model.home_adv = 0.2
    model.attack_strengths = np.zeros(2)
    model.defense_strengths = np.zeros(2)
    model.team_match_counts = {"Home FC": team_counts, "Away FC": team_counts}
    model.is_fitted = True
    return model


def _request(competition: str) -> PredictRequest:
    return PredictRequest(
        home_team="Home FC",
        away_team="Away FC",
        quality_score=100,
        competition=competition,
        market_probabilities=[0.50, 0.27, 0.23],
    )


def _capture_blend_weights(monkeypatch) -> list[float]:
    original = prediction_api.blend_published_1n2
    weights: list[float] = []

    def spy(model_probs, elo_probs, form_probs, market_probabilities, market_weight):
        weights.append(market_weight)
        return original(model_probs, elo_probs, form_probs, market_probabilities, market_weight)

    monkeypatch.setattr(prediction_api, "blend_published_1n2", spy)
    return weights


def test_pd_publishes_market_probabilities_and_the_competition_warning(monkeypatch):
    monkeypatch.setattr(prediction_api, "champion_model", _model(20))

    result = prediction_api.predict(_request("PD"))

    assert "market_weight_per_competition_applied:PD" in result["warnings"]
    published = result["markets"]["1N2"]
    assert published["home"] == pytest.approx(0.50)
    assert published["draw"] == pytest.approx(0.27)
    assert published["away"] == pytest.approx(0.23)
    assert published["home"] + published["draw"] + published["away"] == pytest.approx(1.0)


def test_pd_uses_full_market_weight_in_the_production_blend(monkeypatch):
    monkeypatch.setattr(prediction_api, "champion_model", _model(20))
    weights = _capture_blend_weights(monkeypatch)

    prediction_api.predict(_request("PD"))

    assert weights[0] == pytest.approx(1.0)


def test_other_competition_keeps_the_25_percent_rule(monkeypatch):
    monkeypatch.setattr(prediction_api, "champion_model", _model(20))
    weights = _capture_blend_weights(monkeypatch)

    result = prediction_api.predict(_request("PL"))

    assert "market_weight_per_competition_applied:PL" not in result["warnings"]
    assert weights[0] == pytest.approx(0.25)
    published = result["markets"]["1N2"]
    assert published["home"] != pytest.approx(0.50)
    assert published["home"] + published["draw"] + published["away"] == pytest.approx(1.0)


def test_other_competition_keeps_the_60_percent_rule_for_sparse_history(monkeypatch):
    monkeypatch.setattr(prediction_api, "champion_model", _model(1))
    weights = _capture_blend_weights(monkeypatch)

    result = prediction_api.predict(_request("PL"))

    assert "market_weight_per_competition_applied:PL" not in result["warnings"]
    assert weights[0] == pytest.approx(0.60)
    assert "market_weight_increased_due_to_sparse_history" in result["warnings"]
