"""
FastAPI Prediction Service for ORACLE FOOT (CDC Version 2.0)
Listens strictly on local internal network (127.0.0.1:8001).
"""
import hashlib
import json
import math
import os
import secrets
import time
from copy import deepcopy
from datetime import date, datetime, timedelta, timezone
from functools import wraps
from pathlib import Path
from threading import RLock
from typing import Any, Dict, List, Optional
from dotenv import load_dotenv
import numpy as np
import sklearn
from sklearn.calibration import calibration_curve
from sklearn.metrics import brier_score_loss, log_loss
from fastapi import Depends, FastAPI, Header, HTTPException, status
from fastapi.middleware.cors import CORSMiddleware

from app.core.devig import devig_odds
from app.core.dixon_coles import (
    MAX_ENSEMBLE_LOG_SHIFT,
    compute_score_matrix,
    extract_match_markets_from_matrix,
    project_lambdas_to_dixon_coles,
    reconcile_score_matrices,
)
from app.core.metrics import (
    calculate_brier_multiclass,
    calculate_multiclass_ece,
    calculate_log_loss,
    calculate_rps,
)
from app.core.poisson_regressor import DixonColesModel, MIN_TEAM_MATCHES_FOR_OFFICIAL_PREDICTIONS
from app.core.elo import EloEngine
from app.core.xg_features import (
    XgFeatureBuilder,
    XgMatch,
    adjust_lambdas_with_xg,
)
from app.core.market_specialists import MarketSpecialists
from app.core.market_weight import competition_market_weight, market_weight_for
from app.core.standings_features import apply_probability_edge, edges_from_raw
from app.core.training_validation import walk_forward_validation
from app.core.market_registry import registry_summary
from app.core.market_engine import MarketEngine
from app.core.period_model import PeriodModel
from app.core.selection_engine import rank_categories
from app.core.combination_engine import build_combinations
from app.schemas import (
    DevigRequest,
    DevigResponse,
    EvaluateRequest,
    EvaluateResponse,
    PredictRequest,
    PredictResponse,
    ScoreMatrixRequest,
    TrainRequest,
    TrainResponse,
)
from app.core.poisson_regressor import MatchData

load_dotenv(Path(__file__).resolve().parents[2] / ".env")
_DEFAULT_MODEL_STATE = Path(__file__).resolve().parents[1] / "data" / "dixon_coles_model.json"
MODEL_STATE_PATH = Path(os.getenv("MODEL_STATE_PATH", str(_DEFAULT_MODEL_STATE) if _DEFAULT_MODEL_STATE.exists() else "/app/data/dixon_coles_model.json"))

MODEL_VERSION = "M3_MARKET_SPECIALISTS_v6"
CALIBRATION_VERSION = "calib_v8_shrunk_team_lambdas"
MIN_OFFICIAL_QUALITY_SCORE = 82.0
# Phase de test : une donnée limitée ou un historique insuffisant dégrade la
# confiance mais n'empêche plus de produire une prédiction. Mettre la variable
# à false pour restaurer l'abstention historique.
ALLOW_LIMITED_DATA_PREDICTIONS = os.getenv(
    "PREDICTION_ALLOW_LIMITED_DATA_PREDICTIONS", "true"
).strip().lower() not in {"0", "false", "no", "off"}

app = FastAPI(
    telemetry={"tracing": False, "metrics": False, "logs": False},
    title="ORACLE FOOT Predictive API",
    version="2.0.0",
    docs_url="/docs",
    redoc_url="/redoc",
)

# CORS restrictive aux origines connues (CDC 15.4). En production, la liste
# peut être étendue par variable d'environnement sans toucher au code.
def _allowed_origins() -> List[str]:
    defaults = [
        "http://127.0.0.1:8000",
        "http://localhost:8000",
        "http://127.0.0.1:8001",
        "http://localhost:8001",
        "http://web",
        "http://web:80",
        "http://web:8000",
    ]
    extra = [
        origin.strip()
        for origin in os.getenv("AI_SERVICE_ALLOWED_ORIGINS", "").split(",")
        if origin.strip()
    ]
    return list(dict.fromkeys(defaults + extra))


app.add_middleware(
    CORSMiddleware,
    allow_origins=_allowed_origins(),
    allow_credentials=True,
    allow_methods=["GET", "POST"],
    allow_headers=["*"],
)

# Active internal model instance. Le prior renforce la shrinkage des équipes
# avec 1 à 3 matchs (clubs amateurs de Coupe de France, notamment) : sans lui,
# le modèle leur attribue des forces extrêmes et sous-estime l'écart avec un
# club professionnel.
SPARSE_TEAM_PRIOR_DEFAULT = 20.0
champion_model = DixonColesModel(
    xi=0.0019,
    l2_reg=0.01,
    rho=-0.04,
    sparse_prior=float(os.getenv("DIXON_COLES_SPARSE_PRIOR", str(SPARSE_TEAM_PRIOR_DEFAULT)) or 0.0),
)
elo_engine = EloEngine(k_factor=20.0, default_home_adv=65.0)
elo_ratings: Dict[str, float] = {}
recent_form: Dict[str, List[float]] = {}
market_specialists = MarketSpecialists()
period_profile = PeriodModel()
bootstrap_cache: Dict[str, dict] = {}
# xG history is rebuilt at every training run. The adjustment stays disabled
# unless XG_ADJUSTMENT_WEIGHT is set to a value validated by the backtest.
xg_builder = XgFeatureBuilder()
XG_ADJUSTMENT_WEIGHT_DEFAULT = 0.0
model_training_reference: Optional[datetime] = None
# Log loss chronologique mesuré quand le modèle servi a été accepté. Il sert
# de référence directe : un candidat pire que ce chiffre n'est pas promu.
served_model_log_loss: Optional[float] = None
served_model_log_loss_samples: Optional[int] = None
served_model_log_loss_std: Optional[float] = None
# Les deux log loss comparés viennent de plis différents : l'écart est donc
# jugé par rapport à son erreur-type, pas à zéro.
NOISE_TOLERANCE_FACTOR = 1.0
FALLBACK_SERVED_LOSS_TOLERANCE = 0.005


def served_model_tolerance(
    candidate_std: Optional[float],
    candidate_samples: Optional[int],
    served_std: Optional[float],
    served_samples: Optional[int],
) -> float:
    """Diagnostic d'incertitude de la comparaison candidat / modèle servi.

    Les deux moyennes sont indépendantes : la variance de leur écart est la
    somme de leurs variances de moyenne. Sans dispersion connue (ancien état
    persisté), on retombe sur une valeur plancher. Ce diagnostic ne relâche
    jamais le seuil strict de promotion.
    """
    if (
        candidate_std is not None
        and served_std is not None
        and candidate_samples
        and served_samples
        and candidate_samples > 0
        and served_samples > 0
    ):
        variance = (
            (float(candidate_std) ** 2) / float(candidate_samples)
            + (float(served_std) ** 2) / float(served_samples)
        )
        if np.isfinite(variance) and variance > 0:
            return NOISE_TOLERANCE_FACTOR * float(np.sqrt(variance))
    return FALLBACK_SERVED_LOSS_TOLERANCE


def load_model_state() -> None:
    global model_training_reference, served_model_log_loss, served_model_log_loss_samples
    global served_model_log_loss_std
    if not MODEL_STATE_PATH.exists():
        return
    try:
        state = json.loads(MODEL_STATE_PATH.read_text(encoding="utf-8"))
        team_match_counts = state.get("team_match_counts")
        if (
            state.get("model_version") != MODEL_VERSION
            or
            state.get("team_strength_min_matches") != MIN_TEAM_MATCHES_FOR_OFFICIAL_PREDICTIONS
            or not isinstance(team_match_counts, dict)
            or not team_match_counts
        ):
            champion_model.is_fitted = False
            return
        champion_model.teams = state["teams"]
        champion_model.team_indices = {name: index for index, name in enumerate(champion_model.teams)}
        champion_model.mu = float(state["mu"])
        champion_model.home_adv = float(state["home_adv"])
        champion_model.attack_strengths = np.array(state["attack_strengths"], dtype=float)
        champion_model.defense_strengths = np.array(state["defense_strengths"], dtype=float)
        champion_model.rho = float(state.get("rho", champion_model.rho))
        champion_model.competition_offsets = {
            str(key): (float(value[0]), float(value[1]))
            for key, value in state.get("competition_offsets", {}).items()
            if isinstance(value, (list, tuple)) and len(value) == 2
        }
        champion_model.competition_match_counts = {
            str(key): int(value)
            for key, value in state.get("competition_match_counts", {}).items()
        }
        champion_model.team_match_counts = {team: int(count) for team, count in team_match_counts.items()}
        champion_model.training_hash = state.get("training_hash", "")
        stored_served_loss = state.get("served_model_log_loss")
        served_model_log_loss = (
            float(stored_served_loss)
            if isinstance(stored_served_loss, (int, float))
            else None
        )
        stored_served_samples = state.get("served_model_log_loss_samples")
        served_model_log_loss_samples = (
            int(stored_served_samples)
            if isinstance(stored_served_samples, int)
            else None
        )
        stored_served_std = state.get("served_model_log_loss_std")
        served_model_log_loss_std = (
            float(stored_served_std)
            if isinstance(stored_served_std, (int, float))
            else None
        )
        stored_reference = state.get("training_reference_time")
        model_training_reference = (
            datetime.fromisoformat(stored_reference)
            if isinstance(stored_reference, str)
            else None
        )
        if model_training_reference is not None and model_training_reference.tzinfo is None:
            model_training_reference = model_training_reference.replace(tzinfo=timezone.utc)
        champion_model.is_fitted = bool(state.get("is_fitted", False))
        champion_model.fit_success = champion_model.is_fitted
        champion_model.fit_message = state.get("fit_message", "Loaded persisted model")
        champion_model.training_matches = [
            MatchData(
                home_team=item["home_team"],
                away_team=item["away_team"],
                home_goals=int(item["home_goals"]),
                away_goals=int(item["away_goals"]),
                days_ago=float(item["days_ago"]),
                is_neutral=bool(item.get("is_neutral", False)),
                competition=str(item.get("competition") or "unknown"),
            )
            for item in state.get("training_matches", [])
            if isinstance(item, dict)
        ]
        elo_ratings.clear()
        elo_ratings.update({k: float(v) for k, v in state.get("elo_ratings", {}).items()})
        recent_form.clear()
        recent_form.update({k: [float(x) for x in v] for k, v in state.get("recent_form", {}).items()})
        market_specialists.load_state(state.get("market_specialists", {}))
        period_profile.load(state.get("period_share"))
        xg_builder.reset()
        for item in state.get("xg_matches", []) or []:
            if not isinstance(item, dict):
                continue
            try:
                xg_builder.add(XgMatch(
                    match_date=date.fromisoformat(str(item["date"])[:10]),
                    home_team=str(item["home_team"]),
                    away_team=str(item["away_team"]),
                    home_goals=int(item["home_goals"]),
                    away_goals=int(item["away_goals"]),
                    home_xg=item.get("home_xg"),
                    away_xg=item.get("away_xg"),
                    home_shots=item.get("home_shots"),
                    away_shots=item.get("away_shots"),
                    home_shots_on_target=item.get("home_shots_on_target"),
                    away_shots_on_target=item.get("away_shots_on_target"),
                    competition=str(item.get("competition") or "unknown"),
                ))
            except (KeyError, TypeError, ValueError):
                continue
    except (OSError, KeyError, TypeError, ValueError, json.JSONDecodeError):
        champion_model.is_fitted = False


def save_model_state() -> None:
    MODEL_STATE_PATH.parent.mkdir(parents=True, exist_ok=True)
    state = {
        "teams": champion_model.teams,
        "model_version": MODEL_VERSION,
        "mu": champion_model.mu,
        "home_adv": champion_model.home_adv,
        "rho": champion_model.rho,
        "competition_offsets": champion_model.competition_offsets,
        "competition_match_counts": champion_model.competition_match_counts,
        "attack_strengths": champion_model.attack_strengths.tolist(),
        "defense_strengths": champion_model.defense_strengths.tolist(),
        "team_match_counts": champion_model.team_match_counts,
        "team_strength_min_matches": MIN_TEAM_MATCHES_FOR_OFFICIAL_PREDICTIONS,
        "training_hash": champion_model.training_hash,
        "served_model_log_loss": served_model_log_loss,
        "served_model_log_loss_samples": served_model_log_loss_samples,
        "served_model_log_loss_std": served_model_log_loss_std,
        "training_reference_time": (
            model_training_reference.isoformat() if model_training_reference else None
        ),
        "is_fitted": champion_model.is_fitted,
        "fit_message": champion_model.fit_message,
        "training_matches": [
            {
                "home_team": item.home_team,
                "away_team": item.away_team,
                "home_goals": item.home_goals,
                "away_goals": item.away_goals,
                "days_ago": item.days_ago,
                "is_neutral": item.is_neutral,
                "competition": item.competition,
            }
            for item in champion_model.training_matches
        ],
        "elo_ratings": elo_ratings,
        "recent_form": recent_form,
        "market_specialists": market_specialists.state(),
        "period_share": period_profile.state.to_dict(),
        # Historique xG compact : permet de recalculer des fenêtres glissantes
        # au moment de la prédiction sans re-télécharger les événements.
        "xg_matches": [
            {
                "date": row.match_date.isoformat(),
                "home_team": row.home_team,
                "away_team": row.away_team,
                "home_goals": row.home_goals,
                "away_goals": row.away_goals,
                "home_xg": row.home_xg,
                "away_xg": row.away_xg,
                "home_shots": row.home_shots,
                "away_shots": row.away_shots,
                "home_shots_on_target": row.home_shots_on_target,
                "away_shots_on_target": row.away_shots_on_target,
                "competition": row.competition,
            }
            for row in xg_builder.matches()
        ],
    }
    temporary_path = MODEL_STATE_PATH.with_name(MODEL_STATE_PATH.name + ".tmp")
    temporary_path.write_text(json.dumps(state), encoding="utf-8")
    os.replace(temporary_path, MODEL_STATE_PATH)


_model_state_lock = RLock()


def serialized_model_state(rollback_on_error: bool = False):
    """Serialize training and predictions; roll back all model heads on failure."""
    def decorate(function):
        @wraps(function)
        def wrapped(*args, **kwargs):
            with _model_state_lock:
                snapshot = None
                if rollback_on_error:
                    snapshot = {
                        "champion_model": deepcopy(champion_model),
                        "elo_ratings": deepcopy(elo_ratings),
                        "recent_form": deepcopy(recent_form),
                        "market_specialists": deepcopy(market_specialists),
                        "period_profile": deepcopy(period_profile),
                        "xg_builder": deepcopy(xg_builder),
                        "model_training_reference": model_training_reference,
                        "served_model_log_loss": served_model_log_loss,
                        "served_model_log_loss_samples": served_model_log_loss_samples,
                        "served_model_log_loss_std": served_model_log_loss_std,
                    }
                try:
                    return function(*args, **kwargs)
                except Exception:
                    if snapshot is not None:
                        globals().update(snapshot)
                    raise
        return wrapped
    return decorate


load_model_state()


ISOLATED_PUBLISHED_1N2_MARKET_WEIGHT = 0.60


def apply_standings_prior(lh, la, home_rank, away_rank, league_size):
    """Ajuste légèrement les buts attendus selon l'écart de classement.

    Le classement est un signal réel mais bruité : l'effet est borné à ±20 %
    pour ne jamais écraser la force des équipes apprise sur l'historique.
    """
    if not home_rank or not away_rank or not league_size or league_size < 2:
        return lh, la, False
    edge = (float(away_rank) - float(home_rank)) / max(1.0, float(league_size - 1))
    edge = max(-1.0, min(1.0, edge))
    adjusted_home = max(0.1, min(8.0, lh * math.exp(0.20 * edge)))
    adjusted_away = max(0.1, min(8.0, la * math.exp(-0.20 * edge)))
    return adjusted_home, adjusted_away, True


def blend_published_1n2(model_probs, elo_probs, form_probs, market_probabilities, market_weight):
    """Applies the fixed Elo, form and market weights, then renormalizes."""
    blended = [
        0.65 * model_probs[0] + 0.25 * elo_probs["home"] + 0.10 * form_probs[0],
        0.65 * model_probs[1] + 0.25 * elo_probs["draw"] + 0.10 * form_probs[1],
        0.65 * model_probs[2] + 0.25 * elo_probs["away"] + 0.10 * form_probs[2],
    ]
    if market_probabilities is not None:
        model_weight = 1.0 - market_weight
        blended = [
            model_weight * blended[index] + market_weight * market_probabilities[index]
            for index in range(3)
        ]
    total = sum(blended)
    return [value / total for value in blended]


def apply_platt_1n2(probabilities, calibration):
    """Applique une calibration Platt 1N2 (a, b) par issue, puis renormalise.

    Le candidat n'arrive ici que s'il a battu le modèle servi en validation
    chronologique. Une entrée incomplète laisse les probabilités intactes.
    """
    if not calibration:
        return probabilities
    calibrated = []
    for index, outcome in enumerate(("home", "draw", "away")):
        pair = calibration.get(outcome)
        if not isinstance(pair, dict) or "a" not in pair or "b" not in pair:
            return probabilities
        p = min(1.0 - 1e-6, max(1e-6, float(probabilities[index])))
        logit = np.log(p / (1.0 - p))
        z = float(pair["a"]) * float(logit) + float(pair["b"])
        calibrated.append(float(1.0 / (1.0 + np.exp(-np.clip(z, -60.0, 60.0)))))
    total = sum(calibrated)
    if total <= 0:
        return probabilities
    return [value / total for value in calibrated]


def require_internal_secret(x_service_secret: Optional[str] = Header(default=None)) -> None:
    expected_secret = os.getenv("AI_SERVICE_SECRET")
    if not expected_secret:
        raise HTTPException(status_code=503, detail="Internal service secret is not configured.")
    if not x_service_secret or not secrets.compare_digest(x_service_secret, expected_secret):
        raise HTTPException(status_code=401, detail="Invalid service credentials.")


@app.get("/v1/health")
def health():
    return {"status": "ok", "timestamp": datetime.now(timezone.utc).isoformat()}


def artifact_digest() -> Optional[str]:
    """SHA-256 du fichier d'état réellement écrit par le dernier entraînement.

    Permet de comparer l'artefact servi avec le hash enregistré en base
    (model_versions.artifact_hash) sans ouvrir le fichier de 2 Mo côté Laravel.
    """
    try:
        return hashlib.sha256(MODEL_STATE_PATH.read_bytes()).hexdigest()
    except OSError:
        return None


@app.get("/v1/ready")
def ready():
    return {
        "status": "ready" if champion_model.is_fitted else "degraded",
        "model_loaded": champion_model.is_fitted,
        "model_version": MODEL_VERSION if champion_model.is_fitted else "M3_UNTRAINED_FALLBACK",
        "family": "hybrid",
        "timestamp": datetime.now(timezone.utc).isoformat(),
    }


@app.get("/v1/model/info", dependencies=[Depends(require_internal_secret)])
def model_info():
    return {
        "version": MODEL_VERSION if champion_model.is_fitted else "M3_UNTRAINED_FALLBACK",
        "model_loaded": champion_model.is_fitted,
        "family": "pure",
        # Traçabilité : le hash des données d'entraînement et celui du fichier
        # d'état permettent de vérifier que le modèle servi est bien le dernier
        # entraînement accepté, et non un artefact plus ancien.
        "training_hash": champion_model.training_hash,
        "artifact_hash": artifact_digest(),
        "served_model_log_loss": served_model_log_loss,
        "served_model_log_loss_samples": served_model_log_loss_samples,
        "served_model_log_loss_std": served_model_log_loss_std,
        "training_matches": len(champion_model.training_matches),
        "training_reference_time": (
            model_training_reference.isoformat() if model_training_reference else None
        ),
        "algorithm": "Dixon-Coles Bivariate Poisson with Time Decay and Low-Score Tau Correction",
        "market_heads": market_specialists.head_versions,
        "hyperparameters": {
            "xi_time_decay": champion_model.xi,
            "half_life_days": round(0.693147 / champion_model.xi, 1),
            "l2_regularization": champion_model.l2_reg,
            "rho_tau_correction": champion_model.rho,
            "home_advantage_mu": round(champion_model.home_adv, 3),
        },
        "identifiability_constraint": "sum(att) == 0, sum(def) == 0",
        "matrix_sum_tolerance": 1e-9,
        "max_residual_truncation": 1e-6,
    }


@app.post("/v1/train", response_model=TrainResponse, dependencies=[Depends(require_internal_secret)])
@serialized_model_state(rollback_on_error=True)
def train(req: TrainRequest):
    global model_training_reference, served_model_log_loss, served_model_log_loss_samples
    global served_model_log_loss_std
    training_rows = [
        MatchData(
            home_team=item.home_team,
            away_team=item.away_team,
            home_goals=item.home_goals,
            away_goals=item.away_goals,
            days_ago=item.days_ago,
            is_neutral=item.is_neutral,
            competition=item.competition or "unknown",
        )
        for item in req.matches
    ]
    try:
        validation_reference_time = datetime.now(timezone.utc)
        validation_report = walk_forward_validation(
            training_rows,
            reference_time=validation_reference_time,
            xi=champion_model.xi,
            l2_reg=champion_model.l2_reg,
            rho=champion_model.rho,
            incumbent_matches=champion_model.training_matches if champion_model.is_fitted else None,
            incumbent_reference_time=model_training_reference,
            sparse_prior=champion_model.sparse_prior,
        )
        xg_adjustment_weight = float(
            os.getenv("XG_ADJUSTMENT_WEIGHT", str(XG_ADJUSTMENT_WEIGHT_DEFAULT)) or 0.0
        )
        validation_report.setdefault("forecast_scope", {
            "validated_components": ["Dixon-Coles", "market specialists", "Elo", "recent form"],
            "excluded_components": ["xG adjustment", "match-specific bookmaker odds"],
        })
        validation_report["forecast_scope"]["xg_adjustment_weight"] = xg_adjustment_weight
        validation_report["promotion_eligible"] = xg_adjustment_weight <= 0.0
        if xg_adjustment_weight > 0.0:
            validation_report["promotion_block_reason"] = "xg_adjustment_not_replayed_in_validation"
        accepted = True
        holdout_loss = None
        baseline_loss = None
        served_loss_tolerance = None
        elc_offset_disabled = False
        decision_reason = "initial_training"
        if champion_model.is_fitted:
            if not validation_report["available"] or not validation_report["promotion_eligible"]:
                accepted = False
                decision_reason = (
                    "validation_scope_incomplete"
                    if validation_report["available"]
                    else "insufficient_walk_forward_validation"
                )
            else:
                aggregate = validation_report["aggregate"]
                candidate_aggregate = aggregate["candidate"]
                holdout_loss = candidate_aggregate["one_x_two"]["log_loss"]
                holdout_loss_std = candidate_aggregate["one_x_two"].get("log_loss_std")
                holdout_samples = candidate_aggregate.get("sample_size")
                baseline_loss = aggregate["empirical_baseline"]["one_x_two"]["log_loss"]
                accepted = (
                    np.isfinite(holdout_loss)
                    and np.isfinite(baseline_loss)
                    and holdout_loss <= baseline_loss + 0.03
                )
                rejection_reason = "walk_forward_rejected"
                incumbent_comparison = validation_report["production_champion_comparison"]
                paired_champion_available = (
                    incumbent_comparison["available"]
                    and isinstance(incumbent_comparison.get("candidate"), dict)
                    and isinstance(incumbent_comparison.get("production_champion"), dict)
                )
                if accepted and incumbent_comparison["available"]:
                    incumbent_loss = aggregate["production_champion"]["one_x_two"]["log_loss"]
                    candidate_reference_loss = holdout_loss
                    if paired_champion_available:
                        # Comparaison sur les mêmes plis uniquement : l'historique
                        # du champion ne couvre pas toujours les plis anciens.
                        candidate_reference_loss = incumbent_comparison["candidate"]["one_x_two"]["log_loss"]
                        incumbent_loss = incumbent_comparison["production_champion"]["one_x_two"]["log_loss"]
                    # Critère strict : aucun recul par rapport au champion, même
                    # dans l'erreur-type appariée.
                    accepted = candidate_reference_loss <= incumbent_loss
                    if not accepted:
                        rejection_reason = "candidate_worse_than_champion"
                championship = validation_report.get("competition_comparisons", {}).get("ELC")
                if isinstance(championship, dict) and championship.get("sample_size", 0) >= 30:
                    championship_loss = championship["candidate"]["one_x_two"]["log_loss"]
                    pooled_championship_loss = championship["candidate_pooled"]["one_x_two"]["log_loss"]
                    # Critère strict : si l'offset ELC n'apporte rien sur la
                    # validation, on ne rejette plus tout le candidat : on
                    # désactive uniquement cet offset pour que le modèle servi
                    # utilise la prédiction sans offset, meilleure sur ELC.
                    if accepted and championship_loss > pooled_championship_loss:
                        elc_offset_disabled = True
                        validation_report["elc_offset_policy"] = {
                            "offset_applied": False,
                            "reason": "candidate_with_offset_worse_than_pooled_on_validation",
                            "candidate_with_offset_log_loss": championship_loss,
                            "candidate_without_offset_log_loss": pooled_championship_loss,
                        }
                # Règle stricte demandée : un modèle déjà servi n'est jamais
                # remplacé par un candidat dont le log loss validé est supérieur.
                # L'incertitude reste rapportée, mais ne relâche pas ce verrou.
                if (
                    served_model_log_loss is not None
                    and np.isfinite(served_model_log_loss)
                    and np.isfinite(holdout_loss)
                ):
                    served_loss_tolerance = served_model_tolerance(
                        holdout_loss_std,
                        holdout_samples,
                        served_model_log_loss_std,
                        served_model_log_loss_samples,
                    )
                # Si l'échantillon de validation a changé (nouvelles compétitions,
                # historique enrichi), les deux moyennes ne mesurent pas les mêmes
                # rencontres : le verrou s'applique alors sur les mêmes plis via
                # le champion réentraîné sur son historique antérieur au cutoff.
                validation_sample_changed = (
                    served_model_log_loss_samples is not None
                    and holdout_samples is not None
                    and int(served_model_log_loss_samples) != int(holdout_samples)
                )
                if accepted and validation_sample_changed:
                    if paired_champion_available:
                        paired_candidate_loss = incumbent_comparison["candidate"]["one_x_two"]["log_loss"]
                        paired_champion_loss = incumbent_comparison["production_champion"]["one_x_two"]["log_loss"]
                        if paired_candidate_loss > paired_champion_loss:
                            accepted = False
                            rejection_reason = "candidate_worse_than_served_model"
                    elif holdout_loss > served_model_log_loss:
                        accepted = False
                        rejection_reason = "candidate_worse_than_served_model"
                elif (
                    accepted
                    and served_model_log_loss is not None
                    and np.isfinite(served_model_log_loss)
                    and np.isfinite(holdout_loss)
                    and holdout_loss > served_model_log_loss
                ):
                    accepted = False
                    rejection_reason = "candidate_worse_than_served_model"
                decision_reason = (
                    "walk_forward_accepted" if accepted else rejection_reason
                )
                validation_report["served_model_comparison"] = {
                    "available": served_model_log_loss is not None,
                    "served_model_log_loss": served_model_log_loss,
                    "served_model_holdout_matches": served_model_log_loss_samples,
                    "candidate_log_loss": holdout_loss,
                    "noise_tolerance": served_loss_tolerance,
                    "validation_sample_changed": validation_sample_changed,
                    "paired_champion_comparison_used": bool(
                        validation_sample_changed and paired_champion_available
                    ),
                    "paired_candidate_log_loss": (
                        incumbent_comparison["candidate"]["one_x_two"]["log_loss"]
                        if paired_champion_available else None
                    ),
                    "paired_champion_log_loss": (
                        incumbent_comparison["production_champion"]["one_x_two"]["log_loss"]
                        if paired_champion_available else None
                    ),
                    "promotion_rule": (
                        "paired_same_folds_candidate_log_loss_must_not_exceed_champion"
                        if validation_sample_changed and paired_champion_available
                        else "candidate_log_loss_must_not_exceed_served_log_loss"
                    ),
                    "kept_served_model": not accepted,
                }
        if holdout_loss is None and validation_report.get("available"):
            # Premier entraînement : la validation walk-forward existe déjà.
            # On retient son log loss pour que le
            # prochain candidat soit comparé au modèle réellement servi.
            aggregate = validation_report.get("aggregate") or {}
            candidate_metrics = (aggregate.get("candidate") or {})
            candidate_loss = (candidate_metrics.get("one_x_two") or {}).get("log_loss")
            if isinstance(candidate_loss, (int, float)) and np.isfinite(candidate_loss):
                holdout_loss = float(candidate_loss)
                served_model_log_loss_samples = int(
                    candidate_metrics.get("sample_size") or 0
                ) or None
                baseline_metrics = (aggregate.get("empirical_baseline") or {})
                baseline_loss = (baseline_metrics.get("one_x_two") or {}).get("log_loss")
        if accepted:
            champion_model.fit(training_rows)
            if elc_offset_disabled:
                # La prédiction ELC devient identique à la variante sans offset
                # qui a battu le candidat avec offset en validation.
                champion_model.competition_offsets.pop("ELC", None)
            # Seul un modèle promu fixe la nouvelle référence de comparaison.
            if holdout_loss is not None and np.isfinite(holdout_loss):
                served_model_log_loss = float(holdout_loss)
                promoted_metrics = (
                    validation_report.get("aggregate", {}).get("candidate", {})
                )
                served_model_log_loss_samples = int(
                    promoted_metrics.get("sample_size") or 0
                ) or None
                promoted_std = (promoted_metrics.get("one_x_two") or {}).get(
                    "log_loss_std"
                )
                served_model_log_loss_std = (
                    float(promoted_std)
                    if isinstance(promoted_std, (int, float))
                    and np.isfinite(promoted_std)
                    else None
                )
            elif req.force:
                # Un entraînement forcé n'est pas mesuré : garder l'ancienne
                # référence ferait comparer les candidats suivants au modèle
                # qui vient d'être remplacé.
                served_model_log_loss = None
                served_model_log_loss_samples = None
                served_model_log_loss_std = None
        else:
            # Keep the complete champion state. Updating Elo, specialists, xG,
            # period shares, or its training hash from a rejected candidate
            # would create a mixed model that was never validated together.
            return {
                "trained": champion_model.is_fitted,
                "accepted": False,
                "decision_reason": decision_reason,
                "holdout_log_loss": holdout_loss,
                "baseline_log_loss": baseline_loss,
                "served_model_log_loss": served_model_log_loss,
                "served_model_log_loss_tolerance": served_loss_tolerance,
                "validation_report": validation_report,
                "match_count": len(training_rows),
                "team_count": len(champion_model.team_match_counts),
                "training_hash": champion_model.training_hash,
                "artifact_hash": artifact_digest(),
                "models": {
                    "dixon_coles": {
                        "trained": champion_model.is_fitted,
                        "item_count": len(champion_model.teams),
                        "observed_count": len(champion_model.team_match_counts),
                    },
                    "elo": {"trained": len(elo_ratings) >= 2, "item_count": len(elo_ratings)},
                    "market_specialists": {
                        "trained": market_specialists.is_fitted,
                        "item_count": market_specialists.sample_count,
                    },
                },
            }
        if req.force:
            decision_reason = "forced_training"
        elif elc_offset_disabled and decision_reason == "walk_forward_accepted":
            decision_reason = "walk_forward_accepted_elc_offset_disabled"
        elif decision_reason == "initial_training":
            decision_reason = "initial_training_accepted"
    except RuntimeError as exc:
        # The model keeps its previous valid state; expose the real failure to
        # the caller instead of claiming that retraining succeeded.
        raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc
    market_specialists.fit(training_rows)

    # La part de buts en première période est estimée sur les scores de
    # mi-temps réellement fournis, puis persistée avec le modèle.
    period_model = PeriodModel()
    period_model.fit(req.matches)
    period_model_state = period_model.state.to_dict()
    period_profile.state = period_model.state

    # xG : reconstruit l'historique chronologique. Une source sans xG laisse
    # simplement les champs à None ; aucune valeur n'est extrapolée.
    xg_builder.reset()
    reference_date = date.today()
    for item in req.matches:
        try:
            xg_builder.add(XgMatch(
                match_date=reference_date - timedelta(days=float(item.days_ago)),
                home_team=item.home_team,
                away_team=item.away_team,
                home_goals=item.home_goals,
                away_goals=item.away_goals,
                home_xg=item.home_xg,
                away_xg=item.away_xg,
                home_shots=item.home_shots,
                away_shots=item.away_shots,
                home_shots_on_target=item.home_shots_on_target,
                away_shots_on_target=item.away_shots_on_target,
                competition=item.competition or "unknown",
            ))
        except (TypeError, ValueError):
            continue

    elo_ratings.clear()
    recent_form.clear()
    # Rebuild signals chronologically so no future result leaks into an earlier rating.
    for item in sorted(training_rows, key=lambda row: row.days_ago, reverse=True):
        home_rating = elo_ratings.get(item.home_team, elo_engine.default_elo)
        away_rating = elo_ratings.get(item.away_team, elo_engine.default_elo)
        new_home, new_away = elo_engine.update_ratings(
            home_rating, away_rating, item.home_goals, item.away_goals, item.is_neutral
        )
        elo_ratings[item.home_team] = new_home
        elo_ratings[item.away_team] = new_away
        home_points = 3.0 if item.home_goals > item.away_goals else (1.0 if item.home_goals == item.away_goals else 0.0)
        away_points = 3.0 if item.away_goals > item.home_goals else (1.0 if item.home_goals == item.away_goals else 0.0)
        recent_form.setdefault(item.home_team, []).append(home_points)
        recent_form.setdefault(item.away_team, []).append(away_points)
    for team in recent_form:
        recent_form[team] = recent_form[team][-5:]
    champion_model.training_hash = hashlib.sha256(
        json.dumps([item.model_dump() for item in req.matches], sort_keys=True).encode('utf-8')
    ).hexdigest()
    model_training_reference = validation_reference_time
    save_model_state()
    bootstrap_cache.clear()
    return {
        "trained": champion_model.is_fitted,
        "accepted": True,
        "decision_reason": decision_reason,
        "holdout_log_loss": holdout_loss,
        "baseline_log_loss": baseline_loss,
        "served_model_log_loss": served_model_log_loss,
        "validation_report": validation_report,
        "match_count": len(training_rows),
        "team_count": len(champion_model.team_match_counts),
        "training_hash": champion_model.training_hash,
        "artifact_hash": artifact_digest(),
        "models": {
            "dixon_coles": {
                "trained": champion_model.is_fitted,
                "item_count": len(champion_model.teams),
                "observed_count": len(champion_model.team_match_counts),
            },
            "elo": {
                "trained": len(elo_ratings) >= 2,
                "item_count": len(elo_ratings),
            },
            "market_specialists": {
                "trained": market_specialists.is_fitted,
                "item_count": market_specialists.sample_count,
            },
        },
    }


@app.post("/v1/predict", response_model=PredictResponse, dependencies=[Depends(require_internal_secret)])
@serialized_model_state()
def predict(req: PredictRequest):
    t0 = time.perf_counter()

    # Calculate lambdas
    if req.lambda_home_override is not None and req.lambda_away_override is not None:
        lh = max(0.1, req.lambda_home_override)
        la = max(0.1, req.lambda_away_override)
        warnings = ["custom_lambdas_override"]
    else:
        lh, la, warnings = champion_model.predict_lambdas(
            req.home_team,
            req.away_team,
            req.is_neutral_ground,
            competition_total=req.competition_goals_per_match,
            international=req.is_international,
            competition=req.competition,
        )

    # Classement : les features complètes (position, points par match,
    # différence de buts par match, écart de points, table domicile/extérieur)
    # déplacent le 1N2 publié après le mélange. Le prior simple sur les buts
    # attendus ne sert que si ces features manquent.
    standings_edge = None
    if req.standings is not None:
        computed = edges_from_raw(req.standings.model_dump())
        if computed is not None:
            standings_edge = computed["strength_edge"]
    standings_applied = False
    if standings_edge is None:
        lh, la, standings_applied = apply_standings_prior(
            lh, la, req.home_rank, req.away_rank, req.league_size
        )
        if standings_applied:
            warnings.append("standings_prior_applied")

    # Availability and schedule adjustments are applied only when sourced data exists.
    if req.absence_penalty_home or req.absence_penalty_away:
        lh *= max(0.70, 1.0 - req.absence_penalty_home)
        la *= max(0.70, 1.0 - req.absence_penalty_away)
        warnings.append("availability_adjustment_applied")
    if req.rest_days_home < 3 or req.rest_days_away < 3:
        if req.rest_days_home < 3:
            lh *= 0.95
        if req.rest_days_away < 3:
            la *= 0.95
        warnings.append("short_rest_adjustment_applied")

    # Ajustement xG borné : uniquement des matchs antérieurs à aujourd'hui,
    # poids plafonné par la couverture réelle des deux équipes.
    xg_report = None
    if req.lambda_home_override is None and len(xg_builder) > 0:
        as_of = date.today()
        xg_weight = float(os.getenv("XG_ADJUSTMENT_WEIGHT", str(XG_ADJUSTMENT_WEIGHT_DEFAULT)) or 0.0)
        home_xg_features = xg_builder.features(req.home_team, as_of)
        away_xg_features = xg_builder.features(req.away_team, as_of)
        competition_reference = req.competition
        baseline = xg_builder.baseline(as_of, competition_reference)
        if competition_reference is not None and not baseline.get("available"):
            baseline = xg_builder.baseline(as_of)
            competition_reference = "all"
        adjustment = adjust_lambdas_with_xg(
            lh, la, home_xg_features, away_xg_features, baseline, weight=xg_weight
        )
        lh, la = adjustment.lambda_home, adjustment.lambda_away
        xg_report = adjustment.to_dict()
        xg_report["home_profile"] = home_xg_features.to_dict()
        xg_report["away_profile"] = away_xg_features.to_dict()
        xg_report["competition_reference"] = competition_reference or "all"
        if adjustment.applied:
            warnings.append("xg_adjustment_applied")
        else:
            warnings.append(f"xg_not_applied:{adjustment.reason}")

    # L'ensemble donne une cible de 1N2. La matrice publiée est ensuite
    # recalculée par Dixon-Coles : elle n'est plus déformée zone par zone.
    base_matrix, _, _ = compute_score_matrix(lh, la, champion_model.rho)
    dc_1n2 = extract_match_markets_from_matrix(base_matrix)["1N2"]
    specialist_matrices = market_specialists.predict(base_matrix, req.home_team, req.away_team)
    reconciled = reconcile_score_matrices(
        base_matrix,
        specialist_matrices,
        {"outcome": 0.15, "goals": 0.15, "btts": 0.10, "exact_score": 0.05},
    )
    # Les poids ci-dessus somment à 0,45 et ne servent qu'à lire une cible.
    reconciled = 0.55 * base_matrix + 0.45 * reconciled
    reconciled = reconciled / max(float(reconciled.sum()), 1e-12)
    structural = extract_match_markets_from_matrix(reconciled)
    warnings.append("reconciled_score_distribution_applied")

    elo_probs = elo_engine.predict_1n2(
        elo_ratings.get(req.home_team, elo_engine.default_elo),
        elo_ratings.get(req.away_team, elo_engine.default_elo),
        req.is_neutral_ground,
    )
    home_form = np.mean(recent_form.get(req.home_team, [1.0])) / 3.0
    away_form = np.mean(recent_form.get(req.away_team, [1.0])) / 3.0
    form_delta = float(np.clip(home_form - away_form, -1.0, 1.0))
    form_home = float(np.clip(0.33 + 0.18 * form_delta, 0.10, 0.70))
    form_away = float(np.clip(0.33 - 0.18 * form_delta, 0.10, 0.70))
    form_draw = max(0.0, 1.0 - form_home - form_away)
    form_total = form_home + form_draw + form_away
    form_probs = [form_home / form_total, form_draw / form_total, form_away / form_total]
    has_unknown_team = any(w.startswith("unknown_or_promoted_team:") for w in warnings)
    has_low_sample_team = any(w.startswith("low_sample_team:") for w in warnings)
    has_sparse_team_history = has_unknown_team or has_low_sample_team
    market_weight = 0.0
    tuned_market_weight = competition_market_weight(req.competition)
    if req.market_probabilities is not None:
        market_weight = market_weight_for(req.competition, has_sparse_team_history)
        warnings.append("market_sanity_blend_applied")
        if tuned_market_weight is not None:
            warnings.append(f"market_weight_per_competition_applied:{req.competition}")
        elif has_sparse_team_history:
            warnings.append("market_weight_increased_due_to_sparse_history")
    published = blend_published_1n2(
        [structural["1N2"]["home"], structural["1N2"]["draw"], structural["1N2"]["away"]],
        elo_probs,
        form_probs,
        req.market_probabilities,
        market_weight,
    )
    warnings.append("elo_form_ensemble_applied")

    # Calibration 1N2 mesurée sur les pronostics réglés. Elle s'applique avant
    # la projection Dixon-Coles : la matrice publiée reste donc cohérente avec
    # la cible 1N2 calibrée.
    served_calibration_version = CALIBRATION_VERSION
    if req.one_n_two_calibration:
        published = apply_platt_1n2(published, req.one_n_two_calibration)
        served_calibration_version = req.calibration_version or "platt_1n2"
        warnings.append("one_n_two_calibration_applied")

    # Poids réglé sur la validation walk-forward (rapport
    # `docs/backtests/standings-features.md`).
    standings_feature_weight = float(os.getenv("STANDINGS_FEATURE_WEIGHT", "0") or 0.0)
    if standings_edge is not None and standings_feature_weight > 0:
        published = apply_probability_edge(published, standings_edge, standings_feature_weight)
        warnings.append("standings_features_applied")

    # Une équipe sans historique ne possède aucun signal propre : le marché est
    # alors la seule preuve disponible. Le déplacement reste borné, mais il doit
    # être assez large pour que la cible du blend soit représentable, sinon la
    # projection ramène le 1N2 au modèle et la confiance retombe à tort.
    projection_shift = MAX_ENSEMBLE_LOG_SHIFT
    if has_sparse_team_history and req.market_probabilities is not None:
        projection_shift = 0.5

    lh, la, matrix, residual_mass, n = project_lambdas_to_dixon_coles(
        lh,
        la,
        champion_model.rho,
        published[0],
        published[1],
        published[2],
        max_log_shift=projection_shift,
    )
    warnings.append("dixon_coles_joint_preserved")
    markets = extract_match_markets_from_matrix(matrix)

    # Marchés étendus : construits depuis la matrice finale, la distribution
    # par période et les comptages réellement fournis par Laravel. Une famille
    # sans données ne produit aucune sélection.
    period_model = PeriodModel()
    period_model.state = period_profile.state
    if req.period_share is not None:
        period_model.load(req.period_share)
    engine = MarketEngine(req.market_calibration or {})
    extended = engine.generate(
        str(req.match_id or "match-sim"),
        matrix,
        lh,
        la,
        champion_model.rho,
        context={
            "team_names": {"home": req.home_team, "away": req.away_team},
            "quality_score": req.quality_score,
            "counts": req.counts or {},
            "players": req.players or [],
            "sample_size": len(champion_model.training_matches),
        },
        period_model=period_model,
    )
    categories = rank_categories(extended["predictions"], limit_per_category=8)
    combinations = build_combinations(
        extended["predictions"],
        {str(req.match_id or "match-sim"): matrix},
    )

    # Le 1N2 final publié applique 60 % de marché de façon isolée. La matrice,
    # les marchés dérivés et les combinés restent ceux calculés ci-dessus avec
    # la cible de production.
    if req.market_probabilities is not None:
        isolated_1n2 = blend_published_1n2(
            [structural["1N2"]["home"], structural["1N2"]["draw"], structural["1N2"]["away"]],
            elo_probs,
            form_probs,
            req.market_probabilities,
            (
                tuned_market_weight
                if tuned_market_weight is not None
                else ISOLATED_PUBLISHED_1N2_MARKET_WEIGHT
            ),
        )
        if req.one_n_two_calibration:
            isolated_1n2 = apply_platt_1n2(isolated_1n2, req.one_n_two_calibration)
        if standings_edge is not None and standings_feature_weight > 0:
            isolated_1n2 = apply_probability_edge(isolated_1n2, standings_edge, standings_feature_weight)
        isolated_total = sum(isolated_1n2)
        isolated_1n2 = [float(value) / isolated_total for value in isolated_1n2]
        markets["1N2"] = {
            "home": round(isolated_1n2[0], 4),
            "draw": round(isolated_1n2[1], 4),
            "away": round(isolated_1n2[2], 4),
            "fair_odds": {
                "home": round(1.0 / isolated_1n2[0], 3) if isolated_1n2[0] > 0 else 999.0,
                "draw": round(1.0 / isolated_1n2[1], 3) if isolated_1n2[1] > 0 else 999.0,
                "away": round(1.0 / isolated_1n2[2], 3) if isolated_1n2[2] > 0 else 999.0,
            },
        }
        for prediction in extended["predictions"]:
            if prediction.get("market_id") != "1x2":
                continue
            selection = prediction.get("selection")
            if selection in ("home", "draw", "away"):
                probability = float(markets["1N2"][selection])
                prediction["probability"] = probability
                prediction["fair_odds"] = round(1.0 / probability, 3) if probability > 0 else None

    p_home = markets["1N2"]["home"]
    p_draw = markets["1N2"]["draw"]
    p_away = markets["1N2"]["away"]

    dc_point = [float(dc_1n2["home"]), float(dc_1n2["draw"]), float(dc_1n2["away"])]
    achieved = [p_home, p_draw, p_away]

    def shift_bootstrap_row(row):
        shifted = [max(1e-4, achieved[index] + (float(row[index]) - dc_point[index])) for index in range(3)]
        return shifted

    bootstrap_replicates = int(os.getenv("PREDICTION_BOOTSTRAP_REPLICATES", "0"))
    bootstrap_min_observations = int(os.getenv("PREDICTION_BOOTSTRAP_MIN_OBSERVATIONS", "20"))
    bootstrap_key = f"{champion_model.training_hash}:{req.home_team}:{req.away_team}:{req.is_neutral_ground}:{bootstrap_replicates}:{round(p_home, 4)}"
    intervals = bootstrap_cache.get(bootstrap_key)
    if intervals is None:
        intervals = champion_model.bootstrap_1n2_intervals(
            req.home_team,
            req.away_team,
            req.is_neutral_ground,
            replicates=bootstrap_replicates,
            min_observations=bootstrap_min_observations,
            seed=abs(hash(bootstrap_key)) % (2**32),
            adjust=shift_bootstrap_row if bootstrap_replicates > 0 else None,
        )
        bootstrap_cache[bootstrap_key] = intervals
    if intervals.get("available"):
        interval_values = intervals["intervals"]
        ci80_home, ci95_home = interval_values["home"]["ci80"], interval_values["home"]["ci95"]
        ci80_draw, ci95_draw = interval_values["draw"]["ci80"], interval_values["draw"]["ci95"]
        ci80_away, ci95_away = interval_values["away"]["ci80"], interval_values["away"]["ci95"]
        warnings.append("published_probability_bootstrap_intervals_available")
    else:
        ci80_home = ci95_home = ci80_draw = ci95_draw = ci80_away = ci95_away = None
        warnings.append(f"uncertainty_not_estimable:{intervals.get('method', 'unknown')}")

    ordered_probs = sorted([p_home, p_draw, p_away], reverse=True)
    max_probability = ordered_probs[0]
    probability_margin = ordered_probs[0] - ordered_probs[1]

    # A missing history lowers the displayed confidence. It never removes the pick.
    limited_data_mode = True
    limited_data_reasons: List[str] = []

    if not champion_model.is_fitted:
        quality_tier = "insufficient"
        confidence_tier = "low"
        limited_data_reasons.append("model_not_trained_using_reference_distribution")
    # Seuil aligné sur le tier `usable` de FootballDataService (82+).
    elif req.quality_score < MIN_OFFICIAL_QUALITY_SCORE:
        quality_tier = "insufficient" if req.quality_score < 58 else "degraded"
        confidence_tier = "low"
        limited_data_reasons.append("unverified_data_quality")
    elif has_sparse_team_history and req.market_probabilities is None:
        quality_tier = "degraded"
        confidence_tier = "low"
        limited_data_reasons.append("sparse_team_history_without_market")
    elif "expected_goals_clamped" in warnings:
        quality_tier = "insufficient"
        confidence_tier = "low"
        limited_data_reasons.append("extreme_expected_goals")
    elif max_probability < 0.60 or probability_margin < 0.18:
        quality_tier = "degraded"
        confidence_tier = "low"
        limited_data_reasons.append("low_separation")
    elif max_probability < 0.65 or probability_margin < 0.25:
        quality_tier = "degraded"
        confidence_tier = "medium"
    else:
        quality_tier = "usable"
        confidence_tier = "high"

    # Un marché complet améliore la lecture d'une équipe peu observée, sans
    # jamais transformer la prédiction en probabilité de marché calibrée.
    if has_sparse_team_history and req.market_probabilities is not None:
        warnings.append("market_backed_prediction_with_limited_team_history")
        if quality_tier == "usable":
            quality_tier = "degraded"
        # Un historique d'équipe limité plafonne la confiance, même lorsque la
        # cote du marché renforce la séparation des probabilités.
        if confidence_tier == "high":
            confidence_tier = "medium"

    is_abstained = False
    if limited_data_reasons:
        warnings.extend(f"limited_data:{reason}" for reason in limited_data_reasons)
    abstain_reason = limited_data_reasons[0] if limited_data_reasons else None

    duration_ms = int((time.perf_counter() - t0) * 1000)

    # Cryptographic snapshot hash
    data_str = f"{req.match_id}|{req.home_team}|{req.away_team}|{lh:.3f}|{la:.3f}|{req.quality_score}"
    snapshot_hash = hashlib.sha256(data_str.encode("utf-8")).hexdigest()

    return {
        "match_id": req.match_id or "match-sim",
        "status": "ok",
        "availability_status": "PYTHON_READY",
        "data_quality": req.quality_score,
        "available_markets": list(markets.keys()),
        "missing_data": [warning for warning in warnings if any(token in warning for token in ("unknown", "low_sample", "insufficient", "abstain", "untrained", "limited_data", "reference_distribution"))],
        "uncertainty": (
            {"low": "high", "medium": "medium", "high": "low"}.get(confidence_tier, "high")
            if intervals.get("available")
            else "high"
        ),
        "model": {
            "version": MODEL_VERSION if champion_model.is_fitted else "M3_UNTRAINED_FALLBACK",
            "family": "pure",
            "calibration_version": served_calibration_version,
        },
        "computed_at": datetime.now(timezone.utc).isoformat(),
        "data_snapshot_hash": snapshot_hash,
        "expected_goals": {
            "home": round(lh, 3),
            "away": round(la, 3),
            "total": round(lh + la, 3),
        },
        "probabilities": {
            "home": {"p": p_home, "ci80": ci80_home, "ci95": ci95_home},
            "draw": {"p": p_draw, "ci80": ci80_draw, "ci95": ci95_draw},
            "away": {"p": p_away, "ci80": ci80_away, "ci95": ci95_away},
        },
        "markets": markets,
        "top_scores": markets["top_scores"],
        "matrix": {
            "max_goals": n,
            "truncated_mass": float(residual_mass),
            "grid": [[round(float(cell), 6) for cell in row] for row in matrix],
        },
        "quality": {
            "score": req.quality_score,
            "tier": quality_tier,
            "confidence_tier": confidence_tier,
        },
        "confidence_tier": confidence_tier,
        "abstain": is_abstained,
        "limited_data_mode": limited_data_mode,
        "abstain_reason": abstain_reason,
        "warnings": warnings,
        "duration_ms": duration_ms,
        "uncertainty_method": intervals.get("method", "unavailable"),
        "uncertainty_replicates": int(intervals.get("valid_replicates", 0)),
        "xg": xg_report,
        "market_predictions": extended["predictions"],
        "market_categories": categories,
        "market_coverage": extended["coverage"],
        "combinations": combinations,
        "market_registry": registry_summary(),
        "period_profile": period_model.state.to_dict(),
    }


@app.get("/v1/markets/registry", dependencies=[Depends(require_internal_secret)])
def markets_registry():
    """Catalogue centralisé des marchés et de leur statut de couverture."""
    from app.core.market_registry import MARKETS, FAMILIES

    return {
        "summary": registry_summary(),
        "families": FAMILIES,
        "markets": [definition.to_dict() for definition in MARKETS],
    }


@app.post("/v1/score-matrix", dependencies=[Depends(require_internal_secret)])
def score_matrix(req: ScoreMatrixRequest) -> Dict[str, Any]:
    """Grille de scores pour deux lambdas, sans recalcul de la prédiction.

    Sert aux fiches de match déjà enregistrées : la grille n'est pas stockée en
    base, mais elle se déduit exactement des lambdas enregistrés et du rho du
    modèle servi. C'est la même fonction que celle utilisée par /v1/predict.
    """
    if not champion_model.is_fitted:
        raise HTTPException(status_code=503, detail="Model is not fitted.")

    matrix, residual_mass, n = compute_score_matrix(
        req.lambda_home, req.lambda_away, champion_model.rho
    )

    return {
        "model_version": MODEL_VERSION,
        "lambda_home": req.lambda_home,
        "lambda_away": req.lambda_away,
        "matrix": {
            "max_goals": n,
            "truncated_mass": float(residual_mass),
            "grid": [[round(float(cell), 6) for cell in row] for row in matrix],
        },
    }


@app.post("/v1/odds/devig", response_model=DevigResponse, dependencies=[Depends(require_internal_secret)])
def remove_margin(req: DevigRequest):
    try:
        res = devig_odds(req.odds, req.method)
        return res
    except ValueError as e:
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_ENTITY,
            detail=str(e),
        )


@app.post("/v1/evaluate", response_model=EvaluateResponse, dependencies=[Depends(require_internal_secret)])
def evaluate_predictions(req: EvaluateRequest):
    if not req.items:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail="Evaluation list cannot be empty.",
        )

    rps_list = []
    log_loss_list = []
    brier_list = []
    probability_rows = []
    outcomes = []

    for it in req.items:
        rps = calculate_rps(it.p_home, it.p_draw, it.p_away, it.outcome)
        ll = calculate_log_loss(it.p_home, it.p_draw, it.p_away, it.outcome)
        br = calculate_brier_multiclass(it.p_home, it.p_draw, it.p_away, it.outcome)

        rps_list.append(rps)
        log_loss_list.append(ll)
        brier_list.append(br)

        probability_rows.append([it.p_home, it.p_draw, it.p_away])
        outcomes.append(it.outcome)

    multiclass_ece = calculate_multiclass_ece(probability_rows, outcomes, n_bins=10, adaptive=True)
    ece = multiclass_ece["global_ece"]
    probability_column_by_label = {"HOME": 0, "DRAW": 1, "AWAY": 2}
    sklearn_labels = sorted(probability_column_by_label)
    sklearn_probabilities = np.asarray(probability_rows, dtype=float)[
        :, [probability_column_by_label[label] for label in sklearn_labels]
    ]
    outcome_aliases = {"1": "HOME", "N": "DRAW", "2": "AWAY"}
    sklearn_outcomes = np.asarray([
        outcome_aliases.get(str(outcome).upper(), str(outcome).upper())
        for outcome in outcomes
    ], dtype=str)
    sklearn_brier = float(brier_score_loss(
        sklearn_outcomes,
        sklearn_probabilities,
        labels=sklearn_labels,
        scale_by_half=False,
    ))
    sklearn_log_loss = float(log_loss(
        sklearn_outcomes,
        sklearn_probabilities,
        labels=sklearn_labels,
    ))
    sklearn_calibration = {}
    for index, outcome_name in enumerate(sklearn_labels):
        binary_outcomes = (sklearn_outcomes == outcome_name).astype(int)
        positive_count = int(binary_outcomes.sum())
        negative_count = int(len(binary_outcomes) - positive_count)
        if positive_count == 0 or negative_count == 0:
            sklearn_calibration[outcome_name.lower()] = {
                "available": False,
                "reason": "holdout_contains_only_one_class",
                "positive_count": positive_count,
                "negative_count": negative_count,
                "bins": [],
            }
            continue

        observed_frequency, mean_probability = calibration_curve(
            binary_outcomes,
            sklearn_probabilities[:, index],
            n_bins=min(10, max(2, len(binary_outcomes) // 10)),
            strategy="quantile",
        )
        sklearn_calibration[outcome_name.lower()] = {
            "available": True,
            "positive_count": positive_count,
            "negative_count": negative_count,
            "bins": [
                {
                    "mean_predicted_probability": round(float(predicted), 6),
                    "observed_frequency": round(float(observed), 6),
                }
                for predicted, observed in zip(mean_probability, observed_frequency)
            ],
        }

    return {
        "sample_size": len(req.items),
        "mean_rps": round(float(sum(rps_list) / len(rps_list)), 5),
        "mean_log_loss": round(float(sum(log_loss_list) / len(log_loss_list)), 5),
        "mean_brier": round(float(sum(brier_list) / len(brier_list)), 5),
        "ece": round(ece, 5),
        "details": {
            "bins": multiclass_ece["bins"]["HOME"],
            "multiclass_ece": multiclass_ece,
            "ece_home": multiclass_ece["ece_home"],
            "ece_draw": multiclass_ece["ece_draw"],
            "ece_away": multiclass_ece["ece_away"],
            "scikit_learn": {
                "version": sklearn.__version__,
                "log_loss": round(sklearn_log_loss, 6),
                "brier_score": round(sklearn_brier, 6),
                "brier_scale": "multiclass_0_to_2",
                "calibration": sklearn_calibration,
            },
            "min_rps": round(float(min(rps_list)), 5),
            "max_rps": round(float(max(rps_list)), 5),
        },
    }
