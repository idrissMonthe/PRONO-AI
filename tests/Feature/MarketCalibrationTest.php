<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\ModelVersion;
use App\Models\Prediction;
use App\Models\PredictionEvaluation;
use App\Services\Prediction\MarketCalibrationService;
use App\Services\Prediction\PredictionClient;
use App\Services\Prediction\PredictionRevisionService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SampleMatchesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketCalibrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SampleMatchesSeeder::class);
        config()->set('services.ai_service.secret', 'test-secret');
        config()->set('services.ai_service.url', 'http://ai-service.test');
    }

    public function test_a_market_under_its_announced_rate_is_corrected_without_being_removed(): void
    {
        // 20 réussites sur 35 (57 %), annoncées à 80 % : 23 points d'écart.
        $this->settledPicks('total_goals', 20, 15, 0.80);

        $calibration = app(MarketCalibrationService::class);

        $this->assertSame(35, $calibration->stats()['total_goals']['n']);
        // Facteur : 1 + 0,5 × (0,571 / 0,80 − 1) = 0,857 (force plafonnée).
        $this->assertTrue($calibration->shouldAdapt('total_goals'));
        $this->assertEqualsWithDelta(0.8571, $calibration->factor('total_goals'), 0.001);
        $this->assertEqualsWithDelta(0.686, $calibration->adaptProbability('total_goals', 0.80), 0.001);
        $this->assertArrayHasKey('total_goals', $calibration->adjustments());
    }

    public function test_a_small_sample_keeps_the_probability_unchanged(): void
    {
        $this->settledPicks('btts', 2, 7, 0.85);

        $calibration = app(MarketCalibrationService::class);

        $this->assertSame(1.0, $calibration->factor('btts'));
        $this->assertSame(0.85, $calibration->adaptProbability('btts', 0.85));
        // 9 pronostics : sous le seuil d'envoi au moteur, qui garde 0,5.
        $this->assertArrayNotHasKey('btts', $calibration->calibrationForPayload());
    }

    public function test_an_underperforming_market_still_produces_a_candidate(): void
    {
        $this->settledPicks('total_goals', 20, 15, 0.80);

        $candidates = (new PredictionRevisionService())->candidatesFromResult([
            'markets' => [],
            'market_predictions' => [[
                'match_id' => '1',
                'market_id' => 'total_goals',
                'selection' => 'over_2_5',
                'selection_label' => 'Plus de 2,5 buts',
                'probability' => 0.80,
                'line' => 2.5,
                'coverage' => 'full',
                'reliability' => 0.7,
                'market_status' => 'supported',
                'family' => 'goals',
            ]],
        ]);

        $candidate = collect($candidates)->firstWhere('market', 'total_goals');

        // Le marché reste disponible : seule sa probabilité suit la mesure.
        $this->assertNotNull($candidate);
        $this->assertEqualsWithDelta(0.686, (float) $candidate['probability'], 0.001);
    }

    public function test_a_market_without_enough_corrected_history_is_not_changed(): void
    {
        // 18 pronostics : seuls 3 sont mesurés en chronologique. Trop peu pour
        // décider, donc le facteur mesuré existe mais n'est pas appliqué.
        $this->settledPicks('total_goals', 14, 4, 0.90);

        $calibration = app(MarketCalibrationService::class);

        $this->assertLessThan(1.0, (float) $calibration->stats()['total_goals']['factor']);
        $this->assertFalse($calibration->shouldAdapt('total_goals'));
        $this->assertSame(1.0, $calibration->factor('total_goals'));
        $this->assertSame(0.90, $calibration->adaptProbability('total_goals', 0.90));
    }

    public function test_the_measured_rate_is_sent_to_the_engine(): void
    {
        $this->settledPicks('total_goals', 25, 10, 0.80);

        Http::fake([
            'http://ai-service.test/v1/predict' => Http::response([
                'probabilities' => [
                    'home' => ['p' => 0.5],
                    'draw' => ['p' => 0.3],
                    'away' => ['p' => 0.2],
                ],
            ]),
        ]);

        app(PredictionClient::class)->predict([
            'match_id' => '1',
            'home_team' => 'A',
            'away_team' => 'B',
        ]);

        Http::assertSent(function ($request): bool {
            $sent = $request->data();
            // Le paquet part en objet JSON : la lecture peut rendre un stdClass.
            $calibration = (array) ($sent['market_calibration'] ?? []);

            return isset($calibration['total_goals'])
                && abs((float) $calibration['total_goals'] - 0.6154) < 0.001
                && ! isset($sent['one_n_two_calibration']);
        });
    }

    public function test_the_correction_beats_the_raw_probability_on_the_past_only(): void
    {
        $this->settledPicks('total_goals', 20, 15, 0.80);

        $loss = app(MarketCalibrationService::class)->walkForwardLogLoss();

        $this->assertGreaterThan(0, $loss['adapted']['n']);
        $this->assertNotNull($loss['raw_on_adapted']['log_loss']);
        $this->assertLessThan(
            $loss['raw_on_adapted']['log_loss'],
            $loss['adapted']['log_loss'],
            'La correction mesurée doit battre la probabilité brute sur les mêmes pronostics.',
        );
    }

    public function test_the_command_reports_the_measure(): void
    {
        $this->settledPicks('total_goals', 20, 15, 0.80);

        $this->artisan('oracle:market-calibration')
            ->expectsOutputToContain('Aucun pronostic retiré')
            ->assertSuccessful();
    }

    /**
     * Crée des pronostics publiés et leurs évaluations réglées.
     */
    private function settledPicks(string $market, int $won, int $lost, float $probability): void
    {
        $matchId = (int) FootballMatch::query()->value('id');
        $model = ModelVersion::create([
            'version_name' => 'test_model',
            'family' => 'hybrid',
            'algorithm' => 'Dixon-Coles',
            'status' => 'champion',
        ]);

        $winsSoFar = 0;
        $total = $won + $lost;
        for ($index = 0; $index < $total; $index++) {
            // Réussites réparties dans le temps : un marché réel ne gagne pas
            // 20 fois puis ne perd jamais.
            $isWon = (int) floor(($index + 1) * $won / $total) > $winsSoFar;
            if ($isWon) {
                $winsSoFar++;
            }

            $prediction = Prediction::create([
                'match_id' => $matchId,
                'model_version_id' => $model->id,
                'is_official' => true,
                'prediction_stage' => 'FINAL',
                'content_hash' => hash('sha256', 'calibration-'.$index),
                'home_lambda' => 1.4,
                'away_lambda' => 1.1,
                'prob_home' => 0.45,
                'prob_draw' => 0.27,
                'prob_away' => 0.28,
                'published_market' => $market,
                'published_selection' => 'over',
                'published_probability' => $probability,
            ]);

            PredictionEvaluation::create([
                'prediction_id' => $prediction->id,
                'match_id' => $matchId,
                'market_group' => 'FINAL',
                'market_key' => 'published',
                'predicted_label' => 'Plus de 2,5 buts',
                'predicted_probability' => $probability,
                'probability_bucket' => '0.70-0.85',
                'actual_label' => $isWon ? 'Plus de 2,5 buts' : 'Moins de 2,5 buts',
                'status' => $isWon ? 'WON' : 'LOST',
                'evaluated_at_utc' => now()->utc()->addSeconds($index),
            ]);
        }
    }
}
