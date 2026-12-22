"""Mesure walk-forward d'un poids du marché 1N2 par compétition.

Protocole
---------
* source : export des matchs terminés avec cotes 1N2
  (`oracle:export-xg-dataset --market-odds=closing` ou `prematch`).
* référence : règle de production, 25 % de marché (60 % si une équipe a moins de
  5 matchs dans l'historique du modèle).
* variante « per_competition » : un poids fixe par compétition, choisi sur la
  grille de validation et appliqué à la place de la règle de production pour
  cette compétition.
* variante « pd_only » : poids 1,0 pour PD seulement, règle de production
  ailleurs.
* découpage chronologique strictement disjoint :
  - validation : rencontres avant `--validation-end` (défaut 2026-01-01) ;
  - test A : de `--validation-end` à `--test-a-end` (défaut 2026-07-01) ;
  - test B : à partir de `--test-a-end`.
* sans `--weights-json`, une compétition n'est réglée que si elle compte au
  moins `--min-rows-per-period` (défaut 80) prédictions avec cote dans chaque
  période. Avec `--weights-json`, les poids viennent du fichier et le filtre
  d'éligibilité est ignoré.
* une variante n'est retenue que si la log loss baisse **et** que le test de
  Diebold-Mariano donne p < 0,05 sur **les deux** fenêtres de test.

Usage
-----
    python -m scripts.backtest_market_weight_by_competition \
        --dataset /app/data/market-weight-dataset.json \
        --min-date 2024-07-01 \
        --output-json /app/data/market-weight-tuning.json \
        --output-md /app/data/market-weight-by-competition.md
"""

from __future__ import annotations

import argparse
import json
import math
import sys
from collections import defaultdict
from datetime import datetime, timezone
from pathlib import Path
from typing import Dict, List, Optional

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import numpy as np

from app.core.metrics import diebold_mariano_test
from scripts.backtest_walkforward import BacktestMatch, load_dataset
from scripts.tune_blend_weights import (
    PRODUCTION_BLEND,
    PRODUCTION_MARKET_WEIGHT,
    PRODUCTION_SPARSE_MARKET_WEIGHT,
    PRODUCTION_SPECIALIST_WEIGHT,
    BlendRow,
    _published_probability,
    build_blend_rows,
)

WEIGHT_GRID = [0.0, 0.15, 0.25, 0.35, 0.5, 0.65, 0.8, 0.9, 1.0]
PD_WEIGHT = 1.0
VARIANTS = ("per_competition", "pd_only")


def production_weight(row: BlendRow) -> float:
    return PRODUCTION_SPARSE_MARKET_WEIGHT if row.sparse else PRODUCTION_MARKET_WEIGHT


def probability(row: BlendRow, market_weight: float) -> np.ndarray:
    return _published_probability(
        row,
        (PRODUCTION_BLEND["structural"], PRODUCTION_BLEND["elo"], PRODUCTION_BLEND["form"]),
        PRODUCTION_SPECIALIST_WEIGHT,
        market_weight,
    )


def loss_of(row: BlendRow, market_weight: float) -> float:
    prob = probability(row, market_weight)
    return -math.log(max(1e-12, float(prob[row.outcome_index])))


def run(args: argparse.Namespace) -> Dict[str, object]:
    validation_end = str(getattr(args, "validation_end", "2026-01-01"))
    test_a_end = str(getattr(args, "test_a_end", "2026-07-01"))

    def bucket(date_text: str) -> str:
        if date_text < validation_end:
            return "validation"
        if date_text < test_a_end:
            return "test_a"
        return "test_b"

    all_matches = load_dataset(Path(args.dataset))
    matches = [match for match in all_matches if match.match_date.isoformat() >= str(args.min_date)]
    if len(matches) < 500:
        raise RuntimeError(f"Seulement {len(matches)} matchs depuis le {args.min_date}.")

    rows = build_blend_rows(matches, int(args.min_train), int(args.refit_every))
    market_rows = [row for row in rows if row.market is not None]
    if len(market_rows) < 30:
        raise RuntimeError(f"Seulement {len(market_rows)} prédictions avec cote.")

    periods: Dict[str, List[BlendRow]] = defaultdict(list)
    for row in market_rows:
        periods[bucket(row.match_date.isoformat())].append(row)

    by_competition: Dict[str, Dict[str, List[BlendRow]]] = defaultdict(lambda: defaultdict(list))
    for period, period_rows in periods.items():
        for row in period_rows:
            by_competition[row.competition][period].append(row)

    weights_json = getattr(args, "weights_json", None)
    min_rows = int(getattr(args, "min_rows_per_period", 80))
    choices: Dict[str, float] = {}
    validation_grid: Dict[str, Dict[str, float]] = {}
    if weights_json:
        loaded = json.loads(Path(weights_json).read_text(encoding="utf-8"))
        choices = {str(code): float(weight) for code, weight in loaded.items()}
        eligible = set(choices)
    else:
        eligible = {
            code
            for code, per_period in by_competition.items()
            if all(
                len(per_period.get(period, [])) >= min_rows
                for period in ("validation", "test_a", "test_b")
            )
        }
        for code in sorted(eligible):
            rows_for_comp = by_competition[code]["validation"]
            scores = {}
            for weight in WEIGHT_GRID:
                scores[str(weight)] = round(
                    float(np.mean([loss_of(row, weight) for row in rows_for_comp])), 6
                )
            validation_grid[code] = scores
            choices[code] = float(min(scores, key=scores.get))

    def weight_for(row: BlendRow, variant: str) -> float:
        if variant == "baseline":
            return production_weight(row)
        if variant == "pd_only":
            return PD_WEIGHT if row.competition == "PD" else production_weight(row)
        if row.competition in choices:
            return choices[row.competition]
        return production_weight(row)

    def window_report(period: str, variant: str) -> Dict[str, object]:
        period_rows = periods[period]
        base_losses = [loss_of(row, weight_for(row, "baseline")) for row in period_rows]
        cand_losses = [loss_of(row, weight_for(row, variant)) for row in period_rows]
        dm = diebold_mariano_test(base_losses, cand_losses)
        delta = float(np.mean(cand_losses) - np.mean(base_losses))
        entry: Dict[str, object] = {
            "sample_size": len(period_rows),
            "baseline_log_loss": round(float(np.mean(base_losses)), 6) if base_losses else None,
            "candidate_log_loss": round(float(np.mean(cand_losses)), 6) if cand_losses else None,
            "delta_log_loss": round(delta, 6) if base_losses else None,
            "diebold_mariano": dm,
            "improved_significantly": bool(
                base_losses and delta < 0 and dm.get("is_significant_5pct") and dm.get("mean_diff", 0.0) > 0
            ),
        }
        if variant == "per_competition":
            per_competition = {}
            for code in sorted(by_competition):
                comp_rows = [row for row in period_rows if row.competition == code]
                if not comp_rows:
                    continue
                comp_base = [loss_of(row, weight_for(row, "baseline")) for row in comp_rows]
                comp_cand = [loss_of(row, weight_for(row, variant)) for row in comp_rows]
                comp_dm = diebold_mariano_test(comp_base, comp_cand)
                per_competition[code] = {
                    "sample_size": len(comp_rows),
                    "chosen_weight": choices.get(code),
                    "baseline_log_loss": round(float(np.mean(comp_base)), 6),
                    "candidate_log_loss": round(float(np.mean(comp_cand)), 6),
                    "delta_log_loss": round(float(np.mean(comp_cand) - np.mean(comp_base)), 6),
                    "dm_p": comp_dm.get("p_value"),
                    "significant": bool(
                        comp_dm.get("is_significant_5pct")
                        and comp_dm.get("mean_diff", 0.0) > 0
                        and np.mean(comp_cand) < np.mean(comp_base)
                    ),
                }
            entry["per_competition"] = per_competition
        return entry

    variant_tests: Dict[str, Dict[str, object]] = {}
    for variant in VARIANTS:
        variant_tests[variant] = {
            period: window_report(period, variant) for period in ("test_a", "test_b")
        }

    retained = {
        variant: bool(
            variant_tests[variant]["test_a"]["improved_significantly"]
            and variant_tests[variant]["test_b"]["improved_significantly"]
        )
        for variant in VARIANTS
    }

    per_competition_both = {}
    for code in sorted(by_competition):
        a = variant_tests["per_competition"]["test_a"]["per_competition"].get(code)
        b = variant_tests["per_competition"]["test_b"]["per_competition"].get(code)
        if a is None or b is None:
            continue
        per_competition_both[code] = {
            "chosen_weight": choices.get(code),
            "eligible": code in eligible,
            "delta_test_a": a["delta_log_loss"],
            "p_test_a": a["dm_p"],
            "delta_test_b": b["delta_log_loss"],
            "p_test_b": b["dm_p"],
            "significant_both": bool(a["significant"] and b["significant"]),
        }

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "dataset": {
            "path": str(args.dataset),
            "matches_loaded": len(all_matches),
            "matches_used": len(matches),
            "min_date": str(args.min_date),
            "rows_with_market": len(market_rows),
            "periods": {period: len(values) for period, values in periods.items()},
            "eligible_competitions": sorted(eligible),
            "competitions": sorted(by_competition),
        },
        "protocol": {
            "min_train": int(args.min_train),
            "refit_every": int(args.refit_every),
            "validation": f"avant {validation_end}",
            "test_a": f"{validation_end} → {test_a_end}",
            "test_b": f"à partir de {test_a_end}",
            "weight_grid": WEIGHT_GRID,
            "min_rows_per_period": min_rows,
            "weights_source": weights_json or "grille de validation",
            "baseline": "25 % de marché (60 % si équipe à moins de 5 matchs)",
            "decision_rule": "retenu si log loss baisse ET p(Diebold-Mariano) < 0,05 sur les deux fenêtres",
        },
        "validation_choices": {
            "choices": choices,
            "grid": validation_grid,
        },
        # Compatibilité : « tests » = variante per_competition.
        "tests": variant_tests["per_competition"],
        "variants": variant_tests,
        "per_competition_summary": per_competition_both,
        "retained": retained,
    }


def render_markdown(report: Dict[str, object]) -> str:
    dataset = report["dataset"]
    protocol = report["protocol"]
    lines = [
        "# Poids du marché par compétition (walk-forward)",
        "",
        f"Généré le {report['generated_at']} par `ai-service/scripts/backtest_market_weight_by_competition.py`.",
        "",
        "## Protocole",
        "",
        f"- Matchs chargés : {dataset['matches_loaded']} ; utilisés depuis le {dataset['min_date']} : {dataset['matches_used']}.",
        f"- Prédictions avec cote : {dataset['rows_with_market']}.",
        f"- Périodes : validation {protocol['validation']}, test A {protocol['test_a']}, test B {protocol['test_b']}.",
        f"- Poids testés : {', '.join(str(value) for value in protocol['weight_grid'])}.",
        f"- Source des poids : {protocol['weights_source']}.",
        f"- Référence : {protocol['baseline']}.",
        f"- Compétitions réglées : {', '.join(dataset['eligible_competitions']) or 'aucune'}.",
        f"- Règle : {protocol['decision_rule']}.",
        "",
    ]
    if report["validation_choices"]["grid"]:
        lines += [
            "## Poids choisis sur la validation",
            "",
            "| Compétition | Poids retenu | Log loss par poids |",
            "| --- | --- | --- |",
        ]
        for code, scores in report["validation_choices"]["grid"].items():
            lines.append(
                f"| {code} | {report['validation_choices']['choices'][code]} | "
                + ", ".join(f"{weight}: {value}" for weight, value in scores.items())
                + " |"
            )
        lines.append("")

    for variant, label in (
        ("per_competition", "Variante poids par compétition"),
        ("pd_only", "Variante PD seul (1,0)"),
    ):
        tests = report["variants"][variant]
        lines += [
            f"## {label}",
            "",
            "| Fenêtre | N | Référence | Variante | Δ | p Diebold-Mariano | Baisse significative |",
            "| --- | --- | --- | --- | --- | --- | --- |",
        ]
        for name, window in (("test_a", "Test A"), ("test_b", "Test B")):
            values = tests[name]
            lines.append(
                f"| {window} | {values['sample_size']} | {values['baseline_log_loss']} | "
                f"{values['candidate_log_loss']} | {values['delta_log_loss']} | "
                f"{values['diebold_mariano'].get('p_value')} | {values['improved_significantly']} |"
            )
        lines += [
            "",
            f"**Décision : {'retenu' if report['retained'][variant] else 'non retenu'}** "
            "(les deux fenêtres doivent être significatives).",
            "",
        ]

    lines += [
        "## Par compétition",
        "",
        "| Compétition | Poids | Éligible | Δ test A | p A | Δ test B | p B | Significatif sur les deux |",
        "| --- | --- | --- | --- | --- | --- | --- | --- |",
    ]
    for code, entry in report["per_competition_summary"].items():
        lines.append(
            f"| {code} | {entry['chosen_weight']} | {entry['eligible']} | {entry['delta_test_a']} | "
            f"{entry['p_test_a']} | {entry['delta_test_b']} | {entry['p_test_b']} | {entry['significant_both']} |"
        )
    return "\n".join(lines) + "\n"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--dataset", default="/app/data/market-weight-dataset.json")
    parser.add_argument("--min-date", default="2024-07-01")
    parser.add_argument("--min-train", type=int, default=300)
    parser.add_argument("--refit-every", type=int, default=100)
    parser.add_argument("--validation-end", default="2026-01-01")
    parser.add_argument("--test-a-end", default="2026-07-01")
    parser.add_argument("--weights-json", default=None)
    parser.add_argument("--min-rows-per-period", type=int, default=80)
    parser.add_argument("--output-json", default="/app/data/market-weight-tuning.json")
    parser.add_argument("--output-md", default="/app/data/market-weight-by-competition.md")
    args = parser.parse_args()

    report = run(args)
    Path(args.output_json).write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    Path(args.output_md).write_text(render_markdown(report), encoding="utf-8")
    print(
        f"rows_with_market={report['dataset']['rows_with_market']} "
        f"periods={report['dataset']['periods']}"
    )
    for variant, tests in report["variants"].items():
        for name, values in tests.items():
            print(
                f"{variant} {name}: baseline={values['baseline_log_loss']} "
                f"candidate={values['candidate_log_loss']} delta={values['delta_log_loss']} "
                f"dm_p={values['diebold_mariano'].get('p_value')} "
                f"significant={values['improved_significantly']}"
            )
        print(f"{variant} retained={report['retained'][variant]}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
