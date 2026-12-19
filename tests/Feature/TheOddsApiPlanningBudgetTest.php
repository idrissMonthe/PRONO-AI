<?php

namespace Tests\Feature;

use App\Models\ModelVersion;
use App\Models\OddsSnapshot;
use App\Models\Prediction;
use App\Services\FootballData\FootballDataService;
use App\Services\Odds\TheOddsApiService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TheOddsApiPlanningBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config()->set('services.the_odds_api.api_key', 'test-odds-api-key');
        config()->set('services.the_odds_api.base_url', 'https://api.the-odds-api.com/v4');
        config()->set('services.the_odds_api.regions', 'eu');
        config()->set('services.the_odds_api.markets', ['h2h', 'totals', 'spreads']);
        config()->set('services.the_odds_api.min_remaining_credits', 100);
    }

    public function test_uecl_daily_schedule_keeps_event_markets_with_a_bounded_budget(): void
    {
        $this->assertSame(0, Artisan::call('schedule:list'));
        $lines = preg_split('/\r?\n/', Artisan::output()) ?: [];
        $ueclLine = collect($lines)->first(
            fn (string $line): bool => str_contains($line, 'soccer_uefa_europa_conference_league')
        );
        $weeklyLine = collect($lines)->first(
            fn (string $line): bool => str_contains($line, 'oracle:sync-odds')
                && ! str_contains($line, '--sport')
                && ! str_contains($line, 'soccer_uefa_europa_conference_league')
        );

        $this->assertNotNull($ueclLine, 'La tâche UECL quotidienne doit rester planifiée.');
        $this->assertStringContainsString('--sport="soccer_uefa_europa_conference_league"', $ueclLine);
        $this->assertStringContainsString('--targeted-event-markets', $ueclLine);
        $this->assertStringContainsString('--event-budget=18', $ueclLine);
        $this->assertStringContainsString('--event-horizon-hours=24', $ueclLine);
        $this->assertStringNotContainsString('--basic', $ueclLine,
            'Le sync UECL quotidien ne doit plus désactiver les marchés par événement.');
        $this->assertNotNull($weeklyLine, 'Le sync complet hebdomadaire doit rester planifié.');

        // Budget de crédits : UECL = 3 (h2h/totals/spreads) + 18 événements
        // ciblés × 1 marché = 21 crédits au maximum ; le reste est borné par
        // le garde-fou de réserve du service.
        $ueclWorstCase = 1 * count(config('services.the_odds_api.markets')) + 18;
        $weeklyWorstCase = count(config('services.the_odds_api.sports')) * count(config('services.the_odds_api.markets'))
            + (int) config('services.the_odds_api.event_market_max_events')
                * count(explode(',', (string) config('services.the_odds_api.event_markets')));
        $this->assertSame(21, $ueclWorstCase);
        $this->assertSame(91, $weeklyWorstCase, 'Le sync complet garde son plafond (17 sports × 3 + 8 × 5), Coupe de France incluse.');

        // Les marchés par événement ne sont servis que par certains bookmakers
        // de la région eu ; la liste doit rester dans un seul groupe de
        // facturation (10 bookmakers maximum = 1 région).
        $bookmakers = (array) config('services.the_odds_api.bookmakers');
        $this->assertLessThanOrEqual(10, count($bookmakers));
        $this->assertContains('onexbet', $bookmakers);
        $this->assertContains('marathonbet', $bookmakers);
    }

    public function test_quota_guard_requires_reserve_plus_estimated_run_cost(): void
    {
        $service = app(TheOddsApiService::class);
        $estimated = count(config('services.the_odds_api.sports')) * count(config('services.the_odds_api.markets'))
            + (int) config('services.the_odds_api.event_market_max_events')
                * count(explode(',', (string) config('services.the_odds_api.event_markets')));
        $this->assertSame(91, $estimated);

        $remaining = 100 + $estimated - 1;
        Http::fake([
            '*/v4/sports?*' => Http::response([], 200, ['x-requests-remaining' => (string) $remaining]),
            '*' => Http::response([], 500),
        ]);

        $result = $service->sync();

        $this->assertTrue($result['quota_blocked']);
        $this->assertSame(100 + $estimated, $result['quota_minimum']);
        $this->assertSame($estimated, $result['quota_estimated']);
        Http::assertSentCount(1);
        $this->assertStringContainsString('/v4/sports', Http::recorded()->first()[0]->url());
    }

    public function test_uecl_daily_quota_guard_blocks_below_reserve_plus_21_credits(): void
    {
        config()->set('services.the_odds_api.sports', ['UECL' => 'soccer_uefa_europa_conference_league']);
        config()->set('services.the_odds_api.event_markets', 'btts,team_totals,double_chance,totals_h1,h2h_h1');

        Http::fake([
            '*/v4/sports?*' => Http::response([], 200, ['x-requests-remaining' => '120']),
            '*' => Http::response([], 500),
        ]);

        $result = app(TheOddsApiService::class)->sync(
            null,
            null,
            false,
            ['soccer_uefa_europa_conference_league'],
            false,
            true,
            18,
            24
        );

        $this->assertTrue($result['quota_blocked']);
        $this->assertSame(121, $result['quota_minimum']);
        $this->assertSame(21, $result['quota_estimated']);
        Http::assertSentCount(1);
    }

    public function test_targeted_event_markets_only_fetch_the_published_market_within_horizon_and_budget(): void
    {
        config()->set('services.the_odds_api.sports', ['UECL' => 'soccer_uefa_europa_conference_league']);
        config()->set('services.the_odds_api.event_markets', 'btts,team_totals,double_chance,totals_h1,h2h_h1');
        config()->set('services.the_odds_api.min_remaining_credits', 0);

        $kickoffA = now('Africa/Douala')->addHours(12)->utc();
        $kickoffB = now('Africa/Douala')->addHours(13)->utc();
        $kickoffC = now('Africa/Douala')->addHours(48)->utc();
        $kickoffD = now('Africa/Douala')->addHours(12)->utc();

        $matchA = $this->createUeclMatch('Ajax', 'Getafe CF', $kickoffA, 'pred-target-a', 'double_chance');
        $matchB = $this->createUeclMatch('Gent', 'SK Brann', $kickoffB, 'pred-target-b', 'double_chance');
        $this->createUeclMatch('Pafos FC', 'Hearts', $kickoffC, 'pred-target-c', 'double_chance');
        $this->createUeclMatch('Atalanta BC', 'Mjällby AIF', $kickoffD, 'pred-target-d', '1N2');

        $events = [
            $this->event('evt-target-a', 'Ajax', 'Getafe CF', $kickoffA),
            $this->event('evt-target-b', 'Gent', 'SK Brann', $kickoffB),
            $this->event('evt-target-c', 'Pafos FC', 'Hearts', $kickoffC),
            $this->event('evt-target-d', 'Atalanta BC', 'Mjällby AIF', $kickoffD),
        ];

        $eventOdds = [
            'id' => 'evt-target-a',
            'home_team' => 'Ajax',
            'away_team' => 'Getafe CF',
            'bookmakers' => [[
                'key' => 'pinnacle',
                'title' => 'Pinnacle',
                'markets' => [[
                    'key' => 'double_chance',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => 'Ajax or Draw', 'price' => 1.25],
                        ['name' => 'Getafe CF or Draw', 'price' => 2.60],
                        ['name' => 'Ajax or Getafe CF', 'price' => 1.12],
                    ],
                ]],
            ]],
        ];

        Http::fake(function ($request) use ($events, $eventOdds) {
            $url = $request->url();
            if (str_contains($url, '/sports?') || str_ends_with(strtok($url, '?'), '/sports')) {
                return Http::response([], 200, ['x-requests-remaining' => '400']);
            }
            if (str_contains($url, '/soccer_uefa_europa_conference_league/odds')) {
                return Http::response($events);
            }
            if (str_contains($url, '/events/evt-target-a/odds')) {
                return Http::response($eventOdds);
            }
            if (str_contains($url, '/events/')) {
                return Http::response([], 500);
            }

            return Http::response([], 200);
        });

        $result = app(TheOddsApiService::class)->sync(
            null,
            null,
            false,
            ['soccer_uefa_europa_conference_league'],
            false,
            true,
            1,
            24
        );

        $eventRequests = collect(Http::recorded())
            ->map(fn (array $record) => $record[0]->url())
            ->filter(fn (string $url): bool => str_contains($url, '/events/'))
            ->values();

        $this->assertCount(1, $eventRequests, 'Un seul appel de marché par événement est autorisé par le budget.');
        $this->assertStringContainsString('/events/evt-target-a/odds', $eventRequests->first());
        parse_str((string) parse_url($eventRequests->first(), PHP_URL_QUERY), $query);
        $this->assertSame('double_chance', $query['markets'] ?? null,
            'Seul le marché par événement du pronostic publié doit être demandé.');

        $this->assertSame(3, OddsSnapshot::where('match_id', $matchA->id)
            ->whereHas('market', fn ($q) => $q->where('code', 'double_chance'))->count());
        $this->assertSame(0, OddsSnapshot::where('match_id', $matchB->id)
            ->whereHas('market', fn ($q) => $q->where('code', 'double_chance'))->count());
        $this->assertSame(3, $result['event_markets']['double_chance'] ?? 0);
    }

    private function createUeclMatch(string $home, string $away, \Carbon\Carbon $kickoff, string $hash, string $publishedMarket): \App\Models\FootballMatch
    {
        $match = app(FootballDataService::class)->ingestMatchRecord([
            'external_id' => 'uecl-budget-'.$hash,
            'home_team' => $home,
            'away_team' => $away,
            'date' => $kickoff->copy()->toIso8601String(),
            'league_code' => 'UECL',
            'league_name' => 'UEFA Europa Conference League',
            'country' => 'Europe',
            'season' => '2026-2027',
            'status' => 'SCHEDULED',
        ], 'football-data.org');
        $this->assertNotNull($match);

        Prediction::create([
            'match_id' => $match->id,
            'model_version_id' => ModelVersion::first()->id,
            'content_hash' => hash('sha256', $hash),
            'is_official' => true,
            'is_abstained' => false,
            'published_market' => $publishedMarket,
            'published_selection' => $publishedMarket === 'double_chance' ? '12' : 'home',
            'published_probability' => 0.75,
            'prob_home' => 0.55,
            'prob_draw' => 0.25,
            'prob_away' => 0.20,
            'home_lambda' => 1.6,
            'away_lambda' => 0.9,
            'truncated_residual_mass' => 0.0001,
            'derived_markets_json' => [
                '1N2' => ['home' => 0.55, 'draw' => 0.25, 'away' => 0.20],
                'double_chance' => ['1X' => 0.80, 'X2' => 0.45, '12' => 0.75],
            ],
        ]);

        return $match;
    }

    /** @return array<string, mixed> */
    private function event(string $id, string $home, string $away, \Carbon\Carbon $kickoff): array
    {
        return [
            'id' => $id,
            'commence_time' => $kickoff->copy()->toIso8601String(),
            'home_team' => $home,
            'away_team' => $away,
            'bookmakers' => [[
                'key' => 'pinnacle',
                'title' => 'Pinnacle',
                'markets' => [[
                    'key' => 'h2h',
                    'last_update' => now()->utc()->toIso8601String(),
                    'outcomes' => [
                        ['name' => $home, 'price' => 2.10],
                        ['name' => 'Draw', 'price' => 3.40],
                        ['name' => $away, 'price' => 3.30],
                    ],
                ]],
            ]],
        ];
    }
}
