"""Tests du réglage mesuré des poids du 1N2."""

from __future__ import annotations

import sys
from datetime import date
from pathlib import Path

import numpy as np
import pytest

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

from app.core.elo import EloEngine
from scripts import tune_blend_weights as tuning
from scripts.backtest_walkforward import BacktestMatch
from scripts.tune_blend_weights import (
    BlendRow,
    blend_grid,
    build_blend_rows,
    build_market_curve,
    date_boundary_index,
    production_losses,
    search_weights,
)


def make_row(
    index: int,
    outcome: str,
    structural,
    elo=(1 / 3, 1 / 3, 1 / 3),
    form=(1 / 3, 1 / 3, 1 / 3),
    market=None,
    sparse: bool = False,
) -> BlendRow:
    return BlendRow(
        index=index,
        match_date=date(2026, 1, 1),
        competition="PL",
        outcome=outcome,
        structural=np.asarray(structural, dtype=float),
        specialist=np.asarray(structural, dtype=float),
        elo=np.asarray(elo, dtype=float),
        form=np.asarray(form, dtype=float),
        market=None if market is None else np.asarray(market, dtype=float),
        sparse=sparse,
    )


def test_search_selects_the_component_that_matches_the_outcome() -> None:
    # Le structurel donne la bonne issue ; Elo et forme sont neutres ; le
    # marché se trompe. Le meilleur poids doit donc favoriser le structurel
    # et écarter le marché.
    rows = [
        make_row(index, "HOME", (0.80, 0.12, 0.08), market=(0.30, 0.30, 0.40))
        for index in range(40)
    ]

    selection = search_weights(
        rows,
        blend_grid(0.10),
        [0.0, 0.45],
        [0.0, 0.25, 0.60],
    )

    weights = selection["weights"]
    assert weights is not None
    assert weights["structural"] >= 0.60
    assert weights["market"] == 0.0
    assert float(selection["log_loss"]) < 0.60


def test_market_probabilities_are_none_when_incomplete() -> None:
    complete = BacktestMatch(
        match_date=date(2026, 1, 1),
        home_team="A",
        away_team="B",
        home_goals=1,
        away_goals=0,
        market_home=0.5,
        market_draw=0.3,
        market_away=0.2,
    )
    assert complete.market_probabilities == pytest.approx([0.5, 0.3, 0.2])

    incomplete = BacktestMatch(
        match_date=date(2026, 1, 1),
        home_team="A",
        away_team="B",
        home_goals=1,
        away_goals=0,
        market_home=0.5,
    )
    assert incomplete.market_probabilities is None


def test_weights_are_renormalized_before_scoring() -> None:
    rows = [make_row(0, "HOME", (0.70, 0.20, 0.10), market=(0.45, 0.30, 0.25))]

    # Des probabilités non normalisées ne doivent pas changer la log loss.
    selection = search_weights(rows, [(0.65, 0.25, 0.10)], [0.45], [0.25])
    assert selection["sample_size"] == 1
    assert float(selection["log_loss"]) > 0.0


def test_production_reference_uses_60_percent_market_for_sparse_history() -> None:
    market = (0.90, 0.05, 0.05)
    model = (0.60, 0.20, 0.20)
    sparse_row = make_row(0, "HOME", model, market=market, sparse=True)
    normal_row = make_row(0, "HOME", model, market=market, sparse=False)

    sparse_loss = production_losses([sparse_row])[0]
    normal_loss = production_losses([normal_row])[0]

    # Le marché donne la bonne issue : 60 % de marché doit mieux noter.
    assert sparse_loss < normal_loss


def test_production_reference_uses_per_competition_market_weight() -> None:
    row = make_row(
        0,
        "HOME",
        structural=(0.60, 0.20, 0.20),
        market=(0.90, 0.05, 0.05),
    )
    row.competition = "PD"

    assert production_losses([row])[0] == pytest.approx(-np.log(0.90))


def test_market_curve_reports_one_loss_per_market_weight() -> None:
    # Le marché donne la bonne issue, le structurel se trompe : la log loss de
    # test doit baisser quand le poids de marché monte.
    rows = [
        make_row(index, "HOME", (0.20, 0.30, 0.50), market=(0.80, 0.12, 0.08))
        for index in range(20)
    ]

    curve = build_market_curve(
        rows,
        rows,
        blend_grid(0.50),
        [0.0, 0.45],
        [0.0, 0.5, 1.0],
    )

    entries = curve["entries"]
    assert [entry["market_weight"] for entry in entries] == [0.0, 0.5, 1.0]
    losses = [float(entry["test"]["log_loss"]) for entry in entries]
    assert losses == sorted(losses, reverse=True)
    assert losses[-1] < 0.30
    assert curve["production"]["sample_size"] == 20


def test_production_losses_ignore_rows_without_market() -> None:
    rows = [
        make_row(0, "HOME", (0.6, 0.2, 0.2), market=(0.5, 0.3, 0.2)),
        make_row(1, "AWAY", (0.6, 0.2, 0.2)),
    ]

    assert len(production_losses(rows, available_only=True)) == 1
    assert len(production_losses(rows, available_only=False)) == 2


def test_validation_boundary_does_not_split_a_kickoff_date() -> None:
    matches = [
        BacktestMatch(date(2026, 1, 1), "A", "B", 1, 0),
        BacktestMatch(date(2026, 1, 2), "C", "D", 1, 0),
        BacktestMatch(date(2026, 1, 2), "E", "F", 1, 0),
        BacktestMatch(date(2026, 1, 2), "G", "H", 1, 0),
        BacktestMatch(date(2026, 1, 3), "I", "J", 1, 0),
    ]

    assert date_boundary_index(matches, 3) == 1
    assert date_boundary_index(matches, 4) == 4


def test_blend_predictions_do_not_use_same_day_results(monkeypatch) -> None:
    fit_histories = []

    class FakeDixonColesModel:
        def __init__(self, **kwargs):
            self.rho = kwargs["rho"]
            self.team_match_counts = {"A": 1, "B": 1, "C": 1, "D": 1}

        def fit(self, rows):
            fit_histories.append([row.match_date for row in rows])

        def predict_lambdas(self, _home_team, _away_team, **_kwargs):
            return 1.4, 1.1, self.rho

    class FakeSpecialists:
        def fit(self, _rows):
            pass

        def predict(self, _matrix, _home_team, _away_team):
            return {}

    monkeypatch.setattr(tuning, "DixonColesModel", FakeDixonColesModel)
    monkeypatch.setattr(tuning, "MarketSpecialists", FakeSpecialists)
    monkeypatch.setattr(tuning, "to_training_rows", lambda history, _as_of: list(history))

    matches = [
        BacktestMatch(date(2026, 1, 1), "A", "B", 3, 0),
        BacktestMatch(date(2026, 1, 2), "A", "C", 0, 3),
        BacktestMatch(date(2026, 1, 2), "A", "D", 3, 0),
    ]
    rows = build_blend_rows(matches, min_train=1, refit_every=1)

    ratings = {}
    form = {}
    elo_engine = EloEngine(
        k_factor=tuning.ELO_K_FACTOR,
        default_home_adv=tuning.ELO_HOME_ADVANTAGE,
        default_elo=tuning.ELO_DEFAULT,
    )
    tuning.update_elo_and_form(ratings, form, matches[0], elo_engine)

    assert [row.index for row in rows] == [1, 2]
    np.testing.assert_allclose(rows[1].elo, tuning.elo_row(ratings, matches[2], elo_engine))
    np.testing.assert_allclose(rows[1].form, tuning.form_row(form, matches[2]))
    assert fit_histories == [[date(2026, 1, 1)]]
