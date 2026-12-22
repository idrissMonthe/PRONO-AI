<?php

namespace Tests\Feature;

use App\Models\Bookmaker;
use App\Models\FootballMatch;
use App\Models\League;
use App\Models\Market;
use App\Models\ModelVersion;
use App\Models\OddsSnapshot;
use App\Models\Prediction;
use App\Models\PredictionRegeneration;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\PredictionClient;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PredictionStabilityTest extends TestCase
{
    use RefreshDatabase;

    private function createMatch(): FootballMatch
    {
        $model = ModelVersion::firstOrCreate(
            ['version_name' => 'M3_MARKET_SPECIALISTS_v6'],
            ['family' => 'hybrid', 'algorithm' => 'test', 'status' => 'champion']
        );
        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'Arsenal FC', 'short_name' => 'Arsenal', 'country' => 'England']);
        $away = Team::create(['name' => 'Chelsea FC', 'short_name' => 'Chelsea', 'country' => 'England']);

        return FootballMatch::create([
            'external_id' => 'stability-1',
            'data_source' => 'football-data.org',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => now()->utc()->addHours(10),
            'status' => 'SCHEDULED',
        ]);
    }

    private function predictPayload(FootballMatch $match): array
    {
        return [
            'match_id' => (string) $match->id,
            'status' => 'ok',
            'availability_status' => 'PYTHON_READY',
            'data_quality' => 90.0,
            'available_markets' => ['1N2', 'totals', 'btts'],
            'missing_data' => [],
            'uncertainty' => 'low',
            'model' => [
                'version' => 'M3_MARKET_SPECIALISTS_v6',
                'family' => 'pure',
                'calibration_version' => 'calib_v8_shrunk_team_lambdas',
            ],
            'computed_at' => now()->utc()->toIso8601String(),
            'data_snapshot_hash' => str_repeat('a', 64),
            'expected_goals' => ['home' => 1.62, 'away' => 1.05, 'total' => 2.67],
            'probabilities' => [
                'home' => ['p' => 0.52, 'ci80' => [0.45, 0.59], 'ci95' => [0.40, 0.64]],
                'draw' => ['p' => 0.26, 'ci80' => [0.20, 0.32], 'ci95' => [0.18, 0.34]],
                'away' => ['p' => 0.22, 'ci80' => [0.16, 0.28], 'ci95' => [0.14, 0.30]],
            ],
            'markets' => [
                '1N2' => ['home' => 0.52, 'draw' => 0.26, 'away' => 0.22],
                'double_chance' => ['1X' => 0.78, 'X2' => 0.48, '12' => 0.74],
                'totals' => ['over_2_5' => 0.51, 'under_2_5' => 0.49],
                'btts' => ['yes' => 0.54, 'no' => 0.46],
            ],
            'top_scores' => [['score' => '1-0', 'p' => 0.12]],
            'matrix' => ['max_goals' => 10, 'truncated_mass' => 0.0000001],
            'quality' => ['score' => 90.0, 'tier' => 'usable', 'confidence_tier' => 'high'],
            'confidence_tier' => 'high',
            'abstain' => false,
            'limited_data_mode' => false,
            'abstain_reason' => null,
            'warnings' => [],
            'duration_ms' => 12,
            'uncertainty_method' => 'unavailable',
            'uncertainty_replicates' => 0,
            'market_categories' => [],
            'market_predictions' => [],
        ];
    }

    private function fakePredictionService(FootballMatch $match): void
    {
        config()->set('services.ai_service.secret', 'test-secret');
        config()->set('services.ai_service.url', 'http://127.0.0.1:8001');
        Http::fake([
            '*127.0.0.1:8001/v1/predict*' => Http::response($this->predictPayload($match)),
        ]);
    }

    public function test_a_published_prediction_is_not_regenerated_by_the_next_run(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $match = $this->createMatch();
        $model = ModelVersion::firstOrFail();

        $published = Prediction::create([
            'match_id' => $match->id,
            'model_version_id' => $model->id,
            'content_hash' => str_repeat('a', 64),
            'home_lambda' => 1.5,
            'away_lambda' => 1.0,
            'prob_home' => 0.5,
            'prob_draw' => 0.3,
            'prob_away' => 0.2,
            'is_official' => true,
            'prediction_stage' => 'final',
            'prediction_origin' => 'PYTHON_ESTIMATE',
            'is_abstained' => false,
            'published_market' => '1N2',
            'published_selection' => 'home',
        ]);

        // Le modèle Python ne doit pas être appelé pour un pronostic publié.
        $this->mock(PredictionClient::class, function ($mock): void {
            $mock->shouldNotReceive('predict');
        });

        $this->artisan('oracle:generate-predictions')
            ->expectsOutputToContain('pronostic(s) publié(s) conservé(s)')
            ->assertSuccessful();

        $this->assertSame(1, Prediction::count());
        $this->assertSame($published->id, Prediction::firstOrFail()->id);
        $this->assertSame('home', Prediction::firstOrFail()->published_selection);
        // Publication antérieure à la trace : la référence est enregistrée
        // sans régénérer le pronostic.
        $this->assertDatabaseHas('prediction_regenerations', [
            'match_id' => $match->id,
            'previous_prediction_id' => $published->id,
            'new_prediction_id' => $published->id,
            'reason' => PredictionRegeneration::REASON_BASELINE,
        ]);
    }

    public function test_unchanged_data_keeps_a_published_prediction_even_after_time_passes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $match = $this->createMatch();
        $this->fakePredictionService($match);

        $this->artisan('oracle:generate-predictions')->assertSuccessful();
        Http::assertSentCount(1);

        $published = Prediction::where('match_id', $match->id)->where('is_official', true)->firstOrFail();
        $this->assertFalse((bool) $published->is_abstained);

        // Plusieurs heures passent : la fraîcheur change, pas les données.
        $this->travel(3)->hours();
        $this->artisan('oracle:generate-predictions')
            ->expectsOutputToContain('pronostic(s) publié(s) conservé(s)')
            ->assertSuccessful();
        Http::assertSentCount(1);

        // La référence est enregistrée au premier passage, sans régénérer.
        $this->assertSame(1, PredictionRegeneration::where('match_id', $match->id)->count());
        $this->assertSame(
            PredictionRegeneration::REASON_BASELINE,
            PredictionRegeneration::where('match_id', $match->id)->firstOrFail()->reason
        );

        // Un second passage sans changement ne rappelle pas le modèle.
        $this->travel(1)->hour();
        $this->artisan('oracle:generate-predictions')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame(1, PredictionRegeneration::where('match_id', $match->id)->count());
        $this->assertSame(1, Prediction::where('match_id', $match->id)->where('is_official', true)->count());
    }

    public function test_changed_data_regenerates_the_prediction_and_keeps_a_trace(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $match = $this->createMatch();
        $this->fakePredictionService($match);

        $this->artisan('oracle:generate-predictions')->assertSuccessful();
        $this->artisan('oracle:generate-predictions')->assertSuccessful();
        Http::assertSentCount(1);

        $before = Prediction::where('match_id', $match->id)->where('is_official', true)->firstOrFail();
        $market = Market::create(['code' => '1N2', 'name' => 'Résultat 1N2', 'category' => 'main']);
        $bookmaker = Bookmaker::create(['name' => 'Pinnacle', 'code' => 'pinnacle']);
        foreach (['HOME' => 1.30, 'DRAW' => 5.50, 'AWAY' => 9.00] as $selection => $odds) {
            OddsSnapshot::create([
                'match_id' => $match->id,
                'bookmaker_id' => $bookmaker->id,
                'market_id' => $market->id,
                'selection' => $selection,
                'decimal_odds' => $odds,
                'snapshot_time_utc' => now()->utc()->addMinute(),
                'source' => 'the-odds-api',
            ]);
        }

        $this->artisan('oracle:generate-predictions')->assertSuccessful();
        Http::assertSentCount(2);

        $after = Prediction::where('match_id', $match->id)->where('is_official', true)->firstOrFail();
        $this->assertNotSame($before->id, $after->id);

        $trace = PredictionRegeneration::where('match_id', $match->id)
            ->where('reason', PredictionRegeneration::REASON_DATA_CHANGED)
            ->firstOrFail();
        $this->assertSame($before->id, (int) $trace->previous_prediction_id);
        $this->assertSame($after->id, (int) $trace->new_prediction_id);
        $this->assertNotSame($trace->previous_fingerprint, $trace->fingerprint);
        $this->assertContains('market_probabilities', $trace->changed_fields);
        $this->assertContains('odds_context', $trace->changed_fields);
    }
}
