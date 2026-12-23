<?php

namespace Tests\Feature;

use App\Models\Bookmaker;
use App\Models\FeatureSnapshot;
use App\Models\FootballMatch;
use App\Models\ForecastRun;
use App\Models\League;
use App\Models\Market;
use App\Models\ModelVersion;
use App\Models\OddsSnapshot;
use App\Models\Prediction;
use App\Models\PredictionSnapshot;
use App\Models\Season;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportClvCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_clv_against_closing_line_and_rejects_missing_closing(): void
    {
        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England']);
        $season = Season::create([
            'league_id' => $league->id,
            'name' => '2026-2027',
            'year_start' => 2026,
            'year_end' => 2027,
            'is_current' => true,
        ]);
        $home = Team::create(['name' => 'Arsenal', 'short_name' => 'ARS']);
        $away = Team::create(['name' => 'Chelsea', 'short_name' => 'CHE']);
        $otherHome = Team::create(['name' => 'Liverpool', 'short_name' => 'LIV']);
        $otherAway = Team::create(['name' => 'Everton', 'short_name' => 'EVE']);
        $model = ModelVersion::firstOrCreate(
            ['version_name' => 'test-dc'],
            ['family' => 'pure', 'algorithm' => 'Dixon-Coles', 'status' => 'candidate']
        );
        $bookmaker = Bookmaker::create(['name' => 'Pinnacle', 'code' => 'pinnacle', 'type' => 'low_margin']);
        $market = Market::create(['code' => '1N2', 'name' => '1N2', 'category' => 'result']);

        $withClosing = $this->finishedMatch($league, $season, $home, $away, '2026-12-20 15:00:00', 2, 1);
        $this->frozenPublication($withClosing, $model, [
            'home' => 0.5, 'draw' => 0.3, 'away' => 0.2,
        ], 'home', 2.0, '2026-12-20 12:00:00');

        foreach (['HOME' => 2.5, 'DRAW' => 3.2, 'AWAY' => 3.0] as $selection => $price) {
            OddsSnapshot::create([
                'match_id' => $withClosing->id,
                'bookmaker_id' => $bookmaker->id,
                'market_id' => $market->id,
                'selection' => $selection,
                'decimal_odds' => $price,
                'snapshot_time_utc' => '2026-12-20 14:50:00',
                'is_closing' => true,
                'source' => 'test',
            ]);
        }

        // Second match : pronostic figé mais aucune ligne de clôture.
        $withoutClosing = $this->finishedMatch($league, $season, $otherHome, $otherAway, '2026-12-20 17:30:00', 1, 1);
        $this->frozenPublication($withoutClosing, $model, [
            'home' => 0.45, 'draw' => 0.3, 'away' => 0.25,
        ], 'draw', 3.4, '2026-12-20 14:00:00');

        $path = storage_path('app/testing/clv-report.json');

        $this->artisan('oracle:report-clv', [
            '--from' => '2026-12-12',
            '--output' => 'testing/clv-report.json',
        ])->assertExitCode(0)->expectsOutputToContain('Matchs');

        $payload = json_decode((string) file_get_contents($path), true);

        $this->assertSame(1, $payload['total']['matches']);
        $this->assertSame(1, $payload['rejected']['missing_closing_line']);
        $this->assertSame(0, $payload['rejected']['missing_frozen_probabilities']);
        $this->assertSame(1, $payload['total']['clv_count']);
        $this->assertSame(1, $payload['total']['published_1n2']);
        $this->assertEqualsWithDelta(0.693147, $payload['total']['model_log_loss'], 0.0001);
        $this->assertEqualsWithDelta(0.961411, $payload['total']['closing_log_loss'], 0.001);
        $this->assertEqualsWithDelta(0.117529, $payload['total']['mean_edge_home'], 0.0005);
        $this->assertEqualsWithDelta(-0.118732, $payload['total']['mean_edge_away'], 0.0005);
        $this->assertEqualsWithDelta(0.117529, $payload['total']['published_edge'], 0.0005);
        // ln(2.0 × 0.382471) = -0.268031
        $this->assertEqualsWithDelta(-0.268031, $payload['total']['mean_clv'], 0.0005);
        // ln(2.0 / 2.5) = -0.223144
        $this->assertEqualsWithDelta(-0.223144, $payload['total']['mean_clv_raw'], 0.0005);
        // 1/2.5 + 1/3.2 + 1/3.0 − 1 = 0.045833
        $this->assertEqualsWithDelta(0.045833, $payload['total']['mean_margin'], 0.0005);
        $this->assertEqualsWithDelta(0.0, $payload['total']['positive_clv_share'], 1e-9);
        $this->assertEqualsWithDelta(0.0, $payload['total']['positive_clv_raw_share'], 1e-9);
    }

    private function finishedMatch(
        League $league,
        Season $season,
        Team $home,
        Team $away,
        string $kickoff,
        int $homeScore,
        int $awayScore
    ): FootballMatch {
        return FootballMatch::create([
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $kickoff,
            'status' => 'FINISHED',
            'home_score' => $homeScore,
            'away_score' => $awayScore,
        ]);
    }

    /** @param array{home: float, draw: float, away: float} $modelProbabilities */
    private function frozenPublication(
        FootballMatch $match,
        ModelVersion $model,
        array $modelProbabilities,
        string $selection,
        float $oddsAtPublication,
        string $publishedAt
    ): void {
        $prediction = Prediction::create([
            'match_id' => $match->id,
            'model_version_id' => $model->id,
            'content_hash' => hash('sha256', uniqid('', true)),
            'home_lambda' => 1.5,
            'away_lambda' => 1.1,
            'prob_home' => $modelProbabilities['home'],
            'prob_draw' => $modelProbabilities['draw'],
            'prob_away' => $modelProbabilities['away'],
            'is_official' => true,
            'published_market' => '1N2',
            'published_selection' => $selection,
            'published_probability' => $modelProbabilities[$selection],
            'confidence_tier' => 'medium',
            'quality_tier' => 'usable',
            'source_model' => 'dixon_coles',
        ]);

        FeatureSnapshot::create([
            'prediction_id' => $prediction->id,
            'as_of' => $publishedAt,
            'variables' => ['model_probabilities' => $modelProbabilities],
            'snapshot_hash' => hash('sha256', 'features-'.$match->id),
            'missing_indicators' => [],
        ]);

        $run = ForecastRun::create([
            'match_id' => $match->id,
            'match_date_utc' => $match->match_date_utc,
            'competition_code' => 'PL',
            'generated_at_utc' => $publishedAt,
            'payload_hash' => hash('sha256', 'run-'.$match->id),
        ]);

        PredictionSnapshot::create([
            'forecast_run_id' => $run->id,
            'prediction_id' => $prediction->id,
            'match_id' => $match->id,
            'market_key' => '1N2',
            'selection' => $selection,
            'category' => 'published',
            'probability' => $modelProbabilities[$selection],
            'odds_at_publication' => $oddsAtPublication,
            'odds_provider' => 'test',
            'published_at_utc' => $publishedAt,
            'content_hash' => hash('sha256', 'snapshot-'.$match->id),
        ]);
    }
}
