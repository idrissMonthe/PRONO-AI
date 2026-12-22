"""
Pydantic schemas for the AI Prediction & Statistics Service (CDC Section 14.6 & 29.4)
"""
from math import isclose
from typing import Any, Dict, List, Literal, Optional
from pydantic import BaseModel, Field, field_validator, model_validator


class ProbabilityInterval(BaseModel):
    p: float
    ci80: Optional[List[float]] = None
    ci95: Optional[List[float]] = None


class ProbabilitiesBlock(BaseModel):
    home: ProbabilityInterval
    draw: ProbabilityInterval
    away: ProbabilityInterval


class ExpectedGoalsBlock(BaseModel):
    home: float
    away: float
    total: float


class QualityBlock(BaseModel):
    score: float
    tier: Literal["usable", "degraded", "insufficient"]
    confidence_tier: Literal["low", "medium", "high"]


class MatrixMetaBlock(BaseModel):
    max_goals: int
    truncated_mass: float
    # Grille score-par-score réellement utilisée, ligne = buts domicile.
    grid: Optional[List[List[float]]] = None


class ScoreMatrixRequest(BaseModel):
    lambda_home: float = Field(ge=0.1, le=8.0)
    lambda_away: float = Field(ge=0.1, le=8.0)


class ScorePrediction(BaseModel):
    score: str
    p: float


class StandingsFeatures(BaseModel):
    """Features de classement d'avant-match, calculées par Laravel uniquement
    sur les rencontres terminées avant le coup d'envoi. Absent = aucun
    ajustement par les features de classement."""

    home_position: int = Field(ge=1, le=30)
    away_position: int = Field(ge=1, le=30)
    league_size: int = Field(ge=2, le=30)
    home_points_per_match: float = Field(ge=0.0, le=3.0)
    away_points_per_match: float = Field(ge=0.0, le=3.0)
    home_goal_diff_per_match: float = Field(ge=-10.0, le=10.0)
    away_goal_diff_per_match: float = Field(ge=-10.0, le=10.0)
    points_gap: int = Field(ge=-100, le=100)
    min_played: int = Field(ge=1, le=60)
    home_home_points_per_match: Optional[float] = Field(default=None, ge=0.0, le=3.0)
    away_away_points_per_match: Optional[float] = Field(default=None, ge=0.0, le=3.0)


class PredictRequest(BaseModel):
    match_id: Optional[str] = "demo-match-1"
    home_team: str = Field(min_length=1, max_length=100)
    away_team: str = Field(min_length=1, max_length=100)
    is_neutral_ground: bool = False
    quality_score: float = Field(default=100.0, ge=0.0, le=100.0)
    lambda_home_override: Optional[float] = Field(default=None, ge=0.1, le=8.0)
    lambda_away_override: Optional[float] = Field(default=None, ge=0.1, le=8.0)
    market_probabilities: Optional[List[float]] = Field(default=None, min_length=3, max_length=3)
    absence_penalty_home: float = Field(default=0.0, ge=0.0, le=0.5)
    absence_penalty_away: float = Field(default=0.0, ge=0.0, le=0.5)
    rest_days_home: float = Field(default=7.0, ge=0.0, le=60.0)
    rest_days_away: float = Field(default=7.0, ge=0.0, le=60.0)
    is_international: bool = False
    # Classement courant dans le championnat (1 = premier). Absent = aucun
    # ajustement de classement n'est appliqué.
    home_rank: Optional[int] = Field(default=None, ge=1, le=60)
    away_rank: Optional[int] = Field(default=None, ge=1, le=60)
    league_size: Optional[int] = Field(default=None, ge=2, le=60)
    # Features de classement complètes (position, points par match, différence
    # de buts par match, écart de points, table domicile/extérieur). Quand ce
    # bloc est fourni, il remplace le prior de classement simple ci-dessus.
    standings: Optional[StandingsFeatures] = None
    competition_goals_per_match: Optional[float] = Field(default=None, ge=0.4, le=6.0)
    # Code de compétition interne : sert à choisir la bonne référence xG.
    competition: Optional[str] = Field(default=None, max_length=20)
    # Contexte optionnel des marchés étendus. Absent = ces familles ne sont
    # pas publiées (aucune valeur n'est inventée).
    period_share: Optional[Dict[str, Any]] = None
    counts: Optional[Dict[str, Any]] = None
    players: Optional[List[Dict[str, Any]]] = None
    market_calibration: Optional[Dict[str, float]] = None
    # Calibration Platt 1N2 (a, b) par issue. Laravel ne l'envoie que si elle a
    # battu le modèle servi en validation chronologique.
    one_n_two_calibration: Optional[Dict[str, Dict[str, float]]] = None
    calibration_version: Optional[str] = Field(default=None, max_length=80)

    @field_validator("home_team", "away_team")
    @classmethod
    def team_name_must_not_be_blank(cls, value: str) -> str:
        value = value.strip()
        if not value:
            raise ValueError("Team name must not be blank.")
        return value

    @model_validator(mode="after")
    def lambda_overrides_must_be_paired(self):
        if (self.lambda_home_override is None) != (self.lambda_away_override is None):
            raise ValueError("Both lambda overrides must be provided together.")
        return self

    @field_validator("market_probabilities")
    @classmethod
    def market_probabilities_must_be_valid(cls, value):
        if value is not None and (any(p < 0 or p > 1 for p in value) or abs(sum(value) - 1.0) > 1e-3):
            raise ValueError("Market probabilities must be three values summing to 1.")
        return value


class PredictResponse(BaseModel):
    match_id: str
    status: Literal["ok", "insufficient_data"] = "ok"
    availability_status: Literal["PYTHON_READY", "LIMITED_DATA", "NO_ANALYSIS"] = "PYTHON_READY"
    data_quality: float = 0.0
    available_markets: List[str] = Field(default_factory=list)
    missing_data: List[str] = Field(default_factory=list)
    uncertainty: Literal["low", "medium", "high"] = "low"
    model: Dict[str, str]
    computed_at: str
    data_snapshot_hash: str
    expected_goals: ExpectedGoalsBlock
    probabilities: ProbabilitiesBlock
    markets: Dict[str, Any]
    top_scores: List[ScorePrediction]
    matrix: MatrixMetaBlock
    quality: QualityBlock
    confidence_tier: Literal["low", "medium", "high"]
    abstain: bool
    limited_data_mode: bool = False
    abstain_reason: Optional[str] = None
    warnings: List[str]
    duration_ms: int
    uncertainty_method: str = "unavailable"
    uncertainty_replicates: int = 0
    # Couverture statistique réelle du pronostic (xG et historique d'équipe).
    xg: Optional[Dict[str, Any]] = None
    # Marchés calculés automatiquement, leur classement et leur couverture.
    market_predictions: List[Dict[str, Any]] = Field(default_factory=list)
    market_categories: Dict[str, List[Dict[str, Any]]] = Field(default_factory=dict)
    market_coverage: Dict[str, Any] = Field(default_factory=dict)
    combinations: Dict[str, List[Dict[str, Any]]] = Field(default_factory=dict)
    market_registry: Dict[str, Any] = Field(default_factory=dict)
    period_profile: Optional[Dict[str, Any]] = None


class DevigRequest(BaseModel):
    odds: List[float]
    method: Literal["shin", "power", "proportional"] = "shin"


class DevigResponse(BaseModel):
    method: str
    input_odds: List[float]
    overround: float
    true_probabilities: List[float]
    fair_odds: List[float]
    param: Dict[str, Any]


class EvaluateItem(BaseModel):
    p_home: float = Field(ge=0.0, le=1.0)
    p_draw: float = Field(ge=0.0, le=1.0)
    p_away: float = Field(ge=0.0, le=1.0)
    outcome: Literal["HOME", "DRAW", "AWAY", "1", "N", "2"]

    @model_validator(mode="after")
    def probabilities_must_sum_to_one(self):
        if not isclose(self.p_home + self.p_draw + self.p_away, 1.0, abs_tol=1e-3):
            raise ValueError("1N2 probabilities must sum to 1.")
        return self


class EvaluateRequest(BaseModel):
    items: List[EvaluateItem]


class EvaluateResponse(BaseModel):
    sample_size: int
    mean_rps: float
    mean_log_loss: float
    mean_brier: float
    ece: float
    details: Dict[str, Any]


class TrainingMatch(BaseModel):
    home_team: str = Field(min_length=1, max_length=100)
    away_team: str = Field(min_length=1, max_length=100)
    home_goals: int = Field(ge=0, le=30)
    away_goals: int = Field(ge=0, le=30)
    # Borne volontairement large : une donnée historique (StatsBomb 2015-16)
    # peut dépasser dix ans et reste utilisable pour l'entraînement.
    days_ago: float = Field(ge=0, le=36500)
    is_neutral: bool = False
    # Scores à la mi-temps : servent uniquement à estimer la répartition des
    # buts entre les périodes. Nuls quand la source ne les fournit pas.
    ht_home_score: Optional[int] = Field(default=None, ge=0, le=30)
    ht_away_score: Optional[int] = Field(default=None, ge=0, le=30)
    # xG reste optionnel : une source qui ne le fournit pas laisse ces champs
    # nuls, et le moteur conserve alors Dixon-Coles sans invention de valeur.
    home_xg: Optional[float] = Field(default=None, ge=0.0, le=10.0)
    away_xg: Optional[float] = Field(default=None, ge=0.0, le=10.0)
    home_shots: Optional[int] = Field(default=None, ge=0, le=100)
    away_shots: Optional[int] = Field(default=None, ge=0, le=100)
    home_shots_on_target: Optional[int] = Field(default=None, ge=0, le=100)
    away_shots_on_target: Optional[int] = Field(default=None, ge=0, le=100)
    competition: Optional[str] = Field(default=None, max_length=20)


class TrainRequest(BaseModel):
    matches: List[TrainingMatch] = Field(min_length=5, max_length=50000)
    # Force le recalcul du candidat. Si un modèle est déjà servi, la validation
    # chronologique et la règle stricte de non-régression restent obligatoires.
    force: bool = False


class TrainedModelStatus(BaseModel):
    trained: bool
    item_count: int
    observed_count: Optional[int] = None


class TrainResponse(BaseModel):
    trained: bool
    accepted: bool = True
    decision_reason: Optional[str] = None
    holdout_log_loss: Optional[float] = None
    baseline_log_loss: Optional[float] = None
    # Log loss du modèle actuellement servi : un candidat pire est refusé.
    served_model_log_loss: Optional[float] = None
    # Incertitude estimée, informative uniquement; le contrôle de promotion est strict.
    served_model_log_loss_tolerance: Optional[float] = None
    validation_report: Optional[Dict[str, Any]] = None
    match_count: int
    team_count: int
    training_hash: str
    # SHA-256 du fichier d'état écrit juste après l'entraînement : c'est lui
    # qu'on stocke dans model_versions.artifact_hash pour vérifier le modèle servi.
    artifact_hash: Optional[str] = None
    models: Dict[str, TrainedModelStatus]
