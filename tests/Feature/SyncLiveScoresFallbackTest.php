<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\Season;
use App\Models\SystemAlert;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncLiveScoresFallbackTest extends TestCase
{
    use RefreshDatabase;

    private function createOpenEredivisieMatch(): FootballMatch
    {
        $league = League::create(['code' => 'OF-NL1', 'name' => 'Eredivisie', 'country' => 'Netherlands', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'NEC', 'short_name' => 'NEC', 'country' => 'Netherlands']);
        $away = Team::create(['name' => 'ADO Den Haag', 'short_name' => 'ADO', 'country' => 'Netherlands']);

        return FootballMatch::create([
            'external_id' => 'openfootball:eredivisie:nec-ado',
            'data_source' => 'openfootball-world',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => Carbon::parse('2026-12-20 15:00:00', 'UTC'),
            'status' => 'SCHEDULED',
        ]);
    }

    private function fakeEspnFinished(): void
    {
        Http::fake([
            '*site.api.espn.com/*' => Http::response([
                'leagues' => [['name' => 'Dutch Eredivisie']],
                'events' => [[
                    'id' => '900',
                    'date' => Carbon::parse('2026-12-20 15:00:00', 'UTC')->toIso8601String(),
                    'status' => [
                        'displayClock' => "90'",
                        'type' => ['name' => 'STATUS_FULL_TIME', 'state' => 'post', 'description' => 'Full Time'],
                    ],
                    'competitions' => [[
                        'competitors' => [
                            ['homeAway' => 'home', 'score' => '3', 'team' => ['displayName' => 'NEC']],
                            ['homeAway' => 'away', 'score' => '1', 'team' => ['displayName' => 'ADO Den Haag']],
                        ],
                    ]],
                ]],
            ]),
        ]);
    }

    public function test_football_data_failure_falls_back_to_espn(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 17:30:00', 'UTC'));
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.cache_key', 'espn:test:live-fallback-down');
        $match = $this->createOpenEredivisieMatch();

        Http::fake([
            '*api.football-data.org/*' => Http::response([], 503),
            '*site.api.espn.com/*' => Http::response([
                'leagues' => [['name' => 'Dutch Eredivisie']],
                'events' => [[
                    'id' => '900',
                    'date' => Carbon::parse('2026-12-20 15:00:00', 'UTC')->toIso8601String(),
                    'status' => [
                        'displayClock' => "90'",
                        'type' => ['name' => 'STATUS_FULL_TIME', 'state' => 'post', 'description' => 'Full Time'],
                    ],
                    'competitions' => [[
                        'competitors' => [
                            ['homeAway' => 'home', 'score' => '3', 'team' => ['displayName' => 'NEC']],
                            ['homeAway' => 'away', 'score' => '1', 'team' => ['displayName' => 'ADO Den Haag']],
                        ],
                    ]],
                ]],
            ]),
        ]);

        $this->artisan('oracle:sync-live-scores')->assertSuccessful();

        $match->refresh();
        $this->assertSame('FINISHED', $match->status);
        $this->assertSame(3, (int) $match->home_score);
        $this->assertSame(1, (int) $match->away_score);

        $alert = SystemAlert::where('key', 'provider.football-data.org.live_stale')->where('status', 'open')->firstOrFail();
        $this->assertSame('warning', $alert->severity);

        $this->assertDatabaseHas('score_source_statuses', [
            'league_code' => 'OF-NL1',
            'last_score_source' => 'ESPN',
            'espn_fallback_active' => 1,
            'fallback_reason' => 'football-data.org indisponible',
        ]);
    }

    public function test_a_competition_outside_football_data_uses_the_espn_fallback(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 17:30:00', 'UTC'));
        config()->set('services.football_data.api_key', 'test-fd-key');
        config()->set('services.football_data.base_url', 'https://api.football-data.org/v4');
        config()->set('services.football_data.competitions', ['PL']);
        config()->set('services.football_data.discover_international', false);
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.cache_key', 'espn:test:live-fallback-covered');
        $match = $this->createOpenEredivisieMatch();

        Http::fake([
            '*api.football-data.org/v4/competitions*' => Http::response([
                'count' => 1,
                'competitions' => [['id' => 2021, 'code' => 'PL', 'name' => 'Premier League', 'type' => 'LEAGUE']],
            ]),
            '*api.football-data.org/v4/matches*' => Http::response(['count' => 0, 'matches' => []]),
            '*site.api.espn.com/*' => Http::response([
                'leagues' => [['name' => 'Dutch Eredivisie']],
                'events' => [[
                    'id' => '901',
                    'date' => Carbon::parse('2026-12-20 15:00:00', 'UTC')->toIso8601String(),
                    'status' => [
                        'displayClock' => "90'",
                        'type' => ['name' => 'STATUS_FULL_TIME', 'state' => 'post', 'description' => 'Full Time'],
                    ],
                    'competitions' => [[
                        'competitors' => [
                            ['homeAway' => 'home', 'score' => '3', 'team' => ['displayName' => 'NEC']],
                            ['homeAway' => 'away', 'score' => '1', 'team' => ['displayName' => 'ADO Den Haag']],
                        ],
                    ]],
                ]],
            ]),
        ]);

        $this->artisan('oracle:sync-live-scores')->assertSuccessful();

        $match->refresh();
        $this->assertSame('FINISHED', $match->status);
        $this->assertSame(3, (int) $match->home_score);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'site.api.espn.com'));

        $this->assertDatabaseHas('score_source_statuses', [
            'league_code' => 'PL',
            'primary_source' => 'football-data.org',
            'espn_fallback_active' => 0,
        ]);
        $this->assertDatabaseHas('score_source_statuses', [
            'league_code' => 'OF-NL1',
            'last_score_source' => 'ESPN',
            'espn_fallback_active' => 1,
            'fallback_reason' => 'hors football-data.org',
        ]);
    }
}
