import pytest

from app.core.market_weight import (
    DEFAULT_MARKET_WEIGHT,
    SPARSE_MARKET_WEIGHT,
    competition_market_weight,
    market_weight_for,
)


def test_pd_uses_full_market_weight():
    assert competition_market_weight("PD") == 1.0
    assert competition_market_weight(" pd ") == 1.0
    assert market_weight_for("PD", False) == 1.0
    assert market_weight_for("PD", True) == 1.0


@pytest.mark.parametrize("competition", ["PL", "ELC", "FL2", "OF-NL1", None, ""])
def test_other_competitions_keep_production_rule(competition):
    assert competition_market_weight(competition) is None
    assert market_weight_for(competition, False) == DEFAULT_MARKET_WEIGHT
    assert market_weight_for(competition, True) == SPARSE_MARKET_WEIGHT
