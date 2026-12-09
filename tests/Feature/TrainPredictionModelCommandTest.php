<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\ModelVersion;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\PredictionClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class TrainPredictionModelCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_training_records_the_training_and_artifact_hashes(): void
    {
        $this->finishedMatches(6);

        $client = Mockery::mock(PredictionClient::class);
        $client->shouldReceive('train')->once()->andReturn([
            'trained' => true,
            'accepted' => true,
            'decision_reason' => 'initial_training_accepted',
            'match_count' => 6,
            'team_count' => 2,
            'training_hash' => str_repeat('a', 64),
            'artifact_hash' => str_repeat('b', 64),
            'models' => [
                'dixon_coles' => ['trained' => true, 'item_count' => 2, 'observed_count' => 2],
                'elo' => ['trained' => true, 'item_count' => 2],
                'market_specialists' => ['trained' => true, 'item_count' => 6],
            ],
        ]);
        $client->shouldReceive('modelInfo')->once()->andReturn([
            'version' => 'M3_MARKET_SPECIALISTS_v6',
            'training_hash' => str_repeat('a', 64),
            'artifact_hash' => str_repeat('b', 64),
        ]);
        $this->app->instance(PredictionClient::class, $client);

        $this->artisan('oracle:train-model')->assertSuccessful();

        $model = ModelVersion::where('version_name', 'M3_MARKET_SPECIALISTS_v6')->firstOrFail();
        $this->assertSame(str_repeat('a', 64), $model->data_hash);
        $this->assertSame(str_repeat('b', 64), $model->artifact_hash);
    }

    public function test_a_rejected_candidate_never_overwrites_the_stored_hashes(): void
    {
        $this->finishedMatches(6);

        ModelVersion::create([
            'version_name' => 'M3_MARKET_SPECIALISTS_v6',
            'family' => 'hybrid',
            'algorithm' => 'Dixon-Coles + marché calibré',
            'status' => 'champion',
            'data_hash' => str_repeat('1', 64),
            'artifact_hash' => str_repeat('2', 64),
        ]);

        $client = Mockery::mock(PredictionClient::class);
        $client->shouldReceive('train')->once()->andReturn([
            'trained' => true,
            'accepted' => false,
            'decision_reason' => 'chronological_holdout_rejected',
            'holdout_log_loss' => 1.10,
            'baseline_log_loss' => 1.05,
            'served_model_log_loss' => 1.02,
            'match_count' => 6,
            'team_count' => 2,
            'training_hash' => str_repeat('3', 64),
            'models' => [],
        ]);
        $client->shouldNotReceive('modelInfo');
        $this->app->instance(PredictionClient::class, $client);

        $this->artisan('oracle:train-model')
            ->expectsOutputToContain('Modèle servi conservé')
            ->assertSuccessful();

        $model = ModelVersion::where('version_name', 'M3_MARKET_SPECIALISTS_v6')->firstOrFail();
        $this->assertSame(str_repeat('1', 64), $model->data_hash);
        $this->assertSame(str_repeat('2', 64), $model->artifact_hash);
    }

    private function finishedMatches(int $count): void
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

        for ($index = 0; $index < $count; $index++) {
            FootballMatch::create([
                'league_id' => $league->id,
                'season_id' => $season->id,
                'home_team_id' => $home->id,
                'away_team_id' => $away->id,
                'match_date_utc' => now()->utc()->subDays($index + 1),
                'status' => 'FINISHED',
                'home_score' => 2,
                'away_score' => 1,
                'data_source' => 'football-data.org',
            ]);
        }
    }
}
