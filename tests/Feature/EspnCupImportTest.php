<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EspnCupImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_espn_cup_fixtures_are_imported_with_known_team_aliases(): void
    {
        Http::fake([
            'site.api.espn.com/*dates=20261217*' => Http::response([
                'events' => [
                    [
                        'id' => '401931828',
                        'date' => '2026-12-17T19:00Z',
                        'status' => ['type' => ['state' => 'pre', 'description' => 'Scheduled']],
                        'season' => ['slug' => '2026-27'],
                        'competitions' => [[
                            'notes' => [['headline' => '5th-round']],
                            'competitors' => [
                                ['homeAway' => 'home', 'score' => null, 'team' => ['displayName' => 'Uniao Leiria']],
                                ['homeAway' => 'away', 'score' => null, 'team' => ['displayName' => 'FC Porto']],
                            ],
                        ]],
                    ],
                    [
                        'id' => '401931829',
                        'date' => '2026-12-17T20:45Z',
                        'status' => ['type' => ['state' => 'pre', 'description' => 'Scheduled']],
                        'competitions' => [[
                            'notes' => [['headline' => '5th-round']],
                            'competitors' => [
                                ['homeAway' => 'home', 'score' => null, 'team' => ['displayName' => 'Benfica']],
                                ['homeAway' => 'away', 'score' => null, 'team' => ['displayName' => 'Tondela']],
                            ],
                        ]],
                    ],
                ],
            ]),
            'site.api.espn.com/*' => Http::response(['events' => []]),
        ]);

        $this->artisan('oracle:import-espn-cups', [
            '--cup' => ['TDP'],
            '--date-from' => '2026-12-17',
            '--date-to' => '2026-12-17',
        ])->assertSuccessful();

        $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league'])
            ->whereHas('league', fn ($query) => $query->where('code', 'TDP'))
            ->orderBy('match_date_utc')
            ->get();

        $this->assertCount(2, $matches);
        $this->assertSame('espn', $matches[0]->data_source);
        $this->assertSame('SCHEDULED', $matches[0]->status);
        $this->assertSame('Uniao Leiria', $matches[0]->homeTeam->name);
        $this->assertSame('FC Porto', $matches[0]->awayTeam->name);
        // Alias ESPN « Benfica » -> équipe connue qui porte l'historique.
        $this->assertSame('Sport Lisboa e Benfica', $matches[1]->homeTeam->name);
        $this->assertSame('CD Tondela', $matches[1]->awayTeam->name);
        $this->assertSame('2026-12-17 20:45:00', $matches[1]->match_date_utc->format('Y-m-d H:i:s'));
    }

    public function test_uecl_results_update_existing_the_odds_api_match(): void
    {
        $league = \App\Models\League::create([
            'code' => 'UECL', 'name' => 'UEFA Conference League', 'country' => 'Europe',
        ]);
        $season = \App\Models\Season::create([
            'league_id' => $league->id, 'name' => '2026-2027',
            'year_start' => 2026, 'year_end' => 2027, 'is_current' => true,
        ]);
        $home = \App\Models\Team::create(['league_id' => $league->id, 'name' => 'Ajax', 'short_name' => 'Ajax']);
        $away = \App\Models\Team::create(['league_id' => $league->id, 'name' => 'Getafe CF', 'short_name' => 'Getafe']);
        $existing = FootballMatch::create([
            'external_id' => 'the-odds-api:uecl-ajax-getafe',
            'data_source' => 'the-odds-api',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => '2026-12-17 20:00:00',
            'status' => 'SCHEDULED',
        ]);

        Http::fake([
            'site.api.espn.com/*uefa.europa.conf/scoreboard?dates=20261217*' => Http::response([
                'events' => [[
                    'id' => '401915731',
                    'date' => '2026-12-17T20:00Z',
                    'status' => ['type' => ['state' => 'post', 'description' => 'Full Time']],
                    'competitions' => [[
                        'competitors' => [
                            ['homeAway' => 'home', 'score' => '1', 'team' => ['displayName' => 'Ajax Amsterdam']],
                            ['homeAway' => 'away', 'score' => '2', 'team' => ['displayName' => 'Getafe']],
                        ],
                    ]],
                ]],
            ]),
            'site.api.espn.com/*' => Http::response(['events' => []]),
        ]);

        $this->artisan('oracle:import-espn-cups', [
            '--cup' => ['UECL'],
            '--date-from' => '2026-12-17',
            '--date-to' => '2026-12-17',
        ])->assertSuccessful();

        $existing->refresh();
        $this->assertSame('FINISHED', $existing->status);
        $this->assertSame(1, $existing->home_score);
        $this->assertSame(2, $existing->away_score);
        $this->assertSame('the-odds-api', $existing->data_source);
        $this->assertSame(1, FootballMatch::where('league_id', $league->id)->count());
    }

    public function test_coupe_de_france_fixtures_use_internal_team_names_and_history_dates(): void
    {
        config()->set('imports.espn_cups.competitions.CDF.history_dates', ['2025-05-24']);

        Http::fake([
            'site.api.espn.com/*fra.coupe_de_france/scoreboard?dates=20261218*' => Http::response([
                'events' => [
                    [
                        'id' => '401900001',
                        'date' => '2026-12-18T17:00Z',
                        'status' => ['type' => ['state' => 'pre', 'description' => 'Scheduled']],
                        'competitions' => [[
                            'competitors' => [
                                ['homeAway' => 'home', 'score' => null, 'team' => ['displayName' => 'Nice']],
                                ['homeAway' => 'away', 'score' => null, 'team' => ['displayName' => 'Toulouse']],
                            ],
                        ]],
                    ],
                    [
                        'id' => '401900002',
                        'date' => '2026-12-18T19:45Z',
                        'status' => ['type' => ['state' => 'pre', 'description' => 'Scheduled']],
                        'competitions' => [[
                            'competitors' => [
                                ['homeAway' => 'home', 'score' => null, 'team' => ['displayName' => 'Bayonne']],
                                ['homeAway' => 'away', 'score' => null, 'team' => ['displayName' => 'Angers']],
                            ],
                        ]],
                    ],
                ],
            ]),
            'site.api.espn.com/*fra.coupe_de_france/scoreboard?dates=20250524*' => Http::response([
                'events' => [
                    [
                        'id' => '401800001',
                        'date' => '2025-05-24T19:15Z',
                        'status' => ['type' => ['state' => 'post', 'description' => 'Final']],
                        'season' => ['slug' => '2024-25'],
                        'competitions' => [[
                            'notes' => [['headline' => 'Final']],
                            'competitors' => [
                                ['homeAway' => 'home', 'score' => '3', 'team' => ['displayName' => 'Paris Saint-Germain']],
                                ['homeAway' => 'away', 'score' => '0', 'team' => ['displayName' => 'Stade de Reims']],
                            ],
                        ]],
                    ],
                ],
            ]),
            'site.api.espn.com/*' => Http::response(['events' => []]),
        ]);

        $this->artisan('oracle:import-espn-cups', [
            '--cup' => ['CDF'],
            '--date-from' => '2026-12-18',
            '--date-to' => '2026-12-18',
            '--include-history' => true,
        ])->assertSuccessful();

        $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league'])
            ->whereHas('league', fn ($query) => $query->where('code', 'CDF'))
            ->orderBy('match_date_utc')
            ->get();

        $this->assertCount(3, $matches);
        // La date historique (finale 2025) est importée en plus de la fenêtre.
        $this->assertSame('FINISHED', $matches[0]->status);
        $this->assertSame(3, $matches[0]->home_score);
        $this->assertSame('Paris Saint-Germain FC', $matches[0]->homeTeam->name);
        $this->assertSame('Reims', $matches[0]->awayTeam->name);
        $this->assertSame('2024-2025', $matches[0]->season->name);
        $this->assertSame('OGC Nice', $matches[1]->homeTeam->name);
        $this->assertSame('Toulouse FC', $matches[1]->awayTeam->name);
        $this->assertSame('Bayonne', $matches[2]->homeTeam->name);
        $this->assertSame('Angers SCO', $matches[2]->awayTeam->name);
    }
}
