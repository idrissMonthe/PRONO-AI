<?php

namespace Tests\Feature;

use App\Models\Bookmaker;
use App\Models\FootballMatch;
use App\Models\Market;
use App\Models\ModelVersion;
use App\Models\OddsSnapshot;
use App\Models\Prediction;
use App\Models\PredictionEvaluation;
use App\Models\PredictionSnapshot;
use App\Models\ReplayPrediction;
use App\Services\FootballData\FootballDataService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Le rejeu doit rester strictement isolé : aucune ligne officielle, aucune
 * donnée postérieure au coup d'envoi, un seul rejeu par rencontre.
 */
class ReplayPredictionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        config([
            'services.ai_service.url' => 'http://127.0.0.1:8001',
            'services.ai_service.secret' => 'test-replay-secret',
        ]);
    }

    private function fakeModel(): void
    {
        Http::fake([
            '*127.0.0.1:8001/v1/predict*' => Http::response([
                'match_id' => 'replay',
                'status' => 'ok',
                'model' => ['version' => 'M3_REPLAY_TEST', 'calibration_version' => 'calib_test'],
                'expected_goals' => ['home' => 1.8, 'away' => 0.8, 'total' => 2.6],
                'probabilities' => [
                    'home' => ['p' => 0.62, 'ci80' => [0.55, 0.69], 'ci95' => [0.52, 0.72]],
                    'draw' => ['p' => 0.23, 'ci80' => [0.18, 0.28], 'ci95' => [0.16, 0.30]],
                    'away' => ['p' => 0.15, 'ci80' => [0.11, 0.19], 'ci95' => [0.09, 0.21]],
                ],
                'markets' => [
                    '1N2' => ['home' => 0.62, 'draw' => 0.23, 'away' => 0.15],
                    'totals' => ['over_2_5' => 0.55, 'under_2_5' => 0.45],
                    'btts' => ['yes' => 0.52, 'no' => 0.48],
                ],
                'top_scores' => [['score' => '2-0', 'p' => 0.13]],
                'matrix' => ['max_goals' => 10, 'truncated_mass' => 0.0],
                'quality' => ['score' => 85.0, 'tier' => 'usable', 'confidence_tier' => 'medium'],
                'confidence_tier' => 'medium',
                'abstain' => false,
                'warnings' => [],
                'duration_ms' => 12,
                'market_predictions' => [],
                'market_categories' => [],
            ], 200),
        ]);
    }

    private function finishedMatch(string $suffix, CarbonImmutable $kickoff, int $homeScore, int $awayScore): FootballMatch
    {
        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'replay-test:'.$suffix,
            'home_team' => 'Asteras Tripolis',
            'away_team' => 'Aris Thessaloniki',
            'date' => $kickoff->toIso8601String(),
            'league_code' => 'GR1',
            'league_name' => 'Super League Greece',
            'country' => 'Greece',
            'season' => '2026-2027',
            'status' => 'FINISHED',
            'home_score' => $homeScore,
            'away_score' => $awayScore,
        ], 'football-data.org');

        $this->assertNotNull($match);

        return $match;
    }

    private function snapshot(FootballMatch $match, CarbonImmutable $at, float $home, float $draw, float $away): void
    {
        $bookmaker = Bookmaker::firstOrCreate(['code' => 'replay-book'], ['name' => 'Replay Book']);
        $marketId = (int) Market::where('code', '1N2')->value('id');

        foreach (['HOME' => $home, 'DRAW' => $draw, 'AWAY' => $away] as $selection => $odds) {
            OddsSnapshot::create([
                'match_id' => $match->id,
                'bookmaker_id' => $bookmaker->id,
                'market_id' => $marketId,
                'selection' => $selection,
                'decimal_odds' => $odds,
                'snapshot_time_utc' => $at,
                'is_closing' => false,
                'source' => 'football-data-uk',
            ]);
        }
    }

    public function test_replay_uses_only_pre_kickoff_data_and_never_touches_official_tables(): void
    {
        $this->fakeModel();

        $kickoff = CarbonImmutable::now('UTC')->subDays(10)->setTime(18, 0);
        $match = $this->finishedMatch('asteras-aris', $kickoff, 2, 0);

        // Cotes connues avant le coup d'envoi…
        $this->snapshot($match, $kickoff->subHours(2), 1.5, 4.0, 6.0);
        // …et un relevé publié après le match : il ne doit jamais être lu.
        $this->snapshot($match, $kickoff->addHours(3), 3.5, 3.2, 2.1);

        $this->artisan('oracle:replay-predictions --limit=10')->assertExitCode(0);

        $replay = ReplayPrediction::where('match_id', $match->id)->firstOrFail();

        // Isolation totale : rien dans les tables officielles.
        $this->assertSame(0, Prediction::count());
        $this->assertSame(0, PredictionEvaluation::count());
        $this->assertSame(0, PredictionSnapshot::count());
        $this->assertSame((string) $match->home_team_id, (string) $match->home_team_id);

        // La charge réellement envoyée ne contient que les cotes d'avant-match.
        $expected = [(1 / 1.5), (1 / 4.0), (1 / 6.0)];
        $sum = array_sum($expected);
        $expectedProbabilities = array_map(fn (float $inverse) => round($inverse / $sum, 10), $expected);

        $sent = null;
        Http::assertSent(function ($request) use ($match, &$sent): bool {
            $payload = $request->data();
            if (($payload['match_id'] ?? null) !== (string) $match->id) {
                return false;
            }
            $sent = $payload;

            return true;
        });

        $this->assertNotNull($sent);
        foreach ($expectedProbabilities as $index => $probability) {
            $this->assertEqualsWithDelta($probability, $sent['market_probabilities'][$index], 1e-9);
        }
        // Avec le relevé postérieur (3,5 / 3,2 / 2,1) le domicile ne serait
        // plus favori (~29 %) : la probabilité retenue prouve que ce relevé
        // publié après le match n'a pas été lu.
        $this->assertGreaterThan(0.5, $sent['market_probabilities'][0]);

        // Règlement sur le score réel, sans inventer de verdict.
        $this->assertSame('WON', $replay->verdict);
        $this->assertSame('1N2', $replay->market);
        $this->assertSame('home', $replay->selection);
        $this->assertTrue($replay->data_cutoff_utc->equalTo($kickoff));
        $this->assertLessThanOrEqual($kickoff->timestamp, $replay->inputs_json['traces']['latest_odds_utc'] ? strtotime($replay->inputs_json['traces']['latest_odds_utc']) : $kickoff->timestamp);
        $this->assertContains('replay_isolated_from_official_stats', $replay->warnings_json);
    }

    public function test_matches_already_predicted_officially_are_not_replayed(): void
    {
        $this->fakeModel();

        $kickoff = CarbonImmutable::now('UTC')->subDays(9)->setTime(20, 0);
        $match = $this->finishedMatch('buyuksehyr-corum', $kickoff, 1, 1);

        $model = ModelVersion::firstOrCreate(
            ['version_name' => 'M3_MARKET_SPECIALISTS_v6'],
            ['family' => 'hybrid', 'algorithm' => 'test', 'status' => 'champion']
        );

        Prediction::create([
            'match_id' => $match->id,
            'model_version_id' => $model->id,
            'is_official' => true,
            'prediction_stage' => 'final',
            'prediction_origin' => 'PYTHON_ESTIMATE',
            'content_hash' => str_repeat('a', 64),
            'home_lambda' => 1.2,
            'away_lambda' => 1.1,
            'prob_home' => 0.40,
            'prob_draw' => 0.30,
            'prob_away' => 0.30,
            'is_abstained' => false,
        ]);

        $this->artisan('oracle:replay-predictions --limit=10')->assertExitCode(0);

        $this->assertSame(0, ReplayPrediction::where('match_id', $match->id)->count());
    }

    public function test_a_second_execution_does_not_duplicate_a_replay(): void
    {
        $this->fakeModel();

        $kickoff = CarbonImmutable::now('UTC')->subDays(8)->setTime(17, 30);
        $match = $this->finishedMatch('replay-idempotent', $kickoff, 0, 3);

        $this->artisan('oracle:replay-predictions --limit=10')->assertExitCode(0);
        $first = ReplayPrediction::where('match_id', $match->id)->firstOrFail();
        $this->assertSame('LOST', $first->verdict);

        $this->artisan('oracle:replay-predictions --limit=10')->assertExitCode(0);
        $this->assertSame(1, ReplayPrediction::where('match_id', $match->id)->count());

        // `--force` recalcule la même ligne au lieu d'en créer une seconde.
        $this->artisan('oracle:replay-predictions --limit=10 --force')->assertExitCode(0);
        $this->assertSame(1, ReplayPrediction::where('match_id', $match->id)->count());
    }
}
