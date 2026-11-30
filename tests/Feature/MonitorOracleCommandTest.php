<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\ModelVersion;
use App\Models\Prediction;
use App\Models\Season;
use App\Models\SystemAlert;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MonitorOracleCommandTest extends TestCase
{
    use RefreshDatabase;

    private const ALERT_KEY = 'predictions.official_missing';

    public function test_alerts_when_a_finished_match_has_no_official_prediction(): void
    {
        Http::fake();
        $match = $this->finishedMatch(now()->utc()->subHours(6));

        $this->artisan('oracle:monitor')->assertSuccessful();

        $alert = SystemAlert::where('key', self::ALERT_KEY)->where('status', 'open')->first();
        $this->assertNotNull($alert);
        $this->assertSame('warning', $alert->severity);
        $this->assertSame(1, $alert->context['count']);
        $this->assertSame([$match->id], $alert->context['match_ids']);
        $this->assertStringContainsString('Domicile', $alert->message);
    }

    public function test_resolves_when_every_recent_finished_match_has_a_prediction(): void
    {
        Http::fake();
        $match = $this->finishedMatch(now()->utc()->subHours(6));

        $model = ModelVersion::create(['version_name' => 'monitor-test', 'algorithm' => 'Dixon-Coles', 'status' => 'champion']);
        Prediction::create([
            'match_id' => $match->id,
            'model_version_id' => $model->id,
            'is_official' => true,
            'content_hash' => str_repeat('c', 64),
            'home_lambda' => 1.3,
            'away_lambda' => 1.1,
            'prob_home' => 0.45,
            'prob_draw' => 0.28,
            'prob_away' => 0.27,
            'published_market' => '1N2',
            'published_selection' => 'home',
            'published_probability' => 0.45,
            'is_abstained' => false,
            'quality_score' => 80,
            'quality_tier' => 'usable',
        ]);

        $this->artisan('oracle:monitor')->assertSuccessful();

        $this->assertSame(0, SystemAlert::where('key', self::ALERT_KEY)->where('status', 'open')->count());
    }

    public function test_ignores_finished_matches_outside_the_48_hour_window(): void
    {
        Http::fake();
        $this->finishedMatch(now()->utc()->subHours(72));

        $this->artisan('oracle:monitor')->assertSuccessful();

        $this->assertSame(0, SystemAlert::where('key', self::ALERT_KEY)->where('status', 'open')->count());
    }

    private function finishedMatch(\Carbon\Carbon $kickoff): FootballMatch
    {
        $league = League::create(['name' => 'Ligue test', 'code' => 'MTR', 'country' => 'France', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'Domicile', 'short_name' => 'DOM', 'country' => 'France']);
        $away = Team::create(['name' => 'Extérieur', 'short_name' => 'EXT', 'country' => 'France']);

        return FootballMatch::create([
            'external_id' => 'monitor-'.$kickoff->timestamp,
            'data_source' => 'football-data.org',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $kickoff,
            'status' => 'FINISHED',
            'home_score' => 1,
            'away_score' => 0,
            'quality_score' => 80,
            'quality_tier' => 'usable',
        ]);
    }
}
