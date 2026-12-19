<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\Season;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SportScoreLiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_endpoint_merges_sportscore_scores_and_caches_the_feed(): void
    {
        config()->set('services.sportscore.enabled', true);
        config()->set('services.sportscore.cache_key', 'sportscore:test:live');
        config()->set('services.espn_live.enabled', false);

        $kickoff = now()->utc()->startOfMinute()->subMinutes(67);

        $league = League::create(['code' => 'FL1', 'name' => 'Ligue 1', 'country' => 'France', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'OGC Nice', 'short_name' => 'Nice', 'country' => 'France']);
        $away = Team::create(['name' => 'Toulouse FC', 'short_name' => 'Toulouse', 'country' => 'France']);

        $match = FootballMatch::create([
            'external_id' => 'sportscore_test_1',
            'data_source' => 'football-data.org',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $kickoff,
            'status' => 'SCHEDULED',
            'quality_score' => 90.0,
            'quality_tier' => 'usable',
        ]);

        Http::fake([
            'sportscore.com/*' => Http::response([
                'sport' => 'football',
                'count' => 1,
                'matches' => [[
                    'home' => 'Nice',
                    'away' => 'Toulouse',
                    'home_score' => '2',
                    'away_score' => '1',
                    'status' => 'live',
                    'status_text' => 'Live',
                    'live_minute' => 67,
                    'time' => $kickoff->toIso8601String(),
                    'competition' => 'France Ligue 1',
                ]],
                'updated' => now()->toIso8601String(),
            ]),
        ]);

        $first = $this->getJson(route('api.matches.live'));
        $first->assertOk()
            ->assertJsonPath('source', 'football-data.org + SportScore')
            ->assertJsonPath('live_source.available', true)
            ->assertJsonPath('live_source.cached', false)
            ->assertJsonPath('live_source.matched_live', 1)
            ->assertJsonPath('attribution.url', 'https://sportscore.com/');

        $row = collect($first->json('data'))->firstWhere('id', $match->id);
        $this->assertNotNull($row);
        $this->assertSame('LIVE', $row['status']);
        $this->assertSame(2, $row['home_score']);
        $this->assertSame(1, $row['away_score']);
        $this->assertSame(67, $row['minute']);
        $this->assertSame('SportScore', $row['score_source']);

        $second = $this->getJson(route('api.matches.live'));
        $second->assertOk()->assertJsonPath('live_source.cached', true);

        Http::assertSentCount(1);
    }

    public function test_finished_official_result_is_not_overwritten_by_sportscore(): void
    {
        config()->set('services.sportscore.enabled', true);
        config()->set('services.sportscore.cache_key', 'sportscore:test:finished');
        config()->set('services.espn_live.enabled', false);

        $kickoff = now()->utc()->startOfMinute()->subHours(2);

        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'Arsenal FC', 'short_name' => 'Arsenal', 'country' => 'England']);
        $away = Team::create(['name' => 'Chelsea FC', 'short_name' => 'Chelsea', 'country' => 'England']);

        $match = FootballMatch::create([
            'external_id' => 'sportscore_test_2',
            'data_source' => 'football-data.org',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $kickoff,
            'status' => 'FINISHED',
            'home_score' => 3,
            'away_score' => 0,
            'quality_score' => 90.0,
            'quality_tier' => 'usable',
        ]);

        Http::fake([
            'sportscore.com/*' => Http::response([
                'sport' => 'football',
                'matches' => [[
                    'home' => 'Arsenal',
                    'away' => 'Chelsea',
                    'home_score' => '1',
                    'away_score' => '1',
                    'status' => 'finished',
                    'time' => $kickoff->toIso8601String(),
                ]],
            ]),
        ]);

        $response = $this->getJson(route('api.matches.live'));
        $response->assertOk();

        $row = collect($response->json('data'))->firstWhere('id', $match->id);
        $this->assertNotNull($row);
        $this->assertSame('FINISHED', $row['status']);
        $this->assertSame(3, $row['home_score']);
        $this->assertSame(0, $row['away_score']);
    }
}
