<?php

namespace App\Services\Import;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenLigaDbConnector
{
    public const SOURCE = 'openligadb';

    public function fetchMatchData(int $matchId, ?int $timeoutSeconds = null): array
    {
        $baseUrl = rtrim((string) config('imports.openligadb.base_url'), '/');
        $url = "{$baseUrl}/getmatchdata/{$matchId}";
        $response = Http::timeout($timeoutSeconds ?? (int) config('imports.openligadb.timeout', 25))
            ->acceptJson()
            ->get($url);

        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException("OpenLigaDB : données live indisponibles (match {$matchId}, HTTP {$response->status()}).");
        }

        $match = $response->json();
        if ((int) ($match['matchID'] ?? 0) !== $matchId) {
            throw new RuntimeException("OpenLigaDB : réponse invalide pour le match {$matchId}.");
        }

        return $match;
    }

    /** @return array{status:string,home_score:int,away_score:int,ht_home_score:?int,ht_away_score:?int}|null */
    public function liveScoreUpdate(array $match): ?array
    {
        $halfTime = $this->result($match['matchResults'] ?? [], ['HalfTime']);
        $final = $this->result($match['matchResults'] ?? [], ['After90Minutes', 'EndOfRegularTime']);

        // Some provider rows publish the final result shortly before the
        // matchIsFinished flag flips. The explicit After90Minutes result is
        // stronger evidence and prevents a completed fixture staying stale.
        if ($final !== null) {
            return [
                'status' => 'FINISHED',
                'home_score' => $final[0],
                'away_score' => $final[1],
                'ht_home_score' => $halfTime[0] ?? null,
                'ht_away_score' => $halfTime[1] ?? null,
            ];
        }
        if (! empty($match['matchIsFinished'])) {
            return null;
        }

        $goals = array_values(array_filter($match['goals'] ?? [], static fn ($goal): bool =>
            is_array($goal)
            && is_numeric($goal['scoreTeam1'] ?? null)
            && is_numeric($goal['scoreTeam2'] ?? null)
        ));
        usort($goals, static fn (array $left, array $right): int =>
            [(int) ($left['matchMinute'] ?? 0), (int) ($left['goalID'] ?? 0)]
            <=> [(int) ($right['matchMinute'] ?? 0), (int) ($right['goalID'] ?? 0)]
        );

        $lastGoal = $goals !== [] ? end($goals) : null;
        $score = $lastGoal !== null
            ? [(int) $lastGoal['scoreTeam1'], (int) $lastGoal['scoreTeam2']]
            : $halfTime;
        if ($score === null) {
            // OpenLigaDB n'indique pas explicitement l'état « en cours » :
            // sans événement de but ou résultat de mi-temps, ne pas inventer 0-0.
            return null;
        }

        return [
            'status' => 'IN_PLAY',
            'home_score' => $score[0],
            'away_score' => $score[1],
            'ht_home_score' => $halfTime[0] ?? null,
            'ht_away_score' => $halfTime[1] ?? null,
        ];
    }

    public function fetch(string $shortcut, int $season, array $league): array
    {
        $baseUrl = rtrim((string) config('imports.openligadb.base_url'), '/');
        $url = "{$baseUrl}/getmatchdata/".rawurlencode($shortcut)."/{$season}";
        $response = Http::timeout((int) config('imports.openligadb.timeout', 25))->get($url);
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException("OpenLigaDB : téléchargement impossible ({$url}, HTTP {$response->status()}).");
        }

        $matches = [];
        foreach ($response->json() as $row) {
            if (! is_array($row) || empty($row['matchID']) || empty($row['matchDateTimeUTC'])) {
                continue;
            }
            $home = trim((string) ($row['team1']['teamName'] ?? ''));
            $away = trim((string) ($row['team2']['teamName'] ?? ''));
            if ($home === '' || $away === '') {
                continue;
            }

            $fullTime = $this->result($row['matchResults'] ?? [], ['After90Minutes', 'EndOfRegularTime']);
            if ($fullTime === null && ! empty($row['matchIsFinished'])) {
                $fullTime = $this->result($row['matchResults'] ?? [], []);
            }
            if (! empty($row['matchIsFinished']) && $fullTime === null) {
                // A finished row without a final result must not be imported as
                // a scheduled fixture (or mistaken for its half-time score).
                continue;
            }
            $kickoff = CarbonImmutable::parse((string) $row['matchDateTimeUTC'])->utc();
            if (empty($row['matchIsFinished']) && $kickoff->isPast()) {
                continue;
            }
            $halfTime = $this->result($row['matchResults'] ?? [], ['HalfTime']);
            $matches[] = new NormalizedMatch(
                source: self::SOURCE,
                externalId: self::SOURCE.':'.(string) $row['matchID'],
                leagueCode: (string) $league['code'],
                leagueName: (string) $league['name'],
                country: (string) $league['country'],
                seasonName: $season.'-'.($season + 1),
                seasonYearStart: $season,
                seasonYearEnd: $season + 1,
                kickoffUtc: $kickoff,
                kickoffTimeKnown: true,
                homeTeam: $home,
                awayTeam: $away,
                homeScore: $fullTime[0] ?? null,
                awayScore: $fullTime[1] ?? null,
                htHomeScore: $halfTime[0] ?? null,
                htAwayScore: $halfTime[1] ?? null,
                round: isset($row['group']['groupName']) ? (string) $row['group']['groupName'] : null,
                metadata: ['match_id' => (int) $row['matchID'], 'source' => 'OpenLigaDB'],
            );
        }

        return $matches;
    }

    private function result(array $results, array $acceptedKinds): ?array
    {
        foreach ($results as $result) {
            if (! is_array($result) || ! array_key_exists('pointsTeam1', $result) || ! array_key_exists('pointsTeam2', $result)) {
                continue;
            }
            // OpenLigaDB's current schema exposes resultTypeKind at the top
            // level. Keep nested aliases for older cached/provider payloads.
            $kind = strtolower((string) (
                $result['resultTypeKind']
                ?? $result['resultType']['resultTypeKind']
                ?? $result['resultType']['resultTypeName']
                ?? $result['resultName']
                ?? ''
            ));
            if ($acceptedKinds !== [] && ! in_array($kind, array_map('strtolower', $acceptedKinds), true)) {
                continue;
            }
            if ($acceptedKinds === []
                && empty($result['resultType']['resultTypeIsFinal'])
                && ! in_array($kind, ['after90minutes', 'endofregulartime'], true)) {
                continue;
            }
            if (str_contains($kind, 'halftime') || str_contains($kind, 'half_time')) {
                continue;
            }
            if (! is_numeric($result['pointsTeam1']) || ! is_numeric($result['pointsTeam2'])) {
                continue;
            }

            return [(int) $result['pointsTeam1'], (int) $result['pointsTeam2']];
        }

        return null;
    }
}
