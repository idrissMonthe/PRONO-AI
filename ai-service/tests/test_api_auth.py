import hashlib
from datetime import datetime, timedelta, timezone

import pytest
from fastapi.testclient import TestClient

from app.main import app
from app import main as prediction_api
from app.core.elo import EloEngine
from app.core.market_specialists import MarketSpecialists
from app.core.poisson_regressor import DixonColesModel, MatchData
from app.core.training_validation import walk_forward_validation


@pytest.fixture
def client(monkeypatch):
    monkeypatch.setenv("AI_SERVICE_SECRET", "test-internal-secret")
    monkeypatch.setattr(prediction_api, "champion_model", DixonColesModel())
    return TestClient(app)


def test_health_is_public(client):
    response = client.get("/v1/health")

    assert response.status_code == 200


def test_prediction_requires_the_internal_secret(client):
    payload = {"home_team": "Home FC", "away_team": "Away FC"}

    response = client.post("/v1/predict", json=payload)

    assert response.status_code == 401


def test_prediction_accepts_the_internal_secret(client):
    payload = {"home_team": "Home FC", "away_team": "Away FC"}

    response = client.post(
        "/v1/predict",
        json=payload,
        headers={"X-Service-Secret": "test-internal-secret"},
    )

    assert response.status_code == 200
    payload = response.json()
    assert payload["abstain"] is False
    assert payload["limited_data_mode"] is True
    assert payload["model"]["version"] == "M3_UNTRAINED_FALLBACK"
    assert "limited_data:model_not_trained_using_reference_distribution" in payload["warnings"]
    assert abs(
        payload["probabilities"]["home"]["p"]
        + payload["probabilities"]["draw"]["p"]
        + payload["probabilities"]["away"]["p"]
        - 1.0
    ) < 1e-3


def test_ready_reports_the_untrained_fallback(client):
    response = client.get("/v1/ready")

    assert response.status_code == 200
    assert response.json()["model_loaded"] is False
    assert response.json()["status"] == "degraded"


def test_model_info_does_not_claim_an_untrained_version(client):
    response = client.get(
        "/v1/model/info",
        headers={"X-Service-Secret": "test-internal-secret"},
    )

    assert response.status_code == 200
    assert response.json()["model_loaded"] is False
    assert response.json()["version"] == "M3_UNTRAINED_FALLBACK"


def test_training_updates_and_persists_every_python_model(client, monkeypatch, tmp_path):
    monkeypatch.setattr(prediction_api, "champion_model", DixonColesModel())
    monkeypatch.setattr(prediction_api, "elo_engine", EloEngine())
    monkeypatch.setattr(prediction_api, "market_specialists", MarketSpecialists())
    monkeypatch.setattr(prediction_api, "elo_ratings", {})
    monkeypatch.setattr(prediction_api, "recent_form", {})
    monkeypatch.setattr(prediction_api, "MODEL_STATE_PATH", tmp_path / "model-state.json")
    matches = [
        {
            "home_team": "Home FC" if index % 2 == 0 else "Away FC",
            "away_team": "Away FC" if index % 2 == 0 else "Home FC",
            "home_goals": 2 if index % 3 == 0 else 1,
            "away_goals": 0 if index % 3 == 0 else 1,
            "days_ago": float(index),
            "is_neutral": False,
        }
        for index in range(6)
    ]

    response = client.post(
        "/v1/train",
        json={"matches": matches},
        headers={"X-Service-Secret": "test-internal-secret"},
    )

    assert response.status_code == 200
    result = response.json()
    assert result["trained"] is True
    assert all(
        result["models"][key]["trained"]
        for key in ("dixon_coles", "elo", "market_specialists")
    )
    assert result["models"]["dixon_coles"]["item_count"] == 2
    assert result["models"]["dixon_coles"]["observed_count"] == 2
    saved_state = prediction_api.MODEL_STATE_PATH.read_text(encoding="utf-8")
    assert '"market_specialists"' in saved_state
    assert '"elo_ratings"' in saved_state

    # Le hash d'artefact renvoyé doit être celui du fichier réellement écrit.
    artifact_hash = hashlib.sha256(prediction_api.MODEL_STATE_PATH.read_bytes()).hexdigest()
    assert result["artifact_hash"] == artifact_hash
    assert result["validation_report"]["available"] is False
    assert result["validation_report"]["closing_odds_comparison"]["available"] is False
    assert '"training_reference_time"' in saved_state

    # /v1/model/info expose les mêmes valeurs : on peut comparer le modèle
    # servi avec ce qui a été enregistré en base après l'entraînement.
    info = client.get(
        "/v1/model/info",
        headers={"X-Service-Secret": "test-internal-secret"},
    ).json()
    assert info["training_hash"] == result["training_hash"]
    assert info["artifact_hash"] == artifact_hash


def test_walk_forward_validation_uses_disjoint_date_windows_and_market_metrics():
    matches = [
        MatchData(
            home_team=f"Team {index % 6}",
            away_team=f"Team {(index + 1) % 6}",
            home_goals=index % 4,
            away_goals=(index // 2) % 3,
            days_ago=float(59 - index),
        )
        for index in range(60)
    ]

    report = walk_forward_validation(
        matches,
        reference_time=datetime(2026, 12, 6, tzinfo=timezone.utc),
        xi=0.0019,
        l2_reg=0.01,
        rho=-0.04,
    )

    assert report["available"] is True
    assert report["fold_count"] == 3
    assert report["folds"][0]["holdout_newest_days_ago"] > report["folds"][1]["holdout_oldest_days_ago"]
    aggregate = report["aggregate"]
    assert {"one_x_two", "over_2_5", "both_teams_to_score", "exact_score"} <= set(
        aggregate["candidate"]
    )
    assert aggregate["empirical_baseline"]["one_x_two"]["log_loss"] > 0
    assert report["production_champion_comparison"]["available"] is False
    assert report["closing_odds_comparison"]["available"] is False


def test_walk_forward_compares_an_incumbent_only_on_pre_cutoff_history():
    reference_time = datetime(2026, 12, 6, tzinfo=timezone.utc)
    matches = [
        MatchData(
            home_team=f"Team {index % 6}",
            away_team=f"Team {(index + 1) % 6}",
            home_goals=index % 4,
            away_goals=(index // 2) % 3,
            days_ago=float(59 - index),
        )
        for index in range(60)
    ]
    incumbent_reference = reference_time - timedelta(days=100)
    incumbent_matches = [
        MatchData(
            home_team=f"Team {index % 6}",
            away_team=f"Team {(index + 1) % 6}",
            home_goals=(index + 1) % 4,
            away_goals=(index // 2) % 3,
            days_ago=float(100 + index),
        )
        for index in range(30)
    ]

    report = walk_forward_validation(
        matches,
        reference_time=reference_time,
        xi=0.0019,
        l2_reg=0.01,
        rho=-0.04,
        incumbent_matches=incumbent_matches,
        incumbent_reference_time=incumbent_reference,
    )

    assert report["production_champion_comparison"]["available"] is True
    assert "production_champion" in report["aggregate"]
    assert report["production_champion_comparison"]["method"].startswith("incumbent history refit")


def test_prediction_rejects_a_single_lambda_override(client):
    response = client.post(
        "/v1/predict",
        json={"home_team": "Home FC", "away_team": "Away FC", "lambda_home_override": 1.5},
        headers={"X-Service-Secret": "test-internal-secret"},
    )

    assert response.status_code == 422


def test_evaluation_rejects_probabilities_that_do_not_sum_to_one(client):
    response = client.post(
        "/v1/evaluate",
        json={"items": [{"p_home": 0.5, "p_draw": 0.3, "p_away": 0.3, "outcome": "HOME"}]},
        headers={"X-Service-Secret": "test-internal-secret"},
    )

    assert response.status_code == 422


def test_evaluation_returns_multiclass_ece_breakdown(client):
    response = client.post(
        "/v1/evaluate",
        json={
            "items": [
                {"p_home": 0.8, "p_draw": 0.1, "p_away": 0.1, "outcome": "HOME"},
                {"p_home": 0.8, "p_draw": 0.1, "p_away": 0.1, "outcome": "DRAW"},
                {"p_home": 0.8, "p_draw": 0.1, "p_away": 0.1, "outcome": "AWAY"},
            ]
        },
        headers={"X-Service-Secret": "test-internal-secret"},
    )

    assert response.status_code == 200
    details = response.json()["details"]
    assert details["ece_home"] == pytest.approx(0.4667, abs=1e-4)
    assert details["ece_draw"] == pytest.approx(0.2333, abs=1e-4)
    assert details["ece_away"] == pytest.approx(0.2333, abs=1e-4)
    assert details["multiclass_ece"]["aggregation"] == "macro_mean_one_vs_rest"


def test_evaluation_scikit_learn_metrics_match_home_draw_away_probabilities(client):
    response = client.post(
        "/v1/evaluate",
        json={
            "items": [
                {"p_home": 0.7, "p_draw": 0.2, "p_away": 0.1, "outcome": "HOME"},
                {"p_home": 0.1, "p_draw": 0.8, "p_away": 0.1, "outcome": "DRAW"},
                {"p_home": 0.1, "p_draw": 0.2, "p_away": 0.7, "outcome": "AWAY"},
            ]
        },
        headers={"X-Service-Secret": "test-internal-secret"},
    )

    assert response.status_code == 200
    sklearn_details = response.json()["details"]["scikit_learn"]
    assert sklearn_details["brier_score"] == pytest.approx(0.113333, abs=1e-6)
    assert sklearn_details["log_loss"] == pytest.approx(0.312164, abs=1e-6)


@pytest.mark.parametrize("path", ["/v1/model/info", "/v1/odds/devig", "/v1/evaluate"])
def test_internal_operations_require_the_secret(client, path):
    response = client.get(path) if path.endswith("/info") else client.post(path, json={})

    assert response.status_code == 401
