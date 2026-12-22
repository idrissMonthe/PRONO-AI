<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\MontanteTicket;
use App\Models\Season;
use App\Models\Team;
use App\Services\Montante\MontanteTicketService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncEspnResultsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_finished_espn_match_is_closed_and_the_montante_leg_gets_its_verdict(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 17:30:00', 'UTC'));
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.cache_key', 'espn:test:results');
        config()->set('services.sportscore.enabled', false);

        $kickoff = Carbon::parse('2026-12-20 15:00:00', 'UTC');
        $league = League::create(['code' => 'EL1', 'name' => 'League One', 'country' => 'England', 'tier' => '3', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'AFC Wimbledon', 'short_name' => 'Wimbledon', 'country' => 'England']);
        $away = Team::create(['name' => 'Oxford United', 'short_name' => 'Oxford', 'country' => 'England']);

        $match = FootballMatch::create([
            'external_id' => 'thesportsdb:2500929',
            'data_source' => 'thesportsdb',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $kickoff,
            'status' => 'SCHEDULED',
        ]);

        $service = app(MontanteTicketService::class);
        $service->record(Carbon::parse('2026-12-19', 'Africa/Douala'), [
            'selections' => [[
                'match_id' => $match->id,
                'market_group' => '1N2',
                'selection' => 'HOME',
                'odds' => 2.1,
                'market_family' => '1X2',
                'published_pick' => true,
                'market_calibrated' => true,
                'review_decision' => 'VALIDATED',
                'review_confidence' => 'high',
            ]],
            'combined_odds' => 2.1,
            'combined_probability' => 0.6,
        ], 'repli', 'sig-espn-result', true);

        Http::fake([
            'site.api.espn.com/*' => Http::response([
                'leagues' => [['name' => 'English League One']],
                'events' => [[
                    'id' => '700',
                    'date' => $kickoff->toIso8601String(),
                    'status' => [
                        'displayClock' => "90'",
                        'type' => ['name' => 'STATUS_FULL_TIME', 'state' => 'post', 'description' => 'Full Time'],
                    ],
                    'competitions' => [[
                        'competitors' => [
                            ['homeAway' => 'home', 'score' => '2', 'team' => ['displayName' => 'AFC Wimbledon']],
                            ['homeAway' => 'away', 'score' => '0', 'team' => ['displayName' => 'Oxford United']],
                        ],
                    ]],
                ]],
            ]),
        ]);

        $this->artisan('oracle:sync-espn-results', ['--days' => 2])->assertSuccessful();

        $match->refresh();
        $this->assertSame('FINISHED', $match->status);
        $this->assertSame(2, (int) $match->home_score);
        $this->assertSame(0, (int) $match->away_score);

        $ticket = MontanteTicket::firstOrFail();
        $this->assertSame('WON', $ticket->status);
        $leg = $service->recentTickets(3)->first()['legs'][0];
        $this->assertSame('WON', $leg['outcome']);
        $this->assertSame('Gagnée', $leg['outcome_label']);
    }

    public function test_dry_run_calls_espn_but_writes_nothing_in_database(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 17:30:00', 'UTC'));
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.cache_key', 'espn:test:results-dry-run');
        Cache::flush();

        $kickoff = Carbon::parse('2026-12-20 15:00:00', 'UTC');
        $league = League::create(['code' => 'EL1', 'name' => 'League One', 'country' => 'England', 'tier' => '3', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'AFC Wimbledon', 'short_name' => 'Wimbledon', 'country' => 'England']);
        $away = Team::create(['name' => 'Oxford United', 'short_name' => 'Oxford', 'country' => 'England']);

        $match = FootballMatch::create([
            'external_id' => 'thesportsdb:2500931',
            'data_source' => 'thesportsdb',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $kickoff,
            'status' => 'SCHEDULED',
        ]);

        Http::fake([
            'site.api.espn.com/*' => Http::response([
                'leagues' => [['name' => 'English League One']],
                'events' => [[
                    'id' => '702',
                    'date' => $kickoff->toIso8601String(),
                    'status' => [
                        'displayClock' => "90'",
                        'type' => ['name' => 'STATUS_FULL_TIME', 'state' => 'post', 'description' => 'Full Time'],
                    ],
                    'competitions' => [[
                        'competitors' => [
                            ['homeAway' => 'home', 'score' => '2', 'team' => ['displayName' => 'AFC Wimbledon']],
                            ['homeAway' => 'away', 'score' => '0', 'team' => ['displayName' => 'Oxford United']],
                        ],
                    ]],
                ]],
            ]),
        ]);

        $this->artisan('oracle:sync-espn-results', ['--days' => 2, '--dry-run' => true])
            ->expectsOutputToContain('auraient été clôturées')
            ->assertSuccessful();

        // ESPN est bien appelé en dry-run.
        Http::assertSent(fn ($request) => str_contains($request->url(), 'site.api.espn.com'));

        // Aucune écriture en base : ni match, ni règlement, ni cache.
        $match->refresh();
        $this->assertSame('SCHEDULED', $match->status);
        $this->assertNull($match->home_score);
        $this->assertNull($match->away_score);
        $this->assertDatabaseCount('prediction_evaluations', 0);
        $this->assertDatabaseCount('montante_tickets', 0);
        $this->assertFalse(Cache::has('espn:test:results-dry-run:eng.3:20261220'));
    }

    public function test_a_match_without_an_espn_result_stays_open(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 17:30:00', 'UTC'));
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.cache_key', 'espn:test:results-empty');

        $kickoff = Carbon::parse('2026-12-20 15:00:00', 'UTC');
        $league = League::create(['code' => 'EL1', 'name' => 'League One', 'country' => 'England', 'tier' => '3', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'AFC Wimbledon', 'short_name' => 'Wimbledon', 'country' => 'England']);
        $away = Team::create(['name' => 'Oxford United', 'short_name' => 'Oxford', 'country' => 'England']);

        $match = FootballMatch::create([
            'external_id' => 'thesportsdb:2500930',
            'data_source' => 'thesportsdb',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $kickoff,
            'status' => 'SCHEDULED',
        ]);

        Http::fake([
            'site.api.espn.com/*' => Http::response([
                'leagues' => [['name' => 'English League One']],
                'events' => [[
                    'id' => '701',
                    'date' => $kickoff->toIso8601String(),
                    'status' => [
                        'displayClock' => "70'",
                        'type' => ['name' => 'STATUS_IN_PROGRESS', 'state' => 'in', 'description' => 'In Progress'],
                    ],
                    'competitions' => [[
                        'competitors' => [
                            ['homeAway' => 'home', 'score' => '1', 'team' => ['displayName' => 'AFC Wimbledon']],
                            ['homeAway' => 'away', 'score' => '0', 'team' => ['displayName' => 'Oxford United']],
                        ],
                    ]],
                ]],
            ]),
        ]);

        $this->artisan('oracle:sync-espn-results', ['--days' => 2])->assertSuccessful();

        $match->refresh();
        $this->assertSame('SCHEDULED', $match->status);
        $this->assertNull($match->home_score);
    }
}
