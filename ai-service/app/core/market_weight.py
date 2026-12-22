"""Poids du marché 1N2 par compétition.

Mesuré en walk-forward sur deux fenêtres disjointes (janvier-juin 2026 et
juillet-décembre 2026) avec le test de Diebold-Mariano. Seule la compétition
PD est significative sur les deux fenêtres (p = 0,042 et p = 0,0021) : elle
reçoit un poids de marché de 1,0. Rapport :
`docs/backtests/market-weight-by-competition.md`.

Les autres compétitions gardent la règle de production : 25 % de marché, ou
60 % si une équipe a moins de 5 matchs dans l'historique du modèle.
"""

from __future__ import annotations

from typing import Optional

DEFAULT_MARKET_WEIGHT = 0.25
SPARSE_MARKET_WEIGHT = 0.60

# Poids choisis sur la validation (août-décembre 2025), jamais sur le test.
MARKET_WEIGHT_BY_COMPETITION = {
    "PD": 1.0,
}


def competition_market_weight(competition: Optional[str]) -> Optional[float]:
    """Poids réglé pour la compétition, ou None si elle n'est pas dans la table."""
    if not competition:
        return None
    return MARKET_WEIGHT_BY_COMPETITION.get(str(competition).strip().upper())


def market_weight_for(competition: Optional[str], has_sparse_team_history: bool) -> float:
    """Poids du marché pour un match donné."""
    tuned = competition_market_weight(competition)
    if tuned is not None:
        return float(tuned)
    return SPARSE_MARKET_WEIGHT if has_sparse_team_history else DEFAULT_MARKET_WEIGHT
