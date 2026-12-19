"""Contrat API des marchés étendus (/v1/predict et /v1/markets/registry)."""

import json

import pytest
from fastapi.testclient import TestClient

from app import main as prediction_api
from app.core.elo import EloEngine
from app.core.market_specialists import MarketSpecialists
from app.core.period_model import PeriodModel
from app.core.poisson_regressor import DixonColesModel
from app.main import app

HEADERS = {"X-Service-Secret": "test-internal-secret"}


def build_history(matches: int = 60) -> list:
    teams = ["Alpha FC", "Beta FC", "Gamma FC", "Delta FC"]
    rows = []
    day = 500
    for index in range(matches):
        home = teams[index % 4]
        away = teams[(index + 1) % 4]
        home_goals = 2 if home == "Alpha FC" else 1
        away_goals = 1 if away == "Beta FC" else 0
        rows.append({
            "home_team": home,
            "away_team": away,
            "home_goals": home_goals,
            "away_goals": away_goals,
            "days_ago": day,
            "is_neutral": False,
            "competition": "PL",
            "ht_home_score": 1 if home_goals else 0,
            "ht_away_score": 0,
        })
        day -= 6
    return rows


@pytest.fixture
def client(monkeypatch, tmp_path):
    monkeypatch.setenv("AI_SERVICE_SECRET", "test-internal-secret")
    monkeypatch.setenv("XG_ADJUSTMENT_WEIGHT", "0")
    monkeypatch.setattr(prediction_api, "MODEL_STATE_PATH", tmp_path / "model.json")
    monkeypatch.setattr(prediction_api, "champion_model", DixonColesModel())
    monkeypatch.setattr(prediction_api, "market_specialists", MarketSpecialists())
    monkeypatch.setattr(prediction_api, "elo_engine", EloEngine())
    monkeypatch.setattr(prediction_api, "period_profile", PeriodModel())
    monkeypatch.setattr(prediction_api, "served_model_log_loss", None)
    monkeypatch.setattr(prediction_api, "served_model_log_loss_samples", None)
    monkeypatch.setattr(prediction_api, "model_training_reference", None)
    return TestClient(app)


def train(client) -> None:
    response = client.post("/v1/train", json={"matches": build_history()}, headers=HEADERS)
    assert response.status_code == 200, response.text


def test_the_served_model_log_loss_is_recorded_at_training(client):
    train(client)
    assert prediction_api.served_model_log_loss is not None
    assert prediction_api.served_model_log_loss > 0


def test_a_candidate_worse_than_the_served_model_is_rejected(client, monkeypatch):
    train(client)
    champion_hash = prediction_api.champion_model.training_hash
    champion_matches = len(prediction_api.champion_model.training_matches)
    monkeypatch.setattr(prediction_api, "served_model_log_loss", 1.00)
    monkeypatch.setattr(prediction_api, "walk_forward_validation", lambda *args, **kwargs: {
        "available": True,
        "fold_count": 3,
        "folds": [],
        "aggregate": {
            "candidate": {"sample_size": 50, "one_x_two": {"log_loss": 1.05}},
            "empirical_baseline": {"sample_size": 50, "one_x_two": {"log_loss": 1.20}},
            "production_champion": {"sample_size": 50, "one_x_two": {"log_loss": 1.30}},
        },
        "production_champion_comparison": {"available": True},
        "forecast_scope": {},
    })

    response = client.post("/v1/train", json={"matches": build_history(80)}, headers=HEADERS)

    assert response.status_code == 200, response.text
    payload = response.json()
    assert payload["accepted"] is False
    assert payload["decision_reason"] == "candidate_worse_than_served_model"
    assert payload["served_model_log_loss"] == 1.00
    assert payload["holdout_log_loss"] == 1.05
    assert payload["validation_report"]["served_model_comparison"]["kept_served_model"] is True
    assert prediction_api.champion_model.training_hash == champion_hash
    assert len(prediction_api.champion_model.training_matches) == champion_matches


def _validation_report(candidate_loss: float, candidate_std: float) -> dict:
    return {
        "available": True,
        "fold_count": 3,
        "folds": [],
        "aggregate": {
            "candidate": {
                "sample_size": 50,
                "one_x_two": {"log_loss": candidate_loss, "log_loss_std": candidate_std},
            },
            "empirical_baseline": {
                "sample_size": 50,
                "one_x_two": {"log_loss": 1.20, "log_loss_std": 0.5},
            },
            "production_champion": {
                "sample_size": 50,
                "one_x_two": {"log_loss": 1.30, "log_loss_std": 0.5},
            },
        },
        "production_champion_comparison": {"available": True},
        "forecast_scope": {},
    }


def test_forced_training_still_runs_the_chronological_validation(client):
    """`force` ne contourne plus la validation quand un modèle est servi."""
    train(client)
    served_loss = prediction_api.served_model_log_loss
    assert served_loss is not None

    response = client.post(
        "/v1/train",
        json={"matches": build_history(70), "force": True},
        headers=HEADERS,
    )

    assert response.status_code == 200, response.text
    payload = response.json()
    assert payload["decision_reason"] != "forced_training"
    report = payload["validation_report"] or {}
    assert report.get("reason") != "validation_skipped_by_force"
    # La référence du modèle servi reste celle mesurée : elle n'est plus effacée.
    assert payload["served_model_log_loss"] == served_loss
    assert prediction_api.served_model_log_loss == served_loss


def test_a_candidate_within_the_noise_tolerance_is_still_rejected(client, monkeypatch):
    train(client)
    monkeypatch.setattr(prediction_api, "served_model_log_loss", 1.00)
    monkeypatch.setattr(prediction_api, "served_model_log_loss_samples", 50)
    monkeypatch.setattr(prediction_api, "served_model_log_loss_std", 0.5)
    # Tolérance = sqrt(0.5²/50 + 0.5²/50) = 0.1 : 1.05 est dans le bruit.
    monkeypatch.setattr(
        prediction_api,
        "walk_forward_validation",
        lambda *args, **kwargs: _validation_report(1.05, 0.5),
    )

    response = client.post("/v1/train", json={"matches": build_history(80)}, headers=HEADERS)

    assert response.status_code == 200, response.text
    payload = response.json()
    # L'incertitude reste rapportée, mais elle ne relâche pas le seuil strict.
    assert payload["accepted"] is False
    assert payload["decision_reason"] == "candidate_worse_than_served_model"
    assert payload["validation_report"]["served_model_comparison"]["noise_tolerance"] > 0.09
    assert prediction_api.served_model_log_loss == 1.00


def test_a_candidate_worse_beyond_the_noise_tolerance_is_rejected(client, monkeypatch):
    train(client)
    champion_hash = prediction_api.champion_model.training_hash
    monkeypatch.setattr(prediction_api, "served_model_log_loss", 1.00)
    monkeypatch.setattr(prediction_api, "served_model_log_loss_samples", 50)
    monkeypatch.setattr(prediction_api, "served_model_log_loss_std", 0.5)
    monkeypatch.setattr(
        prediction_api,
        "walk_forward_validation",
        lambda *args, **kwargs: _validation_report(1.20, 0.5),
    )

    response = client.post("/v1/train", json={"matches": build_history(80)}, headers=HEADERS)

    assert response.status_code == 200, response.text
    payload = response.json()
    assert payload["accepted"] is False
    assert payload["decision_reason"] == "candidate_worse_than_served_model"
    assert payload["validation_report"]["served_model_comparison"]["noise_tolerance"] > 0.09
    assert prediction_api.champion_model.training_hash == champion_hash


def test_a_paired_champion_regression_within_stderr_is_rejected(client, monkeypatch):
    train(client)
    champion_hash = prediction_api.champion_model.training_hash
    monkeypatch.setattr(prediction_api, "served_model_log_loss", 1.00)
    monkeypatch.setattr(prediction_api, "served_model_log_loss_samples", 40)
    monkeypatch.setattr(prediction_api, "served_model_log_loss_std", 0.5)
    report = _validation_report(0.99, 0.5)
    report["aggregate"]["production_champion"] = {
        "sample_size": 50, "one_x_two": {"log_loss": 1.20, "log_loss_std": 0.5},
    }
    report["production_champion_comparison"] = {
        "available": True,
        "candidate": {"sample_size": 50, "one_x_two": {"log_loss": 1.06}},
        "production_champion": {"sample_size": 50, "one_x_two": {"log_loss": 1.05}},
        "delta_log_loss": 0.01,
        "delta_stderr": 0.5,
    }
    monkeypatch.setattr(
        prediction_api, "walk_forward_validation", lambda *args, **kwargs: report
    )

    response = client.post("/v1/train", json={"matches": build_history(80)}, headers=HEADERS)

    assert response.status_code == 200, response.text
    payload = response.json()
    assert payload["accepted"] is False
    assert payload["decision_reason"] == "candidate_worse_than_champion"
    assert prediction_api.champion_model.training_hash == champion_hash


def test_a_candidate_better_than_the_served_model_is_promoted(client, monkeypatch):
    train(client)
    monkeypatch.setattr(prediction_api, "served_model_log_loss", 1.00)
    monkeypatch.setattr(prediction_api, "walk_forward_validation", lambda *args, **kwargs: {
        "available": True,
        "fold_count": 3,
        "folds": [],
        "aggregate": {
            "candidate": {"sample_size": 50, "one_x_two": {"log_loss": 0.95}},
            "empirical_baseline": {"sample_size": 50, "one_x_two": {"log_loss": 1.20}},
            "production_champion": {"sample_size": 50, "one_x_two": {"log_loss": 1.30}},
        },
        "production_champion_comparison": {"available": True},
        "forecast_scope": {},
    })

    response = client.post("/v1/train", json={"matches": build_history(80)}, headers=HEADERS)

    assert response.status_code == 200, response.text
    payload = response.json()
    assert payload["accepted"] is True
    assert payload["decision_reason"] == "walk_forward_accepted"
    assert payload["served_model_log_loss"] == 0.95
    assert prediction_api.served_model_log_loss == 0.95


def test_registry_endpoint_lists_statuses(client):
    response = client.get("/v1/markets/registry", headers=HEADERS)
    assert response.status_code == 200
    payload = response.json()
    assert payload["summary"]["market_count"] >= 60
    statuses = {market["status"] for market in payload["markets"]}
    assert statuses <= {"supported", "conditional", "insufficient", "unsupported"}
    assert payload["summary"]["live_enabled"] is False


def test_predict_returns_classified_market_predictions(client):
    train(client)
    response = client.post(
        "/v1/predict",
        json={"home_team": "Alpha FC", "away_team": "Beta FC", "quality_score": 95.0, "competition": "PL"},
        headers=HEADERS,
    )
    assert response.status_code == 200, response.text
    payload = response.json()
    assert payload["market_predictions"]
    assert set(payload["market_categories"]) == {"prudent", "equilibre", "audacieux"}
    signatures = []
    for name, items in payload["market_categories"].items():
        for item in items:
            assert 0.0 < item["probability"] < 1.0
            assert item["coverage"] != "none"
            assert item["reliability"] >= 0.35
            signatures.append((item["match_id"], item["market_id"], item["selection"], item["line"]))
    assert len(signatures) == len(set(signatures))
    assert payload["period_profile"]["coverage"] in {"thin", "partial", "full"}
    assert any(item["market_id"] == "ht_1x2" for item in payload["market_predictions"])


def test_predict_without_counts_does_not_invent_corners(client):
    train(client)
    payload = client.post(
        "/v1/predict",
        json={"home_team": "Alpha FC", "away_team": "Beta FC", "quality_score": 95.0},
        headers=HEADERS,
    ).json()
    assert not any(item["family"] == "corners" for item in payload["market_predictions"])


def test_predict_with_counts_publishes_corners_and_cards(client):
    train(client)
    counts = {
        "corners": {
            "home": {"mean": 6.4, "variance": 10.2, "sample_size": 20},
            "away": {"mean": 4.5, "variance": 7.1, "sample_size": 20},
        },
        "yellow_cards": {
            "home": {"mean": 2.0, "variance": 3.1, "sample_size": 20},
            "away": {"mean": 2.5, "variance": 3.6, "sample_size": 20},
        },
        "cards": {
            "home": {"mean": 2.2, "variance": 3.4, "sample_size": 20},
            "away": {"mean": 2.7, "variance": 3.9, "sample_size": 20},
        },
    }
    payload = client.post(
        "/v1/predict",
        json={"home_team": "Alpha FC", "away_team": "Beta FC", "quality_score": 95.0, "counts": counts},
        headers=HEADERS,
    ).json()
    families = {item["family"] for item in payload["market_predictions"]}
    assert {"corners", "cards"} <= families
    total = [item for item in payload["market_predictions"] if item["market_id"] == "total_corners"]
    assert total
    # Over et Under sont complémentaires. Sur une ligne quart, la masse
    # remboursée/demi-réglée explique l'écart à 1 : elle n'est pas comptée
    # comme un gain plein.
    for over in [item for item in total if item["selection"].startswith("over")][:4]:
        line = over["line"]
        under = next(item for item in total if item["selection"] == f"under:{line}")
        settlement = over["settlement"]
        compensated = settlement["push"] + 0.5 * (settlement["half_win"] + settlement["half_loss"])
        assert over["probability"] + under["probability"] + compensated == pytest.approx(1.0, abs=2e-2)
    assert payload["market_coverage"]["families"]["corners"]["generated"] > 0


def test_combinations_do_not_multiply_same_match_probabilities(client):
    train(client)
    payload = client.post(
        "/v1/predict",
        json={"home_team": "Alpha FC", "away_team": "Beta FC", "quality_score": 95.0},
        headers=HEADERS,
    ).json()
    for profile in payload["combinations"].values():
        for combination in profile:
            if combination["method"] == "joint_score_matrix":
                assert len(combination["selections"]) == 2
                leg_probabilities = [leg["probability"] for leg in combination["selections"]]
                assert combination["joint_probability"] <= min(leg_probabilities) + 1e-6


def test_predict_publishes_statistics_markets_from_fouls_and_offsides(client):
    """Chaîne des comptages extraits de StatsBomb : fouls/offsides/hors-jeu."""
    train(client)
    counts = {
        "fouls": {
            "home": {"mean": 11.2, "variance": 15.4, "sample_size": 20},
            "away": {"mean": 12.6, "variance": 18.1, "sample_size": 20},
        },
        "offsides": {
            "home": {"mean": 2.1, "variance": 3.4, "sample_size": 20},
            "away": {"mean": 1.8, "variance": 2.9, "sample_size": 20},
        },
        "shots": {
            "home": {"mean": 13.5, "variance": 20.0, "sample_size": 20},
            "away": {"mean": 10.4, "variance": 16.2, "sample_size": 20},
        },
    }
    payload = client.post(
        "/v1/predict",
        json={"home_team": "Alpha FC", "away_team": "Beta FC", "quality_score": 95.0, "counts": counts},
        headers=HEADERS,
    ).json()
    ids = {item["market_id"] for item in payload["market_predictions"]}
    assert "fouls" in ids
    assert "offsides" in ids
    for item in payload["market_predictions"]:
        if item["market_id"] in {"fouls", "offsides"}:
            assert item["data_sources"] == ["team_match_stats"]


def test_predict_publishes_player_markets_from_real_player_history(client):
    """Chaîne des statistiques individuelles : payload joueurs -> marchés joueurs."""
    train(client)
    players = [
        {
            "name": "Alpha FC Neuf",
            "team": "home",
            "sample_size": 14,
            "start_probability": 0.92,
            "expected_minutes": 84.0,
            "goals_per90": 0.58,
            "shots_per90": 2.6,
            "shots_on_target_per90": 1.1,
            "cards_per90": 0.12,
        },
        {
            "name": "Beta FC Milieu",
            "team": "away",
            "sample_size": 15,
            "start_probability": 0.88,
            "expected_minutes": 80.0,
            "cards_per90": 0.34,
        },
    ]
    payload = client.post(
        "/v1/predict",
        json={
            "home_team": "Alpha FC",
            "away_team": "Beta FC",
            "quality_score": 95.0,
            "players": players,
        },
        headers=HEADERS,
    ).json()
    ids = {item["market_id"] for item in payload["market_predictions"]}
    assert "player_anytime_scorer" in ids
    assert "player_carded" in ids
    assert "players" in payload["market_coverage"]["families"]
