<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\TeamRating;
use App\Services\Prediction\PredictionClient;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SampleMatchesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class ComparatorControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SampleMatchesSeeder::class);
    }

    public function test_missing_ratings_and_scores_are_shown_as_unavailable_instead_of_fabricated_values(): void
    {
        $teams = Team::orderBy('id')->take(2)->get();
        TeamRating::whereIn('team_id', $teams->pluck('id'))->delete();

        $this->mock(PredictionClient::class)
            ->shouldReceive('predict')
            ->once()
            ->andReturn([
                'probabilities' => [
                    'home' => ['p' => 0.5],
                    'draw' => ['p' => 0.3],
                    'away' => ['p' => 0.2],
                ],
                'top_scores' => [],
            ]);

        $response = $this->get(route('comparator.index', [
            'team_a' => $teams[0]->id,
            'team_b' => $teams[1]->id,
        ]));

        $response->assertOk()
            ->assertSee('Non renseigné')
            ->assertSee('Non renseignée')
            ->assertSee('Non disponible')
            ->assertDontSee('1750')
            ->assertDontSee('1720');
    }

    public function test_prediction_service_failure_is_reported_without_exposing_exception_details(): void
    {
        $teams = Team::orderBy('id')->take(2)->get();

        $this->mock(PredictionClient::class)
            ->shouldReceive('predict')
            ->once()
            ->andThrow(new RuntimeException('private upstream details'));

        $response = $this->get(route('comparator.index', [
            'team_a' => $teams[0]->id,
            'team_b' => $teams[1]->id,
        ]));

        $response->assertOk()
            ->assertSee('Le service de prédiction est indisponible. Réessayez plus tard.')
            ->assertDontSee('private upstream details');
    }
}
