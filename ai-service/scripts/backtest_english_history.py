"""Mesure walk-forward de l'apport de l'historique anglais ancien.

Question mesurée : entraîner le moteur sur les 15 saisons anglaises
(seanelvidge/England-football-results) fait-il baisser la log loss par rapport
à un entraînement limité aux matchs récents ?

Protocole
---------
* évaluation : toutes les rencontres des N dernières saisons (2 par défaut) ;
* réentraînement tous les `--refit-every` matchs évalués, uniquement sur les
  matchs strictement antérieurs ;
* référence : les `--baseline-matches` derniers matchs avant la prédiction
  (plafond d'historique proche de celui du modèle servi) ;
* variante : tout l'historique anglais disponible (jusqu'à 15 saisons) ;
* mêmes constantes de production pour les deux (Dixon-Coles, spécialistes,
  Elo, forme), aucune cote (le fichier source n'en contient pas) ;
* décision : variante retenue si la log loss baisse au test et que le test de
  Diebold-Mariano donne p < 0,05.

Usage
-----
    python -m scripts.backtest_english_history \
        --dataset /app/data/england-results-dataset.json \
        --output-json /app/data/english-history-tuning.json \
        --output-md /app/data/english-history.md
"""

from __future__ import annotations

import argparse
import json
import math
import sys
from collections import defaultdict
from datetime import datetime, timezone
from pathlib import Path
from typing import Dict, List, Optional, Sequence

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import numpy as np

from app.core.dixon_coles import compute_score_matrix, extract_match_markets_from_matrix, reconcile_score_matrices
from app.core.elo import EloEngine
from app.core.market_specialists import MarketSpecialists
from app.core.metrics import calculate_log_loss, diebold_mariano_test
from app.core.poisson_regressor import DixonColesModel
from scripts.backtest_walkforward import BacktestMatch, load_dataset, to_training_rows
from scripts.tune_blend_weights import (
    ELO_DEFAULT,
    ELO_HOME_ADVANTAGE,
    ELO_K_FACTOR,
    PRODUCTION_BLEND,
    PRODUCTION_DC,
    PRODUCTION_RECONCILIATION,
    PRODUCTION_SPECIALIST_WEIGHT,
    _normalize,
    elo_row,
    form_row,
    update_elo_and_form,
)

OUTCOME_INDEX = {"HOME": 0, "DRAW": 1, "AWAY": 2}


def outcome_label(match: BacktestMatch) -> str:
    if match.home_goals > match.away_goals:
        return "HOME"
    if match.home_goals == match.away_goals:
        return "DRAW"
    return "AWAY"


class FittedEngine:
    """Dixon-Coles + spécialistes + mixture de production, sans marché."""

    def __init__(self, matches: Sequence[BacktestMatch], as_of_index: int, max_matches: Optional[int]) -> None:
        history = matches[:as_of_index]
        if max_matches is not None:
            history = history[-max_matches:]
        self.model = DixonColesModel(**PRODUCTION_DC)
        self.model.fit(to_training_rows(history, matches[as_of_index].match_date))
        self.specialists = MarketSpecialists()
        self.specialists.fit(to_training_rows(history, matches[as_of_index].match_date))
        self.team_counts = self.model.team_match_counts

    def probability(self, match: BacktestMatch, elo: np.ndarray, form: np.ndarray) -> np.ndarray:
        lambda_home, lambda_away, _ = self.model.predict_lambdas(
            match.home_team, match.away_team, competition=match.competition
        )
        base_matrix, _, _ = compute_score_matrix(lambda_home, lambda_away, self.model.rho)
        specialist_matrices = self.specialists.predict(base_matrix, match.home_team, match.away_team)
        reconciled = reconcile_score_matrices(base_matrix, specialist_matrices, PRODUCTION_RECONCILIATION)
        reconciled = 0.55 * base_matrix + 0.45 * reconciled
        reconciled = reconciled / max(float(reconciled.sum()), 1e-12)

        base_1n2 = extract_match_markets_from_matrix(base_matrix)["1N2"]
        structural = np.array([base_1n2["home"], base_1n2["draw"], base_1n2["away"]], dtype=float)
        structural = _normalize(structural)
        specialist = np.array(
            [
                extract_match_markets_from_matrix(reconciled)["1N2"][key]
                for key in ("home", "draw", "away")
            ],
            dtype=float,
        )
        structural = _normalize(
            (1.0 - PRODUCTION_SPECIALIST_WEIGHT) * structural
            + PRODUCTION_SPECIALIST_WEIGHT * _normalize(specialist)
        )
        combined = _normalize(
            PRODUCTION_BLEND["structural"] * structural
            + PRODUCTION_BLEND["elo"] * elo
            + PRODUCTION_BLEND["form"] * form
        )
        return combined


def run(args: argparse.Namespace) -> Dict[str, object]:
    matches = load_dataset(Path(args.dataset))
    seasons = sorted({match.season for match in matches})
    eval_seasons = set(seasons[-int(args.test_seasons):])
    eval_start = next(index for index, match in enumerate(matches) if match.season in eval_seasons)

    engine_elo = EloEngine(k_factor=ELO_K_FACTOR, default_home_adv=ELO_HOME_ADVANTAGE, default_elo=ELO_DEFAULT)
    ratings: Dict[str, float] = {}
    form: Dict[str, List[float]] = {}

    baseline_model: Optional[FittedEngine] = None
    candidate_model: Optional[FittedEngine] = None
    last_fit_index = -10**9

    baseline_losses: List[float] = []
    candidate_losses: List[float] = []
    by_competition: Dict[str, Dict[str, List[float]]] = defaultdict(lambda: {"baseline": [], "candidate": []})
    by_season: Dict[str, Dict[str, List[float]]] = defaultdict(lambda: {"baseline": [], "candidate": []})
    refits = 0
    missing = 0

    for index, match in enumerate(matches):
        elo = elo_row(ratings, match, engine_elo)
        form_row_value = form_row(form, match)
        if index >= eval_start:
            if index - last_fit_index >= int(args.refit_every):
                try:
                    baseline_model = FittedEngine(matches, index, int(args.baseline_matches))
                    candidate_model = FittedEngine(matches, index, None)
                    last_fit_index = index
                    refits += 1
                except (RuntimeError, ValueError, FloatingPointError):
                    pass
            if baseline_model is None or candidate_model is None:
                missing += 1
            else:
                try:
                    baseline_probability = baseline_model.probability(match, elo, form_row_value)
                    candidate_probability = candidate_model.probability(match, elo, form_row_value)
                except (RuntimeError, ValueError, FloatingPointError):
                    missing += 1
                else:
                    outcome = outcome_label(match)
                    base_loss = calculate_log_loss(*baseline_probability, outcome)
                    cand_loss = calculate_log_loss(*candidate_probability, outcome)
                    baseline_losses.append(base_loss)
                    candidate_losses.append(cand_loss)
                    by_competition[match.competition]["baseline"].append(base_loss)
                    by_competition[match.competition]["candidate"].append(cand_loss)
                    by_season[match.season]["baseline"].append(base_loss)
                    by_season[match.season]["candidate"].append(cand_loss)
        update_elo_and_form(ratings, form, match, engine_elo)

    if len(baseline_losses) < 100:
        raise RuntimeError(f"Seulement {len(baseline_losses)} prédictions évaluées.")
    dm = diebold_mariano_test(baseline_losses, candidate_losses)
    delta = float(np.mean(candidate_losses) - np.mean(baseline_losses))
    retained = bool(delta < 0 and dm.get("is_significant_5pct") and dm.get("mean_diff", 0.0) > 0)

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "dataset": {
            "path": str(args.dataset),
            "matches": len(matches),
            "seasons": [seasons[0], seasons[-1]],
            "evaluation_seasons": sorted(eval_seasons),
        },
        "protocol": {
            "baseline_matches": int(args.baseline_matches),
            "candidate_history": "tout l'historique disponible (15 saisons)",
            "refit_every": int(args.refit_every),
            "refits": refits,
            "evaluated": len(baseline_losses),
            "skipped": missing,
            "decision_rule": "retenu si log loss baisse au test et p(Diebold-Mariano) < 0,05",
            "market_probabilities": "aucune (le fichier source n'a pas de cotes)",
        },
        "test": {
            "sample_size": len(baseline_losses),
            "baseline_log_loss": round(float(np.mean(baseline_losses)), 6),
            "candidate_log_loss": round(float(np.mean(candidate_losses)), 6),
            "delta_log_loss": round(delta, 6),
            "diebold_mariano": dm,
        },
        "per_competition": {
            code: {
                "sample_size": len(values["baseline"]),
                "baseline_log_loss": round(float(np.mean(values["baseline"])), 6),
                "candidate_log_loss": round(float(np.mean(values["candidate"])), 6),
                "delta_log_loss": round(
                    float(np.mean(values["candidate"])) - float(np.mean(values["baseline"])), 6
                ),
            }
            for code, values in sorted(by_competition.items())
        },
        "per_season": {
            season: {
                "sample_size": len(values["baseline"]),
                "baseline_log_loss": round(float(np.mean(values["baseline"])), 6),
                "candidate_log_loss": round(float(np.mean(values["candidate"])), 6),
                "delta_log_loss": round(
                    float(np.mean(values["candidate"])) - float(np.mean(values["baseline"])), 6
                ),
            }
            for season, values in sorted(by_season.items())
        },
        "retained": retained,
    }


def render_markdown(report: Dict[str, object]) -> str:
    test = report["test"]
    protocol = report["protocol"]
    dataset = report["dataset"]
    per_competition = "\n".join(
        f"| {code} | {values['sample_size']} | {values['baseline_log_loss']} | "
        f"{values['candidate_log_loss']} | {values['delta_log_loss']} |"
        for code, values in report["per_competition"].items()
    )
    per_season = "\n".join(
        f"| {season} | {values['sample_size']} | {values['baseline_log_loss']} | "
        f"{values['candidate_log_loss']} | {values['delta_log_loss']} |"
        for season, values in report["per_season"].items()
    )
    return f"""# Historique anglais ancien (walk-forward)

Généré le {report['generated_at']} par `ai-service/scripts/backtest_english_history.py`.

Source : seanelvidge/England-football-results (CC BY 4.0), 15 saisons anglaises
({dataset['seasons'][0]} → {dataset['seasons'][1]}, {dataset['matches']} matchs, 4 divisions).

## Protocole

- Évaluation : saisons {', '.join(dataset['evaluation_seasons'])}.
- Référence : les {protocol['baseline_matches']} derniers matchs avant la prédiction.
- Variante : {protocol['candidate_history']}.
- Réentraînement tous les {protocol['refit_every']} matchs évalués ({protocol['refits']} réentraînements).
- Prédictions évaluées : {protocol['evaluated']} (ignorées : {protocol['skipped']}).
- Cotes : {protocol['market_probabilities']}.
- Règle de décision : {protocol['decision_rule']}.

## Test

| Modèle | N | Log loss | Δ vs référence |
| --- | --- | --- | --- |
| Référence (historique récent) | {test['sample_size']} | {test['baseline_log_loss']} | — |
| Variante (15 saisons) | {test['sample_size']} | {test['candidate_log_loss']} | {test['delta_log_loss']} |

Test de Diebold-Mariano : statistique {test['diebold_mariano'].get('dm_statistic')}, p = {test['diebold_mariano'].get('p_value')}, significatif à 5 % : {test['diebold_mariano'].get('is_significant_5pct')}.

## Par division

| Division | N | Référence | Variante | Δ |
| --- | --- | --- | --- | --- |
{per_competition}

## Par saison

| Saison | N | Référence | Variante | Δ |
| --- | --- | --- | --- | --- |
{per_season}

## Décision

**Variante {'retenue' if report['retained'] else 'non retenue'}.**

Rappel : ce test porte sur les matchs anglais seuls, sans cotes de marché. Le
modèle servi mélange 25 % de marché quand une cote existe, ce qui réduit
mécaniquement l'effet d'un changement de modèle.
"""


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--dataset", default="/app/data/england-results-dataset.json")
    parser.add_argument("--test-seasons", type=int, default=2)
    parser.add_argument("--baseline-matches", type=int, default=5000)
    parser.add_argument("--refit-every", type=int, default=200)
    parser.add_argument("--output-json", default="/app/data/english-history-tuning.json")
    parser.add_argument("--output-md", default="/app/data/english-history.md")
    args = parser.parse_args()

    report = run(args)
    Path(args.output_json).write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    Path(args.output_md).write_text(render_markdown(report), encoding="utf-8")
    test = report["test"]
    print(
        f"baseline={test['baseline_log_loss']} candidate={test['candidate_log_loss']} "
        f"delta={test['delta_log_loss']} dm_p={test['diebold_mariano'].get('p_value')} "
        f"retained={report['retained']} n={test['sample_size']}"
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
