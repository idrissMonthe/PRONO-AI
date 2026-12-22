<?php

namespace App\Services\FootballData;

use App\Models\FootballMatch;
use Carbon\Carbon;

/**
 * Clôture avec le scoreboard public d'ESPN les rencontres ouvertes dont la
 * source principale (football-data.org, football-data-uk, TheSportsDB,
 * openfootball…) ne fournit pas le score final.
 *
 * Le repli est choisi par compétition : seules les compétitions présentes
 * dans `services.espn_live.leagues` sont interrogées, et une compétition
 * déjà traitée par la source principale peut être exclue.
 */
class EspnResultSyncService
{
    public function __construct(
        private readonly EspnLiveScoresService $espn,
        private readonly SportScoreService $normalizer,
    ) {
    }

    /**
     * @param  array<int, string>  $excludeLeagueCodes  Codes de compétition déjà couverts par la source principale
     * @return array{updated: int, matches: array<int, array<string, mixed>>, available: bool, errors: array<int, string>}
     */
    public function sync(int $days = 2, array $excludeLeagueCodes = [], bool $dryRun = false): array
    {
        $empty = ['updated' => 0, 'matches' => [], 'available' => false, 'errors' => []];

        if (! $this->espn->enabled()) {
            return $empty;
        }

        $days = max(1, min(14, $days));
        $now = Carbon::now('Africa/Douala');
        $leagues = $this->espn->leagues();
        $exclude = array_map('strval', $excludeLeagueCodes);

        $matches = FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name', 'league:id,code,name'])
            ->whereIn('status', ['SCHEDULED', 'TIMED', 'LIVE', 'IN_PLAY', 'PAUSED'])
            ->whereBetween('match_date_utc', [
                $now->copy()->subDays($days + 1)->utc(),
                // Inclure les matchs proches du coup d'envoi afin de persister
                // les états LIVE/PAUSED en base, pas seulement les résultats finis.
                $now->copy()->addHours(3)->utc(),
            ])
            ->orderBy('match_date_utc')
            ->get()
            ->filter(function (FootballMatch $match) use ($leagues): bool {
                $code = (string) ($match->league->code ?? '');
                return isset($leagues[$code]);
            });

        if ($matches->isEmpty()) {
            return ['updated' => 0, 'matches' => [], 'available' => true, 'errors' => []];
        }

        $requests = [];
        foreach ($matches as $match) {
            $code = (string) $match->league->code;
            $requests[$code][] = $match->match_date_utc->copy()->timezone('Africa/Douala')->toDateString();
            $requests[$code][] = $match->match_date_utc->copy()->utc()->toDateString();
        }
        $requests = array_map(fn (array $dates): array => array_values(array_unique($dates)), $requests);

        // Un scoreboard ESPN pèse plus de 100 Ko : avec le délai court du live
        // (8 s), la requête expirait avant la fin du téléchargement.
        config()->set('services.espn_live.timeout', max(30, (int) config('services.espn_live.timeout', 8)));

        // En dry-run, aucune écriture en base, cache compris : le cache est
        // stocké dans la base (`CACHE_STORE=database`) en production.
        $feed = $this->espn->feed($requests, ! $dryRun);
        $candidates = $feed['matches'] ?? [];

        $updated = 0;
        $results = [];
        $recordedByLeague = [];
        foreach ($matches as $match) {
            $best = $this->bestLiveOrFinishedResult($match, $candidates);
            if ($best === null) {
                continue;
            }
            $code = strtoupper((string) ($match->league?->code ?? ''));
            if ((string) ($best['status'] ?? '') === 'finished' && in_array($code, $exclude, true)) {
                continue;
            }

            $results[] = [
                'match_id' => $match->id,
                'home' => (string) ($match->homeTeam?->name ?? ''),
                'away' => (string) ($match->awayTeam?->name ?? ''),
                'home_score' => $best['home_score'] !== null ? (int) $best['home_score'] : null,
                'away_score' => $best['away_score'] !== null ? (int) $best['away_score'] : null,
                'status' => (string) ($best['status'] ?? ''),
            ];

            if (! $dryRun) {
                $status = match ((string) ($best['status'] ?? '')) {
                    'live' => 'LIVE',
                    'ht' => 'PAUSED',
                    'finished' => 'FINISHED',
                    default => null,
                };
                if ($status === null) {
                    continue;
                }

                $match->forceFill([
                    'status' => $status,
                    'home_score' => $best['home_score'] !== null ? (int) $best['home_score'] : $match->home_score,
                    'away_score' => $best['away_score'] !== null ? (int) $best['away_score'] : $match->away_score,
                    'last_synced_at' => now()->utc(),
                ])->save();
                $code = strtoupper((string) ($match->league?->code ?? ''));
                if ($code !== '') {
                    $recordedByLeague[$code] ??= ['count' => 0, 'name' => $match->league?->name];
                    $recordedByLeague[$code]['count']++;
                }
            }
            $updated++;
        }

        if (! $dryRun) {
            foreach ($recordedByLeague as $code => $info) {
                app(ScoreSourceStatusService::class)->recordScores(
                    (string) $code,
                    ScoreSourceStatusService::SOURCE_ESPN,
                    (int) $info['count'],
                    $info['name'] !== null ? (string) $info['name'] : null
                );
            }
        }

        return [
            'updated' => $updated,
            'matches' => $results,
            'available' => (bool) ($feed['available'] ?? false),
            'errors' => (array) ($feed['errors'] ?? []),
        ];
    }

    /**
     * Même compétition, mêmes équipes (clés normalisées), coup d'envoi à ±6 h
     * et statut terminé avec un score : sinon la rencontre est ignorée.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<string, mixed>|null
     */
    private function bestLiveOrFinishedResult(FootballMatch $match, array $candidates): ?array
    {
        $leagueCode = (string) ($match->league->code ?? '');
        $homeKey = $this->normalizer->normalizeTeam((string) ($match->homeTeam->name ?? ''));
        $awayKey = $this->normalizer->normalizeTeam((string) ($match->awayTeam->name ?? ''));

        $best = null;
        $bestDelta = null;
        foreach ($candidates as $candidate) {
            if (($candidate['league_code'] ?? '') !== $leagueCode
                || ! in_array((string) ($candidate['status'] ?? ''), ['live', 'ht', 'finished'], true)
                || empty($candidate['kickoff_utc'])) {
                continue;
            }
            if (! $this->normalizer->teamsMatch($homeKey, (string) ($candidate['home_key'] ?? ''))
                || ! $this->normalizer->teamsMatch($awayKey, (string) ($candidate['away_key'] ?? ''))) {
                continue;
            }

            $delta = abs($match->match_date_utc->timestamp - Carbon::parse($candidate['kickoff_utc'])->timestamp);
            if ($delta > 6 * 3600) {
                continue;
            }
            if ($bestDelta === null || $delta < $bestDelta) {
                $best = $candidate;
                $bestDelta = $delta;
            }
        }

        return $best;
    }
}
