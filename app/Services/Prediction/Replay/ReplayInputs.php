<?php

namespace App\Services\Prediction\Replay;

use App\Models\FootballMatch;
use App\Models\Market;
use App\Services\Odds\OddsService;
use App\Services\Prediction\MatchContextService;
use App\Services\Prediction\PlayerAvailabilityContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Construit la charge envoyée au moteur pendant un rejeu.
 *
 * Règle unique : rien de postérieur au coup d'envoi n'entre dans la charge.
 * Les cotes sont filtrées sur leur horodatage réel (le fichier de clôture
 * publié après le match ne sert donc jamais), l'historique et les comptages
 * sont bornés par la date de la rencontre, et les disponibilités sont filtrées
 * sur leur heure réelle de publication.
 */
class ReplayInputs
{
    public function __construct(
        private readonly MatchContextService $context,
        private readonly OddsService $odds,
        private readonly PlayerAvailabilityContext $availabilityContext,
    ) {
    }

    /**
     * @return array{payload: array<string, mixed>, odds_context: array<string, mixed>, quality: array<string, mixed>, traces: array<string, mixed>}
     */
    public function build(FootballMatch $match): array
    {
        $cutoff = $match->match_date_utc->copy();
        $snapshots = $this->asOfSnapshots($match, $cutoff);

        $marketId = Market::where('code', '1N2')->value('id');
        $latestOddsSet = $marketId
            ? $this->odds->latestComplete1N2Set($snapshots, (int) $marketId)
            : null;

        $marketProbabilities = null;
        if ($latestOddsSet) {
            $marketProbabilities = $this->odds->proportionalProbabilities(
                collect(['HOME', 'DRAW', 'AWAY'])
                    ->map(fn (string $selection): float => (float) $latestOddsSet[$selection]->decimal_odds)
                    ->all()
            );
        }

        $totalsMarketId = Market::where('code', 'totals')->value('id');
        $bttsMarketId = Market::where('code', 'btts')->value('id');
        $teamTotalsMarketId = Market::where('code', 'team_totals')->value('id');
        $doubleChanceMarketId = Market::where('code', 'double_chance')->value('id');

        $totalsOdds = $snapshots
            ->whereIn('selection', ['OVER', 'UNDER'])
            ->whereNotNull('line')
            ->when($totalsMarketId !== null, fn ($collection) => $collection->where('market_id', $totalsMarketId))
            ->groupBy(fn ($o) => (string) (float) $o->line)
            ->map(fn ($group) => [
                'over' => (float) ($group->firstWhere('selection', 'OVER')?->decimal_odds ?? null),
                'under' => (float) ($group->firstWhere('selection', 'UNDER')?->decimal_odds ?? null),
            ])->all();

        $bttsOdds = $snapshots
            ->whereIn('selection', ['YES', 'NO'])
            ->when($bttsMarketId !== null, fn ($collection) => $collection->where('market_id', $bttsMarketId))
            ->mapWithKeys(fn ($o) => [strtolower($o->selection) => (float) $o->decimal_odds])
            ->all();

        $teamTotalsOdds = $snapshots
            ->whereNotNull('line')
            ->when($teamTotalsMarketId !== null, fn ($collection) => $collection->where('market_id', $teamTotalsMarketId))
            ->mapWithKeys(fn ($o) => [strtolower((string) $o->selection).'@'.(float) $o->line => (float) $o->decimal_odds])
            ->all();

        $doubleChanceOdds = $snapshots
            ->whereIn('selection', ['1X', 'X2', '12'])
            ->when($doubleChanceMarketId !== null, fn ($collection) => $collection->where('market_id', $doubleChanceMarketId))
            ->mapWithKeys(fn ($o) => [(string) $o->selection => (float) $o->decimal_odds])
            ->all();

        $handicapOdds = $snapshots
            ->filter(fn ($odd) => ($odd->market?->code) === 'asian_handicap')
            ->map(fn ($odd) => [
                'selection' => (string) $odd->selection,
                'line' => (float) $odd->line,
                'odds' => (float) $odd->decimal_odds,
            ])->values()->all();

        $oddsContext = [
            'match_id' => (string) $match->id,
            'home_team' => $match->homeTeam->name,
            'away_team' => $match->awayTeam->name,
            'handicap' => $handicapOdds,
            '1N2' => $latestOddsSet ? [
                'home' => (float) ($latestOddsSet['HOME']->decimal_odds ?? 0),
                'draw' => (float) ($latestOddsSet['DRAW']->decimal_odds ?? 0),
                'away' => (float) ($latestOddsSet['AWAY']->decimal_odds ?? 0),
            ] : null,
            'totals' => $totalsOdds,
            'btts' => $bttsOdds,
            'team_totals' => $teamTotalsOdds,
            'double_chance' => $doubleChanceOdds,
        ];

        $quality = $this->qualityAsOf($match, $snapshots, $marketId);
        $counts = $this->context->counts($match);
        $players = $this->context->players($match);
        $absencePenalty = $this->availabilityContext->penalties($match, $cutoff);

        $payload = [
            'match_id' => (string) $match->id,
            'home_team' => $match->homeTeam->name,
            'away_team' => $match->awayTeam->name,
            'is_neutral_ground' => (bool) $match->is_neutral_ground,
            'quality_score' => (float) $quality['score'],
            'market_probabilities' => $marketProbabilities,
            // N'utilise que les signalements réellement connus avant le coup
            // d'envoi; les absences publiées après le match sont ignorées.
            'absence_penalty_home' => $absencePenalty['home'],
            'absence_penalty_away' => $absencePenalty['away'],
            'rest_days_home' => $this->context->restDays($match, (int) $match->home_team_id),
            'rest_days_away' => $this->context->restDays($match, (int) $match->away_team_id),
            'is_international' => $this->context->isInternational($match),
            'competition_goals_per_match' => $this->context->leagueGoalBaseline($match),
            'competition' => $match->league?->code,
            'period_share' => $this->context->periodShare($match),
            // Un tableau PHP vide se sérialise en `[]`, refusé par Pydantic
            // pour un champ dictionnaire : objet vide obligatoire.
            'counts' => (object) $counts,
            'players' => $players,
        ];

        return [
            'payload' => $payload,
            'odds_context' => $oddsContext,
            'quality' => $quality,
            'traces' => [
                'cutoff_utc' => $cutoff->toIso8601String(),
                'odds_snapshots_as_of' => $snapshots->count(),
                'latest_odds_utc' => $snapshots->max(fn ($odd) => $odd->snapshot_time_utc?->toIso8601String()),
                'market_probabilities_as_of' => $marketProbabilities,
                'counts_families' => array_keys($counts),
                'players_as_of' => count($players),
                'recent_form_as_of' => $this->context->recentForm($match),
            ],
        ];
    }

    /**
     * Cotes réellement publiées avant le coup d'envoi, la plus récente en tête.
     */
    private function asOfSnapshots(FootballMatch $match, CarbonInterface $cutoff): Collection
    {
        return $match->oddsSnapshots
            ->filter(fn ($odd) => $odd->snapshot_time_utc !== null && $odd->snapshot_time_utc->lt($cutoff))
            ->sortByDesc(fn ($odd) => $odd->snapshot_time_utc->timestamp)
            ->values();
    }

    /**
     * Score de qualité calculé avec les mêmes poids que la génération
     * officielle, mais à partir des seules données disponibles avant le coup
     * d'envoi. La fraîcheur de synchronisation n'est pas historisée : elle
     * n'apporte aucun point au lieu d'être devinée.
     *
     * @return array{score: float, tier: string, breakdown: array<string, int>, missing: array<int, string>}
     */
    private function qualityAsOf(FootballMatch $match, Collection $snapshots, ?int $marketId): array
    {
        $score = 0;
        $missing = [];

        if ($match->home_team_id && $match->away_team_id) {
            $score += 12;
        } else {
            $missing[] = 'teams_unidentified';
        }

        if ($match->match_date_utc) {
            $score += 8;
        } else {
            $missing[] = 'date_missing';
        }

        if ($match->league_id) {
            $score += 5;
        } else {
            $missing[] = 'league_missing';
        }

        if ($match->external_id && in_array($match->data_source, ['football-data.org', 'api-football'], true)) {
            $score += 10;
        } elseif (in_array($match->data_source, ['football-data.org', 'the-odds-api', 'football-data-uk', 'thesportsdb', 'espn'], true)) {
            $score += 6;
        } else {
            $missing[] = 'source_unverified';
        }

        $score += 3;

        // La synchronisation n'existe qu'après coup : zéro point, signalé.
        $missing[] = 'fixture_freshness_not_historised';

        $oddsAsOf = $marketId
            ? $snapshots
                ->where('market_id', $marketId)
                ->whereIn('selection', ['HOME', 'DRAW', 'AWAY'])
                ->where('decimal_odds', '>', 1)
            : collect();

        $latestBySelection = $oddsAsOf
            ->sortByDesc(fn ($odd) => $odd->snapshot_time_utc->timestamp)
            ->groupBy('selection')
            ->map(fn ($rows) => $rows->first());

        if ($latestBySelection->count() === 3) {
            $score += 15;

            $oldestOdds = $latestBySelection->min(fn ($odd) => $odd->snapshot_time_utc->timestamp);
            $oddsAgeHours = max(0, $match->match_date_utc->timestamp - (int) $oldestOdds) / 3600;
            $score += $oddsAgeHours <= 2 ? 8 : ($oddsAgeHours <= 12 ? 5 : ($oddsAgeHours <= 48 ? 2 : 0));
            if ($oddsAgeHours > 48) {
                $missing[] = 'market_odds_stale_at_kickoff';
            }

            $inverseSum = $latestBySelection->sum(fn ($odd) => 1 / max(1.01, (float) $odd->decimal_odds));
            if ($inverseSum >= 1.01 && $inverseSum <= 1.25) {
                $score += 4;
            } else {
                $missing[] = 'market_odds_incoherent';
            }

            if ($latestBySelection->contains(fn ($odd) => $odd->source === 'the-odds-api')) {
                $score += 3;
            }
        } else {
            $missing[] = 'market_odds_incomplete_at_kickoff';
        }

        $homeHistory = FootballMatch::where('status', 'FINISHED')
            ->where('match_date_utc', '<', $match->match_date_utc)
            ->where(fn ($query) => $query->where('home_team_id', $match->home_team_id)->orWhere('away_team_id', $match->home_team_id))
            ->count();
        $awayHistory = FootballMatch::where('status', 'FINISHED')
            ->where('match_date_utc', '<', $match->match_date_utc)
            ->where(fn ($query) => $query->where('home_team_id', $match->away_team_id)->orWhere('away_team_id', $match->away_team_id))
            ->count();
        $historyCoverage = min(1.0, min($homeHistory, $awayHistory) / 8);
        $score += (int) round(15 * $historyCoverage);
        if ($historyCoverage < 1.0) {
            $missing[] = 'team_history_limited';
        }

        $missing[] = 'availability_not_sourced';

        $score = max(0, min(100, (int) $score));
        $tier = $score >= 82 ? 'usable' : ($score >= 58 ? 'degraded' : 'insufficient');

        return [
            'score' => (float) $score,
            'tier' => $tier,
            'breakdown' => [
                'market_odds_as_of' => $marketId ? $oddsAsOf->count() : 0,
                'home_history' => $homeHistory,
                'away_history' => $awayHistory,
            ],
            'missing' => array_values(array_unique($missing)),
        ];
    }
}
