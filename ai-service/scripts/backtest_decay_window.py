"""Mesure walk-forward : xi Dixon-Coles par division et fenêtre d'historique plus courte.

Deux variantes sont comparées à la référence de production (Dixon-Coles avec
`xi = 0,0019` sur les 5 000 derniers matchs) sur les championnats anglais
(seanelvidge/England-football-results, 15 saisons, 4 divisions) :

* `division_xi` : un `xi` par division, choisi sur la validation ; le reste de
  la chaîne (spécialistes, Elo, forme) est identique à la référence ;
* `short_window` : même `xi`, mais l'historique d'entraînement est limité aux
  `W` derniers matchs, `W` choisi sur la validation.

Le choix des paramètres se fait uniquement sur la validation (saisons
2023-2024 et 2024-2025). Les variantes sont ensuite notées une seule fois sur
le test (saisons 2025-2026 et 2026-2027). Une variante n'est retenue que si la
log loss baisse au test et que le test de Diebold-Mariano donne p < 0,05.

Usage
-----
    python -m scripts.backtest_decay_window \
        --dataset /app/data/england-results-dataset.json \
        --output-json /app/data/decay-window-tuning.json \
        --output-md /app/data/decay-window.md
"""

from __future__ import annotations

import argparse
import json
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

XI_GRID = [0.0008, 0.0019, 0.0035, 0.006]
WINDOW_GRID = [1500, 2500, 3500, 5000]
BASELINE_WINDOW = 5000


def outcome_label(match: BacktestMatch) -> str:
    if match.home_goals > match.away_goals:
        return "HOME"
    if match.home_goals == match.away_goals:
        return "DRAW"
    return "AWAY"


def fit_model(
    history: Sequence[BacktestMatch],
    as_of: BacktestMatch,
    xi: float,
    max_matches: Optional[int],
) -> tuple[DixonColesModel, MarketSpecialists]:
    subset = list(history)
    if max_matches is not None:
        subset = subset[-max_matches:]
    rows = to_training_rows(subset, as_of.match_date)
    model = DixonColesModel(xi=xi, l2_reg=PRODUCTION_DC["l2_reg"], rho=PRODUCTION_DC["rho"])
    model.fit(rows)
    specialists = MarketSpecialists()
    specialists.fit(rows)
    return model, specialists


def predict_probability(
    model: DixonColesModel,
    specialists: MarketSpecialists,
    match: BacktestMatch,
    elo: np.ndarray,
    form: np.ndarray,
) -> np.ndarray:
    lambda_home, lambda_away, _ = model.predict_lambdas(
        match.home_team, match.away_team, competition=match.competition
    )
    base_matrix, _, _ = compute_score_matrix(lambda_home, lambda_away, model.rho)
    specialist_matrices = specialists.predict(base_matrix, match.home_team, match.away_team)
    reconciled = reconcile_score_matrices(base_matrix, specialist_matrices, PRODUCTION_RECONCILIATION)
    reconciled = 0.55 * base_matrix + 0.45 * reconciled
    reconciled = reconciled / max(float(reconciled.sum()), 1e-12)

    base_markets = extract_match_markets_from_matrix(base_matrix)["1N2"]
    structural = _normalize(np.array([base_markets["home"], base_markets["draw"], base_markets["away"]], dtype=float))
    reconciled_markets = extract_match_markets_from_matrix(reconciled)["1N2"]
    specialist = _normalize(
        np.array([reconciled_markets["home"], reconciled_markets["draw"], reconciled_markets["away"]], dtype=float)
    )
    structural = _normalize(
        (1.0 - PRODUCTION_SPECIALIST_WEIGHT) * structural + PRODUCTION_SPECIALIST_WEIGHT * specialist
    )
    return _normalize(
        PRODUCTION_BLEND["structural"] * structural
        + PRODUCTION_BLEND["elo"] * elo
        + PRODUCTION_BLEND["form"] * form
    )


class BlockContext:
    """Modèles partagés par les variantes pour un bloc de prédiction."""

    def __init__(self, matches: Sequence[BacktestMatch], index: int) -> None:
        history = matches[:index]
        self.baseline = fit_model(history, matches[index], PRODUCTION_DC["xi"], BASELINE_WINDOW)
        self.division_models: Dict[tuple[str, float], Optional[tuple[DixonColesModel, MarketSpecialists]]] = {}
        self.window_models: Dict[int, Optional[tuple[DixonColesModel, MarketSpecialists]]] = {}
        self._matches = matches
        self._index = index

    def division_model(self, code: str, xi: float):
        # Même fenêtre de 5 000 matchs que la référence, filtrée sur la
        # division : seul xi change par rapport à la référence.
        key = (code, xi)
        if key not in self.division_models:
            try:
                window = self._matches[: self._index][-BASELINE_WINDOW:]
                subset = [match for match in window if match.competition == code]
                self.division_models[key] = fit_model(subset, self._matches[self._index], xi, None)
            except (RuntimeError, ValueError, FloatingPointError):
                self.division_models[key] = None
        return self.division_models[key]

    def window_model(self, window: int):
        if window not in self.window_models:
            try:
                self.window_models[window] = fit_model(
                    self._matches[: self._index], self._matches[self._index], PRODUCTION_DC["xi"], window
                )
            except (RuntimeError, ValueError, FloatingPointError):
                self.window_models[window] = None
        return self.window_models[window]


def evaluate_period(
    matches: Sequence[BacktestMatch],
    seasons: set[str],
    division_xi: Optional[Dict[str, float]] = None,
    short_window: Optional[int] = None,
    refit_every: int = 250,
) -> Dict[str, object]:
    """Walk-forward sur une période, avec sélection éventuelle des paramètres."""
    engine_elo = EloEngine(k_factor=ELO_K_FACTOR, default_home_adv=ELO_HOME_ADVANTAGE, default_elo=ELO_DEFAULT)
    ratings: Dict[str, float] = {}
    form: Dict[str, List[float]] = {}

    context: Optional[BlockContext] = None
    last_fit_index = -10**9
    losses: Dict[str, List[float]] = defaultdict(list)
    division_losses: Dict[str, Dict[float, List[float]]] = defaultdict(lambda: defaultdict(list))
    window_losses: Dict[int, List[float]] = defaultdict(list)
    by_competition: Dict[str, Dict[str, List[float]]] = defaultdict(lambda: defaultdict(list))
    predictions_by_variant: Dict[str, List[float]] = defaultdict(list)
    meta: List[tuple[str, str]] = []

    for index, match in enumerate(matches):
        elo = elo_row(ratings, match, engine_elo)
        form_value = form_row(form, match)
        if match.season in seasons:
            if index - last_fit_index >= refit_every:
                try:
                    context = BlockContext(matches, index)
                    last_fit_index = index
                except (RuntimeError, ValueError, FloatingPointError):
                    context = None
            if context is not None:
                outcome = outcome_label(match)
                baseline_model = context.baseline
                base_prob = predict_probability(*baseline_model, match, elo, form_value)
                base_loss = calculate_log_loss(*base_prob, outcome)
                losses["baseline"].append(base_loss)

                if division_xi is None:
                    # Phase de validation : grille par division et grille de fenêtre.
                    for xi in XI_GRID:
                        candidate = context.division_model(match.competition, xi)
                        if candidate is None:
                            continue
                        try:
                            probability = predict_probability(candidate[0], baseline_model[1], match, elo, form_value)
                        except (RuntimeError, ValueError, FloatingPointError):
                            continue
                        division_losses[match.competition][xi].append(calculate_log_loss(*probability, outcome))
                    for window in WINDOW_GRID:
                        fitted = context.window_model(window)
                        if fitted is None:
                            continue
                        try:
                            probability = predict_probability(*fitted, match, elo, form_value)
                        except (RuntimeError, ValueError, FloatingPointError):
                            continue
                        window_losses[window].append(calculate_log_loss(*probability, outcome))
                else:
                    candidate = context.division_model(match.competition, division_xi[match.competition])
                    if candidate is not None:
                        probability = predict_probability(candidate[0], baseline_model[1], match, elo, form_value)
                        losses["division_xi"].append(calculate_log_loss(*probability, outcome))
                        by_competition["division_xi"][match.competition].append(losses["division_xi"][-1])
                    else:
                        losses["division_xi"].append(base_loss)
                        by_competition["division_xi"][match.competition].append(base_loss)

                    fitted = context.window_model(short_window)
                    if fitted is not None:
                        probability = predict_probability(*fitted, match, elo, form_value)
                        losses["short_window"].append(calculate_log_loss(*probability, outcome))
                        by_competition["short_window"][match.competition].append(losses["short_window"][-1])
                    else:
                        losses["short_window"].append(base_loss)
                        by_competition["short_window"][match.competition].append(base_loss)
                    by_competition["baseline"][match.competition].append(base_loss)
        update_elo_and_form(ratings, form, match, engine_elo)

    return {
        "losses": {key: value for key, value in losses.items()},
        "division_losses": {
            code: {
                str(xi): [round(float(v), 6) for v in values]
                for xi, values in sorted(per_xi.items())
            }
            for code, per_xi in division_losses.items()
        },
        "window_losses": {
            str(window): [round(float(v), 6) for v in values]
            for window, values in sorted(window_losses.items())
        },
        "by_competition": {
            variant: {
                code: round(float(np.mean(values)), 6)
                for code, values in per_code.items()
            }
            for variant, per_code in by_competition.items()
        },
    }


def run(args: argparse.Namespace) -> Dict[str, object]:
    matches = load_dataset(Path(args.dataset))
    seasons = sorted({match.season for match in matches})
    test_seasons = set(seasons[-2:])
    validation_seasons = set(seasons[-4:-2])
    competitions = sorted({match.competition for match in matches})

    validation = evaluate_period(matches, validation_seasons, refit_every=int(args.refit_every))
    division_choice: Dict[str, float] = {}
    division_validation: Dict[str, Dict[str, float]] = {}
    for code in competitions:
        per_xi = validation["division_losses"].get(code, {})
        if not per_xi:
            continue
        scores = {float(xi): float(np.mean(values)) for xi, values in per_xi.items() if values}
        if not scores:
            continue
        division_choice[code] = min(scores, key=scores.get)
        division_validation[code] = {str(xi): round(value, 6) for xi, value in sorted(scores.items())}

    window_scores = {
        int(window): float(np.mean(values)) for window, values in validation["window_losses"].items() if values
    }
    short_window = min(window_scores, key=window_scores.get) if window_scores else BASELINE_WINDOW

    test = evaluate_period(
        matches,
        test_seasons,
        division_xi=division_choice,
        short_window=short_window,
        refit_every=int(args.refit_every),
    )

    baseline_losses = test["losses"]["baseline"]
    report_variants: Dict[str, object] = {}
    for name in ("division_xi", "short_window"):
        candidate_losses = test["losses"].get(name, [])
        if len(candidate_losses) != len(baseline_losses) or not candidate_losses:
            continue
        dm = diebold_mariano_test(baseline_losses, candidate_losses)
        delta = float(np.mean(candidate_losses) - np.mean(baseline_losses))
        report_variants[name] = {
            "sample_size": len(candidate_losses),
            "baseline_log_loss": round(float(np.mean(baseline_losses)), 6),
            "candidate_log_loss": round(float(np.mean(candidate_losses)), 6),
            "delta_log_loss": round(delta, 6),
            "diebold_mariano": dm,
            "retained": bool(delta < 0 and dm.get("is_significant_5pct") and dm.get("mean_diff", 0.0) > 0),
            "by_competition": test["by_competition"].get(name, {}),
            "baseline_by_competition": test["by_competition"].get("baseline", {}),
        }

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "dataset": {
            "path": str(args.dataset),
            "matches": len(matches),
            "seasons": [seasons[0], seasons[-1]],
            "validation_seasons": sorted(validation_seasons),
            "test_seasons": sorted(test_seasons),
            "competitions": competitions,
        },
        "protocol": {
            "refit_every": int(args.refit_every),
            "baseline": f"xi={PRODUCTION_DC['xi']}, fenêtre={BASELINE_WINDOW} matchs, l2={PRODUCTION_DC['l2_reg']}",
            "xi_grid": XI_GRID,
            "window_grid": WINDOW_GRID,
            "decision_rule": "retenu si log loss baisse au test et p(Diebold-Mariano) < 0,05",
            "market_probabilities": "aucune (le fichier source n'a pas de cotes)",
        },
        "validation": {
            "validation_rows": len(validation["losses"]["baseline"]),
            "division_xi": division_validation,
            "division_choice": division_choice,
            "window_losses": {str(window): round(value, 6) for window, value in window_scores.items()},
            "short_window_choice": short_window,
        },
        "test": {
            "evaluated": len(baseline_losses),
            "baseline_log_loss": round(float(np.mean(baseline_losses)), 6) if baseline_losses else None,
            "variants": report_variants,
        },
    }


def render_markdown(report: Dict[str, object]) -> str:
    dataset = report["dataset"]
    validation = report["validation"]
    test = report["test"]
    lines = [
        "# Décroissance Dixon-Coles par division et fenêtre d'historique plus courte",
        "",
        f"Généré le {report['generated_at']} par `ai-service/scripts/backtest_decay_window.py`.",
        "",
        "Source : seanelvidge/England-football-results (CC BY 4.0), "
        f"{dataset['matches']} matchs, 15 saisons ({dataset['seasons'][0]} → {dataset['seasons'][1]}, "
        f"{', '.join(dataset['competitions'])}).",
        "",
        "## Protocole",
        "",
        f"- Validation : saisons {', '.join(dataset['validation_seasons'])} ({validation['validation_rows']} prédictions).",
        f"- Test : saisons {', '.join(dataset['test_seasons'])} ({test['evaluated']} prédictions).",
        f"- Référence : {report['protocol']['baseline']}.",
        f"- Grille xi : {', '.join(str(value) for value in report['protocol']['xi_grid'])}.",
        f"- Grille fenêtre : {', '.join(str(value) for value in report['protocol']['window_grid'])} matchs.",
        f"- Réentraînement tous les {report['protocol']['refit_every']} matchs ; règle : {report['protocol']['decision_rule']}.",
        "",
        "## Choix sur la validation",
        "",
        "| Division | xi retenu | Log loss par xi |",
        "| --- | --- | --- |",
    ]
    for code, scores in validation["division_xi"].items():
        chosen = validation["division_choice"].get(code)
        scores_text = ", ".join(f"{xi}: {value}" for xi, value in scores.items())
        lines.append(f"| {code} | {chosen} | {scores_text} |")
    lines += [
        "",
        "Fenêtre d'historique : "
        + ", ".join(f"{window} matchs : {value}" for window, value in validation["window_losses"].items())
        + f". Fenêtre retenue : **{validation['short_window_choice']}**.",
        "",
        "## Test",
        "",
        "| Variante | N | Référence | Variante | Δ | p Diebold-Mariano | Décision |",
        "| --- | --- | --- | --- | --- | --- | --- |",
        f"| Référence | {test['evaluated']} | {test['baseline_log_loss']} | — | — | — | — |",
    ]
    for name, values in test["variants"].items():
        lines.append(
            f"| {name} | {values['sample_size']} | {values['baseline_log_loss']} | "
            f"{values['candidate_log_loss']} | {values['delta_log_loss']} | "
            f"{values['diebold_mariano'].get('p_value')} | {'retenue' if values['retained'] else 'non retenue'} |"
        )
    for name, values in test["variants"].items():
        lines += [
            "",
            f"### `{name}` par division",
            "",
            "| Division | Référence | Variante |",
            "| --- | --- | --- |",
        ]
        for code, baseline in values["baseline_by_competition"].items():
            lines.append(f"| {code} | {baseline} | {values['by_competition'].get(code)} |")
    return "\n".join(lines) + "\n"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--dataset", default="/app/data/england-results-dataset.json")
    parser.add_argument("--refit-every", type=int, default=250)
    parser.add_argument("--output-json", default="/app/data/decay-window-tuning.json")
    parser.add_argument("--output-md", default="/app/data/decay-window.md")
    args = parser.parse_args()

    report = run(args)
    Path(args.output_json).write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    Path(args.output_md).write_text(render_markdown(report), encoding="utf-8")
    print(
        f"validation rows={report['validation']['validation_rows']} "
        f"division_choice={report['validation']['division_choice']} "
        f"short_window={report['validation']['short_window_choice']}"
    )
    for name, values in report["test"]["variants"].items():
        print(
            f"{name}: baseline={values['baseline_log_loss']} candidate={values['candidate_log_loss']} "
            f"delta={values['delta_log_loss']} dm_p={values['diebold_mariano'].get('p_value')} "
            f"retained={values['retained']}"
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
