<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SampleMatchesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CouponPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Analyse synthétique disponible.']]]]],
            ]),
        ]);
        $this->seed(DatabaseSeeder::class);
        $this->seed(SampleMatchesSeeder::class);
    }

    public function test_coupon_page_shows_empty_state_and_four_actions(): void
    {
        $response = $this->get('/coupon');

        $response->assertOk()
            ->assertSee('id="coupon-page"', false)
            ->assertSee('Mon coupon')
            ->assertSee('Ton coupon est actuellement vide')
            ->assertSee('Découvrir les pronostics')
            ->assertSee('Ajouter d’autres pronostics')
            ->assertSee('Vider mon coupon')
            ->assertSee('Confirmer la suppression')
            ->assertSee('Annuler')
            ->assertSee('Cote cumulée');
    }

    public function test_navigation_displays_the_coupon_link_and_counter(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('href="'.route('coupon.index').'"', false)
            ->assertSee('data-coupon-count', false)
            ->assertSee('Mon coupon');
    }

    public function test_dashboard_has_add_to_coupon_buttons(): void
    {
        $match = FootballMatch::with(['homeTeam', 'awayTeam', 'officialPrediction'])->firstOrFail();
        $match->update(['status' => 'SCHEDULED', 'match_date_utc' => now('UTC')->addHours(3)]);
        $match->officialPrediction->update([
            'is_abstained' => false,
            'published_market' => '1N2',
            'published_selection' => 'home',
            'published_probability' => 0.62,
            'derived_markets_json' => array_merge($match->officialPrediction->derived_markets_json ?? [], [
                'market_categories' => [
                    'prudent' => [[
                        'market_id' => '1x2',
                        'market_name' => 'Résultat',
                        'selection' => 'home',
                        'selection_label' => 'Victoire '.$match->homeTeam->name,
                        'probability' => 0.62,
                        'coverage' => 'full',
                        'family' => 'result',
                        'reliability' => 0.7,
                    ]],
                ],
            ]),
        ]);

        $response = $this->get('/');

        $response->assertOk()->assertSee('data-add-to-coupon', false);
    }

    public function test_matches_list_exposes_add_to_coupon_for_the_published_pick(): void
    {
        $match = FootballMatch::with(['homeTeam', 'awayTeam', 'officialPrediction'])->firstOrFail();
        $match->update(['status' => 'SCHEDULED', 'match_date_utc' => now('UTC')->addHours(3)]);
        $match->officialPrediction->update([
            'is_abstained' => false,
            'review_decision' => 'VALIDATED',
            'published_market' => '1N2',
            'published_selection' => 'home',
            'published_probability' => 0.61,
        ]);

        $response = $this->get('/matches?date_filter=all');

        $response->assertOk()
            ->assertSee('data-add-to-coupon', false)
            ->assertSee('Victoire '.$match->homeTeam->name)
            ->assertSee('Ajouter au coupon');
    }

    public function test_modal_data_includes_pick_odds_key_without_changing_pick(): void
    {
        $match = FootballMatch::with('officialPrediction')->firstOrFail();
        $match->officialPrediction->update([
            'published_market' => '1N2',
            'published_selection' => 'home',
            'published_probability' => 0.6,
        ]);

        $response = $this->getJson('/matches/'.$match->id.'/modal-data');

        $response->assertOk()
            ->assertJsonPath('official_prediction.published_pick.selection', 'home')
            ->assertJsonStructure([
                'official_prediction' => [
                    'published_pick' => ['label', 'market', 'selection', 'probability', 'odds'],
                ],
            ]);
    }

    public function test_existing_coupon_builder_and_parlays_pages_still_load(): void
    {
        $this->get('/coupon-builder')->assertOk();
        $this->get('/parlays')->assertOk();
    }
}
