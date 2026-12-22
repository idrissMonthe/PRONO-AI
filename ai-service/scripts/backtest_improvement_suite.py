"""Suite de mesures walk-forward pour réduire la log loss 1N2.

Évalue trois leviers strictement hors-échantillon (validation < 2026-01-01,
test A: 2026-01-01..2026-07-01, test B: >= 2026-07-01) avec test de
Diebold-Mariano sur chaque fenêtre de test :

1. Temperature scaling global sur le 1N2 publié (p'_i ∝ p_i^(1/T)) et
   temperature scaling séparé (matchs avec cote marché vs sans cote marché).
2. Poids du marché global fixe (grille 0.0 -> 1.0) vs règle actuelle
   (0.25 normal, 0.60 si équipe avec < 5 matchs).
3. Diagnostic d'erreur par taille d'échantillon (sparse vs dense) et par
   compétition (ligues homogènes vs coupes).

Aucune promotion automatique : ce script produit uniquement des mesures.
"""

from __future__ import annotations

import argparse
import json
import math
import sys
from collections import defaultdict
from pathlib import Path
from typing import Dict, List, Sequence, Tuple

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import numpy as np
from scipy.optimize import minimize_scalar

from app.core.metrics import diebold_mariano_test
from scripts.backtest_walkforward import load_dataset
from scripts.tune_blend_weights import (
    PRODUCTION_BLEND,
    PRODUCTION_MARKET_WEIGHT,
    PRODUCTION_SPARSE_MARKET_WEIGHT,
    PRODUCTION_SPECIALIST_WEIGHT,
    BlendRow,
    _published_probability,
    build_blend_rows,
)


def apply_temperature(probs: np.ndarray, temperature: float) -> np.ndarray:
    t = max(0.2, min(5.0, float(temperature)))
    logp = np.log(np.clip(probs, 1e-12, 1.0)) / t
    logp -= np.max(logp)
    ex = np.exp(logp)
    return ex / np.sum(ex)


def nll(probs: Sequence[np.ndarray], targets: Sequence[int]) -> float:
    if not probs:
        return float("nan")
    return float(np.mean([-math.log(max(1e-12, float(p[y]))) for p, y in zip(probs, targets)]))


def fit_temperature(probs: Sequence[np.ndarray], targets: Sequence[int]) -> float:
    if len(probs) < 50:
        return 1.0

    def obj(t: float) -> float:
        return nll([apply_temperature(p, t) for p in probs], targets)

    res = minimize_scalar(obj, bounds=(0.5, 2.5), method="bounded")
    return float(res.x) if res.success else 1.0


def row_prob(row: BlendRow, market_weight: float | None = None) -> np.ndarray:
    if market_weight is None:
        mw = PRODUCTION_SPARSE_MARKET_WEIGHT if row.sparse else PRODUCTION_MARKET_WEIGHT
    else:
        mw = market_weight
    return _published_probability(
        row,
        (PRODUCTION_BLEND["structural"], PRODUCTION_BLEND["elo"], PRODUCTION_BLEND["form"]),
        PRODUCTION_SPECIALIST_WEIGHT,
        mw,
    )


def eval_pair(
    name: str,
    base_losses: Dict[str, List[float]],
    var_losses: Dict[str, List[float]],
) -> Dict[str, object]:
    out: Dict[str, object] = {"name": name}
    for split in ("val", "test_a", "test_b"):
        b = base_losses[split]
        v = var_losses[split]
        if not b:
            out[split] = None
            continue
        dm = diebold_mariano_test(v, b)
        out[split] = {
            "n": len(b),
            "base": round(float(np.mean(b)), 5),
            "variant": round(float(np.mean(v)), 5),
            "delta": round(float(np.mean(v) - np.mean(b)), 5),
            "dm_stat": round(float(dm.get("statistic", 0.0)), 4),
            "p_value": round(float(dm.get("p_value", 1.0)), 5),
        }
    return out


def run(dataset_path: Path, min_date: str, val_end: str, test_a_end: str, min_train: int = 300, refit_every: int = 100) -> Dict[str, object]:
    matches = [m for m in load_dataset(dataset_path) if m.match_date.isoformat() >= min_date]
    rows = build_blend_rows(matches, min_train, refit_every)

    splits: Dict[str, List[BlendRow]] = {"val": [], "test_a": [], "test_b": []}
    for r in rows:
        d = r.match_date.isoformat()
        if d < val_end:
            splits["val"].append(r)
        elif d < test_a_end:
            splits["test_a"].append(r)
        else:
            splits["test_b"].append(r)

    base_probs = {k: [row_prob(r) for r in v] for k, v in splits.items()}
    targets = {k: [r.outcome_index for r in v] for k, v in splits.items()}
    base_losses = {
        k: [-math.log(max(1e-12, float(p[y]))) for p, y in zip(base_probs[k], targets[k])]
        for k in splits
    }

    results: List[Dict[str, object]] = []

    # 1. Global temperature scaling
    t_global = fit_temperature(base_probs["val"], targets["val"])
    temp_losses = {
        k: [
            -math.log(max(1e-12, float(apply_temperature(p, t_global)[y])))
            for p, y in zip(base_probs[k], targets[k])
        ]
        for k in splits
    }
    r1 = eval_pair(f"temperature_global(T={t_global:.3f})", base_losses, temp_losses)
    r1["T_global"] = round(t_global, 4)
    results.append(r1)

    # 1b. Temperature scaling sans marché (tous matchs)
    no_mkt_val = [row_prob(r, 0.0) for r in splits["val"]]
    t_nomkt = fit_temperature(no_mkt_val, targets["val"])
    no_mkt_base = {
        k: [-math.log(max(1e-12, float(row_prob(r, 0.0)[r.outcome_index]))) for r in splits[k]]
        for k in splits
    }
    no_mkt_temp = {
        k: [-math.log(max(1e-12, float(apply_temperature(row_prob(r, 0.0), t_nomkt)[r.outcome_index]))) for r in splits[k]]
        for k in splits
    }
    r1b = eval_pair(f"no_market_temperature(T={t_nomkt:.3f})", no_mkt_base, no_mkt_temp)
    r1b["T_no_market"] = round(t_nomkt, 4)
    results.append(r1b)

    # 2. Poids marché global optimal sur la validation (lignes avec cote)
    mkt_splits = {k: [r for r in v if r.market is not None] for k, v in splits.items()}
    mkt_base = {
        k: [-math.log(max(1e-12, float(row_prob(r)[r.outcome_index]))) for r in mkt_splits[k]]
        for k in mkt_splits
    }
    best_w = PRODUCTION_MARKET_WEIGHT
    best_val_loss = float("inf")
    grid_report = {}
    for w in [0.0, 0.15, 0.25, 0.4, 0.5, 0.65, 0.8, 0.9, 1.0]:
        val_l = float(np.mean([-math.log(max(1e-12, float(row_prob(r, w)[r.outcome_index]))) for r in mkt_splits["val"]]))
        grid_report[str(w)] = round(val_l, 5)
        if val_l < best_val_loss:
            best_val_loss = val_l
            best_w = w
    mkt_var = {
        k: [-math.log(max(1e-12, float(row_prob(r, best_w)[r.outcome_index]))) for r in mkt_splits[k]]
        for k in mkt_splits
    }
    r2 = eval_pair(f"market_weight_global(w={best_w})", mkt_base, mkt_var)
    r2["best_w"] = best_w
    r2["val_grid"] = grid_report
    results.append(r2)

    # 2b. Poids marché + temperature scaling combiné
    mkt_var_probs_val = [row_prob(r, best_w) for r in mkt_splits["val"]]
    mkt_var_targets = {k: [r.outcome_index for r in mkt_splits[k]] for k in mkt_splits}
    t_mkt = fit_temperature(mkt_var_probs_val, mkt_var_targets["val"])
    mkt_combo = {
        k: [-math.log(max(1e-12, float(apply_temperature(row_prob(r, best_w), t_mkt)[r.outcome_index]))) for r in mkt_splits[k]]
        for k in mkt_splits
    }
    r2b = eval_pair(f"market_weight+temp(w={best_w},T={t_mkt:.3f})", mkt_base, mkt_combo)
    r2b["best_w"] = best_w
    r2b["T_mkt"] = round(t_mkt, 4)
    results.append(r2b)

    # 3. Diagnostic par densité d'échantillon (sparse vs dense)
    by_sparse: Dict[str, List[float]] = defaultdict(list)
    by_sparse_nomkt: Dict[str, List[float]] = defaultdict(list)
    for k in ("test_a", "test_b"):
        for r in splits[k]:
            key = "sparse(<5)" if r.sparse else "dense(>=5)"
            by_sparse[key].append(-math.log(max(1e-12, float(row_prob(r)[r.outcome_index]))))
            by_sparse_nomkt[key].append(-math.log(max(1e-12, float(row_prob(r, 0.0)[r.outcome_index]))))

    sample_diag = {
        key: {
            "n": len(vals),
            "log_loss_prod": round(float(np.mean(vals)), 5),
            "log_loss_no_market": round(float(np.mean(by_sparse_nomkt[key])), 5),
        }
        for key, vals in by_sparse.items()
    }

    return {
        "dataset": str(dataset_path),
        "splits": {k: len(v) for k, v in splits.items()},
        "market_splits": {k: len(v) for k, v in mkt_splits.items()},
        "experiments": results,
        "sample_density_diagnostic_test": sample_diag,
    }


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--dataset", default="/app/data/market-weight-dataset.json")
    parser.add_argument("--min-date", default="2024-07-01")
    parser.add_argument("--validation-end", default="2026-01-01")
    parser.add_argument("--test-a-end", default="2026-07-01")
    parser.add_argument("--min-train", type=int, default=300)
    parser.add_argument("--refit-every", type=int, default=400)
    parser.add_argument("--output-json", default="/app/data/improvement-suite.json")
    args = parser.parse_args()
    out = run(Path(args.dataset), args.min_date, args.validation_end, args.test_a_end, args.min_train, args.refit_every)
    Path(args.output_json).write_text(json.dumps(out, indent=2), encoding="utf-8")
    print(json.dumps(out, indent=2))


if __name__ == "__main__":
    main()
