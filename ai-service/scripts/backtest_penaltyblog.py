"""Compare penaltyblog score models with PRONO-IA on a frozen time split.

The challenger is selected on the validation seasons only, then evaluated once
on later seasons. The English results dataset has no historical bookmaker odds,
so this compares the structural 1N2 engine, not the market-blended production
forecast.

Run in a disposable research container after installing penaltyblog==1.14.0:
    python -m scripts.backtest_penaltyblog
"""

from __future__ import annotations

import argparse
import json
import sys
from collections import defaultdict
from datetime import date, datetime, timezone
from importlib.metadata import version
from pathlib import Path
from statistics import fmean
from typing import Any, Dict, List, Sequence, Tuple

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

from app.core.elo import EloEngine
from app.core.metrics import calculate_log_loss, diebold_mariano_test
from scripts.backtest_english_history import FittedEngine, outcome_label
from scripts.backtest_walkforward import BacktestMatch, load_dataset
from scripts.tune_blend_weights import (
    ELO_DEFAULT,
    ELO_HOME_ADVANTAGE,
    ELO_K_FACTOR,
    PRODUCTION_BLEND,
    elo_row,
    form_row,
    update_elo_and_form,
)

MODEL_NAMES = (
    "bivariate_poisson",
    "negative_binomial",
)


def penaltyblog_models() -> Tuple[Dict[str, Any], Any, str]:
    try:
        from penaltyblog.models import (
            BivariatePoissonGoalModel,
            NegativeBinomialGoalModel,
            dixon_coles_weights,
        )
    except ImportError as error:
        raise RuntimeError(
            "This research script requires penaltyblog==1.14.0. "
            "Install it only in a disposable research environment."
        ) from error

    package_version = version("penaltyblog")
    if package_version != "1.14.0":
        raise RuntimeError(
            f"Expected penaltyblog==1.14.0 for this benchmark, got {package_version}."
        )

    return {
        "bivariate_poisson": BivariatePoissonGoalModel,
        "negative_binomial": NegativeBinomialGoalModel,
    }, dixon_coles_weights, package_version


def date_groups(matches: Sequence[BacktestMatch]):
    start = 0
    while start < len(matches):
        end = start + 1
        while end < len(matches) and matches[end].match_date == matches[start].match_date:
            end += 1
        yield start, end
        start = end


def fit_candidate(
    model_class: Any,
    weights_function: Any,
    history: Sequence[BacktestMatch],
    as_of: date,
    max_history: int,
    xi: float,
):
    training = list(history[-max_history:])
    if len(training) < 30:
        raise ValueError(f"Only {len(training)} training matches before {as_of}.")

    weights = weights_function(
        [match.match_date for match in training],
        xi=xi,
        base_date=as_of,
    )
    model = model_class(
        [match.home_goals for match in training],
        [match.away_goals for match in training],
        [match.home_team for match in training],
        [match.away_team for match in training],
        weights=weights,
    )
    model.fit()

    return model


def model_supports(model: Any, match: BacktestMatch) -> bool:
    return match.home_team in model.teams and match.away_team in model.teams


def model_probability(
    model: Any,
    match: BacktestMatch,
    elo: Sequence[float],
    form: Sequence[float],
) -> List[float]:
    probabilities = model.predict(match.home_team, match.away_team).home_draw_away
    blended = [
        PRODUCTION_BLEND["structural"] * float(probabilities[index])
        + PRODUCTION_BLEND["elo"] * float(elo[index])
        + PRODUCTION_BLEND["form"] * float(form[index])
        for index in range(3)
    ]
    total = sum(blended)
    if total <= 0:
        raise ValueError("The blended challenger probabilities must have positive mass.")
    return [value / total for value in blended]


def loss(probability: Sequence[float], match: BacktestMatch) -> float:
    return calculate_log_loss(*probability, outcome_label(match))


def summarize_losses(losses: Sequence[float]) -> Dict[str, Any]:
    return {
        "sample_size": len(losses),
        "log_loss": round(fmean(losses), 6) if losses else None,
    }


def run(args: argparse.Namespace) -> Dict[str, Any]:
    classes, weights_function, package_version = penaltyblog_models()
    matches = load_dataset(Path(args.dataset))
    validation_start = date.fromisoformat(args.validation_start)
    test_start = date.fromisoformat(args.test_start)
    if validation_start >= test_start:
        raise ValueError("validation-start must be earlier than test-start.")

    validation_index = next(
        (index for index, match in enumerate(matches) if match.match_date >= validation_start),
        None,
    )
    test_index = next(
        (index for index, match in enumerate(matches) if match.match_date >= test_start),
        None,
    )
    if validation_index is None or test_index is None or validation_index >= test_index:
        raise ValueError("The dataset does not cover both requested evaluation windows.")

    ratings: Dict[str, float] = {}
    form: Dict[str, List[float]] = {}
    elo = EloEngine(
        k_factor=ELO_K_FACTOR,
        default_home_adv=ELO_HOME_ADVANTAGE,
        default_elo=ELO_DEFAULT,
    )
    current_model = None
    candidate_models: Dict[str, Any] = {}
    selected_model = None
    selected_name = None
    last_refit_index = -args.refit_every

    validation_current_all: List[float] = []
    validation_current_common: List[float] = []
    validation_candidates: Dict[str, List[float]] = {name: [] for name in MODEL_NAMES}
    validation_unavailable = 0

    test_current_all: List[float] = []
    test_current_common: List[float] = []
    test_candidate: List[float] = []
    test_unavailable = 0
    test_by_season: Dict[str, Dict[str, List[float]]] = defaultdict(
        lambda: {"current": [], "candidate": []}
    )
    refits = {"validation": 0, "test": 0}

    for start, end in date_groups(matches):
        match_date = matches[start].match_date
        if match_date < validation_start:
            for match in matches[start:end]:
                update_elo_and_form(ratings, form, match, elo)
            continue

        validation = match_date < test_start
        phase = "validation" if validation else "test"
        entering_test = False
        if not validation and selected_name is None:
            available = {
                name: fmean(values)
                for name, values in validation_candidates.items()
                if values
            }
            if not available:
                raise RuntimeError("No common validation predictions were produced.")
            selected_name = min(available, key=available.get)
            selected_model = classes[selected_name]
            entering_test = True

        if (
            current_model is None
            or entering_test
            or start - last_refit_index >= args.refit_every
        ):
            current_model = FittedEngine(matches, start, args.baseline_matches)
            history = matches[:start]
            if validation:
                candidate_models = {
                    name: fit_candidate(
                        classes[name],
                        weights_function,
                        history,
                        match_date,
                        args.baseline_matches,
                        args.xi,
                    )
                    for name in MODEL_NAMES
                }
                refits["validation"] += 1
            else:
                if selected_model is None or selected_name is None:
                    raise RuntimeError("No challenger was selected from validation.")
                candidate_models = {
                    selected_name: fit_candidate(
                        selected_model,
                        weights_function,
                        history,
                        match_date,
                        args.baseline_matches,
                        args.xi,
                    )
                }
                refits["test"] += 1
            last_refit_index = start
            print(f"refit phase={phase} date={match_date} selected={selected_name or 'pending'}")

        for match in matches[start:end]:
            elo_probability = elo_row(ratings, match, elo)
            form_probability = form_row(form, match)
            current_probability = current_model.probability(match, elo_probability, form_probability)
            current_loss = loss(current_probability, match)

            if validation:
                validation_current_all.append(current_loss)
                supported = all(model_supports(model, match) for model in candidate_models.values())
                if supported:
                    validation_current_common.append(current_loss)
                    for name, model in candidate_models.items():
                        validation_candidates[name].append(
                            loss(model_probability(model, match, elo_probability, form_probability), match)
                        )
                else:
                    validation_unavailable += 1
            else:
                test_current_all.append(current_loss)
                candidate = candidate_models[selected_name]
                if model_supports(candidate, match):
                    candidate_loss = loss(
                        model_probability(candidate, match, elo_probability, form_probability),
                        match,
                    )
                    test_current_common.append(current_loss)
                    test_candidate.append(candidate_loss)
                    test_by_season[match.season]["current"].append(current_loss)
                    test_by_season[match.season]["candidate"].append(candidate_loss)
                else:
                    test_unavailable += 1

        for match in matches[start:end]:
            update_elo_and_form(ratings, form, match, elo)

    if len(test_candidate) < 100:
        raise RuntimeError(
            f"Only {len(test_candidate)} comparable test predictions; at least 100 are required."
        )

    validation_scores = {
        name: summarize_losses(values)
        for name, values in validation_candidates.items()
    }
    selected_validation = validation_scores[selected_name]
    dm = diebold_mariano_test(test_current_common, test_candidate)
    test_delta = fmean(test_candidate) - fmean(test_current_common)
    per_season = {
        season: {
            "current": summarize_losses(values["current"]),
            "candidate": summarize_losses(values["candidate"]),
            "delta_log_loss": round(
                fmean(values["candidate"]) - fmean(values["current"]), 6
            ),
        }
        for season, values in sorted(test_by_season.items())
        if values["candidate"]
    }
    test_coverage = len(test_candidate) / len(test_current_all)
    retained = bool(
        test_delta < 0
        and dm.get("is_significant_5pct")
        and test_coverage >= 0.95
        and all(value["delta_log_loss"] <= 0 for value in per_season.values())
    )

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "package": {"name": "penaltyblog", "version": package_version},
        "dataset": {
            "path": str(Path(args.dataset)),
            "matches": len(matches),
            "first_date": matches[0].match_date.isoformat(),
            "last_date": matches[-1].match_date.isoformat(),
            "seasons": sorted({match.season for match in matches}),
            "source": "seanelvidge/England-football-results (CC BY 4.0)",
            "market_odds": False,
        },
        "protocol": {
            "validation_start": validation_start.isoformat(),
            "test_start": test_start.isoformat(),
            "refit_every_matches": args.refit_every,
            "max_history": args.baseline_matches,
            "time_decay_xi": args.xi,
            "same_day_leakage": "prevented: fit/predict before updating on that date's results",
            "selection": "lowest validation log loss among penaltyblog challengers",
            "challenger_blend": "same structural/Elo/form weights as PRONO-IA; no market odds",
            "challenger_structure": "penaltyblog 1N2 replaces the local structural-plus-specialist component",
            "decision_rule": "retain only if holdout improves significantly, coverage >= 95%, and no test-season regression",
            "refits": refits,
        },
        "validation": {
            "current_all": summarize_losses(validation_current_all),
            "current_common": summarize_losses(validation_current_common),
            "candidate_common": validation_scores,
            "unavailable_matches": validation_unavailable,
            "selected": selected_name,
            "selected_log_loss": selected_validation["log_loss"],
        },
        "test": {
            "current_all": summarize_losses(test_current_all),
            "current_common": summarize_losses(test_current_common),
            "candidate": summarize_losses(test_candidate),
            "candidate_name": selected_name,
            "candidate_coverage": round(test_coverage, 4),
            "unavailable_matches": test_unavailable,
            "delta_log_loss": round(test_delta, 6),
            "diebold_mariano": dm,
            "per_season": per_season,
            "retained": retained,
        },
    }


def render_markdown(report: Dict[str, Any]) -> str:
    validation = report["validation"]
    test = report["test"]
    rows = "\n".join(
        f"| {name} | {values['sample_size']} | {values['log_loss']} |"
        for name, values in validation["candidate_common"].items()
    )
    season_rows = "\n".join(
        f"| {season} | {values['current']['sample_size']} | "
        f"{values['current']['log_loss']} | {values['candidate']['log_loss']} | "
        f"{values['delta_log_loss']} |"
        for season, values in test["per_season"].items()
    )
    return f"""# penaltyblog challenger : backtest walk-forward

Version : {report['package']['version']} (licence MIT).
Jeu : {report['dataset']['source']}, {report['dataset']['matches']} matchs
({report['dataset']['first_date']} → {report['dataset']['last_date']}).

## Protocole

- Validation à partir du {report['protocol']['validation_start']} ; test tenu à
  part à partir du {report['protocol']['test_start']}.
- Modèles ajustés sur les {report['protocol']['max_history']} derniers matchs,
  avec décroissance temporelle xi = {report['protocol']['time_decay_xi']}.
- Réajustement tous les {report['protocol']['refit_every_matches']} matchs,
  uniquement à une frontière de journée. Aucune rencontre du même jour ne
  contribue à la prédiction de cette journée.
- Le meilleur modèle penaltyblog sur la validation est gelé avant le test :
  **{validation['selected']}**.
- Les challengers utilisent les mêmes poids de mélange structural/Elo/forme
  que PRONO-IA ; aucun des deux moteurs ne reçoit de cote historique.
- La sortie 1N2 penaltyblog remplace le composant local structural + spécialistes :
  ce test évalue un candidat complet, pas l’effet isolé de la famille de buts.
- Les données n’ont pas de cotes historiques. Ce test compare les probabilités
  structurelles au moteur PRONO-IA sans marché ; il ne valide pas directement
  le mélange final avec les cotes.

## Validation

| Challenger | N commun | Log loss |
| --- | ---: | ---: |
{rows}

Référence PRONO-IA sur l’échantillon commun : **{validation['current_common']['log_loss']}**
({validation['current_common']['sample_size']} matchs). Modèle sélectionné :
**{validation['selected_log_loss']}**.

## Test indépendant

- Référence PRONO-IA (tous les matchs) : **{test['current_all']['log_loss']}**
  (N = {test['current_all']['sample_size']}).
- Comparaison appariée sur les matchs couverts par le challenger :
  PRONO-IA **{test['current_common']['log_loss']}** vs
  {test['candidate_name']} **{test['candidate']['log_loss']}**
  (N = {test['candidate']['sample_size']}, couverture = {test['candidate_coverage']:.1%}).
- Δ log loss challenger − référence : **{test['delta_log_loss']}**.
- Test de Diebold-Mariano : p = {test['diebold_mariano'].get('p_value')},
  significatif à 5 % : {test['diebold_mariano'].get('is_significant_5pct')}.

| Saison | N | Référence | Challenger | Δ |
| --- | ---: | ---: | ---: | ---: |
{season_rows}

## Décision

**{('Retenu pour une prochaine étape de validation' if test['retained'] else 'Non retenu : conserver le moteur actuel')}.**

Règle préalable : baisse significative sur le test indépendant, couverture
d’au moins 95 % et aucune régression par saison. Les matchs non couverts sont
signalés et exclus de la comparaison appariée ; le résultat n’est pas présenté
comme une victoire du challenger sur ces matchs.
"""


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--dataset", default="/app/data/england-results-dataset.json")
    parser.add_argument("--validation-start", default="2023-08-01")
    parser.add_argument("--test-start", default="2025-08-01")
    parser.add_argument("--baseline-matches", type=int, default=5000)
    parser.add_argument("--refit-every", type=int, default=800)
    parser.add_argument("--xi", type=float, default=0.0019)
    parser.add_argument("--output-json", default="/app/data/penaltyblog-challenger.json")
    parser.add_argument("--output-md", default="/app/data/penaltyblog-challenger.md")
    args = parser.parse_args()

    if args.baseline_matches < 30 or args.refit_every < 1 or args.xi < 0:
        parser.error("baseline-matches >= 30, refit-every >= 1 and xi >= 0 are required.")

    report = run(args)
    Path(args.output_json).write_text(
        json.dumps(report, ensure_ascii=False, indent=2),
        encoding="utf-8",
    )
    Path(args.output_md).write_text(render_markdown(report), encoding="utf-8")
    test = report["test"]
    print(
        f"selected={test['candidate_name']} "
        f"current={test['current_common']['log_loss']} "
        f"candidate={test['candidate']['log_loss']} "
        f"delta={test['delta_log_loss']} "
        f"dm_p={test['diebold_mariano'].get('p_value')} "
        f"coverage={test['candidate_coverage']} retained={test['retained']}"
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
