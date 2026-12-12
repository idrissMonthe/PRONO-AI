"""Tune Dixon-Coles hyperparameters with chronological holdout folds.

This produces a recommendation only. It never changes the running model.
"""
from __future__ import annotations

import argparse
import json
import sys
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import optuna

from app.core.market_specialists import MarketSpecialists
from app.core.training_validation import (
    _baseline_records,
    _fit_model,
    _forecast_records,
    _summarize,
    walk_forward_validation,
)
from scripts.backtest_walkforward import load_dataset, to_training_rows


def main() -> None:
    parser = argparse.ArgumentParser(description="Optimisation Optuna Dixon-Coles sans fuite temporelle.")
    parser.add_argument("--dataset", required=True, type=Path, help="JSON créé par oracle:export-xg-dataset")
    parser.add_argument("--trials", type=int, default=40, help="Nombre d'essais (défaut: 40)")
    parser.add_argument("--study", default="pronoia-dixon-coles", help="Nom de l'étude persistée")
    default_db = (ROOT / "data" / "optuna-study.db").as_posix()
    parser.add_argument("--storage", default=f"sqlite:///{default_db}", help="URI Optuna Storage persistante")
    parser.add_argument("--output", type=Path, default=ROOT / "data" / "optuna-recommendation.json")
    parser.add_argument("--seed", type=int, default=42)
    args = parser.parse_args()

    if args.trials < 1:
        parser.error("--trials doit être supérieur ou égal à 1")
    matches = load_dataset(args.dataset)
    holdout_start = int(len(matches) * 0.8)
    development_matches = matches[:holdout_start]
    holdout_matches = matches[holdout_start:]
    if len(development_matches) < 30 or len(holdout_matches) < 5:
        raise ValueError("Il faut au moins 30 matchs pour le développement et 5 dans le test chronologique final.")
    reference_time = datetime.now(timezone.utc)
    development_rows = to_training_rows(development_matches, reference_time.date())
    holdout_rows = to_training_rows(holdout_matches, reference_time.date())

    def objective(trial: optuna.Trial) -> float:
        xi = trial.suggest_float("xi", 0.0002, 0.006, log=True)
        l2_reg = trial.suggest_float("l2_reg", 0.0001, 5.0, log=True)
        rho = trial.suggest_float("rho", -0.2, 0.2)
        report = walk_forward_validation(
            development_rows,
            reference_time=reference_time,
            xi=xi,
            l2_reg=l2_reg,
            rho=rho,
        )
        if not report.get("available"):
            raise optuna.TrialPruned(str(report.get("reason", "validation indisponible")))
        candidate = report.get("aggregate", {}).get("candidate", {})
        score = candidate.get("one_x_two", {}).get("log_loss")
        if score is None:
            raise optuna.TrialPruned("log-loss chronologique indisponible")
        trial.set_user_attr("fold_count", report.get("fold_count"))
        trial.set_user_attr("sample_size", candidate.get("sample_size"))
        trial.set_user_attr(
            "empirical_baseline_log_loss",
            report.get("aggregate", {}).get("empirical_baseline", {}).get("one_x_two", {}).get("log_loss"),
        )
        return float(score)

    sampler = optuna.samplers.TPESampler(seed=args.seed)
    study = optuna.create_study(
        study_name=args.study,
        storage=args.storage,
        load_if_exists=True,
        direction="minimize",
        sampler=sampler,
    )
    study.optimize(objective, n_trials=args.trials, n_jobs=1)

    completed = [trial for trial in study.trials if trial.state == optuna.trial.TrialState.COMPLETE]
    if not completed:
        raise RuntimeError("Optuna n'a terminé aucun essai exploitable.")
    best = study.best_trial
    baseline = best.user_attrs.get("empirical_baseline_log_loss")
    # Final untouched holdout: the newest 20% was excluded from every Optuna
    # trial and is evaluated once for both the tuned candidate and incumbent.
    final_model = _fit_model(development_rows, **best.params)
    final_specialists = MarketSpecialists()
    final_specialists.fit(development_rows)
    final_records = _forecast_records(final_model, final_specialists, holdout_rows)
    final_baseline = _baseline_records(development_rows, holdout_rows, final_records)

    incumbent_params = {"xi": 0.0019, "l2_reg": 0.01, "rho": -0.04}
    incumbent_model = _fit_model(development_rows, **incumbent_params)
    incumbent_specialists = MarketSpecialists()
    incumbent_specialists.fit(development_rows)
    incumbent_records = _forecast_records(incumbent_model, incumbent_specialists, holdout_rows)
    tuned_holdout = _summarize(final_records)
    incumbent_holdout = _summarize(incumbent_records)
    baseline_holdout = _summarize(final_baseline)
    tuned_loss = tuned_holdout["one_x_two"]["log_loss"]
    incumbent_loss = incumbent_holdout["one_x_two"]["log_loss"]
    baseline_loss = baseline_holdout["one_x_two"]["log_loss"]
    beats_incumbent = tuned_loss < incumbent_loss
    beats_holdout_baseline = tuned_loss < baseline_loss
    output = args.output if args.output.is_absolute() else Path.cwd() / args.output
    output.parent.mkdir(parents=True, exist_ok=True)
    payload = {
        "generated_at": reference_time.isoformat(),
        "dataset": str(args.dataset.resolve()),
        "dataset_matches": len(matches),
        "development_matches": len(development_matches),
        "untouched_final_holdout_matches": len(holdout_matches),
        "validation": "Optuna sur les trois plis chronologiques des premiers 80% uniquement",
        "objective": "log_loss 1N2 agrégé des plis de développement, à minimiser",
        "study": args.study,
        "trials_total": len(study.trials),
        "trials_complete": len(completed),
        "best_value": best.value,
        "best_params": best.params,
        "development_empirical_baseline_log_loss": baseline,
        "final_holdout": {
            "tuned_candidate": tuned_holdout,
            "incumbent_parameters": incumbent_params,
            "incumbent_model": incumbent_holdout,
            "empirical_baseline": baseline_holdout,
            "beats_incumbent": beats_incumbent,
            "beats_empirical_baseline": beats_holdout_baseline,
        },
        "recommended_for_production": beats_incumbent and beats_holdout_baseline,
        "adoption": "recommandation seulement; aucune mise à jour du modèle actif",
    }
    output.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")
    print(json.dumps(payload, ensure_ascii=False, indent=2))
    print(f"Recommandation écrite dans {output}")


if __name__ == "__main__":
    main()
