<?php

namespace Tests\Feature;

use App\Models\SystemAlert;
use App\Services\FootballData\ApiFootballService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApiFootballPauseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config()->set('services.api_football.api_key', 'test-api-football-key');
        config()->set('services.api_football.base_url', 'https://v3.football.api-sports.io');
        config()->set('services.api_football.competitions', [6]);
        config()->set('services.api_football.seasons', [2025]);
        config()->set('services.api_football.discover', true);
        config()->set('services.api_football.empty_catalog_pause_hours', 24);
    }

    public function test_empty_catalogue_pauses_provider_and_stops_league_calls(): void
    {
        Http::fake([
            'v3.football.api-sports.io/leagues*' => Http::response([
                'errors' => [],
                'paging' => ['current' => 1, 'total' => 1],
                'response' => [],
            ]),
            'v3.football.api-sports.io/fixtures*' => Http::response([
                'errors' => [],
                'paging' => ['current' => 1, 'total' => 1],
                'response' => [],
            ]),
        ]);

        $service = app(ApiFootballService::class);
        $first = $service->syncLive();

        $this->assertTrue($first['paused']);
        $this->assertTrue($service->isPaused());
        $this->assertSame(1, Http::recorded()->count(), 'Un seul appel /leagues doit être envoyé avant la pause.');
        $this->assertStringContainsString('/leagues', Http::recorded()->first()[0]->url());

        $second = $service->syncLive();
        $this->assertTrue($second['paused']);
        $this->assertSame(1, Http::recorded()->count(), 'Aucun appel ne doit être envoyé pendant la pause.');

        $fixtures = $service->syncFixtures('2026-12-17', '2026-12-18');
        $this->assertTrue($fixtures['paused']);
        $this->assertSame(1, Http::recorded()->count());

        $alert = SystemAlert::where('key', 'provider.api-football.plan-restricted')->where('status', 'open')->first();
        $this->assertNotNull($alert);
        $this->assertSame('warning', $alert->severity);
        $this->assertStringContainsString('catalogue vide', $alert->message);
        $this->assertStringContainsString('pause', $alert->message);
    }

    public function test_command_exits_cleanly_and_explains_pause_without_http_call(): void
    {
        Cache::put('api-football.plan-paused', [
            'until' => now()->addDay()->toIso8601String(),
            'reason' => 'empty_catalog',
            'hours' => 24,
        ], now()->addDay());

        Http::fake();

        $this->artisan('oracle:sync-api-football', ['--live' => true])
            ->expectsOutputToContain('API-Football : le plan actuel ne donne accès à aucune compétition')
            ->assertExitCode(0);

        $this->assertSame(0, Http::recorded()->count());
    }

    public function test_manual_catalogue_refresh_leaves_pause_when_catalogue_returns(): void
    {
        Http::fake([
            'v3.football.api-sports.io/leagues*' => Http::sequence()
                ->push(['errors' => [], 'paging' => ['current' => 1, 'total' => 1], 'response' => []])
                ->push([
                    'errors' => [],
                    'paging' => ['current' => 1, 'total' => 1],
                    'response' => [[
                        'league' => ['id' => 71, 'name' => 'Serie A', 'type' => 'League'],
                        'country' => ['name' => 'Brazil'],
                        'seasons' => [['year' => 2025, 'current' => true]],
                    ]],
                ]),
        ]);

        $service = app(ApiFootballService::class);
        $this->assertSame([], $service->catalog());
        $this->assertTrue($service->isPaused());

        $catalog = $service->catalog(true);

        $this->assertNotEmpty($catalog);
        $this->assertFalse($service->isPaused());
        $this->assertDatabaseMissing('system_alerts', [
            'key' => 'provider.api-football.plan-restricted',
            'status' => 'open',
        ]);
    }
}
