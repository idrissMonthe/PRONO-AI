<?php

namespace Tests\Feature;

use App\Models\League;
use App\Models\Team;
use App\Models\TeamAlias;
use App\Services\FootballData\FootballDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamAliasKickoffGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_alias_keeps_no_kickoff_time_when_it_is_saved(): void
    {
        $team = Team::create(['name' => 'Milton Keynes Dons', 'short_name' => 'MK Dons']);

        $alias = TeamAlias::create([
            'team_id' => $team->id,
            'alias' => ' 12:30  Milton Keynes Dons ',
            'source' => 'the-odds-api',
            'confidence' => 95.0,
            'is_validated' => true,
        ]);

        $this->assertSame('Milton Keynes Dons', $alias->fresh()->alias);
    }

    public function test_alias_with_time_at_the_end_is_cleaned_too(): void
    {
        $team = Team::create(['name' => 'Nottingham Forest', 'short_name' => 'Forest']);

        $alias = TeamAlias::firstOrCreate(
            ['team_id' => $team->id, 'alias' => 'Nottingham Forest 19h30'],
            ['source' => 'auto_resolver', 'confidence' => 90.0, 'is_validated' => false]
        );

        $this->assertSame('Nottingham Forest', $alias->fresh()->alias);
    }

    public function test_alias_that_is_only_a_time_is_not_saved(): void
    {
        $team = Team::create(['name' => 'Brighton & Hove Albion', 'short_name' => 'Brighton']);

        $alias = new TeamAlias([
            'team_id' => $team->id,
            'alias' => '20:00',
            'source' => 'the-odds-api',
            'confidence' => 95.0,
            'is_validated' => false,
        ]);

        $this->assertFalse($alias->save());
        $this->assertSame(0, TeamAlias::count());
    }

    public function test_real_team_names_are_kept_unchanged(): void    {
        $this->assertSame('1. FC Köln', TeamAlias::stripKickoffTime('1. FC Köln'));
        $this->assertSame('Mainz 05', TeamAlias::stripKickoffTime('Mainz 05'));
        $this->assertSame('Hannover 96', TeamAlias::stripKickoffTime('Hannover 96'));
        $this->assertFalse(TeamAlias::hasKickoffTime('Schalke 04'));
        $this->assertTrue(TeamAlias::hasKickoffTime('20:00 Manchester United'));
    }

    public function test_import_resolution_creates_no_team_nor_alias_with_a_kickoff_time(): void
    {
        $league = League::create([
            'code' => 'EL2',
            'name' => 'League Two',
            'country' => 'England',
            'tier' => '4',
            'is_active' => true,
        ]);

        $service = app(FootballDataService::class);

        $fromProvider = $service->resolveTeam('12:30 Milton Keynes Dons', $league);
        $plain = $service->resolveTeam('Milton Keynes Dons', $league);

        $this->assertSame('Milton Keynes Dons', $fromProvider->name);
        $this->assertSame($fromProvider->id, $plain->id);
        $this->assertSame(1, Team::count());
        $this->assertSame(0, TeamAlias::where('alias', 'like', '%:%')->count());
        $this->assertSame(0, Team::where('name', 'like', '%:%')->count());
    }
}
