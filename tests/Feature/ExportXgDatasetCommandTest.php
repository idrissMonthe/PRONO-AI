<?php

namespace Tests\Feature;

use App\Models\Bookmaker;
use App\Models\FootballMatch;
use App\Models\League;
use App\Models\Market;
use App\Models\OddsSnapshot;
use App\Models\Season;
use App\Models\Team;
use App\Models\TeamMatchStat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExportXgDatasetCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_writes_chronological_matches_with_measured_xg(): void
    {
        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $home = Team::create(['name' => 'Arsenal FC', 'short_name' => 'ARS', 'country' => 'England']);
        $away = Team::create(['name' => 'Chelsea FC', 'short_name' => 'CHE', 'country' => 'England']);

        $withXg = FootballMatch::create([
            'external_id' => 'statsbomb:1',
            'data_source' => 'statsbomb',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => '2026-01-10 15:00:00',
            'status' => 'FINISHED',
            'home_score' => 2,
            'away_score' => 1,
        ]);

        $withoutXg = FootballMatch::create([
            'external_id' => 'openfootball:2',
            'data_source' => 'openfootball',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $away->id,
            'away_team_id' => $home->id,
            'match_date_utc' => '2026-01-17 15:00:00',
            'status' => 'FINISHED',
            'home_score' => 0,
            'away_score' => 0,
        ]);

        TeamMatchStat::create(['match_id' => $withXg->id, 'team_id' => $home->id, 'provider' => 'statsbomb', 'xg_provider' => 'statsbomb', 'is_home' => true, 'shots' => 14, 'shots_on_target' => 6, 'xg' => 1.87]);
        TeamMatchStat::create(['match_id' => $withXg->id, 'team_id' => $away->id, 'provider' => 'statsbomb', 'xg_provider' => 'statsbomb', 'is_home' => false, 'shots' => 9, 'shots_on_target' => 3, 'xg' => 1.12]);
        TeamMatchStat::create(['match_id' => $withoutXg->id, 'team_id' => $away->id, 'is_home' => true, 'shots' => 7, 'shots_on_target' => 2, 'xg' => null]);

        $path = storage_path('app/testing/xg-dataset.json');

        $this->artisan('oracle:export-xg-dataset', ['--output' => $path, '--league' => 'PL'])
            ->assertExitCode(0);

        $this->assertFileExists($path);
        $payload = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($payload['matches']);
        $this->assertCount(2, $payload['matches']);

        // Chronological order: the backtest depends on it.
        $this->assertSame('2026-01-10', $payload['matches'][0]['date']);
        $this->assertSame('2026-01-17', $payload['matches'][1]['date']);

        $this->assertSame('Arsenal FC', $payload['matches'][0]['home_team']);
        $this->assertEqualsWithDelta(1.87, $payload['matches'][0]['home_xg'], 0.001);
        $this->assertEqualsWithDelta(1.12, $payload['matches'][0]['away_xg'], 0.001);
        $this->assertSame(14, $payload['matches'][0]['home_shots']);
        $this->assertSame('PL', $payload['matches'][0]['competition']);

        // A match without measured xG must stay null, never zero.
        $this->assertNull($payload['matches'][1]['home_xg']);
        $this->assertNull($payload['matches'][1]['away_xg']);

        @unlink($path);
    }

    public function test_export_drops_xg_from_sources_forbidden_for_training(): void
    {
        $league = League::create(['code' => 'ELC', 'name' => 'Championship', 'country' => 'England', 'tier' => '2', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $home = Team::create(['name' => 'Leeds United FC', 'short_name' => 'LEE', 'country' => 'England']);
        $away = Team::create(['name' => 'Hull City AFC', 'short_name' => 'HUL', 'country' => 'England']);

        $match = FootballMatch::create([
            'external_id' => 'football-data-uk:elc-1',
            'data_source' => 'football-data-uk',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => '2026-09-12 14:00:00',
            'status' => 'FINISHED',
            'home_score' => 1,
            'away_score' => 0,
        ]);

        TeamMatchStat::create([
            'match_id' => $match->id, 'team_id' => $home->id, 'provider' => 'football-data-uk',
            'is_home' => true, 'shots' => 12, 'shots_on_target' => 5, 'xg' => 1.50,
        ]);
        TeamMatchStat::create([
            'match_id' => $match->id, 'team_id' => $away->id, 'provider' => 'football-data-uk',
            'is_home' => false, 'shots' => 8, 'shots_on_target' => 2, 'xg' => 1.20,
        ]);

        $path = storage_path('app/testing/xg-dataset-excluded.json');

        $this->artisan('oracle:export-xg-dataset', ['--output' => $path, '--league' => 'ELC'])
            ->assertExitCode(0);

        $payload = json_decode((string) file_get_contents($path), true);

        // Licence: football-data.co.uk interdit l'entraînement d'un modèle d'IA.
        $this->assertNull($payload['matches'][0]['home_xg']);
        $this->assertNull($payload['matches'][0]['away_xg']);
        // Les autres champs restent disponibles pour les autres marchés.
        $this->assertSame(12, $payload['matches'][0]['home_shots']);
        $this->assertSame(5, $payload['matches'][0]['home_shots_on_target']);

        @unlink($path);
    }

    public function test_export_never_mixes_two_xg_providers(): void
    {
        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $home = Team::create(['name' => 'Arsenal FC', 'short_name' => 'ARS', 'country' => 'England']);
        $away = Team::create(['name' => 'Chelsea FC', 'short_name' => 'CHE', 'country' => 'England']);

        $fixture = function (string $externalId, string $date) use ($league, $season, $home, $away): FootballMatch {
            return FootballMatch::create([
                'external_id' => $externalId,
                'data_source' => 'statsbomb',
                'league_id' => $league->id,
                'season_id' => $season->id,
                'home_team_id' => $home->id,
                'away_team_id' => $away->id,
                'match_date_utc' => $date.' 15:00:00',
                'status' => 'FINISHED',
                'home_score' => 2,
                'away_score' => 1,
            ]);
        };

        // Source majoritaire : deux matchs StatsBomb contre un match 11footy.
        foreach (['2026-01-10', '2026-01-17'] as $date) {
            $match = $fixture('statsbomb:'.$date, $date);
            TeamMatchStat::create(['match_id' => $match->id, 'team_id' => $home->id, 'provider' => 'statsbomb', 'xg_provider' => 'statsbomb', 'is_home' => true, 'xg' => 1.80]);
            TeamMatchStat::create(['match_id' => $match->id, 'team_id' => $away->id, 'provider' => 'statsbomb', 'xg_provider' => 'statsbomb', 'is_home' => false, 'xg' => 1.10]);
        }
        $other = $fixture('11footy:1', '2026-01-24');
        TeamMatchStat::create(['match_id' => $other->id, 'team_id' => $home->id, 'provider' => '11footy', 'xg_provider' => '11footy', 'is_home' => true, 'xg' => 1.35]);
        TeamMatchStat::create(['match_id' => $other->id, 'team_id' => $away->id, 'provider' => '11footy', 'xg_provider' => '11footy', 'is_home' => false, 'xg' => 0.95]);

        $path = storage_path('app/testing/xg-dataset-provider.json');

        $this->artisan('oracle:export-xg-dataset', ['--output' => $path, '--league' => 'PL'])
            ->assertExitCode(0);

        $payload = json_decode((string) file_get_contents($path), true);

        $this->assertSame('statsbomb', $payload['matches'][0]['home_xg_provider']);
        $this->assertSame(1.80, (float) $payload['matches'][0]['home_xg']);
        // Le match de la source minoritaire ne porte aucun xG.
        $this->assertNull($payload['matches'][2]['home_xg']);
        $this->assertNull($payload['matches'][2]['home_xg_provider']);

        @unlink($path);
    }

    public function test_export_writes_the_devigged_closing_market_probabilities(): void
    {
        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $home = Team::create(['name' => 'Arsenal FC', 'short_name' => 'ARS', 'country' => 'England']);
        $away = Team::create(['name' => 'Chelsea FC', 'short_name' => 'CHE', 'country' => 'England']);
        $match = FootballMatch::create([
            'external_id' => 'football-data-uk:odds-1',
            'data_source' => 'football-data-uk',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => '2026-02-07 15:00:00',
            'status' => 'FINISHED',
            'home_score' => 2,
            'away_score' => 0,
        ]);

        $market = Market::create(['code' => '1N2', 'name' => 'Résultat 1N2', 'category' => 'result']);
        $bookmaker = Bookmaker::create(['name' => 'Test', 'code' => 'test-book', 'type' => 'high_margin', 'is_active' => true]);

        $snapshot = function (string $selection, float $odds, string $at, bool $closing) use ($match, $market, $bookmaker): void {
            OddsSnapshot::create([
                'match_id' => $match->id,
                'bookmaker_id' => $bookmaker->id,
                'market_id' => $market->id,
                'selection' => $selection,
                'decimal_odds' => $odds,
                'snapshot_time_utc' => $at,
                'is_closing' => $closing,
                'source' => 'test',
            ]);
        };

        // Une cote non-closing plus tardive ne doit pas battre la clôture.
        foreach (['HOME' => 1.50, 'DRAW' => 4.00, 'AWAY' => 7.00] as $selection => $odds) {
            $snapshot($selection, $odds, '2026-02-06 10:00:00', false);
        }
        foreach (['HOME' => 2.00, 'DRAW' => 3.50, 'AWAY' => 4.00] as $selection => $odds) {
            $snapshot($selection, $odds, '2026-02-07 14:55:00', true);
        }

        $path = storage_path('app/testing/xg-dataset-market.json');

        $this->artisan('oracle:export-xg-dataset', ['--output' => $path, '--market-odds' => 'closing'])
            ->assertExitCode(0);

        $payload = json_decode((string) file_get_contents($path), true);
        $row = $payload['matches'][0];

        $this->assertSame('closing', $row['market_odds_kind']);
        $this->assertEqualsWithDelta(1.0, $row['market_home'] + $row['market_draw'] + $row['market_away'], 1e-6);
        // Marge retirée : 1/2.00 + 1/3.50 + 1/4.00 = 1.0357.
        $this->assertEqualsWithDelta(0.4828, $row['market_home'], 0.001);
        $this->assertGreaterThan($row['market_draw'], $row['market_home']);

        @unlink($path);
    }

    public function test_export_can_use_only_the_live_market_odds(): void
    {
        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $home = Team::create(['name' => 'Arsenal FC', 'short_name' => 'ARS', 'country' => 'England']);
        $away = Team::create(['name' => 'Chelsea FC', 'short_name' => 'CHE', 'country' => 'England']);
        $match = FootballMatch::create([
            'external_id' => 'football-data-uk:live-1',
            'data_source' => 'football-data-uk',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => '2026-02-14 15:00:00',
            'status' => 'FINISHED',
            'home_score' => 1,
            'away_score' => 1,
        ]);

        $market = Market::create(['code' => '1N2', 'name' => 'Résultat 1N2', 'category' => 'result']);
        $bookmaker = Bookmaker::create(['name' => 'Test', 'code' => 'live-book', 'type' => 'high_margin', 'is_active' => true]);
        $snapshot = function (string $selection, float $odds, string $at, bool $closing) use ($match, $market, $bookmaker): void {
            OddsSnapshot::create([
                'match_id' => $match->id,
                'bookmaker_id' => $bookmaker->id,
                'market_id' => $market->id,
                'selection' => $selection,
                'decimal_odds' => $odds,
                'snapshot_time_utc' => $at,
                'is_closing' => $closing,
                'source' => 'test',
            ]);
        };

        foreach (['HOME' => 1.50, 'DRAW' => 4.00, 'AWAY' => 7.00] as $selection => $odds) {
            $snapshot($selection, $odds, '2026-02-13 10:00:00', false);
        }
        foreach (['HOME' => 2.00, 'DRAW' => 3.50, 'AWAY' => 4.00] as $selection => $odds) {
            $snapshot($selection, $odds, '2026-02-14 14:55:00', true);
        }

        $path = storage_path('app/testing/xg-dataset-live-market.json');

        $this->artisan('oracle:export-xg-dataset', ['--output' => $path, '--market-odds' => 'live'])
            ->assertExitCode(0);

        $row = json_decode((string) file_get_contents($path), true)['matches'][0];

        // La clôture est ignorée : seul le prix non-closing est retenu.
        $this->assertSame('live', $row['market_odds_kind']);
        $this->assertEqualsWithDelta(0.6291, $row['market_home'], 0.001);

        @unlink($path);
    }

    public function test_export_prematch_odds_excludes_snapshots_at_or_after_kickoff(): void
    {
        $league = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $season = Season::create(['league_id' => $league->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $home = Team::create(['name' => 'Arsenal FC', 'short_name' => 'ARS', 'country' => 'England']);
        $away = Team::create(['name' => 'Chelsea FC', 'short_name' => 'CHE', 'country' => 'England']);
        $kickoff = '2026-02-14 15:00:00';
        $match = FootballMatch::create([
            'external_id' => 'prematch-cutoff-test',
            'data_source' => 'test',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $kickoff,
            'status' => 'FINISHED',
            'home_score' => 1,
            'away_score' => 0,
        ]);

        $market = Market::create(['code' => '1N2', 'name' => 'Résultat 1N2', 'category' => 'result']);
        $bookmaker = Bookmaker::create(['name' => 'Test', 'code' => 'prematch-book', 'type' => 'high_margin', 'is_active' => true]);
        $snapshot = function (string $selection, float $odds, string $at) use ($match, $market, $bookmaker): void {
            OddsSnapshot::create([
                'match_id' => $match->id,
                'bookmaker_id' => $bookmaker->id,
                'market_id' => $market->id,
                'selection' => $selection,
                'decimal_odds' => $odds,
                'snapshot_time_utc' => $at,
                'is_closing' => true,
                'source' => 'test',
            ]);
        };

        foreach (['HOME' => 1.50, 'DRAW' => 4.00, 'AWAY' => 7.00] as $selection => $odds) {
            $snapshot($selection, $odds, '2026-02-14 14:55:00');
        }
        // Ces cotes sont horodatées à l'heure du coup d'envoi : elles ne sont
        // pas une observation connue strictement avant le match.
        foreach (['HOME' => 2.00, 'DRAW' => 3.50, 'AWAY' => 4.00] as $selection => $odds) {
            $snapshot($selection, $odds, $kickoff);
        }

        $path = storage_path('app/testing/xg-dataset-prematch-market.json');

        $this->artisan('oracle:export-xg-dataset', ['--output' => $path, '--market-odds' => 'prematch'])
            ->assertExitCode(0);

        $row = json_decode((string) file_get_contents($path), true)['matches'][0];

        $this->assertSame('prematch', $row['market_odds_kind']);
        // Il faut retenir les cotes de 14:55, jamais le snapshot à 15:00.
        $this->assertEqualsWithDelta(0.6291, $row['market_home'], 0.001);

        @unlink($path);
    }

    public function test_export_keeps_the_xg_source_of_each_competition(): void
    {
        $pl = League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);
        $sa = League::create(['code' => 'SA', 'name' => 'Serie A', 'country' => 'Italy', 'tier' => '1', 'is_active' => true]);
        $plSeason = Season::create(['league_id' => $pl->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $saSeason = Season::create(['league_id' => $sa->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $arsenal = Team::create(['name' => 'Arsenal FC', 'short_name' => 'ARS', 'country' => 'England']);
        $chelsea = Team::create(['name' => 'Chelsea FC', 'short_name' => 'CHE', 'country' => 'England']);
        $inter = Team::create(['name' => 'Inter', 'short_name' => 'INT', 'country' => 'Italy']);
        $milan = Team::create(['name' => 'AC Milan', 'short_name' => 'MIL', 'country' => 'Italy']);

        $fixture = function (string $externalId, string $date, League $league, Season $season, Team $home, Team $away): FootballMatch {
            return FootballMatch::create([
                'external_id' => $externalId,
                'data_source' => 'statsbomb',
                'league_id' => $league->id,
                'season_id' => $season->id,
                'home_team_id' => $home->id,
                'away_team_id' => $away->id,
                'match_date_utc' => $date.' 15:00:00',
                'status' => 'FINISHED',
                'home_score' => 2,
                'away_score' => 1,
            ]);
        };

        // Chaque ligue n'a qu'une source : elle doit garder son xG.
        $plMatch = $fixture('statsbomb:pl-1', '2026-01-10', $pl, $plSeason, $arsenal, $chelsea);
        TeamMatchStat::create(['match_id' => $plMatch->id, 'team_id' => $arsenal->id, 'provider' => 'statsbomb', 'xg_provider' => 'statsbomb', 'is_home' => true, 'xg' => 1.80]);
        TeamMatchStat::create(['match_id' => $plMatch->id, 'team_id' => $chelsea->id, 'provider' => 'statsbomb', 'xg_provider' => 'statsbomb', 'is_home' => false, 'xg' => 1.10]);

        $saMatch = $fixture('11footy:sa-1', '2026-01-11', $sa, $saSeason, $inter, $milan);
        TeamMatchStat::create(['match_id' => $saMatch->id, 'team_id' => $inter->id, 'provider' => '11footy', 'xg_provider' => '11footy', 'is_home' => true, 'xg' => 1.35]);
        TeamMatchStat::create(['match_id' => $saMatch->id, 'team_id' => $milan->id, 'provider' => '11footy', 'xg_provider' => '11footy', 'is_home' => false, 'xg' => 0.95]);

        $path = storage_path('app/testing/xg-dataset-by-competition.json');

        $this->artisan('oracle:export-xg-dataset', ['--output' => $path])
            ->assertExitCode(0);

        $payload = json_decode((string) file_get_contents($path), true);
        $rows = collect($payload['matches'])->keyBy('competition');

        $this->assertSame('statsbomb', $rows['PL']['home_xg_provider']);
        $this->assertEqualsWithDelta(1.80, $rows['PL']['home_xg'], 0.001);
        $this->assertSame('11footy', $rows['SA']['home_xg_provider']);
        $this->assertEqualsWithDelta(1.35, $rows['SA']['home_xg'], 0.001);

        @unlink($path);
    }

    public function test_export_rejects_a_league_without_finished_matches(): void
    {
        $path = storage_path('app/testing/empty-dataset.json');

        $this->artisan('oracle:export-xg-dataset', ['--output' => $path, '--league' => 'UNKNOWN'])
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($path);
    }
}
