<?php

namespace Tests\Feature;

use App\Models\League;
use App\Models\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PurgeOrphanTeamsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_lists_without_deleting_then_purges_only_teams_without_matches(): void
    {
        $league = League::create([
            'name' => 'FA Cup',
            'code' => 'FAC',
            'country' => 'England',
            'tier' => '1',
            'is_active' => true,
        ]);

        $usedId = DB::table('teams')->insertGetId([
            'league_id' => $league->id,
            'name' => 'Équipe utilisée',
            'short_name' => 'USED',
            'country' => 'England',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $opponentId = DB::table('teams')->insertGetId([
            'league_id' => $league->id,
            'name' => 'Adversaire',
            'short_name' => 'OPP',
            'country' => 'England',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orphanId = DB::table('teams')->insertGetId([
            'league_id' => $league->id,
            'name' => 'Équipe orpheline',
            'short_name' => 'ORPH',
            'country' => 'England',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $season = Season::create([
            'league_id' => $league->id,
            'name' => '2026-2027',
            'year_start' => 2026,
            'year_end' => 2027,
            'is_current' => true,
        ]);

        DB::table('matches')->insert([
            'external_id' => 'purge-test-match',
            'data_source' => 'test',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $usedId,
            'away_team_id' => $opponentId,
            'match_date_utc' => now()->utc(),
            'status' => 'SCHEDULED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('team_aliases')->insert([
            ['team_id' => $usedId, 'alias' => 'Alias utilisé', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()],
            ['team_id' => $orphanId, 'alias' => 'Alias orphelin', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('provider_entity_maps')->insert([
            'entity_type' => 'team',
            'internal_id' => $orphanId,
            'provider' => 'test',
            'external_id' => 'orphan-external',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('oracle:purge-orphan-teams', ['--league' => 'FAC', '--dry-run' => true])
            ->expectsOutputToContain('1 équipe(s) orpheline(s)')
            ->assertSuccessful();

        $this->assertDatabaseHas('teams', ['id' => $orphanId]);
        $this->assertDatabaseHas('team_aliases', ['team_id' => $orphanId]);

        $this->artisan('oracle:purge-orphan-teams', ['--league' => 'FAC'])
            ->assertSuccessful();

        // Le contrôle 0-match protège l'équipe engagée dans une rencontre.
        $this->assertDatabaseHas('teams', ['id' => $usedId]);
        $this->assertDatabaseHas('teams', ['id' => $opponentId]);
        $this->assertDatabaseHas('team_aliases', ['team_id' => $usedId]);

        $this->assertDatabaseMissing('teams', ['id' => $orphanId]);
        $this->assertDatabaseMissing('team_aliases', ['team_id' => $orphanId]);
        $this->assertDatabaseMissing('provider_entity_maps', [
            'entity_type' => 'team',
            'internal_id' => $orphanId,
        ]);
    }
}
