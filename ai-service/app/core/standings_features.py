"""Features de classement, construites uniquement sur les matchs antérieurs.

La table est incrémentale : `record()` n'est appelé qu'après la prédiction d'une
rencontre. Une équipe ne voit donc jamais son propre match en cours, ni un
match joué plus tard.

Chaque compétition et chaque saison ont leur propre table. Une équipe avec
moins de `MIN_MATCHES` rencontres dans la saison ne reçoit aucune feature :
aucune valeur n'est inventée sur un échantillon trop mince.
"""

from __future__ import annotations

import math
from dataclasses import dataclass
from typing import Dict, List, Optional, Sequence, Tuple

MIN_MATCHES = 3

# Plafonds des écarts, exprimés dans l'unité de la grandeur comparée.
PPG_SCALE = 1.5
GD_SCALE = 1.5
VENUE_SCALE = 1.5


def _clip(value: float, low: float = -1.0, high: float = 1.0) -> float:
    return max(low, min(high, float(value)))


def combine_edges(
    rank_edge: float,
    ppg_edge: float,
    gd_edge: float,
    points_gap_edge: float,
    venue_edge: float,
) -> float:
    """Arête de classement, moyenne bornée des cinq composantes."""
    return _clip((rank_edge + ppg_edge + gd_edge + points_gap_edge + venue_edge) / 5.0)


def edges_from_raw(values: Dict[str, float]) -> Optional[Dict[str, float]]:
    """Mêmes composantes que `features()`, à partir des valeurs brutes envoyées
    par le moteur (positions, points par match, différence de buts par match,
    écart de points, table domicile/extérieur). Retourne None si une valeur
    indispensable manque.
    """
    required = (
        "home_position",
        "away_position",
        "league_size",
        "home_points_per_match",
        "away_points_per_match",
        "home_goal_diff_per_match",
        "away_goal_diff_per_match",
        "points_gap",
        "min_played",
    )
    for key in required:
        if values.get(key) is None:
            return None
    size = float(values["league_size"])
    if size < 2:
        return None

    rank_edge = _clip((float(values["away_position"]) - float(values["home_position"])) / (size - 1.0))
    ppg_edge = _clip((float(values["home_points_per_match"]) - float(values["away_points_per_match"])) / PPG_SCALE)
    gd_edge = _clip((float(values["home_goal_diff_per_match"]) - float(values["away_goal_diff_per_match"])) / GD_SCALE)
    played_for_gap = max(1.0, float(values["min_played"]))
    points_gap_edge = _clip(float(values["points_gap"]) / (3.0 * played_for_gap))
    venue_edge = 0.0
    home_home = values.get("home_home_points_per_match")
    away_away = values.get("away_away_points_per_match")
    if home_home is not None and away_away is not None:
        venue_edge = _clip((float(home_home) - float(away_away)) / VENUE_SCALE)

    return {
        "rank_edge": round(rank_edge, 4),
        "ppg_edge": round(ppg_edge, 4),
        "gd_edge": round(gd_edge, 4),
        "points_gap_edge": round(points_gap_edge, 4),
        "venue_edge": round(venue_edge, 4),
        "strength_edge": round(combine_edges(rank_edge, ppg_edge, gd_edge, points_gap_edge, venue_edge), 4),
    }


def apply_probability_edge(probability: Sequence[float], edge: float, weight: float) -> List[float]:
    """Déplace les logits victoire/extérieur de ±weight × edge.

    Le nul garde sa probabilité, puis les trois valeurs sont renormalisées.
    C'est la forme mesurée en walk-forward (rapport `standings-features.md`).
    """
    home, draw, away = float(probability[0]), float(probability[1]), float(probability[2])
    if weight == 0.0 or edge == 0.0:
        return [home, draw, away]
    home *= math.exp(weight * edge)
    away *= math.exp(-weight * edge)
    total = home + draw + away
    if total <= 0:
        return [float(probability[0]), float(probability[1]), float(probability[2])]
    return [home / total, draw / total, away / total]


@dataclass
class TeamStandings:
    played: int = 0
    points: int = 0
    goals_for: int = 0
    goals_against: int = 0
    home_played: int = 0
    home_points: int = 0
    home_goals_for: int = 0
    home_goals_against: int = 0
    away_played: int = 0
    away_points: int = 0
    away_goals_for: int = 0
    away_goals_against: int = 0

    @property
    def goal_diff(self) -> int:
        return self.goals_for - self.goals_against

    @property
    def points_per_match(self) -> float:
        return self.points / self.played if self.played else 0.0

    @property
    def goal_diff_per_match(self) -> float:
        return self.goal_diff / self.played if self.played else 0.0

    @property
    def home_points_per_match(self) -> float:
        return self.home_points / self.home_played if self.home_played else 0.0

    @property
    def away_points_per_match(self) -> float:
        return self.away_points / self.away_played if self.away_played else 0.0

    def add(self, *, home: bool, goals_for: int, goals_against: int) -> None:
        self.played += 1
        self.goals_for += goals_for
        self.goals_against += goals_against
        if goals_for > goals_against:
            points = 3
        elif goals_for == goals_against:
            points = 1
        else:
            points = 0
        self.points += points
        if home:
            self.home_played += 1
            self.home_points += points
            self.home_goals_for += goals_for
            self.home_goals_against += goals_against
        else:
            self.away_played += 1
            self.away_points += points
            self.away_goals_for += goals_for
            self.away_goals_against += goals_against


class StandingsTable:
    """Tables de classement par (compétition, saison), mises à jour en avant."""

    def __init__(self) -> None:
        self._tables: Dict[Tuple[str, str], Dict[str, TeamStandings]] = {}

    def record(
        self,
        competition: str,
        season: str,
        home_team: str,
        away_team: str,
        home_goals: int,
        away_goals: int,
    ) -> None:
        table = self._tables.setdefault((competition, season), {})
        home = table.setdefault(home_team, TeamStandings())
        away = table.setdefault(away_team, TeamStandings())
        home.add(home=True, goals_for=home_goals, goals_against=away_goals)
        away.add(home=False, goals_for=away_goals, goals_against=home_goals)

    def table(self, competition: str, season: str) -> Dict[str, TeamStandings]:
        return self._tables.get((competition, season), {})

    @staticmethod
    def ordered(table: Dict[str, TeamStandings]) -> List[Tuple[str, TeamStandings]]:
        return sorted(
            table.items(),
            key=lambda item: (
                -item[1].points,
                -item[1].goal_diff,
                -item[1].goals_for,
                item[0],
            ),
        )

    def position(self, competition: str, season: str, team: str) -> Optional[int]:
        table = self.table(competition, season)
        if team not in table:
            return None
        for rank, (name, _) in enumerate(self.ordered(table), start=1):
            if name == team:
                return rank
        return None

    def features(
        self,
        competition: str,
        season: str,
        home_team: str,
        away_team: str,
    ) -> Optional[Dict[str, float]]:
        """Features du match, ou None si l'une des deux équipes a trop peu joué."""
        table = self.table(competition, season)
        home = table.get(home_team)
        away = table.get(away_team)
        if home is None or away is None:
            return None
        if home.played < MIN_MATCHES or away.played < MIN_MATCHES:
            return None

        ordered = self.ordered(table)
        size = len(ordered)
        if size < 2:
            return None
        ranks = {name: rank for rank, (name, _) in enumerate(ordered, start=1)}
        home_rank = ranks[home_team]
        away_rank = ranks[away_team]

        # Écart de position : positif quand l'équipe à domicile est mieux classée.
        rank_edge = _clip((away_rank - home_rank) / max(1.0, float(size - 1)))
        ppg_edge = _clip((home.points_per_match - away.points_per_match) / PPG_SCALE)
        gd_edge = _clip((home.goal_diff_per_match - away.goal_diff_per_match) / GD_SCALE)
        points_gap = int(home.points - away.points)
        played_for_gap = max(1, min(home.played, away.played))
        points_gap_edge = _clip(points_gap / float(3 * played_for_gap))
        venue_edge = 0.0
        if home.home_played > 0 and away.away_played > 0:
            venue_edge = _clip((home.home_points_per_match - away.away_points_per_match) / VENUE_SCALE)

        strength_edge = combine_edges(rank_edge, ppg_edge, gd_edge, points_gap_edge, venue_edge)

        return {
            "home_position": float(home_rank),
            "away_position": float(away_rank),
            "league_size": float(size),
            "home_points_per_match": round(home.points_per_match, 4),
            "away_points_per_match": round(away.points_per_match, 4),
            "home_goal_diff_per_match": round(home.goal_diff_per_match, 4),
            "away_goal_diff_per_match": round(away.goal_diff_per_match, 4),
            "points_gap": float(points_gap),
            "home_home_points_per_match": round(home.home_points_per_match, 4),
            "away_away_points_per_match": round(away.away_points_per_match, 4),
            "rank_edge": round(rank_edge, 4),
            "ppg_edge": round(ppg_edge, 4),
            "gd_edge": round(gd_edge, 4),
            "points_gap_edge": round(points_gap_edge, 4),
            "venue_edge": round(venue_edge, 4),
            "strength_edge": round(strength_edge, 4),
        }
