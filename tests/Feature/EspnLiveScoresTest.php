<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\Season;
use App\Models\Team;
use App\Services\FootballData\EspnLiveScoresService;
use App\Services\FootballData\EspnResultSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EspnLiveScoresTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_configured_espn_cup_competitions_are_exposed_to_the_live_feed(): void
    {
        $leagues = app(EspnLiveScoresService::class)->leagues();

        $this->assertSame('eng.trophy', $leagues['EFLT']);
        $this->assertSame('sui.1', $leagues['OF-CH1']);
        $this->assertSame('por.taca.portugal', $leagues['TDP']);
        $this->assertSame('fra.coupe_de_france', $leagues['CDF']);
        $this->assertSame('uefa.europa.conf', $leagues['UECL']);
    }

    public function test_espn_live_sync_persists_live_status_and_score_in_database(): void
    {
        $this->travelTo(Carbon::parse('2026-12-22 20:00:00', 'UTC'));
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.cache_key', 'espn:test:persist-live');
        config()->set('services.espn_live.leagues', ['OF-PT1' => 'por.1']);

        $league = League::create(['code' => 'OF-PT1', 'name' => 'Primeira Liga', 'country' => 'Portugal', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'Sporting Clube de Braga', 'short_name' => 'Braga', 'country' => 'Portugal']);
        $away = Team::create(['name' => 'Académico de Viseu', 'short_name' => 'Viseu', 'country' => 'Portugal']);
        $kickoff = Carbon::parse('2026-12-22 18:45:00', 'UTC');

        $match = FootballMatch::create([
            'external_id' => 'espn:401885363',
            'data_source' => 'espn',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $kickoff,
            'status' => 'SCHEDULED',
        ]);

        Http::fake([
            'site.api.espn.com/*' => Http::response([
                'leagues' => [['name' => 'Portuguese Primeira Liga']],
                'events' => [[
                    'id' => '401885363',
                    'date' => $kickoff->toIso8601String(),
                    'status' => [
                        'displayClock' => "54'",
                        'type' => ['name' => 'STATUS_IN_PROGRESS', 'state' => 'in', 'description' => 'Second Half'],
                    ],
                    'competitions' => [[
                        'competitors' => [
                            ['homeAway' => 'home', 'score' => '1', 'team' => ['displayName' => 'Sporting Clube de Braga']],
                            ['homeAway' => 'away', 'score' => '0', 'team' => ['displayName' => 'Academico Viseu']],
                        ],
                    ]],
                ]],
            ]),
        ]);

        $result = app(EspnResultSyncService::class)->sync(1);

        $this->assertSame(1, $result['updated']);
        $match->refresh();
        $this->assertSame('LIVE', $match->status);
        $this->assertSame(1, $match->home_score);
        $this->assertSame(0, $match->away_score);
        $this->assertNotNull($match->last_synced_at);
    }

    public function test_live_endpoint_merges_espn_scores_for_major_leagues_and_caches_the_feed(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 15:00:00', 'UTC'));
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.cache_key', 'espn:test:live');
        config()->set('services.sportscore.enabled', false);

        $kickoff = now()->utc()->startOfMinute()->subMinutes(67);

        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'Arsenal FC', 'short_name' => 'Arsenal', 'country' => 'England']);
        $away = Team::create(['name' => 'Chelsea FC', 'short_name' => 'Chelsea', 'country' => 'England']);

        $match = FootballMatch::create([
            'external_id' => 'espn_test_1',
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
            'site.api.espn.com/*' => Http::response([
                'leagues' => [['name' => 'English Premier League']],
                'events' => [[
                    'id' => '123456',
                    'date' => $kickoff->toIso8601String(),
                    'status' => [
                        'displayClock' => "67'",
                        'type' => [
                            'name' => 'STATUS_IN_PROGRESS',
                            'state' => 'in',
                            'description' => 'In Progress',
                        ],
                    ],
                    'competitions' => [[
                        'competitors' => [
                            [
                                'homeAway' => 'home',
                                'score' => '2',
                                'team' => ['displayName' => 'Arsenal'],
                            ],
                            [
                                'homeAway' => 'away',
                                'score' => '1',
                                'team' => ['displayName' => 'Chelsea'],
                            ],
                        ],
                    ]],
                ]],
            ]),
        ]);

        $first = $this->getJson(route('api.matches.live'));
        $first->assertOk()
            ->assertJsonPath('source', 'football-data.org + ESPN')
            ->assertJsonPath('live_source.available', true)
            ->assertJsonPath('live_source.cached', false)
            ->assertJsonPath('live_source.matched_live', 1)
            ->assertJsonPath('live_source.sources.espn.available', true)
            ->assertJsonPath('live_source.sources.espn.cached', false)
            ->assertJsonPath('attribution.url', 'https://sportscore.com/');

        $this->assertContains('PL', $first->json('live_source.sources.espn.leagues'));

        $row = collect($first->json('data'))->firstWhere('id', $match->id);
        $this->assertNotNull($row);
        $this->assertSame('LIVE', $row['status']);
        $this->assertSame(2, $row['home_score']);
        $this->assertSame(1, $row['away_score']);
        $this->assertSame(67, $row['minute']);
        $this->assertSame('ESPN', $row['score_source']);

        $second = $this->getJson(route('api.matches.live'));
        $second->assertOk()
            ->assertJsonPath('live_source.cached', true)
            ->assertJsonPath('live_source.sources.espn.cached', true);

        Http::assertSentCount(1);
    }

    public function test_finished_official_result_is_not_overwritten_by_espn(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 15:00:00', 'UTC'));
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.cache_key', 'espn:test:finished');
        config()->set('services.sportscore.enabled', false);

        $kickoff = now()->utc()->startOfMinute()->subHours(2);

        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'Arsenal FC', 'short_name' => 'Arsenal', 'country' => 'England']);
        $away = Team::create(['name' => 'Chelsea FC', 'short_name' => 'Chelsea', 'country' => 'England']);

        $match = FootballMatch::create([
            'external_id' => 'espn_test_2',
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
            'site.api.espn.com/*' => Http::response([
                'leagues' => [['name' => 'English Premier League']],
                'events' => [[
                    'id' => '654321',
                    'date' => $kickoff->toIso8601String(),
                    'status' => [
                        'displayClock' => "90'",
                        'type' => ['name' => 'STATUS_FULL_TIME', 'state' => 'post', 'description' => 'Full Time'],
                    ],
                    'competitions' => [[
                        'competitors' => [
                            ['homeAway' => 'home', 'score' => '1', 'team' => ['displayName' => 'Arsenal']],
                            ['homeAway' => 'away', 'score' => '1', 'team' => ['displayName' => 'Chelsea']],
                        ],
                    ]],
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
