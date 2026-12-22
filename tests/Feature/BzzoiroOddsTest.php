<?php

namespace Tests\Feature;

use App\Models\Bookmaker;
use App\Models\Market;
use App\Models\OddsSnapshot;
use App\Services\FootballData\FootballDataService;
use App\Services\Odds\BzzoiroOddsService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BzzoiroOddsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config()->set('services.bzzoiro.enabled', true);
        config()->set('services.bzzoiro.api_key', null);
        config()->set('services.bzzoiro.base_url', 'https://sports.bzzoiro.com/api/v2');
        config()->set('services.bzzoiro.timeout', 10);
        config()->set('services.bzzoiro.days_ahead', 7);
        config()->set('services.bzzoiro.max_events', 50);
        config()->set('services.bzzoiro.max_pages', 1);
    }

    public function test_missing_api_key_makes_no_request_and_writes_no_odds(): void
    {
        Http::fake();

        $this->artisan('oracle:sync-bzzoiro-odds')
            ->expectsOutputToContain('BZZOIRO_API_KEY absente')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, OddsSnapshot::count());
    }

    public function test_disabled_source_makes_no_request_even_with_key(): void
    {
        config()->set('services.bzzoiro.api_key', 'test-bzzoiro-key');
        config()->set('services.bzzoiro.enabled', false);
        Http::fake();

        $result = app(BzzoiroOddsService::class)->sync();

        $this->assertSame('disabled', $result['skipped']);
        Http::assertNothingSent();
        $this->assertSame(0, OddsSnapshot::count());
    }

    public function test_dry_run_does_not_write_markets_bookmakers_or_odds(): void
    {
        config()->set('services.bzzoiro.api_key', 'test-bzzoiro-key');
        $kickoff = now('Africa/Douala')->addDay()->setTime(20, 0);
        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'bzzoiro-dry-run-match',
            'home_team' => 'Getafe CF',
            'away_team' => 'Celta Vigo',
            'date' => $kickoff->copy()->utc()->toIso8601String(),
            'league_code' => 'PD',
            'league_name' => 'Primera Division',
            'country' => 'Spain',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data.org');
        $this->assertNotNull($match);

        $before = [
            'markets' => Market::count(),
            'bookmakers' => Bookmaker::count(),
            'odds' => OddsSnapshot::count(),
        ];

        Http::fake([
            '*/api/v2/events/*' => Http::response([
                'count' => 1,
                'next' => null,
                'previous' => null,
                'results' => [[
                    'id' => 777003,
                    'event_date' => $kickoff->copy()->utc()->toIso8601String(),
                    'status' => 'notstarted',
                    'home_team' => 'Getafe CF',
                    'away_team' => 'Celta Vigo',
                    'league_id' => 32,
                    'league_name' => 'La Liga',
                ]],
            ]),
            '*' => Http::response([], 404),
        ]);

        $result = app(BzzoiroOddsService::class)->sync(
            $kickoff->toDateString(),
            $kickoff->toDateString(),
            dryRun: true
        );

        $this->assertSame(1, $result['matched']);
        $this->assertSame($before['markets'], Market::count());
        $this->assertSame($before['bookmakers'], Bookmaker::count());
        $this->assertSame($before['odds'], OddsSnapshot::count());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/odds/'));
    }

    public function test_configured_source_stores_only_the_real_consensus_prices(): void
    {
        config()->set('services.bzzoiro.api_key', 'test-bzzoiro-key');
        $kickoff = now('Africa/Douala')->addDay()->setTime(21, 0);

        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'bzzoiro-match-1',
            'home_team' => 'Paris Saint-Germain',
            'away_team' => 'Olympique de Marseille',
            'date' => $kickoff->copy()->utc()->toIso8601String(),
            'league_code' => 'FL1',
            'league_name' => 'Ligue 1',
            'country' => 'France',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data.org');
        $this->assertNotNull($match);

        $updatedAt = now()->utc()->subMinutes(5)->toIso8601String();
        $row = static fn (string $market, string $outcome, float $price, ?float $line = null): array => array_filter([
            'event_id' => 777001,
            'market' => $market,
            'outcome' => $outcome,
            'line' => $line,
            'decimal_odds' => $price,
            'bookmaker_slug' => 'consensus',
            'bookmaker_name' => 'Consensus',
            'bookmaker_count' => 12,
            'is_live' => false,
            'updated_at' => $updatedAt,
        ], static fn ($value): bool => $value !== null);

        $oddsRows = [
            $row('1x2', 'HOME', 1.65),
            $row('1x2', 'DRAW', 3.90),
            $row('1x2', 'AWAY', 5.20),
            $row('over_under_25', 'over', 1.92, 2.5),
            $row('over_under_25', 'under', 1.88, 2.5),
            $row('btts', 'yes', 1.78),
            $row('btts', 'no', 2.02),
            $row('double_chance', '1X', 1.25),
            $row('asian_handicap', 'HOME', 1.95, -1.0),
            // Marché hors périmètre et ligne live : doivent être ignorés.
            $row('total_corners', 'over', 1.90, 9.5),
            array_merge($row('1x2', 'HOME', 1.40), ['is_live' => true]),
        ];

        Http::fake([
            '*/api/v2/odds/*' => Http::response([
                'count' => count($oddsRows),
                'next' => null,
                'previous' => null,
                'results' => $oddsRows,
            ]),
            '*/api/v2/events/*' => Http::response([
                'count' => 1,
                'next' => null,
                'previous' => null,
                'results' => [[
                    'id' => 777001,
                    'event_date' => $kickoff->copy()->utc()->toIso8601String(),
                    'status' => 'notstarted',
                    'home_team' => 'Paris Saint-Germain',
                    'away_team' => 'Olympique de Marseille',
                    'league_id' => 17,
                    'league_name' => 'Ligue 1',
                ]],
            ]),
            '*' => Http::response([], 404),
        ]);

        $result = app(BzzoiroOddsService::class)->sync(
            $kickoff->toDateString(),
            $kickoff->toDateString()
        );

        $this->assertTrue($result['configured']);
        $this->assertSame(1, $result['matched']);
        $this->assertSame(9, $result['snapshots']);
        $this->assertSame(9, OddsSnapshot::where('match_id', $match->id)->where('source', 'bzzoiro')->count());
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'source' => 'bzzoiro',
            'selection' => 'HOME',
            'decimal_odds' => 1.65,
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'source' => 'bzzoiro',
            'selection' => 'OVER',
            'line' => 2.5,
            'decimal_odds' => 1.92,
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'source' => 'bzzoiro',
            'selection' => 'YES',
            'decimal_odds' => 1.78,
        ]);
        $this->assertDatabaseHas('odds_snapshots', [
            'match_id' => $match->id,
            'source' => 'bzzoiro',
            'selection' => '1X',
            'decimal_odds' => 1.25,
        ]);
        $this->assertDatabaseHas('bookmakers', [
            'code' => 'bzzoiro_consensus',
            'name' => 'Bzzoiro Consensus',
        ]);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/api/v2/odds/')
            && str_contains($request->url(), 'event_id=777001')
            && str_contains($request->url(), 'is_live=false')
            && $request->hasHeader('Authorization', 'Token test-bzzoiro-key'));
    }

    public function test_event_without_published_odds_is_left_without_snapshots(): void
    {
        config()->set('services.bzzoiro.api_key', 'test-bzzoiro-key');
        $kickoff = now('Africa/Douala')->addDay()->setTime(20, 0);

        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'bzzoiro-match-2',
            'home_team' => 'Getafe CF',
            'away_team' => 'Celta Vigo',
            'date' => $kickoff->copy()->utc()->toIso8601String(),
            'league_code' => 'PD',
            'league_name' => 'Primera Division',
            'country' => 'Spain',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data.org');

        Http::fake([
            '*/api/v2/odds/*' => Http::response(['count' => 0, 'next' => null, 'previous' => null, 'results' => []]),
            '*/api/v2/events/*' => Http::response([
                'count' => 1,
                'next' => null,
                'previous' => null,
                'results' => [[
                    'id' => 777002,
                    'event_date' => $kickoff->copy()->utc()->toIso8601String(),
                    'status' => 'notstarted',
                    'home_team' => 'Getafe CF',
                    'away_team' => 'Celta Vigo',
                    'league_id' => 32,
                    'league_name' => 'La Liga',
                ]],
            ]),
            '*' => Http::response([], 404),
        ]);

        $result = app(BzzoiroOddsService::class)->sync(
            $kickoff->toDateString(),
            $kickoff->toDateString()
        );

        $this->assertSame(1, $result['matched']);
        $this->assertSame(0, $result['snapshots']);
        $this->assertSame(0, OddsSnapshot::where('match_id', $match->id)->count());
    }
}
