<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\ImportRun;
use App\Models\League;
use App\Models\Team;
use App\Services\FootballData\FootballDataService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TheSportsDbLeaguesImportTest extends TestCase
{
    use RefreshDatabase;

    private string $cachePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cachePath = sys_get_temp_dir().'/prono-tsdb-leagues-'.spl_object_hash($this);
        config([
            'imports.thesportsdb.enabled' => true,
            'imports.thesportsdb.base_url' => 'https://www.thesportsdb.com/api/v1/json',
            'imports.thesportsdb.api_key' => '123',
            'imports.thesportsdb.pause_ms' => 0,
            'imports.thesportsdb.retry_pause_ms' => 0,
            'imports.thesportsdb.cache_path' => $this->cachePath,
            'imports.thesportsdb.fixture_leagues' => [
                'EL1' => [
                    'id' => 4396,
                    'season' => '2026-2027',
                    'rounds' => 20,
                    'code' => 'EL1',
                    'name' => 'League One',
                    'country' => 'England',
                    'team_aliases' => [
                        'Cambridge United' => 'Cambridge',
                        'Peterborough United' => 'Peterboro',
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

    public function test_upcoming_matches_are_imported_with_aliases_and_without_duplicates(): void
    {
        $footballData = app(FootballDataService::class);
        $league = League::create([
            'name' => 'League One',
            'code' => 'EL1',
            'country' => 'England',
            'tier' => '3',
            'is_active' => true,
        ]);
        $footballData->resolveTeam('Cambridge', $league);
        $footballData->resolveTeam('Peterboro', $league);
        $footballData->resolveTeam('Reading FC', $league);
        $footballData->resolveTeam('Blackpool FC', $league);
        $this->assertSame(4, Team::count());

        $kickoffOne = CarbonImmutable::now('UTC')->addDay()->setTime(15, 0);
        $kickoffTwo = CarbonImmutable::now('UTC')->addDays(2)->setTime(19, 45);

        Http::fake([
            'www.thesportsdb.com/api/v1/json/123/eventsnextleague.php*' => Http::response([
                'events' => [[
                    'idEvent' => 'next-e1',
                    'intRound' => '20',
                    'strHomeTeam' => 'Cambridge United',
                    'strAwayTeam' => 'Peterborough United',
                    'strTimestamp' => $kickoffOne->format('Y-m-d\TH:i:s'),
                ]],
            ]),
            'www.thesportsdb.com/api/v1/json/123/eventsround.php*' => Http::response([
                'events' => [
                    [
                        'idEvent' => 'e1',
                        'strHomeTeam' => 'Cambridge United',
                        'strAwayTeam' => 'Peterborough United',
                        'idHomeTeam' => '100',
                        'idAwayTeam' => '200',
                        'strTimestamp' => $kickoffOne->format('Y-m-d\TH:i:s'),
                        'dateEvent' => $kickoffOne->format('Y-m-d'),
                        'intRound' => '20',
                        'strStatus' => 'NS',
                    ],
                    [
                        'idEvent' => 'e2',
                        'strHomeTeam' => 'Reading',
                        'strAwayTeam' => 'Blackpool',
                        'idHomeTeam' => '101',
                        'idAwayTeam' => '201',
                        'strTimestamp' => $kickoffTwo->format('Y-m-d\TH:i:s'),
                        'dateEvent' => $kickoffTwo->format('Y-m-d'),
                        'intRound' => '20',
                        'strStatus' => 'NS',
                    ],
                ],
            ]),
        ]);

        $this->artisan('oracle:import-thesportsdb-leagues', ['--league' => ['EL1']])
            ->assertExitCode(0);

        $this->assertSame(2, FootballMatch::where('data_source', 'thesportsdb')->count());
        $this->assertSame(2, FootballMatch::where('status', 'SCHEDULED')->count());

        $first = FootballMatch::where('external_id', 'thesportsdb:e1')->firstOrFail();
        $this->assertSame('Cambridge', $first->homeTeam->name);
        $this->assertSame('Peterboro', $first->awayTeam->name);
        $this->assertSame($kickoffOne->format('Y-m-d H:i:s'), $first->match_date_utc->format('Y-m-d H:i:s'));
        $this->assertNull($first->home_score);
        $this->assertNull($first->away_score);

        $second = FootballMatch::where('external_id', 'thesportsdb:e2')->firstOrFail();
        $this->assertSame('Reading FC', $second->homeTeam->name);
        $this->assertSame('Blackpool FC', $second->awayTeam->name);

        $this->assertSame(4, Team::count(), 'Les alias ne doivent pas créer de nouvelles équipes.');
        $this->assertDatabaseMissing('teams', ['name' => 'Cambridge United']);
        $this->assertDatabaseMissing('teams', ['name' => 'Peterborough United']);

        $this->artisan('oracle:import-thesportsdb-leagues', ['--league' => ['EL1']])
            ->assertExitCode(0);

        $this->assertSame(2, FootballMatch::count(), 'Une seconde exécution ne doit pas dupliquer les matchs.');
        $this->assertSame(4, Team::count(), 'Une seconde exécution ne doit pas dupliquer les équipes.');
        $this->assertSame(2, ImportRun::where('source', 'thesportsdb')->where('scope', 'league-fixtures')->count());
    }
}
