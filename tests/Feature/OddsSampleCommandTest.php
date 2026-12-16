<?php

namespace Tests\Feature;

use App\Models\Bookmaker;
use App\Models\FootballMatch;
use App\Models\League;
use App\Models\Market;
use App\Models\OddsSnapshot;
use App\Models\Season;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OddsSampleCommandTest extends TestCase
{
    use RefreshDatabase;

    private function oddsFor(FootballMatch $match, int $bookmakerId, int $marketId, string $at, array $selections): void
    {
        foreach ($selections as $selection => $price) {
            OddsSnapshot::create([
                'match_id' => $match->id,
                'bookmaker_id' => $bookmakerId,
                'market_id' => $marketId,
                'selection' => $selection,
                'decimal_odds' => $price,
                'snapshot_time_utc' => $at,
                'is_closing' => false,
                'source' => 'test',
            ]);
        }
    }

    public function test_reports_only_complete_prematch_series(): void
    {
        $league = League::create(['code' => 'ELC', 'name' => 'Championship', 'country' => 'England']);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'Leeds', 'short_name' => 'LEE']);
        $away = Team::create(['name' => 'Norwich', 'short_name' => 'NOR']);

        $finished = FootballMatch::create([
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => '2026-11-21 15:00:00',
            'status' => 'FINISHED',
            'home_score' => 2,
            'away_score' => 1,
        ]);

        // Match encore programmé : jamais compté dans l'échantillon.
        $scheduled = FootballMatch::create([
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $away->id,
            'away_team_id' => $home->id,
            'match_date_utc' => '2026-12-20 15:00:00',
            'status' => 'SCHEDULED',
        ]);

        $bookmaker = Bookmaker::create(['name' => 'Test', 'code' => 'test', 'type' => 'low_margin']);
        $market = Market::create(['code' => '1N2', 'name' => '1N2', 'category' => 'main']);

        // Série complète avant le coup d'envoi : comptée.
        $this->oddsFor($finished, $bookmaker->id, $market->id, '2026-11-21 10:00:00', [
            'HOME' => 2.10, 'DRAW' => 3.30, 'AWAY' => 3.50,
        ]);

        // Série incomplète après le coup d'envoi : ignorée.
        $this->oddsFor($finished, $bookmaker->id, $market->id, '2026-11-21 16:00:00', [
            'HOME' => 2.00, 'DRAW' => 3.40,
        ]);

        // Série complète sur un match non terminé : ignorée.
        $this->oddsFor($scheduled, $bookmaker->id, $market->id, '2026-12-20 10:00:00', [
            'HOME' => 1.90, 'DRAW' => 3.50, 'AWAY' => 4.00,
        ]);

        $path = storage_path('app/testing/odds-sample.json');

        $this->artisan('oracle:odds-sample', ['--output' => 'testing/odds-sample.json', '--target' => '500'])
            ->assertExitCode(0)
            ->expectsOutputToContain('1 / 500');

        $payload = json_decode((string) file_get_contents($path), true);

        $this->assertSame(1, $payload['available']);
        $this->assertSame(499, $payload['remaining']);
        $this->assertSame(['2026-11' => 1], $payload['by_month']);
        $this->assertSame(['ELC' => 1], $payload['by_league']);
    }
}
