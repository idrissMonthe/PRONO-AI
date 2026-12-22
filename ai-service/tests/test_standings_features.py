"""Features de classement : absence de fuite et cohérence moteur/backtest."""

from app.core.standings_features import (
    StandingsTable,
    apply_probability_edge,
    edges_from_raw,
)


def _table() -> StandingsTable:
    table = StandingsTable()
    table.record("PL", "2026-2027", "A", "B", 2, 0)
    table.record("PL", "2026-2027", "C", "D", 1, 1)
    for _ in range(2):
        table.record("PL", "2026-2027", "B", "C", 1, 0)
        table.record("PL", "2026-2027", "D", "A", 0, 3)
        table.record("PL", "2026-2027", "C", "D", 2, 2)
    return table


def test_features_are_absent_when_team_has_too_few_matches():
    table = StandingsTable()
    table.record("PL", "2026-2027", "A", "B", 2, 0)
    table.record("PL", "2026-2027", "C", "D", 1, 1)
    assert table.features("PL", "2026-2027", "A", "B") is None
    assert table.features("PL", "2026-2027", "A", "D") is None
    # Une autre saison a sa propre table : aucune feature héritée.
    assert table.features("PL", "2025-2026", "A", "B") is None


def test_features_reflect_only_the_matches_already_recorded():
    table = StandingsTable()
    for _ in range(3):
        table.record("PL", "2026-2027", "A", "B", 1, 0)
        table.record("PL", "2026-2027", "C", "D", 1, 1)
    before = table.features("PL", "2026-2027", "A", "B")
    assert before is not None
    assert before["home_goal_diff_per_match"] == 1.0
    # Un score lourd n'entre dans la table qu'au moment où il est enregistré.
    table.record("PL", "2026-2027", "A", "D", 9, 0)
    after = table.features("PL", "2026-2027", "A", "B")
    assert after is not None
    assert after["home_goal_diff_per_match"] > before["home_goal_diff_per_match"]


def test_features_carry_position_points_and_home_away_splits():
    features = _table().features("PL", "2026-2027", "A", "B")
    assert features is not None
    assert features["home_position"] == 1
    assert features["away_position"] == 2
    assert features["league_size"] == 4
    assert features["home_points_per_match"] == 3.0
    assert features["points_gap"] == 3
    assert features["home_home_points_per_match"] == 3.0
    assert features["away_away_points_per_match"] == 0.0
    assert -1.0 <= features["strength_edge"] <= 1.0
    assert features["strength_edge"] > 0


def test_engine_edges_from_raw_match_the_table_features():
    features = _table().features("PL", "2026-2027", "A", "B")
    assert features is not None
    raw = {**features, "min_played": 3}
    edges = edges_from_raw(raw)
    assert edges is not None
    for key in ("rank_edge", "ppg_edge", "gd_edge", "points_gap_edge", "venue_edge", "strength_edge"):
        assert edges[key] == features[key]


def test_edges_from_raw_returns_none_on_missing_values():
    assert edges_from_raw({"home_position": 1}) is None


def test_probability_edge_moves_the_favourite_and_keeps_the_draw():
    probability = [0.40, 0.30, 0.30]
    moved = apply_probability_edge(probability, 0.6, 0.2)
    assert abs(sum(moved) - 1.0) < 1e-9
    # Le nul n'est pas déplacé avant renormalisation : il baisse moins que
    # l'extérieur, qui perd son déplacement.
    assert 0.28 < moved[1] < 0.30
    assert moved[0] > 0.40
    assert moved[2] < 0.30
    unchanged = apply_probability_edge(probability, 0.6, 0.0)
    assert unchanged == probability
