"""Convert a local 11footy SQLite release into PronoIA's normalized import JSON.

The source dataset is CC BY-NC 4.0. Keep the source file and generated data
outside tracked source control; this converter does not download or redistribute it.
"""
from __future__ import annotations

import argparse
import json
import lzma
import sqlite3
import tempfile
from pathlib import Path
from typing import Any


COMPETITIONS = {
    "championship": ("ELC", "Championship", "England"),
    "english championship": ("ELC", "Championship", "England"),
    "efl championship": ("ELC", "Championship", "England"),
    "2. bundesliga": ("BL2", "2. Bundesliga", "Germany"),
    "2 bundesliga": ("BL2", "2. Bundesliga", "Germany"),
}


def table_columns(connection: sqlite3.Connection, table: str) -> set[str]:
    return {row[1] for row in connection.execute(f"PRAGMA table_info({table})")}


def rows_by_id(connection: sqlite3.Connection, table: str, key: str, columns: str) -> dict[int, dict[str, Any]]:
    return {int(row[key]): dict(row) for row in connection.execute(f"SELECT {columns} FROM {table}")}


def convert(source: Path, players_source: Path | None = None) -> dict[str, Any]:
    temporary: tempfile.TemporaryDirectory[str] | None = None
    if source.suffix.lower() == ".xz" or (players_source is not None and players_source.suffix.lower() == ".xz"):
        temporary = tempfile.TemporaryDirectory(prefix="pronoia-11footy-")

    def database_path(path: Path, name: str) -> Path:
        if path.suffix.lower() != ".xz":
            return path
        assert temporary is not None
        database = Path(temporary.name) / name
        with lzma.open(path, "rb") as compressed, database.open("wb") as output:
            while block := compressed.read(1024 * 1024):
                output.write(block)
        return database

    database = database_path(source, "competition.db")

    try:
        connection = sqlite3.connect(f"{database.resolve().as_uri()}?mode=ro", uri=True)
        connection.row_factory = sqlite3.Row
        if players_source is not None:
            players_database = database_path(players_source, "players.db")
            connection.execute("ATTACH DATABASE ? AS shared_players", (str(players_database.resolve()),))
        tables = {row[0] for row in connection.execute("SELECT name FROM sqlite_master WHERE type='table'")}
        required = {"format_version", "matches", "teams", "seasons", "match_team_statistics"}
        if missing := required - tables:
            raise ValueError(f"SQLite invalide, tables manquantes: {', '.join(sorted(missing))}")

        version = connection.execute("SELECT * FROM format_version LIMIT 1").fetchone()
        if not version or "CC BY-NC 4.0" not in str(version["licence"]).upper():
            raise ValueError("Licence inattendue: le fichier doit déclarer CC BY-NC 4.0.")
        teams = rows_by_id(connection, "teams", "team_id", "team_id, name")
        seasons = rows_by_id(connection, "seasons", "season_id", "season_id, season, name")
        match_columns = table_columns(connection, "matches")
        if not {"home_goals", "away_goals", "kickoff_utc"} <= match_columns:
            raise ValueError("Schéma matches incompatible avec la version attendue.")

        stats_by_match: dict[int, dict[int, dict[str, Any]]] = {}
        stat_columns = table_columns(connection, "match_team_statistics")
        team_stat_fields = [
            "shots", "shots_on_target", "corners", "fouls", "offsides",
            "yellow_cards", "red_cards", "possession_percent",
        ]
        available = [field for field in team_stat_fields if field in stat_columns]
        query = "SELECT match_id, team_id, layer, " + ", ".join(available) + " FROM match_team_statistics"
        for row in connection.execute(query):
            values = dict(row)
            match_stats = stats_by_match.setdefault(int(values["match_id"]), {})
            team_id = int(values["team_id"])
            current = match_stats.get(team_id)
            # The README designates report as the default for league matches;
            # otherwise keep the available feed layer.
            if current is None or (values.get("layer") == "report" and current.get("layer") != "report"):
                match_stats[team_id] = values

        xg_by_match: dict[int, dict[int, float]] = {}
        if "shots" in tables and {"match_id", "team_id", "xg"} <= table_columns(connection, "shots"):
            for row in connection.execute(
                "SELECT match_id, team_id, SUM(xg) AS xg, COUNT(xg) AS count_xg "
                "FROM shots GROUP BY match_id, team_id"
            ):
                if row["count_xg"]:
                    xg_by_match.setdefault(int(row["match_id"]), {})[int(row["team_id"])] = float(row["xg"])

        # Les statistiques et compositions individuelles ne sont pas présentes
        # dans toutes les anciennes releases : les importer quand elles existent.
        player_names: dict[int, dict[str, Any]] = {}
        if "players" in tables and {"player_id", "name"} <= table_columns(connection, "players"):
            player_columns = table_columns(connection, "players")
            selected = "player_id, name" + (", usual_position_group" if "usual_position_group" in player_columns else "")
            player_names = rows_by_id(connection, "players", "player_id", selected)
        elif players_source is not None:
            player_columns = {row[1] for row in connection.execute("PRAGMA shared_players.table_info(players)")}
            if {"player_id", "name"} <= player_columns:
                selected = "player_id, name" + (", usual_position_group" if "usual_position_group" in player_columns else "")
                player_names = {
                    int(row["player_id"]): dict(row)
                    for row in connection.execute(f"SELECT {selected} FROM shared_players.players")
                }

        player_by_match: dict[int, dict[tuple[int, int], dict[str, Any]]] = {}
        lineup_teams_by_player: dict[tuple[int, int], set[int]] = {}
        player_team_by_match: dict[tuple[int, int], int] = {}

        def merge_player_row(match_id: int, team_id: int, player_id: int, values: dict[str, Any]) -> None:
            target = player_by_match.setdefault(match_id, {}).setdefault((team_id, player_id), {})
            for key, value in values.items():
                if value is not None:
                    target[key] = value

        if "match_players" in tables:
            columns = table_columns(connection, "match_players")
            if {"match_id", "team_id", "player_id"} <= columns:
                fields = [field for field in ("started", "minutes_played", "position_group", "position_code") if field in columns]
                for row in connection.execute("SELECT match_id, team_id, player_id" + (", " + ", ".join(fields) if fields else "") + " FROM match_players"):
                    values = dict(row)
                    match_id = int(values["match_id"])
                    team_id = int(values["team_id"])
                    player_id = int(values["player_id"])
                    lineup_teams_by_player.setdefault((match_id, player_id), set()).add(team_id)
                    merge_player_row(match_id, team_id, player_id, {
                        "is_starter": bool(values["started"]) if values.get("started") is not None else None,
                        "minutes_played": values.get("minutes_played"),
                        "position": values.get("position_group") or values.get("position_code"),
                    })
            player_team_by_match = {
                identity: next(iter(team_ids))
                for identity, team_ids in lineup_teams_by_player.items()
                if len(team_ids) == 1
            }

        if "player_match_statistics" in tables:
            columns = table_columns(connection, "player_match_statistics")
            if {"match_id", "team_id", "player_id"} <= columns:
                fields = ("minutes_played", "goals", "assists", "shots", "shots_on_target", "key_passes", "yellow_cards", "red_cards", "saves")
                selected = [field for field in fields if field in columns]
                for row in connection.execute("SELECT match_id, team_id, player_id" + (", " + ", ".join(selected) if selected else "") + " FROM player_match_statistics"):
                    values = dict(row)
                    match_id = int(values["match_id"])
                    player_id = int(values["player_id"])
                    team_id = player_team_by_match.get((match_id, player_id), int(values["team_id"]))
                    merge_player_row(match_id, team_id, player_id, {
                        field: values.get(field) for field in fields
                    })

        if "player_match_event_counts" in tables:
            columns = table_columns(connection, "player_match_event_counts")
            if {"match_id", "team_id", "player_id"} <= columns:
                fields = ("goals", "assists", "attempts", "attempts_on_target", "yellow_cards", "red_cards")
                selected = [field for field in fields if field in columns]
                for row in connection.execute("SELECT match_id, team_id, player_id" + (", " + ", ".join(selected) if selected else "") + " FROM player_match_event_counts"):
                    values = dict(row)
                    match_id = int(values["match_id"])
                    player_id = int(values["player_id"])
                    team_id = player_team_by_match.get((match_id, player_id), int(values["team_id"]))
                    identity = (team_id, player_id)
                    current = player_by_match.get(match_id, {}).get(identity, {})
                    merge_player_row(match_id, team_id, player_id, {
                        "goals": current.get("goals", values.get("goals")),
                        "assists": current.get("assists", values.get("assists")),
                        "shots": current.get("shots", values.get("attempts")),
                        "shots_on_target": current.get("shots_on_target", values.get("attempts_on_target")),
                        "yellow_cards": current.get("yellow_cards", values.get("yellow_cards")),
                        "red_cards": current.get("red_cards", values.get("red_cards")),
                    })

        player_xg_by_match: dict[int, dict[tuple[int, int], float]] = {}
        if "shots" in tables and {"match_id", "team_id", "player_id", "xg"} <= table_columns(connection, "shots"):
            for row in connection.execute(
                "SELECT match_id, team_id, player_id, SUM(xg) AS xg, COUNT(xg) AS count_xg "
                "FROM shots WHERE player_id IS NOT NULL GROUP BY match_id, team_id, player_id"
            ):
                if row["count_xg"]:
                    player_xg_by_match.setdefault(int(row["match_id"]), {})[
                        (int(row["team_id"]), int(row["player_id"]))
                    ] = float(row["xg"])

        absences: list[dict[str, Any]] = []
        if "player_absences" in tables:
            columns = table_columns(connection, "player_absences")
            required_absence_fields = {"player_id", "team_id", "kind", "certainty", "from_date", "recorded_at"}
            if required_absence_fields <= columns:
                optional = [field for field in ("expected_until", "ended_on", "sources_count", "basis") if field in columns]
                selected = ["player_id", "team_id", "kind", "certainty", "from_date", "recorded_at", *optional]
                for row in connection.execute("SELECT " + ", ".join(selected) + " FROM player_absences"):
                    values = dict(row)
                    person = player_names.get(int(values["player_id"]), {})
                    team = teams.get(int(values["team_id"]), {})
                    if not person.get("name") or not team.get("name") or not values.get("recorded_at"):
                        continue
                    absences.append({
                        "external_player_id": str(values["player_id"]),
                        "player_name": str(person["name"]),
                        "external_team_id": str(values["team_id"]),
                        "team_name": str(team["name"]),
                        "kind": str(values["kind"] or ""),
                        "certainty": str(values["certainty"] or ""),
                        "from_date": str(values["from_date"] or ""),
                        "expected_until": values.get("expected_until"),
                        "ended_on": values.get("ended_on"),
                        "sources_count": values.get("sources_count"),
                        "recorded_at": str(values["recorded_at"]),
                        "basis": values.get("basis"),
                    })

        matches: list[dict[str, Any]] = []
        query = connection.execute(
            "SELECT match_id, season_id, competition_name, kickoff_utc, kickoff_precision, "
            "home_team_id, away_team_id, neutral_venue, matchday, status, home_goals, away_goals, "
            "home_goals_half_time, away_goals_half_time FROM matches ORDER BY kickoff_utc"
        )
        for row in query:
            name = str(row["competition_name"] or "").strip().casefold()
            competition = COMPETITIONS.get(name)
            if not competition or row["home_goals"] is None or row["away_goals"] is None:
                continue
            home_id, away_id = int(row["home_team_id"]), int(row["away_team_id"])
            home, away = teams.get(home_id), teams.get(away_id)
            season = seasons.get(int(row["season_id"]))
            kickoff = row["kickoff_utc"]
            if not home or not away or not season or not kickoff:
                continue
            match_id = int(row["match_id"])
            stats = stats_by_match.get(match_id, {})
            xg = xg_by_match.get(match_id, {})

            def side_stats(team_id: int) -> dict[str, Any] | None:
                source = stats.get(team_id)
                values: dict[str, Any] = {}
                if source:
                    for field in team_stat_fields:
                        value = source.get(field if field != "possession_percent" else "possession_percent")
                        if value is not None:
                            values["possession_pct" if field == "possession_percent" else field] = value
                if team_id in xg:
                    values["xg"] = round(xg[team_id], 4)
                return values or None

            season_year = int(season["season"])
            player_rows = []
            seen_player_ids: set[int] = set()
            for (team_id, player_id), values in player_by_match.get(match_id, {}).items():
                side = "home" if team_id == home_id else ("away" if team_id == away_id else None)
                player = player_names.get(player_id, {})
                if side is None or not player.get("name") or player_id in seen_player_ids:
                    continue
                seen_player_ids.add(player_id)
                player_xg = player_xg_by_match.get(match_id, {}).get((team_id, player_id))
                player_rows.append({
                    "external_player_id": str(player_id),
                    "team_side": side,
                    "name": str(player["name"]),
                    "position": values.get("position") or player.get("usual_position_group"),
                    "is_starter": values.get("is_starter"),
                    "minutes_played": values.get("minutes_played"),
                    "goals": values.get("goals"),
                    "assists": values.get("assists"),
                    "shots": values.get("shots"),
                    "shots_on_target": values.get("shots_on_target"),
                    "key_passes": values.get("key_passes"),
                    "xg": round(player_xg, 4) if player_xg is not None else None,
                    "yellow_cards": values.get("yellow_cards"),
                    "red_cards": values.get("red_cards"),
                    "saves": values.get("saves"),
                })

            matches.append({
                "external_id": f"11footy:{match_id}",
                "external_team_ids": {"home": str(home_id), "away": str(away_id)},
                "competition_code": competition[0],
                "competition_name": competition[1],
                "country": competition[2],
                "season": str(season.get("name") or f"{season_year}-{season_year + 1}"),
                "season_year_start": season_year,
                "season_year_end": season_year + 1,
                "kickoff_utc": str(kickoff),
                "kickoff_time_known": str(row["kickoff_precision"] or "").casefold() not in {"date", "day", "unknown", ""},
                "home_team": str(home["name"]),
                "away_team": str(away["name"]),
                "home_score": int(row["home_goals"]),
                "away_score": int(row["away_goals"]),
                "ht_home_score": row["home_goals_half_time"],
                "ht_away_score": row["away_goals_half_time"],
                "round": str(row["matchday"]) if row["matchday"] is not None else None,
                "is_neutral_ground": bool(row["neutral_venue"]),
                "stats": {"home": side_stats(home_id), "away": side_stats(away_id)},
                "players": player_rows,
            })

        connection.close()
        if not matches:
            raise ValueError("Aucun match terminé Championship / 2. Bundesliga trouvé.")
        return {
            "source": "11footy",
            "licence": "CC BY-NC 4.0",
            "attribution": "11footy",
            "dataset_built_at": version["built_at"],
            "matches": matches,
            "absences": absences,
        }
    finally:
        if temporary is not None:
            temporary.cleanup()


def main() -> None:
    parser = argparse.ArgumentParser(description="Prépare l'import local des données historiques 11footy.")
    parser.add_argument("--input", required=True, type=Path, help="Base .db ou archive .db.xz téléchargée depuis 11footy")
    parser.add_argument("--players-db", type=Path, help="Archive players.db.xz séparée de la release, si les noms ne sont pas dans --input")
    parser.add_argument("--output", required=True, type=Path, help="JSON normalisé à placer sous storage/app/imports")
    args = parser.parse_args()
    payload = convert(args.input, args.players_db)
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")
    player_count = sum(len(match.get("players", [])) for match in payload["matches"])
    print(f"{len(payload['matches'])} matchs, {player_count} lignes joueurs et {len(payload['absences'])} absences préparés; attribution 11footy; licence CC BY-NC 4.0.")


if __name__ == "__main__":
    main()
