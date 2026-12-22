"""Mesure walk-forward d'un modèle dédié au nul (1N2).

Protocole
---------
* mêmes fenêtres expansives que `tune_blend_weights.py` : un modèle Dixon-Coles
  n'est entraîné que sur des matchs strictement antérieurs ;
* la probabilité de référence est celle réellement publiée : mélange
  structurel / Elo / forme, spécialistes à 45 %, puis 25 % de marché (60 % si
  une équipe a moins de 5 matchs) quand une cote 1N2 existe ;
* le modèle du nul est une régression logistique ajustée **uniquement** sur la
  fenêtre de validation (60 % → 80 % du jeu), puis notée une seule fois sur le
  test (derniers 20 %) ;
* le nul prédit remplace le nul de référence ; les parts victoire/extérieur
  gardent leur rapport, donc les trois probabilités somment à 1 ;
* décision : la variante n'est retenue que si la log loss baisse au test **et**
  que le test de Diebold-Mariano donne p < 0,05.

Usage
-----
    python -m scripts.backtest_draw_model \
        --dataset /app/data/prematch-tuning-dataset.json \
        --output-json /app/data/draw-model-turning.json \
        --output-md ../docs/backtests/draw-model.md
"""

from __future__ import annotations

import argparse
import json
import math
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Dict, List, Optional, Sequence

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import numpy as np

from app.core.metrics import (
    calculate_brier_multiclass,
    calculate_log_loss,
    diebold_mariano_test,
)
from scripts.backtest_walkforward import BacktestMatch, load_dataset
from scripts.tune_blend_weights import (
    BlendRow,
    PRODUCTION_BLEND,
    PRODUCTION_SPECIALIST_WEIGHT,
    PRODUCTION_SPARSE_MARKET_WEIGHT,
    PRODUCTION_MARKET_WEIGHT,
    _normalize,
    build_blend_rows,
)

OUTCOME_INDEX = {"HOME": 0, "DRAW": 1, "AWAY": 2}


def _logit(value: float) -> float:
    value = float(np.clip(value, 1e-6, 1.0 - 1e-6))
    return math.log(value / (1.0 - value))


def _sigmoid(value: float) -> float:
    return 1.0 / (1.0 + math.exp(-float(value)))


def production_probability(row: BlendRow) -> np.ndarray:
    """Probabilité réellement servie, avec la règle de marché de production."""
    market_weight = 0.0 if row.market is None else (
        PRODUCTION_SPARSE_MARKET_WEIGHT if row.sparse else PRODUCTION_MARKET_WEIGHT
    )
    structural = _normalize(row.structural)
    structural = _normalize(
        (1.0 - PRODUCTION_SPECIALIST_WEIGHT) * structural
        + PRODUCTION_SPECIALIST_WEIGHT * _normalize(row.specialist)
    )
    combined = _normalize(
        PRODUCTION_BLEND["structural"] * structural
        + PRODUCTION_BLEND["elo"] * row.elo
        + PRODUCTION_BLEND["form"] * row.form
    )
    if row.market is not None and market_weight > 0:
        combined = _normalize((1.0 - market_weight) * combined + market_weight * row.market)
    return combined


def draw_features(row: BlendRow, probability: np.ndarray) -> List[float]:
    """Contexte du nul, disponible avant le coup d'envoi.

    Aucune cote manquante n'est inventée : les colonnes de marché ne servent
    que si la cote existe, et l'absence est marquée par 0.
    """
    home, draw, away = float(probability[0]), float(probability[1]), float(probability[2])
    gap = abs(home - away) / max(1e-6, home + away)
    elo = _normalize(row.elo)
    market = row.market
    market_draw = float(market[1]) if market is not None else 0.0
    market_gap = (
        abs(float(market[0]) - float(market[2])) / max(1e-6, float(market[0]) + float(market[2]))
        if market is not None
        else 0.0
    )
    return [
        _logit(draw),
        gap,
        _logit(float(elo[1])),
        market_draw,
        market_gap,
        1.0 if market is not None else 0.0,
    ]


def apply_draw_probability(probability: np.ndarray, draw: float) -> np.ndarray:
    """Remplace le nul et garde le rapport victoire/extérieur."""
    draw = float(np.clip(draw, 1e-4, 1.0 - 1e-4))
    home, away = float(probability[0]), float(probability[2])
    total = home + away
    if total <= 1e-9:
        return _normalize([(1.0 - draw) / 2.0, draw, (1.0 - draw) / 2.0])
    return _normalize([(1.0 - draw) * home / total, draw, (1.0 - draw) * away / total])


def fit_draw_model(train_rows: Sequence[tuple]) -> object:
    from sklearn.linear_model import LogisticRegression
    from sklearn.preprocessing import StandardScaler
    from sklearn.pipeline import make_pipeline

    model = make_pipeline(
        StandardScaler(),
        LogisticRegression(C=1.0, max_iter=2000, class_weight=None),
    )
    features = np.array([item[0] for item in train_rows], dtype=float)
    target = np.array([1 if item[1] else 0 for item in train_rows], dtype=int)
    model.fit(features, target)
    return model


def metrics_for(losses: Sequence[float]) -> Dict[str, object]:
    if not losses:
        return {"sample_size": 0}
    return {
        "sample_size": len(losses),
        "log_loss": round(float(np.mean(losses)), 6),
    }


def score_rows(
    rows: Sequence[BlendRow],
    draw_probabilities: Sequence[float],
    baseline_probabilities: Sequence[np.ndarray],
) -> Dict[str, object]:
    baseline_losses: List[float] = []
    candidate_losses: List[float] = []
    baseline_brier: List[float] = []
    candidate_brier: List[float] = []
    baseline_draw: List[float] = []
    candidate_draw: List[float] = []
    by_outcome: Dict[str, Dict[str, List[float]]] = {
        "HOME": {"baseline": [], "candidate": []},
        "DRAW": {"baseline": [], "candidate": []},
        "AWAY": {"baseline": [], "candidate": []},
    }
    for row, draw, baseline in zip(rows, draw_probabilities, baseline_probabilities):
        candidate = apply_draw_probability(baseline, draw)
        outcome = row.outcome
        baseline_losses.append(calculate_log_loss(*baseline, outcome))
        candidate_losses.append(calculate_log_loss(*candidate, outcome))
        baseline_brier.append(calculate_brier_multiclass(*baseline, outcome))
        candidate_brier.append(calculate_brier_multiclass(*candidate, outcome))
        baseline_draw.append(float(baseline[1]))
        candidate_draw.append(float(candidate[1]))
        by_outcome[outcome]["baseline"].append(baseline_losses[-1])
        by_outcome[outcome]["candidate"].append(candidate_losses[-1])

    dm = diebold_mariano_test(baseline_losses, candidate_losses)
    return {
        "baseline": {
            **metrics_for(baseline_losses),
            "brier": round(float(np.mean(baseline_brier)), 6),
            "mean_draw_probability": round(float(np.mean(baseline_draw)), 4),
        },
        "candidate": {
            **metrics_for(candidate_losses),
            "brier": round(float(np.mean(candidate_brier)), 6),
            "mean_draw_probability": round(float(np.mean(candidate_draw)), 4),
        },
        "delta_log_loss": round(float(np.mean(candidate_losses)) - float(np.mean(baseline_losses)), 6),
        "diebold_mariano": dm,
        "significant_improvement": bool(
            float(np.mean(candidate_losses)) < float(np.mean(baseline_losses))
            and dm.get("is_significant_5pct")
            and dm.get("mean_diff", 0.0) > 0
        ),
        "per_outcome": {
            outcome: {
                "sample_size": len(values["baseline"]),
                "baseline_log_loss": round(float(np.mean(values["baseline"])), 6) if values["baseline"] else None,
                "candidate_log_loss": round(float(np.mean(values["candidate"])), 6) if values["candidate"] else None,
            }
            for outcome, values in by_outcome.items()
        },
        "per_match_losses": {
            "baseline": [round(float(value), 6) for value in baseline_losses],
            "candidate": [round(float(value), 6) for value in candidate_losses],
        },
    }


def run(args: argparse.Namespace) -> Dict[str, object]:
    matches = load_dataset(Path(args.dataset))
    min_train = max(30, min(int(args.min_train), len(matches) // 2))
    rows = build_blend_rows(matches, min_train, int(args.refit_every))
    if len(rows) < 100:
        raise RuntimeError(f"Seulement {len(rows)} prédictions walk-forward : échantillon trop faible.")

    validation_start = int(len(rows) * 0.6)
    test_start = int(len(rows) * 0.8)
    validation_rows = rows[validation_start:test_start]
    test_rows = rows[test_start:]
    if len(test_rows) < 30:
        raise RuntimeError(f"Seulement {len(test_rows)} prédictions de test : échantillon trop faible.")

    baseline = {id(row): production_probability(row) for row in rows}

    train_pairs = [
        (draw_features(row, baseline[id(row)]), row.outcome == "DRAW")
        for row in validation_rows
    ]
    model = fit_draw_model(train_pairs)

    def predicted_draw(subset: Sequence[BlendRow]) -> List[float]:
        features = np.array([draw_features(row, baseline[id(row)]) for row in subset], dtype=float)
        probability = model.predict_proba(features)[:, 1]
        return [float(value) for value in probability]

    validation_result = score_rows(
        validation_rows,
        predicted_draw(validation_rows),
        [baseline[id(row)] for row in validation_rows],
    )
    test_result = score_rows(
        test_rows,
        predicted_draw(test_rows),
        [baseline[id(row)] for row in test_rows],
    )

    # Contrôle : même règle appliquée sans modèle, le nul de référence recopié.
    identity = score_rows(
        test_rows,
        [float(baseline[id(row)][1]) for row in test_rows],
        [baseline[id(row)] for row in test_rows],
    )

    coefficients = {}
    steps = list(model.named_steps.items())
    if len(steps) >= 2:
        logistic = steps[-1][1]
        coefficients = {
            "intercept": round(float(logistic.intercept_[0]), 6),
            "weights": {
                name: round(float(value), 6)
                for name, value in zip(
                    ["logit_draw", "outcome_gap", "logit_elo_draw", "market_draw", "market_gap", "market_available"],
                    logistic.coef_[0],
                )
            },
        }

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "dataset": {
            "path": str(args.dataset),
            "matches": len(matches),
            "scored_rows": len(rows),
            "first_date": matches[0].match_date.isoformat(),
            "last_date": matches[-1].match_date.isoformat(),
            "matches_with_market": len([row for row in rows if row.market is not None]),
        },
        "protocol": {
            "min_train": min_train,
            "refit_every": int(args.refit_every),
            "validation_share": "60 % → 80 %",
            "test_share": "20 % finaux",
            "validation_rows": len(validation_rows),
            "test_rows": len(test_rows),
            "draw_model": "régression logistique standardisée, C=1.0, ajustée sur la validation seule",
            "decision_rule": "retenu si log loss baisse au test et p(Diebold-Mariano) < 0,05",
            "baseline": "probabilité 1N2 publiée en production (structurel 0,65 + Elo 0,25 + forme 0,10, spécialistes 45 %, marché 25 %/60 %)",
        },
        "draw_model_coefficients": coefficients,
        "validation": {key: value for key, value in validation_result.items() if key != "per_match_losses"},
        "test": {key: value for key, value in test_result.items() if key != "per_match_losses"},
        "control_identity": {key: value for key, value in identity.items() if key != "per_match_losses"},
        "retained": bool(test_result["significant_improvement"]),
        "per_match_losses": test_result["per_match_losses"],
    }


def render_markdown(report: Dict[str, object]) -> str:
    dataset = report["dataset"]
    protocol = report["protocol"]
    test = report["test"]
    validation = report["validation"]
    control = report["control_identity"]
    outcome_rows = "\n".join(
        f"| {outcome} | {values['sample_size']} | {values['baseline_log_loss']} | {values['candidate_log_loss']} |"
        for outcome, values in test["per_outcome"].items()
    )
    decision = "retenu" if report["retained"] else "non retenu"
    return f"""# Modèle dédié au nul (walk-forward)

Généré le {report['generated_at']} par `ai-service/scripts/backtest_draw_model.py`.

## Protocole

- Matchs du jeu de données : **{dataset['matches']}** ({dataset['first_date']} → {dataset['last_date']}).
- Prédictions walk-forward notées : **{dataset['scored_rows']}**, dont {dataset['matches_with_market']} avec une cote 1N2.
- Entraînement initial : {protocol['min_train']} matchs ; réentraînement tous les {protocol['refit_every']} matchs.
- Validation : {protocol['validation_share']} ({protocol['validation_rows']} prédictions) ; test : {protocol['test_share']} ({protocol['test_rows']} prédictions).
- Modèle du nul : {protocol['draw_model']}.
- Référence : {protocol['baseline']}.
- Règle de décision : {protocol['decision_rule']}.

## Validation (ajustement du modèle du nul)

| Modèle | N | Log loss | Brier | Nul moyen |
| --- | --- | --- | --- | --- |
| Référence | {validation['baseline']['sample_size']} | {validation['baseline']['log_loss']} | {validation['baseline']['brier']} | {validation['baseline']['mean_draw_probability']} |
| Avec modèle du nul | {validation['candidate']['sample_size']} | {validation['candidate']['log_loss']} | {validation['candidate']['brier']} | {validation['candidate']['mean_draw_probability']} |

## Test (mesuré une seule fois)

| Modèle | N | Log loss | Brier | Nul moyen |
| --- | --- | --- | --- | --- |
| Référence | {test['baseline']['sample_size']} | {test['baseline']['log_loss']} | {test['baseline']['brier']} | {test['baseline']['mean_draw_probability']} |
| Avec modèle du nul | {test['candidate']['sample_size']} | {test['candidate']['log_loss']} | {test['candidate']['brier']} | {test['candidate']['mean_draw_probability']} |

Δ log loss (variante − référence) : **{test['delta_log_loss']}**.

| Issue | N | Log loss référence | Log loss variante |
| --- | --- | --- | --- |
{outcome_rows}

Test de Diebold-Mariano : statistique {test['diebold_mariano'].get('dm_statistic')}, p = {test['diebold_mariano'].get('p_value')}, significatif à 5 % : {test['diebold_mariano'].get('is_significant_5pct')}.

Contrôle (nul de référence recopié, sans modèle) : Δ log loss {control['delta_log_loss']}, p = {control['diebold_mariano'].get('p_value')}.

## Décision

**Modèle du nul {decision}.**

Les coefficients standardisés sont dans le JSON du rapport. Aucune valeur n'est publiée en production tant que le gain n'est pas significatif.
"""


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--dataset", default="/app/data/prematch-tuning-dataset.json")
    parser.add_argument("--min-train", type=int, default=300)
    parser.add_argument("--refit-every", type=int, default=100)
    parser.add_argument("--output-json", default="/app/data/draw-model-tuning.json")
    parser.add_argument("--output-md", default="../docs/backtests/draw-model.md")
    args = parser.parse_args()

    report = run(args)
    Path(args.output_json).write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    Path(args.output_md).parent.mkdir(parents=True, exist_ok=True)
    Path(args.output_md).write_text(render_markdown(report), encoding="utf-8")

    test = report["test"]
    print(
        f"baseline={test['baseline']['log_loss']} candidate={test['candidate']['log_loss']} "
        f"delta={test['delta_log_loss']} dm_p={test['diebold_mariano'].get('p_value')} "
        f"retained={report['retained']}"
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
