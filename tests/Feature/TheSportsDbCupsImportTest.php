<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\ProviderEntityMap;
use App\Services\FootballData\FootballDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TheSportsDbCupsImportTest extends TestCase
{
    use RefreshDatabase;

    private string $cachePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cachePath = sys_get_temp_dir().'/prono-tsdb-'.spl_object_hash($this);
        config([
            'imports.thesportsdb.enabled' => true,
            'imports.thesportsdb.base_url' => 'https://www.thesportsdb.com/api/v1/json',
            'imports.thesportsdb.api_key' => '123',
            'imports.thesportsdb.pause_ms' => 0,
            'imports.thesportsdb.retry_pause_ms' => 0,
            'imports.thesportsdb.cache_path' => $this->cachePath,
            'imports.thesportsdb.cups' => [
                'CDR' => [
                    'id' => 4483,
                    'season' => '2026-2027',
                    'rounds' => [32],
                    'code' => 'CDR',
                    'name' => 'Copa del Rey',
                    'country' => 'Spain',
                    'team_aliases' => [
                        'Real Zaragoza' => 'Zaragoza',
                        'Barcelona' => 'FC Barcelona',
                    ],
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cachePath);
        parent::tearDown();
    }

    public function test_cup_fixtures_are_imported_without_duplicating_an_existing_odds_match(): void
    {
        $footballData = app(FootballDataService::class);
        $existing = $footballData->ingestMatchRecord([
            'external_id' => 'the-odds-api:existing-cdr',
            'league_code' => 'CDR',
            'league_name' => 'Copa del Rey',
            'country' => 'Spain',
            'season' => '2026-2027',
            'season_year_start' => 2026,
            'season_year_end' => 2027,
            'home_team' => 'Zaragoza',
            'away_team' => 'FC Barcelona',
            'date' => '2026-12-15T20:00:00Z',
            'status' => 'SCHEDULED',
        ], 'the-odds-api');
        $liveKickoff = now('UTC')->subMinutes(30);
        $existingLive = $footballData->ingestMatchRecord([
            'external_id' => 'the-odds-api:existing-live-cdr',
            'league_code' => 'CDR',
            'league_name' => 'Copa del Rey',
            'country' => 'Spain',
            'season' => '2026-2027',
            'season_year_start' => 2026,
            'season_year_end' => 2027,
            'home_team' => 'Antequera',
            'away_team' => 'Villarreal',
            'date' => $liveKickoff->toIso8601String(),
            'status' => 'FINISHED',
            'home_score' => 0,
            'away_score' => 2,
        ], 'the-odds-api');

        Http::fake([
            'www.thesportsdb.com/api/v1/json/123/eventsround.php*' => Http::response([
                'events' => [
                    [
                        'idEvent' => 'e1',
                        'strHomeTeam' => 'Real Zaragoza',
                        'strAwayTeam' => 'Barcelona',
                        'idHomeTeam' => '100',
                        'idAwayTeam' => '200',
                        'strTimestamp' => '2026-12-15T20:00:00',
                        'dateEvent' => '2026-12-15',
                        'intRound' => '32',
                        'strStatus' => 'NS',
                    ],
                    [
                        'idEvent' => 'e2',
                        'strHomeTeam' => 'CE Europa',
                        'strAwayTeam' => 'Málaga',
                        'idHomeTeam' => '101',
                        'idAwayTeam' => '201',
                        'strTimestamp' => '2026-12-15T18:00:00',
                        'dateEvent' => '2026-12-15',
                        'intRound' => '32',
                        'strStatus' => 'FT',
                        'intHomeScore' => '1',
                        'intAwayScore' => '0',
                    ],
                    [
                        'idEvent' => 'e3',
                        'strHomeTeam' => 'FC Andorra',
                        'strAwayTeam' => 'Tenerife',
                        'idHomeTeam' => '102',
                        'idAwayTeam' => '202',
                        'strTimestamp' => '2026-12-17T18:00:00',
                        'dateEvent' => '2026-12-17',
                        'intRound' => '32',
                        'strStatus' => 'NS',
                    ],
                    [
                        'idEvent' => 'e4',
                        'strHomeTeam' => 'Antequera',
                        'strAwayTeam' => 'Villarreal',
                        'idHomeTeam' => '103',
                        'idAwayTeam' => '203',
                        'strTimestamp' => $liveKickoff->format('Y-m-d\TH:i:s'),
                        'dateEvent' => $liveKickoff->format('Y-m-d'),
                        'intRound' => '32',
                        'strStatus' => '2nd Half',
                        'intHomeScore' => '0',
                        'intAwayScore' => '0',
                    ],
                ],
            ]),
        ]);

        $this->artisan('oracle:import-thesportsdb-cups', ['--league' => ['CDR']])
            ->assertExitCode(0);

        $this->assertSame(4, FootballMatch::count());
        $this->assertSame('the-odds-api', $existing->fresh()->data_source);
        $this->assertDatabaseHas('provider_entity_maps', [
            'entity_type' => 'match',
            'provider' => 'thesportsdb',
            'external_id' => 'thesportsdb:e1',
            'internal_id' => $existing->id,
        ]);
        $this->assertDatabaseHas('provider_entity_maps', [
            'entity_type' => 'match',
            'provider' => 'thesportsdb',
            'external_id' => 'thesportsdb:e4',
            'internal_id' => $existingLive->id,
        ]);

        $scheduled = FootballMatch::where('data_source', 'thesportsdb')
            ->where('external_id', 'thesportsdb:e3')
            ->firstOrFail();
        $this->assertSame('SCHEDULED', $scheduled->status);
        $this->assertSame('2026-12-17 18:00:00', $scheduled->match_date_utc->format('Y-m-d H:i:s'));

        $finished = FootballMatch::where('external_id', 'thesportsdb:e2')->firstOrFail();
        $this->assertSame('FINISHED', $finished->status);
        $this->assertSame([1, 0], [$finished->home_score, $finished->away_score]);

        $live = $existingLive->fresh();
        $this->assertSame('LIVE', $live->status, 'Un score partiel publié pendant la seconde mi-temps ne signifie pas que le match est fini.');
        $this->assertSame([0, 0], [$live->home_score, $live->away_score]);

        $this->artisan('oracle:import-thesportsdb-cups', ['--league' => ['CDR']])
            ->assertExitCode(0);
        $this->assertSame(4, FootballMatch::count(), 'Une seconde exécution ne doit pas dupliquer les matchs.');
    }

    public function test_stale_extra_time_or_penalty_status_is_marked_finished(): void
    {
        $kickoff = now('UTC')->subHours(6);

        Http::fake([
            'www.thesportsdb.com/api/v1/json/123/eventsround.php*' => Http::response([
                'events' => [
                    [
                        'idEvent' => 'stale-et',
                        'strHomeTeam' => 'Cádiz',
                        'strAwayTeam' => 'Sporting de Gijón',
                        'idHomeTeam' => '300',
                        'idAwayTeam' => '400',
                        'strTimestamp' => $kickoff->format('Y-m-d\TH:i:s'),
                        'dateEvent' => $kickoff->format('Y-m-d'),
                        'intRound' => '32',
                        'strStatus' => 'ET',
                        'intHomeScore' => '2',
                        'intAwayScore' => '4',
                    ],
                    [
                        'idEvent' => 'stale-p',
                        'strHomeTeam' => 'FC Andorra',
                        'strAwayTeam' => 'Tenerife',
                        'idHomeTeam' => '301',
                        'idAwayTeam' => '401',
                        'strTimestamp' => $kickoff->format('Y-m-d\TH:i:s'),
                        'dateEvent' => $kickoff->format('Y-m-d'),
                        'intRound' => '32',
                        'strStatus' => 'P',
                        'intHomeScore' => '1',
                        'intAwayScore' => '1',
                    ],
                ],
            ]),
        ]);

        $this->artisan('oracle:import-thesportsdb-cups', ['--league' => ['CDR']])
            ->assertExitCode(0);

        $extraTime = FootballMatch::where('external_id', 'thesportsdb:stale-et')->firstOrFail();
        $this->assertSame('FINISHED', $extraTime->status);
        $this->assertSame([2, 4], [$extraTime->home_score, $extraTime->away_score]);

        $penalties = FootballMatch::where('external_id', 'thesportsdb:stale-p')->firstOrFail();
        $this->assertSame('FINISHED', $penalties->status);
        $this->assertSame([1, 1], [$penalties->home_score, $penalties->away_score]);
    }

    public function test_live_cup_match_gets_its_final_status_and_score(): void
    {
        $footballData = app(FootballDataService::class);
        $kickoff = now('UTC')->subHour();
        $existing = $footballData->ingestMatchRecord([
            'external_id' => 'the-odds-api:live-cdr',
            'league_code' => 'CDR',
            'league_name' => 'Copa del Rey',
            'country' => 'Spain',
            'season' => '2026-2027',
            'season_year_start' => 2026,
            'season_year_end' => 2027,
            'home_team' => 'Zaragoza',
            'away_team' => 'FC Barcelona',
            'date' => $kickoff->toIso8601String(),
            'status' => 'LIVE',
            'home_score' => 0,
            'away_score' => 1,
        ], 'the-odds-api');

        Http::fake([
            'www.thesportsdb.com/api/v1/json/123/eventsround.php*' => Http::response([
                'events' => [[
                    'idEvent' => 'live-e1',
                    'strHomeTeam' => 'Real Zaragoza',
                    'strAwayTeam' => 'Barcelona',
                    'idHomeTeam' => '100',
                    'idAwayTeam' => '200',
                    'strTimestamp' => $kickoff->format('Y-m-d\TH:i:s'),
                    'dateEvent' => $kickoff->format('Y-m-d'),
                    'intRound' => '32',
                    'strStatus' => 'FT',
                    'intHomeScore' => '0',
                    'intAwayScore' => '3',
                ]],
            ]),
        ]);

        $this->artisan('oracle:import-thesportsdb-cups', ['--league' => ['CDR'], '--live' => true])
            ->assertExitCode(0);

        $fresh = $existing->fresh();
        $this->assertSame('FINISHED', $fresh->status);
        $this->assertSame([0, 3], [$fresh->home_score, $fresh->away_score]);
    }
}
