"""Mesure walk-forward des features de classement (1N2).

La référence est la probabilité réellement publiée (même règle que
`backtest_draw_model.py`). Les features viennent de `StandingsTable`, remplie
uniquement avec les matchs strictement antérieurs.

Deux variantes sont mesurées :
* `rank_only` : la position seule, comme le prior de classement déjà présent
  dans le moteur (`apply_standings_prior`) ;
* `all_features` : position, points par match, différence de buts par match,
  écart de points avec l'adversaire et table domicile/extérieur.

Chaque variante déplace les logits victoire/extérieur de ±w × arête, sans
toucher au nul. Le poids w est choisi sur la validation (60 % → 80 %), puis la
variante est notée une seule fois sur le test (20 % finaux). Elle n'est retenue
que si la log loss baisse au test et que Diebold-Mariano donne p < 0,05.

Usage
-----
    python -m scripts.backtest_standings_features \
        --dataset /app/data/prematch-tuning-dataset.json \
        --output-json /app/data/standings-features-tuning.json \
        --output-md /app/data/standings-features.md
"""

from __future__ import annotations

import argparse
import json
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Dict, List, Optional, Sequence

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import numpy as np

from app.core.metrics import calculate_brier_multiclass, calculate_log_loss, diebold_mariano_test
from app.core.standings_features import StandingsTable, apply_probability_edge
from scripts.backtest_draw_model import production_probability
from scripts.backtest_walkforward import BacktestMatch, load_dataset
from scripts.tune_blend_weights import BlendRow, build_blend_rows

WEIGHT_GRID = [0.0, 0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.8, 1.0, 1.2]


def apply_edge(probability: np.ndarray, edge: float, weight: float) -> np.ndarray:
    """Même ajustement que le moteur (`apply_probability_edge`)."""
    return np.asarray(apply_probability_edge(probability, edge, weight), dtype=float)


def standing_rows(matches: Sequence[BacktestMatch], wanted: Dict[int, BlendRow]) -> Dict[int, Dict[str, float]]:
    """Features de classement pour chaque index prédit, avant d'enregistrer le match."""
    table = StandingsTable()
    features: Dict[int, Dict[str, float]] = {}
    for index, match in enumerate(matches):
        if index in wanted:
            found = table.features(
                match.competition, match.season, match.home_team, match.away_team
            )
            if found is not None:
                features[index] = found
        # Le match en cours n'entre dans la table qu'après sa prédiction.
        table.record(
            match.competition,
            match.season,
            match.home_team,
            match.away_team,
            match.home_goals,
            match.away_goals,
        )
    return features


def losses_for(
    rows: Sequence[BlendRow],
    baseline: Dict[int, np.ndarray],
    edges: Dict[int, Optional[float]],
    weight: float,
) -> List[float]:
    losses: List[float] = []
    for row in rows:
        probability = baseline[id(row)]
        edge = edges.get(row.index)
        if edge is not None:
            probability = apply_edge(probability, edge, weight)
        losses.append(calculate_log_loss(*probability, row.outcome))
    return losses


def score(
    rows: Sequence[BlendRow],
    baseline: Dict[int, np.ndarray],
    edges: Dict[int, Optional[float]],
    weight: float,
) -> Dict[str, object]:
    losses = losses_for(rows, baseline, edges, weight)
    base_losses = losses_for(rows, baseline, edges, 0.0)
    brier = [
        calculate_brier_multiclass(*apply_edge(baseline[id(row)], edges.get(row.index) or 0.0, weight), row.outcome)
        for row in rows
    ]
    dm = diebold_mariano_test(base_losses, losses)
    return {
        "weight": weight,
        "sample_size": len(losses),
        "log_loss": round(float(np.mean(losses)), 6),
        "baseline_log_loss": round(float(np.mean(base_losses)), 6),
        "delta_log_loss": round(float(np.mean(losses) - np.mean(base_losses)), 6),
        "brier": round(float(np.mean(brier)), 6),
        "diebold_mariano": dm,
        "per_match_losses": losses,
        "per_match_baseline": base_losses,
    }


def run(args: argparse.Namespace) -> Dict[str, object]:
    matches = load_dataset(Path(args.dataset))
    min_train = max(30, min(int(args.min_train), len(matches) // 2))
    rows = build_blend_rows(matches, min_train, int(args.refit_every))
    if len(rows) < 100:
        raise RuntimeError(f"Seulement {len(rows)} prédictions walk-forward.")

    by_index = {row.index: row for row in rows}
    features = standing_rows(matches, by_index)
    baseline = {id(row): production_probability(row) for row in rows}

    seasons = {row.index: matches[row.index].season for row in rows}
    eval_tokens = [
        value.strip()
        for value in str(getattr(args, "test_seasons", "") or "").split(",")
        if value.strip()
    ]
    eval_seasons = [token for token in eval_tokens if token != "last20"]
    include_last20 = "last20" in eval_tokens
    tail_rows = rows[int(len(rows) * 0.8):] if include_last20 else []
    tail_indices = {row.index for row in tail_rows}
    fixed_weights: Dict[str, float] = {}
    if eval_tokens:
        # Fenêtre(s) de test dédiée(s) : les poids sont figés sur ceux choisis
        # sur la validation de la première mesure, jamais réajustés ici.
        validation_rows = []
        season_indices = {row.index for row in rows if seasons[row.index] in eval_seasons}
        selected_indices = tail_indices | season_indices
        test_rows = [row for row in rows if row.index in selected_indices]
        if len(test_rows) < 30:
            raise RuntimeError(f"Seulement {len(test_rows)} prédictions pour les fenêtres {eval_tokens}.")
        fixed_weights = {
            "rank_only": float(getattr(args, "rank_weight", 0.1)),
            "all_features": float(getattr(args, "all_weight", 0.2)),
        }
    else:
        validation_start = int(len(rows) * 0.6)
        test_start = int(len(rows) * 0.8)
        validation_rows = rows[validation_start:test_start]
        test_rows = rows[test_start:]

    variants = {
        "rank_only": {index: found["rank_edge"] for index, found in features.items()},
        "all_features": {index: found["strength_edge"] for index, found in features.items()},
    }

    report_variants: Dict[str, object] = {}
    for name, edges in variants.items():
        validation_grid = []
        if name in fixed_weights:
            chosen = fixed_weights[name]
        else:
            for weight in WEIGHT_GRID:
                result = score(validation_rows, baseline, edges, weight)
                validation_grid.append(
                    {key: value for key, value in result.items() if not key.startswith("per_match")}
                )
            best = min(validation_grid, key=lambda item: item["log_loss"])
            chosen = float(best["weight"])
        test = score(test_rows, baseline, edges, chosen)
        identity = score(test_rows, baseline, edges, 0.0)
        retained = bool(
            test["delta_log_loss"] < 0
            and test["diebold_mariano"].get("is_significant_5pct")
            and test["diebold_mariano"].get("mean_diff", 0.0) > 0
        )
        coverage = sum(1 for row in test_rows if edges.get(row.index) is not None) / max(1, len(test_rows))
        report_variants[name] = {
            "validation_grid": validation_grid,
            "chosen_weight": chosen,
            "test": {key: value for key, value in test.items() if not key.startswith("per_match")},
            "control_identity": {key: value for key, value in identity.items() if not key.startswith("per_match")},
            "coverage_test": round(coverage, 4),
            "retained": retained,
        }

    means = {
        key: round(float(np.mean([found[key] for found in features.values()])), 4)
        for key in ("strength_edge", "rank_edge", "ppg_edge", "gd_edge", "points_gap_edge", "venue_edge")
    } if features else {}

    # Comparaison directe des deux variantes sur la même fenêtre de test.
    comparison: Dict[str, object] = {}
    if report_variants:
        rank_score = score(
            test_rows, baseline, variants["rank_only"], float(report_variants["rank_only"]["chosen_weight"])
        )
        all_score = score(
            test_rows, baseline, variants["all_features"], float(report_variants["all_features"]["chosen_weight"])
        )
        dm = diebold_mariano_test(rank_score["per_match_losses"], all_score["per_match_losses"])
        comparison = {
            "rank_only_log_loss": rank_score["log_loss"],
            "all_features_log_loss": all_score["log_loss"],
            "delta_all_minus_rank": round(float(all_score["log_loss"]) - float(rank_score["log_loss"]), 6),
            "diebold_mariano": dm,
            "all_features_better_significant": bool(
                float(all_score["log_loss"]) < float(rank_score["log_loss"])
                and dm.get("is_significant_5pct")
                and dm.get("mean_diff", 0.0) > 0
            ),
        }

    # Détail par fenêtre quand plusieurs fenêtres sont regroupées.
    window_breakdown: Dict[str, object] = {}
    if include_last20 and eval_seasons:
        season_rows = [row for row in test_rows if row.index not in tail_indices]
        for window_name, subset in (("last20", tail_rows), ("season_2025_2026", season_rows)):
            if not subset:
                continue
            base = score(subset, baseline, {}, 0.0)
            entry: Dict[str, object] = {
                "sample_size": base["sample_size"],
                "baseline_log_loss": base["log_loss"],
            }
            for name, edges in variants.items():
                result = score(subset, baseline, edges, float(report_variants[name]["chosen_weight"]))
                entry[name] = {
                    "log_loss": result["log_loss"],
                    "delta_log_loss": result["delta_log_loss"],
                    "dm_p": result["diebold_mariano"].get("p_value"),
                }
            window_breakdown[window_name] = entry

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "dataset": {
            "path": str(args.dataset),
            "matches": len(matches),
            "scored_rows": len(rows),
            "first_date": matches[0].match_date.isoformat(),
            "last_date": matches[-1].match_date.isoformat(),
            "rows_with_standings_features": len(features),
            "matches_with_market": len([row for row in rows if row.market is not None]),
            "seasons": sorted(set(seasons.values())),
            "evaluation_seasons": (
                eval_seasons + (["derniers 20 %"] if include_last20 else [])
            ) or ["derniers 20 % (sans filtre de saison)"],
        },
        "feature_means": means,
        "protocol": {
            "min_train": min_train,
            "refit_every": int(args.refit_every),
            "validation_rows": len(validation_rows),
            "test_rows": len(test_rows),
            "fixed_weights": fixed_weights,
            "weight_grid": WEIGHT_GRID,
            "min_matches_team": 3,
            "decision_rule": "retenu si log loss baisse au test et p(Diebold-Mariano) < 0,05",
            "variant_form": "p'_home ∝ p_home·exp(w·edge), p'_away ∝ p_away·exp(-w·edge), nul inchangé puis renormalisation",
        },
        "variants": report_variants,
        "variant_comparison": comparison,
        "window_breakdown": window_breakdown,
    }


def _table_row(label: str, values: Dict[str, object]) -> str:
    dm = values["diebold_mariano"]
    return (
        f"| {label} | {values['sample_size']} | {values['baseline_log_loss']} | "
        f"{values['log_loss']} | {values['delta_log_loss']} | {dm.get('p_value')} |"
    )


def render_markdown(report: Dict[str, object]) -> str:
    dataset = report["dataset"]
    protocol = report["protocol"]
    lines = [
        "# Features de classement (walk-forward)",
        "",
        f"Généré le {report['generated_at']} par `ai-service/scripts/backtest_standings_features.py`.",
        "",
        "## Protocole",
        "",
        f"- Matchs du jeu de données : **{dataset['matches']}** ({dataset['first_date']} → {dataset['last_date']}).",
        f"- Prédictions walk-forward notées : **{dataset['scored_rows']}**, dont {dataset['matches_with_market']} avec une cote 1N2.",
        f"- Prédictions avec features de classement : **{dataset['rows_with_standings_features']}**.",
        f"- Entraînement initial : {protocol['min_train']} matchs ; réentraînement tous les {protocol['refit_every']} matchs.",
        f"- Validation : {protocol['validation_rows']} prédictions ; test : {protocol['test_rows']} prédictions.",
        f"- Saisons évaluées : {', '.join(dataset['evaluation_seasons'])}.",
        (f"- Poids figés sur la validation de la première mesure : {protocol['fixed_weights']}."
         if protocol.get('fixed_weights')
         else "- Poids choisis sur la grille de validation."),
        f"- Features : position, points par match, différence de buts par match, écart de points, table domicile/extérieur ; minimum {protocol['min_matches_team']} matchs par équipe.",
        f"- Forme de la variante : {protocol['variant_form']}.",
        f"- Règle de décision : {protocol['decision_rule']}.",
        "",
        "## Moyennes des composantes de l'arête (matchs prédits)",
        "",
        "| Composante | Moyenne |",
        "| --- | --- |",
    ]
    for key, value in report.get("feature_means", {}).items():
        lines.append(f"| {key} | {value} |")
    for name, payload in report["variants"].items():
        test = payload["test"]
        lines += [
            "",
            f"## Variante `{name}`",
            "",
            f"Poids choisi sur la validation : **{payload['chosen_weight']}**. Couverture au test : {payload['coverage_test']}.",
            "",
            "| Modèle | N | Log loss référence | Log loss variante | Δ | p Diebold-Mariano |",
            "| --- | --- | --- | --- | --- | --- |",
            _table_row("Référence", {**test, "log_loss": test["baseline_log_loss"], "delta_log_loss": 0.0, "diebold_mariano": {"p_value": 1.0}}),
            _table_row(name, test),
        ]
        lines += [
            "",
            f"Contrôle sans déplacement : Δ {payload['control_identity']['delta_log_loss']}, "
            f"p = {payload['control_identity']['diebold_mariano'].get('p_value')}.",
            "",
            f"**Décision : {'retenue' if payload['retained'] else 'non retenue'}.**",
        ]
    comparison = report.get("variant_comparison") or {}
    if comparison:
        dm = comparison.get("diebold_mariano", {})
        lines += [
            "",
            "## Toutes les features contre le prior de position seul",
            "",
            "| Modèle | Log loss | Δ (toutes − position) | p Diebold-Mariano |",
            "| --- | --- | --- | --- |",
            f"| Position seule | {comparison['rank_only_log_loss']} | — | — |",
            f"| Toutes les features | {comparison['all_features_log_loss']} | {comparison['delta_all_minus_rank']} | {dm.get('p_value')} |",
            "",
            f"Toutes les features mieux de façon significative : **{comparison['all_features_better_significant']}**.",
        ]
    breakdown = report.get("window_breakdown") or {}
    if breakdown:
        lines += [
            "",
            "## Détail par fenêtre regroupée",
            "",
            "| Fenêtre | N | Référence | Position seule (Δ, p) | Toutes les features (Δ, p) |",
            "| --- | --- | --- | --- | --- |",
        ]
        for window, entry in breakdown.items():
            rank = entry["rank_only"]
            all_features = entry["all_features"]
            lines.append(
                f"| {window} | {entry['sample_size']} | {entry['baseline_log_loss']} | "
                f"{rank['delta_log_loss']} (p = {rank['dm_p']}) | "
                f"{all_features['delta_log_loss']} (p = {all_features['dm_p']}) |"
            )
    return "\n".join(lines) + "\n"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--dataset", default="/app/data/prematch-tuning-dataset.json")
    parser.add_argument("--min-train", type=int, default=300)
    parser.add_argument("--refit-every", type=int, default=100)
    parser.add_argument("--test-seasons", default="", help="Saisons d'évaluation séparées par des virgules, ex. 2025-2026")
    parser.add_argument("--rank-weight", type=float, default=0.1)
    parser.add_argument("--all-weight", type=float, default=0.2)
    parser.add_argument("--output-json", default="/app/data/standings-features-tuning.json")
    parser.add_argument("--output-md", default="/app/data/standings-features.md")
    args = parser.parse_args()

    report = run(args)
    Path(args.output_json).write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    Path(args.output_md).write_text(render_markdown(report), encoding="utf-8")
    for name, payload in report["variants"].items():
        test = payload["test"]
        print(
            f"{name}: weight={payload['chosen_weight']} baseline={test['baseline_log_loss']} "
            f"candidate={test['log_loss']} delta={test['delta_log_loss']} "
            f"dm_p={test['diebold_mariano'].get('p_value')} retained={payload['retained']}"
        )
    comparison = report.get("variant_comparison") or {}
    if comparison:
        print(
            f"all_vs_rank: rank={comparison['rank_only_log_loss']} all={comparison['all_features_log_loss']} "
            f"delta={comparison['delta_all_minus_rank']} dm_p={comparison['diebold_mariano'].get('p_value')} "
            f"all_better_significant={comparison['all_features_better_significant']}"
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
