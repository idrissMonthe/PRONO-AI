<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\OddsSnapshot;
use App\Models\SystemAlert;
use App\Services\FootballData\FootballDataService;
use App\Services\Odds\TheOddsApiService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TheOddsApiSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config()->set('services.the_odds_api.api_key', 'test-odds-api-key');
        config()->set('services.the_odds_api.base_url', 'https://api.the-odds-api.com/v4');
        config()->set('services.the_odds_api.regions', 'eu');
        config()->set('services.the_odds_api.bookmakers', ['pinnacle']);
        config()->set('services.the_odds_api.markets', ['h2h', 'totals', 'spreads']);
    }

    public function test_automatic_odds_sync_includes_champions_league_events_and_records_real_odds(): void
    {
        $this->assertSame('soccer_uefa_champs_league', config('services.the_odds_api.sports.CL'));
        $kickoff = now('Africa/Douala')->addDay()->setTime(20, 0);
        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'odds-api-cl-match',
            'home_team' => 'Paris Saint-Germain',
            'away_team' => 'FC Bayern München',
            'date' => $kickoff->copy()->utc()->toIso8601String(),
            'league_code' => 'CL',
            'league_name' => 'UEFA Champions League',
            'country' => 'Europe',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data.org');
        $this->assertInstanceOf(FootballMatch::class, $match);

        $event = [
                'id' => 'event-1',
                'commence_time' => $kickoff->copy()->utc()->toIso8601String(),
                'home_team' => 'Paris Saint-Germain',
                'away_team' => 'FC Bayern München',
                'bookmakers' => [[
                    'key' => 'pinnacle',
                    'title' => 'Pinnacle',
                    'markets' => [
                        [
                            'key' => 'h2h',
                            'last_update' => now()->utc()->toIso8601String(),
                            'outcomes' => [
                                ['name' => 'Paris Saint-Germain', 'price' => 2.1],
                                ['name' => 'FC Bayern München', 'price' => 3.2],
                                ['name' => 'Draw', 'price' => 3.4],
                            ],
                        ],
                        [
                            'key' => 'totals',
                            'last_update' => now()->utc()->toIso8601String(),
                            'outcomes' => [
                                ['name' => 'Over', 'point' => 2.5, 'price' => 1.95],
                                ['name' => 'Under', 'point' => 2.5, 'price' => 1.85],
                            ],
                        ],
                        [
                            'key' => 'spreads',
                            'last_update' => now()->utc()->toIso8601String(),
                            'outcomes' => [
                                ['name' => 'Paris Saint-Germain', 'point' => -0.5, 'price' => 2.05],
                                ['name' => 'FC Bayern München', 'point' => 0.5, 'price' => 1.80],
                            ],
                        ],
                    ],
                ]],
            ];
        Http::fake(fn ($request) => str_contains($request->url(), '/soccer_uefa_champs_league/odds')
            ? Http::response([$event])
            : Http::response([]));

        $result = app(TheOddsApiService::class)->sync(
            $kickoff->toDateString(),
            $kickoff->toDateString()
        );

        $this->assertSame(1, $result['matched']);
        $this->assertSame(7, OddsSnapshot::where('match_id', $match->id)->count());
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'source' => 'the-odds-api',
            'selection' => 'HOME',
            'decimal_odds' => 2.1,
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'OVER',
            'line' => 2.5,
            'decimal_odds' => 1.95,
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'HOME',
            'line' => -0.5,
            'decimal_odds' => 2.05,
        ]);
        $clRequest = Http::recorded()->first(
            fn (array $recorded): bool => str_contains($recorded[0]->url(), '/soccer_uefa_champs_league/odds')
        );
        $this->assertNotNull($clRequest);
        $request = $clRequest[0];
        $this->assertStringContainsString('/soccer_uefa_champs_league/odds', $request->url());
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
        $this->assertArrayHasKey('commenceTimeTo', $query);
        $this->assertSame('test-odds-api-key', $query['apiKey']);
    }

    public function test_advanced_team_name_resolution_matches_canonical_divergences_and_records_alias(): void
    {
        config()->set('services.the_odds_api.sports.PD', 'soccer_spain_la_liga');
        $kickoff = now('Africa/Douala')->addDays(2)->setTime(21, 0);

        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'odds-api-bilbao-match',
            'home_team' => 'Athletic Club',
            'away_team' => 'Real Betis Balompié',
            'date' => $kickoff->copy()->utc()->toIso8601String(),
            'league_code' => 'PD',
            'league_name' => 'Primera Division',
            'country' => 'Spain',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data.org');

        $event = [
            'id' => 'event-la-liga-1',
            'commence_time' => $kickoff->copy()->utc()->toIso8601String(),
            'home_team' => 'Athletic Bilbao',
            'away_team' => 'Real Betis',
            'bookmakers' => [[
                'key' => 'pinnacle',
                'title' => 'Pinnacle',
                'markets' => [
                    [
                        'key' => 'h2h',
                        'last_update' => now()->utc()->toIso8601String(),
                        'outcomes' => [
                            ['name' => 'Athletic Bilbao', 'price' => 1.95],
                            ['name' => 'Real Betis', 'price' => 4.20],
                            ['name' => 'Draw', 'price' => 3.40],
                        ],
                    ],
                ],
            ]],
        ];

        Http::fake([
            '*/soccer_spain_la_liga/odds*' => Http::response([$event]),
            '*' => Http::response([]),
        ]);

        $result = app(TheOddsApiService::class)->sync(
            $kickoff->toDateString(),
            $kickoff->toDateString()
        );

        $this->assertSame(1, $result['matched']);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'HOME',
            'decimal_odds' => 1.95,
        ]);
        $this->assertDatabaseHas('team_aliases', [
            'team_id' => $match->home_team_id,
            'alias' => 'Athletic Bilbao',
        ]);
        $this->assertDatabaseHas('team_aliases', [
            'team_id' => $match->away_team_id,
            'alias' => 'Real Betis',
        ]);
    }

    public function test_event_level_btts_odds_are_stored_with_bookmaker_price(): void
    {
        config()->set('services.the_odds_api.sports.PD', 'soccer_spain_la_liga');
        config()->set('services.the_odds_api.event_markets', 'btts,team_totals');
        config()->set('services.the_odds_api.event_market_max_events', 5);

        $kickoff = now('Africa/Douala')->addDays(3)->setTime(21, 0);
        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'odds-api-btts-match',
            'home_team' => 'Sevilla FC',
            'away_team' => 'Valencia CF',
            'date' => $kickoff->copy()->utc()->toIso8601String(),
            'league_code' => 'PD',
            'league_name' => 'Primera Division',
            'country' => 'Spain',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data.org');

        $event = [
            'id' => 'event-btts-1',
            'commence_time' => $kickoff->copy()->utc()->toIso8601String(),
            'home_team' => 'Sevilla FC',
            'away_team' => 'Valencia CF',
            'bookmakers' => [[
                'key' => 'pinnacle',
                'title' => 'Pinnacle',
                'markets' => [[
                    'key' => 'h2h',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Sevilla FC', 'price' => 2.30],
                        ['name' => 'Valencia CF', 'price' => 3.10],
                        ['name' => 'Draw', 'price' => 3.20],
                    ],
                ]],
            ]],
        ];

        $eventOdds = [
            'id' => 'event-btts-1',
            'bookmakers' => [[
                'key' => 'pinnacle',
                'title' => 'Pinnacle',
                'markets' => [[
                    'key' => 'btts',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Yes', 'price' => 1.72],
                        ['name' => 'No', 'price' => 2.05],
                    ],
                ], [
                    'key' => 'team_totals',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Over', 'description' => 'Sevilla FC', 'point' => 1.5, 'price' => 2.05],
                        ['name' => 'Under', 'description' => 'Sevilla FC', 'point' => 1.5, 'price' => 1.78],
                    ],
                ]],
            ]],
        ];

        Http::fake([
            '*/events/event-btts-1/odds*' => Http::response($eventOdds),
            '*/soccer_spain_la_liga/odds*' => Http::response([$event]),
            '*' => Http::response([]),
        ]);

        $result = app(TheOddsApiService::class)->sync(
            $kickoff->toDateString(),
            $kickoff->toDateString()
        );

        $this->assertSame(1, $result['matched']);
        $this->assertSame(2, $result['event_markets']['btts']);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'YES',
            'decimal_odds' => 1.72,
            'source' => 'the-odds-api',
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'NO',
            'decimal_odds' => 2.05,
            'source' => 'the-odds-api',
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'HOME_OVER',
            'line' => 1.5,
            'decimal_odds' => 2.05,
            'source' => 'the-odds-api',
        ]);
    }

    public function test_first_half_markets_are_imported_for_published_prediction_markets(): void
    {
        config()->set('services.the_odds_api.sports.PD', 'soccer_spain_la_liga');
        config()->set('services.the_odds_api.event_markets', 'totals_h1,h2h_h1');
        config()->set('services.the_odds_api.event_market_max_events', 5);

        $kickoff = now('Africa/Douala')->addDays(4)->setTime(21, 0);
        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'odds-api-halftime-match',
            'home_team' => 'Villarreal CF',
            'away_team' => 'Real Sociedad',
            'date' => $kickoff->copy()->utc()->toIso8601String(),
            'league_code' => 'PD',
            'league_name' => 'Primera Division',
            'country' => 'Spain',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data.org');

        $event = [
            'id' => 'event-halftime-1',
            'commence_time' => $kickoff->copy()->utc()->toIso8601String(),
            'home_team' => 'Villarreal CF',
            'away_team' => 'Real Sociedad',
            'bookmakers' => [[
                'key' => 'pinnacle',
                'title' => 'Pinnacle',
                'markets' => [[
                    'key' => 'h2h',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Villarreal CF', 'price' => 2.20],
                        ['name' => 'Real Sociedad', 'price' => 3.30],
                        ['name' => 'Draw', 'price' => 3.10],
                    ],
                ]],
            ]],
        ];

        $eventOdds = [
            'id' => 'event-halftime-1',
            'home_team' => 'Villarreal CF',
            'away_team' => 'Real Sociedad',
            'bookmakers' => [[
                'key' => 'pinnacle',
                'title' => 'Pinnacle',
                'markets' => [[
                    'key' => 'totals_h1',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Over', 'point' => 0.5, 'price' => 1.55],
                        ['name' => 'Under', 'point' => 0.5, 'price' => 2.45],
                    ],
                ], [
                    'key' => 'h2h_h1',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Villarreal CF', 'price' => 3.40],
                        ['name' => 'Draw', 'price' => 2.10],
                        ['name' => 'Real Sociedad', 'price' => 4.10],
                    ],
                ]],
            ]],
        ];

        Http::fake([
            '*/events/event-halftime-1/odds*' => Http::response($eventOdds),
            '*/soccer_spain_la_liga/odds*' => Http::response([$event]),
            '*' => Http::response([]),
        ]);

        $result = app(TheOddsApiService::class)->sync(
            $kickoff->toDateString(),
            $kickoff->toDateString()
        );

        $this->assertSame(1, $result['matched']);
        $this->assertDatabaseHas('markets', ['code' => 'half_time_totals']);
        $this->assertDatabaseHas('markets', ['code' => 'half_time_result']);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'OVER',
            'line' => 0.5,
            'decimal_odds' => 1.55,
            'source' => 'the-odds-api',
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'DRAW',
            'decimal_odds' => 2.10,
            'source' => 'the-odds-api',
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'AWAY',
            'decimal_odds' => 4.10,
            'source' => 'the-odds-api',
        ]);
    }

    public function test_missing_event_market_is_taken_from_the_next_bookmaker(): void
    {
        config()->set('services.the_odds_api.sports.PD', 'soccer_spain_la_liga');
        config()->set('services.the_odds_api.bookmakers', ['pinnacle', 'bet365']);
        config()->set('services.the_odds_api.event_markets', 'btts,team_totals');
        config()->set('services.the_odds_api.event_market_max_events', 5);

        $kickoff = now('Africa/Douala')->addDays(5)->setTime(21, 0);
        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'odds-api-fallback-match',
            'home_team' => 'Getafe CF',
            'away_team' => 'Celta Vigo',
            'date' => $kickoff->copy()->utc()->toIso8601String(),
            'league_code' => 'PD',
            'league_name' => 'Primera Division',
            'country' => 'Spain',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data.org');

        $event = [
            'id' => 'event-fallback-1',
            'commence_time' => $kickoff->copy()->utc()->toIso8601String(),
            'home_team' => 'Getafe CF',
            'away_team' => 'Celta Vigo',
            'bookmakers' => [[
                'key' => 'pinnacle',
                'title' => 'Pinnacle',
                'markets' => [[
                    'key' => 'h2h',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Getafe CF', 'price' => 2.40],
                        ['name' => 'Celta Vigo', 'price' => 3.00],
                        ['name' => 'Draw', 'price' => 3.10],
                    ],
                ]],
            ]],
        ];

        $eventOdds = [
            'id' => 'event-fallback-1',
            'home_team' => 'Getafe CF',
            'away_team' => 'Celta Vigo',
            'bookmakers' => [[
                'key' => 'pinnacle',
                'title' => 'Pinnacle',
                'markets' => [[
                    'key' => 'btts',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Yes', 'price' => 1.85],
                        ['name' => 'No', 'price' => 1.95],
                    ],
                ]],
            ], [
                'key' => 'bet365',
                'title' => 'Bet365',
                'markets' => [[
                    'key' => 'team_totals',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Over', 'description' => 'Getafe CF', 'point' => 1.5, 'price' => 2.20],
                        ['name' => 'Under', 'description' => 'Getafe CF', 'point' => 1.5, 'price' => 1.65],
                    ],
                ]],
            ]],
        ];

        Http::fake([
            '*/events/event-fallback-1/odds*' => Http::response($eventOdds),
            '*/soccer_spain_la_liga/odds*' => Http::response([$event]),
            '*' => Http::response([]),
        ]);

        $result = app(TheOddsApiService::class)->sync(
            $kickoff->toDateString(),
            $kickoff->toDateString()
        );

        $this->assertSame(1, $result['matched']);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'YES',
            'decimal_odds' => 1.85,
            'source' => 'the-odds-api',
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'selection' => 'HOME_OVER',
            'line' => 1.5,
            'decimal_odds' => 2.20,
            'source' => 'the-odds-api',
        ]);
        $this->assertDatabaseHas('bookmakers', ['code' => 'bet365']);
    }

    public function test_sync_is_skipped_and_alert_is_raised_when_remaining_credits_are_too_low(): void
    {
        config()->set('services.the_odds_api.enabled', true);
        config()->set('services.the_odds_api.sports', ['PD' => 'soccer_spain_la_liga']);
        config()->set('services.the_odds_api.min_remaining_credits', 100);

        Http::fake([
            '*/v4/sports?*' => Http::response([], 200, ['x-requests-remaining' => '40']),
            '*' => Http::response([], 500),
        ]);

        $this->artisan('oracle:sync-odds')->assertSuccessful();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/soccer_'));
        $this->assertDatabaseHas('system_alerts', [
            'key' => 'provider.the-odds-api.quota_low',
            'status' => 'open',
            'severity' => 'warning',
        ]);
    }

    public function test_sync_runs_and_resolves_quota_alert_when_remaining_credits_are_enough(): void
    {
        config()->set('services.the_odds_api.enabled', true);
        config()->set('services.the_odds_api.sports', ['PD' => 'soccer_spain_la_liga']);
        config()->set('services.the_odds_api.min_remaining_credits', 100);
        SystemAlert::raise('provider.the-odds-api.quota_low', 'Ancienne alerte', 'warning', 'the-odds-api');

        Http::fake([
            '*/v4/sports?*' => Http::response([], 200, ['x-requests-remaining' => '400']),
            '*/soccer_spain_la_liga/odds*' => Http::response([]),
            '*' => Http::response([], 500),
        ]);

        $this->artisan('oracle:sync-odds')->assertSuccessful();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/soccer_spain_la_liga/odds'));
        $this->assertSame(0, SystemAlert::where('key', 'provider.the-odds-api.quota_low')->where('status', 'open')->count());
    }

    public function test_added_leagues_have_their_odds_api_sport_key(): void
    {
        $this->assertSame('soccer_england_league1', config('services.the_odds_api.sports.EL1'));
        $this->assertSame('soccer_england_league2', config('services.the_odds_api.sports.EL2'));
        $this->assertSame('soccer_italy_serie_b', config('services.the_odds_api.sports.SB'));
        $this->assertSame('soccer_france_ligue_two', config('services.the_odds_api.sports.FL2'));
    }

    public function test_league_one_and_ligue_two_events_store_real_odds(): void
    {
        config()->set('services.the_odds_api.sports', [
            'EL1' => 'soccer_england_league1',
            'FL2' => 'soccer_france_ligue_two',
        ]);
        config()->set('services.the_odds_api.event_markets', '');

        $matches = [];
        foreach ([
            ['EL1', 'League One', 'England', 'Barnsley', 'Wigan Athletic'],
            ['FL2', 'Ligue 2', 'France', 'Stade de Reims', 'Amiens SC'],
        ] as [$code, $name, $country, $home, $away]) {
            $kickoff = now('Africa/Douala')->addDay()->setTime(20, 0);
            $matches[$code] = [
                'kickoff' => $kickoff,
                'match' => app(FootballDataService::class)->ingestMatchRecord([
                    'external_id' => 'odds-api-'.$code.'-match',
                    'home_team' => $home,
                    'away_team' => $away,
                    'date' => $kickoff->copy()->utc()->toIso8601String(),
                    'league_code' => $code,
                    'league_name' => $name,
                    'country' => $country,
                    'season' => '2026-2027',
                    'status' => 'SCHEDULED',
                ], 'football-data-uk'),
                'home' => $home,
                'away' => $away,
            ];
        }

        $events = [];
        foreach ($matches as $code => $data) {
            $events['/'.$code.'/'] = [[
                'id' => 'event-'.$code,
                'commence_time' => $data['kickoff']->copy()->utc()->toIso8601String(),
                'home_team' => $data['home'],
                'away_team' => $data['away'],
                'bookmakers' => [[
                    'key' => 'pinnacle',
                    'title' => 'Pinnacle',
                    'markets' => [[
                        'key' => 'h2h',
                        'last_update' => now()->utc()->toIso8601String(),
                        'outcomes' => [
                            ['name' => $data['home'], 'price' => 2.10],
                            ['name' => 'Draw', 'price' => 3.40],
                            ['name' => $data['away'], 'price' => 3.30],
                        ],
                    ]],
                ]],
            ]];
        }

        Http::fake(function ($request) use ($events) {
            if (str_contains($request->url(), 'soccer_england_league1/odds')) {
                return Http::response($events['/EL1/']);
            }
            if (str_contains($request->url(), 'soccer_france_ligue_two/odds')) {
                return Http::response($events['/FL2/']);
            }

            return Http::response([]);
        });

        $result = app(TheOddsApiService::class)->sync();

        $this->assertSame(2, $result['matched']);
        foreach (['EL1', 'FL2'] as $code) {
            $match = $matches[$code]['match'];
            $this->assertSame(3, OddsSnapshot::where('match_id', $match->id)->where('source', 'the-odds-api')->count());
            $this->assertDatabaseHas('odds_snapshots', [
                'match_id' => $match->id,
                'selection' => 'HOME',
                'decimal_odds' => 2.10,
            ]);
        }
    }

    public function test_configured_team_aliases_match_abbreviated_internal_names(): void
    {
        config()->set('services.the_odds_api.sports', ['EL1' => 'soccer_england_league1']);
        config()->set('services.the_odds_api.event_markets', '');

        $kickoff = now('Africa/Douala')->addDay()->setTime(20, 0);
        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'odds-api-el1-alias-match',
            'home_team' => 'Peterboro',
            'away_team' => 'Burton',
            'date' => $kickoff->copy()->utc()->toIso8601String(),
            'league_code' => 'EL1',
            'league_name' => 'League One',
            'country' => 'England',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data-uk');

        Http::fake([
            '*/soccer_england_league1/odds*' => Http::response([[
                'id' => 'event-el1-alias',
                'commence_time' => $kickoff->copy()->utc()->toIso8601String(),
                'home_team' => 'Peterborough United',
                'away_team' => 'Burton Albion',
                'bookmakers' => [[
                    'key' => 'pinnacle',
                    'title' => 'Pinnacle',
                    'markets' => [[
                        'key' => 'h2h',
                        'last_update' => now()->utc()->toIso8601String(),
                        'outcomes' => [
                            ['name' => 'Peterborough United', 'price' => 2.10],
                            ['name' => 'Draw', 'price' => 3.40],
                            ['name' => 'Burton Albion', 'price' => 3.30],
                        ],
                    ]],
                ]],
            ]]),
            '*' => Http::response([]),
        ]);

        $result = app(TheOddsApiService::class)->sync();

        $this->assertSame(1, $result['matched']);
        $this->assertSame(3, OddsSnapshot::where('match_id', $match->id)->where('source', 'the-odds-api')->count());
    }

    public function test_outcome_names_do_not_match_a_different_club_by_substring(): void
    {
        $service = app(TheOddsApiService::class);
        $method = new \ReflectionMethod($service, 'nameMatches');

        $this->assertTrue($method->invoke($service, 'Paris Saint-Germain Over', 'Paris Saint-Germain'));
        $this->assertFalse($method->invoke($service, 'Paris Saint-Germain', 'Paris'));
        $this->assertFalse($method->invoke($service, 'Inter Milan', 'AC Milan'));
        $this->assertTrue($method->invoke($service, 'AC Milan', 'AC Milan'));
    }
}
