<?php

namespace App\Services\FootballData;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\ScoreSourceStatus;
use Carbon\Carbon;

/**
 * Suivi par compétition de la source des derniers scores et du repli ESPN.
 */
class ScoreSourceStatusService
{
    public const SOURCE_FOOTBALL_DATA = 'football-data.org';
    public const SOURCE_ESPN = 'ESPN';

    /**
     * Sources dont les matchs portent un score vérifié. Les plateformes de
     * cotes et les saisies sans provenance ne sont pas considérées comme une
     * source de score connue.
     *
     * @var array<string, string>
     */
    private const KNOWN_SCORE_SOURCES = [
        'football-data.org' => self::SOURCE_FOOTBALL_DATA,
        'football-data-uk' => 'football-data-uk',
        'openfootball-world' => 'openfootball-world',
        'openligadb' => 'openligadb',
        'thesportsdb' => 'thesportsdb',
        'api-football' => 'api-football',
        'espn' => self::SOURCE_ESPN,
        'statsbomb' => 'statsbomb',
        '11footy' => '11footy',
    ];

    /**
     * Enregistre qu'une source vient de fournir le score de N rencontres
     * d'une compétition.
     */
    public function recordScores(string $leagueCode, string $source, int $count = 1, ?string $leagueName = null): void
    {
        $leagueCode = strtoupper(trim($leagueCode));
        if ($leagueCode === '' || $count <= 0) {
            return;
        }

        $status = ScoreSourceStatus::firstOrNew(['league_code' => $leagueCode]);
        if ($leagueName !== null && $leagueName !== '') {
            $status->league_name = $leagueName;
        }
        $status->last_score_source = $source;
        $status->last_score_at_utc = now()->utc();
        $status->last_score_count = $count;
        if ($source === self::SOURCE_ESPN) {
            $status->espn_fallback_active = true;
        }
        $status->save();
    }

    /**
     * Reprise initiale : renseigne la source connue du dernier score pour les
     * compétitions qui ont déjà des matchs terminés. Une source déjà
     * enregistrée n'est jamais remplacée et une source inconnue reste vide.
     *
     * @return int nombre de compétitions renseignées
     */
    public function backfillFromFinishedMatches(): int
    {
        $primaryCodes = array_map('strval', (array) config('services.football_data.competitions', []));
        $espnCodes = array_map('strval', array_keys((array) config('services.espn_live.leagues', [])));
        $espnEnabled = (bool) config('services.espn_live.enabled', true);
        $codes = array_values(array_unique(array_filter(array_map(
            fn ($code): string => strtoupper(trim((string) $code)),
            array_merge($primaryCodes, $espnCodes, ScoreSourceStatus::query()->pluck('league_code')->all())
        ), fn (string $code): bool => $code !== '')));
        $statuses = ScoreSourceStatus::query()->get()->keyBy('league_code');
        $filled = 0;

        foreach ($codes as $code) {
            $status = $statuses->get($code);
            if ($status && trim((string) $status->last_score_source) !== '') {
                continue;
            }

            $league = League::query()->where('code', $code)->first();
            if (! $league) {
                continue;
            }

            $match = FootballMatch::query()
                ->where('league_id', $league->id)
                ->whereIn('status', ['FINISHED', 'AWARDED'])
                ->whereNotNull('home_score')
                ->whereNotNull('away_score')
                ->whereIn('data_source', array_keys(self::KNOWN_SCORE_SOURCES))
                ->orderByDesc('match_date_utc')
                ->orderByDesc('id')
                ->first();
            if (! $match) {
                continue;
            }

            $source = self::KNOWN_SCORE_SOURCES[strtolower(trim((string) $match->data_source))] ?? null;
            if ($source === null) {
                continue;
            }

            $matchAt = Carbon::parse((string) $match->getRawOriginal('match_date_utc'), 'UTC')->utc();
            $count = FootballMatch::query()
                ->where('league_id', $league->id)
                ->where('status', $match->status)
                ->where('data_source', $match->data_source)
                ->whereNotNull('home_score')
                ->whereNotNull('away_score')
                ->whereBetween('match_date_utc', [
                    $matchAt->copy()->startOfDay(),
                    $matchAt->copy()->endOfDay(),
                ])
                ->count();

            if (! $status) {
                $status = new ScoreSourceStatus(['league_code' => $code]);
                $espnConfigured = $espnEnabled && in_array($code, $espnCodes, true);
                $primaryKnown = in_array($code, $primaryCodes, true);
                $fallbackActive = $espnConfigured && ! $primaryKnown;
                $status->primary_source = null;
                $status->espn_fallback_active = $fallbackActive;
                $status->fallback_reason = $fallbackActive ? 'hors football-data.org' : null;
            }
            if (! $status->league_name) {
                $status->league_name = $league->name;
            }
            $status->last_score_source = $source;
            $status->last_score_at_utc = $matchAt;
            $status->last_score_count = max(1, $count);
            $status->save();
            $statuses->put($code, $status);
            $filled++;
        }

        return $filled;
    }

    /**
     * Enregistre l'issue du dernier passage de football-data.org et l'état du
     * repli ESPN pour chaque compétition suivie.
     *
     * @param  array<int, string>  $covered  compétitions réellement couvertes par l'abonnement
     * @param  array<int, string>  $primaryConfigured  compétitions demandées à football-data.org
     * @param  array<int, string>  $espnMapped  compétitions mappées dans services.espn_live.leagues
     */
    public function markRun(
        bool $primaryOk,
        array $covered,
        array $primaryConfigured,
        array $espnMapped,
        ?string $error = null
    ): void {
        $primaryConfigured = array_values(array_unique(array_map('strval', $primaryConfigured)));
        $espnMapped = array_values(array_unique(array_map('strval', $espnMapped)));
        $covered = array_values(array_unique(array_map('strval', $covered)));
        $codes = array_values(array_unique(array_merge(
            $primaryConfigured,
            $espnMapped,
            ScoreSourceStatus::query()->pluck('league_code')->all()
        )));
        $names = League::query()->whereIn('code', $codes)->pluck('name', 'code');
        $espnEnabled = (bool) config('services.espn_live.enabled', true);

        foreach ($codes as $code) {
            $code = strtoupper(trim((string) $code));
            if ($code === '') {
                continue;
            }

            $status = ScoreSourceStatus::firstOrNew(['league_code' => $code]);
            if (! $status->league_name) {
                $status->league_name = $names[$code] ?? null;
            }

            $primaryCovers = $primaryOk && in_array($code, $covered, true);
            $primaryKnown = in_array($code, $primaryConfigured, true);
            $status->primary_source = $primaryCovers ? self::SOURCE_FOOTBALL_DATA : null;

            $espnConfigured = $espnEnabled && in_array($code, $espnMapped, true);
            $fallbackActive = $espnConfigured && ! $primaryCovers;
            $status->espn_fallback_active = $fallbackActive;
            $status->fallback_reason = $fallbackActive
                ? (! $primaryOk
                    ? 'football-data.org indisponible'
                    : ($primaryKnown ? 'compétition hors abonnement' : 'hors football-data.org'))
                : null;
            $status->checked_at_utc = now()->utc();
            $status->save();
        }
    }

    /**
     * État lisible par le Centre de diagnostic, trié par code de compétition.
     *
     * @return array<int, array<string, mixed>>
     */
    public function diagnostics(): array
    {
        $espnEnabled = (bool) config('services.espn_live.enabled', true);
        $espnCodes = array_map('strval', array_keys((array) config('services.espn_live.leagues', [])));
        $primaryCodes = array_map('strval', (array) config('services.football_data.competitions', []));
        $rows = ScoreSourceStatus::query()->get()->keyBy('league_code');
        $codes = array_values(array_unique(array_merge($primaryCodes, $espnCodes, $rows->keys()->all())));
        $names = League::query()->whereIn('code', $codes)->pluck('name', 'code');
        $finishedCodes = FootballMatch::query()
            ->join('leagues', 'leagues.id', '=', 'matches.league_id')
            ->whereIn('leagues.code', $codes)
            ->whereIn('matches.status', ['FINISHED', 'AWARDED'])
            ->whereNotNull('matches.home_score')
            ->whereNotNull('matches.away_score')
            ->distinct()
            ->pluck('leagues.code')
            ->map(fn ($code): string => strtoupper(trim((string) $code)))
            ->all();

        $result = [];
        foreach ($codes as $code) {
            $code = strtoupper(trim((string) $code));
            if ($code === '') {
                continue;
            }

            $row = $rows[$code] ?? null;
            $primaryKnown = in_array($code, $primaryCodes, true);
            $espnConfigured = $espnEnabled && in_array($code, $espnCodes, true);
            $fallbackActive = $row
                ? (bool) $row->espn_fallback_active
                : ($espnConfigured && ! $primaryKnown);
            $reason = $row?->fallback_reason;

            if ($row?->primary_source) {
                $primaryLabel = $row->primary_source;
            } elseif ($primaryKnown && $reason === 'compétition hors abonnement') {
                $primaryLabel = self::SOURCE_FOOTBALL_DATA.' (hors abonnement)';
            } elseif ($primaryKnown) {
                $primaryLabel = self::SOURCE_FOOTBALL_DATA.' (en attente de passage)';
            } else {
                $primaryLabel = 'non configurée';
            }

            if ($fallbackActive) {
                $fallbackLabel = 'Actif'.($reason ? ' — '.$reason : '');
            } elseif ($espnConfigured) {
                $fallbackLabel = 'Inactif — source principale utilisée';
            } else {
                $fallbackLabel = 'Non configuré';
            }

            $result[] = [
                'code' => $code,
                'name' => (string) ($row?->league_name ?? $names[$code] ?? $code),
                'primary_label' => $primaryLabel,
                'last_source' => $row?->last_score_source,
                'last_at' => $row?->last_score_at_utc,
                'last_count' => (int) ($row?->last_score_count ?? 0),
                'has_finished_matches' => in_array($code, $finishedCodes, true),
                'espn_configured' => $espnConfigured,
                'fallback_active' => $fallbackActive,
                'fallback_reason' => $reason,
                'fallback_label' => $fallbackLabel,
                'checked_at' => $row?->checked_at_utc,
            ];
        }

        usort($result, fn (array $left, array $right): int => strcmp($left['code'], $right['code']));

        return $result;
    }
}
