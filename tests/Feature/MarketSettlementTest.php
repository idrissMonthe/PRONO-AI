<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\ModelVersion;
use App\Models\Prediction;
use App\Models\PredictionEvaluation;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\PredictionSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketSettlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_asian_total_push_is_neither_a_win_nor_a_loss(): void
    {
        $league = League::create(['name' => 'Ligue', 'code' => 'SET', 'country' => 'France', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $home = Team::create(['name' => 'Domicile', 'short_name' => 'DOM', 'country' => 'France']);
        $away = Team::create(['name' => 'Extérieur', 'short_name' => 'EXT', 'country' => 'France']);
        $model = ModelVersion::create(['version_name' => 'settlement', 'algorithm' => 'Dixon-Coles', 'status' => 'champion']);
        $match = FootballMatch::create([
            'external_id' => 'settle-asian',
            'data_source' => 'football-data.org',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => now()->subDay(),
            'status' => 'FINISHED',
            'home_score' => 1,
            'away_score' => 1,
            'quality_score' => 80,
            'quality_tier' => 'usable',
        ]);
        Prediction::create([
            'match_id' => $match->id,
            'model_version_id' => $model->id,
            'is_official' => true,
            'content_hash' => str_repeat('a', 64),
            'home_lambda' => 1.2,
            'away_lambda' => 1.1,
            'prob_home' => 0.40,
            'prob_draw' => 0.28,
            'prob_away' => 0.32,
            'published_market' => 'asian_totals',
            'published_selection' => 'over_2_0',
            'published_probability' => 0.46,
            'is_abstained' => false,
            'quality_score' => 80,
            'quality_tier' => 'usable',
        ]);

        app(PredictionSettlementService::class)->settleFinishedPredictions();

        $push = PredictionEvaluation::query()->where('market_key', 'published')->first();
        $this->assertNotNull($push);
        $this->assertSame('PUSH', $push->status);
        $this->assertNull($push->brier_score);
        $family = PredictionEvaluation::query()->where('market_group', 'Ligne asiatique')->first();
        $this->assertSame('PUSH', $family->status);
        $this->assertNotSame('WON', $push->status);
        $this->assertNotSame('LOST', $push->status);
    }

    public function test_team_totals_python_selection_format_settles_from_the_score(): void
    {
        $service = app(PredictionSettlementService::class);

        $won = $service->selectionOutcome('team_totals', 'home:under_2_5', 2, 1, 'home', 'Domicile', 'Extérieur');
        $this->assertTrue($won['hit']);
        $this->assertSame('Domicile a marqué 2', $won['actual_label']);

        $lost = $service->selectionOutcome('team_totals', 'away:under_2_5', 2, 3, 'away', 'Domicile', 'Extérieur');
        $this->assertFalse($lost['hit']);
        $this->assertSame('Extérieur a marqué 3', $lost['actual_label']);

        // L'écriture historique en majuscules reste réglée à l'identique.
        $legacy = $service->selectionOutcome('team_totals', 'HOME_OVER_1_5', 2, 1, 'home', 'Domicile', 'Extérieur');
        $this->assertTrue($legacy['hit']);
    }

    public function test_result_total_combo_published_selection_settles_from_the_score(): void
    {
        $service = app(PredictionSettlementService::class);

        // Zaragoza 0-3 FC Barcelone : victoire extérieure + plus de 1,5 but.
        $won = $service->selectionOutcome('result_total_combo', 'away_win_over_1_5', 0, 3, 'away', 'Zaragoza', 'FC Barcelone');
        $this->assertNotNull($won);
        $this->assertTrue($won['hit']);
        $this->assertSame('Victoire FC Barcelone + plus de 1,5 but', $won['label']);
        $this->assertSame('Score final 0-3', $won['actual_label']);

        $lost = $service->selectionOutcome('result_total_combo', 'home_win_over_2_5', 0, 3, 'away', 'Zaragoza', 'FC Barcelone');
        $this->assertFalse($lost['hit']);

        $btts = $service->selectionOutcome('result_btts_combo', 'away_win_btts_yes', 1, 2, 'away', 'Zaragoza', 'FC Barcelone');
        $this->assertTrue($btts['hit']);
        $this->assertSame('Victoire FC Barcelone + les deux marquent', $btts['label']);

        // Une sélection inconnue reste sans verdict au lieu d'être perdue.
        $this->assertNull($service->selectionOutcome('result_total_combo', 'n_importe_quoi', 0, 3, 'away', 'Zaragoza', 'FC Barcelone'));
    }

    public function test_existing_half_line_total_still_settles_as_win_or_loss(): void
    {
        $league = League::create(['name' => 'Ligue 2', 'code' => 'SE2', 'country' => 'France', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $home = Team::create(['name' => 'Home', 'short_name' => 'HOM', 'country' => 'France']);
        $away = Team::create(['name' => 'Away', 'short_name' => 'AWA', 'country' => 'France']);
        $model = ModelVersion::create(['version_name' => 'settlement-half', 'algorithm' => 'Dixon-Coles', 'status' => 'champion']);
        $match = FootballMatch::create([
            'external_id' => 'settle-half',
            'data_source' => 'football-data.org',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => now()->subDay(),
            'status' => 'FINISHED',
            'home_score' => 2,
            'away_score' => 1,
            'quality_score' => 80,
            'quality_tier' => 'usable',
        ]);
        Prediction::create([
            'match_id' => $match->id,
            'model_version_id' => $model->id,
            'is_official' => true,
            'content_hash' => str_repeat('b', 64),
            'home_lambda' => 1.4,
            'away_lambda' => 1.1,
            'prob_home' => 0.50,
            'prob_draw' => 0.25,
            'prob_away' => 0.25,
            'published_market' => 'totals',
            'published_selection' => 'over_2_5',
            'published_probability' => 0.61,
            'derived_markets_json' => ['totals' => ['over_2_5' => 0.61, 'under_2_5' => 0.39]],
            'is_abstained' => false,
            'quality_score' => 80,
            'quality_tier' => 'usable',
        ]);

        app(PredictionSettlementService::class)->settleFinishedPredictions();

        $this->assertSame('WON', PredictionEvaluation::query()->where('market_key', 'published')->value('status'));
    }
}
