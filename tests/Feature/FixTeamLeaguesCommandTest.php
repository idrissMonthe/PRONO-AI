<?php

namespace Tests\Feature;

use App\Models\League;
use App\Models\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FixTeamLeaguesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_shows_the_merge_plan_without_writing(): void
    {
        $fixture = $this->seedClubs();

        $this->artisan('oracle:fix-team-leagues', ['--dry-run' => true])
            ->expectsOutputToContain('DRY-RUN')
            ->expectsOutputToContain('West Bromwich Albion')
            ->assertSuccessful();

        $this->assertDatabaseHas('teams', ['id' => $fixture['westBromId'], 'league_id' => $fixture['plId']]);
        $this->assertDatabaseHas('teams', ['id' => $fixture['westBromDuplicateId'], 'league_id' => $fixture['elcId']]);
        $this->assertDatabaseHas('matches', [
            'id' => $fixture['duplicateMatchId'],
            'home_team_id' => $fixture['westBromDuplicateId'],
        ]);
        $this->assertDatabaseHas('team_match_stats', [
            'match_id' => $fixture['duplicateMatchId'],
            'team_id' => $fixture['westBromDuplicateId'],
        ]);
        $this->assertDatabaseHas('team_aliases', [
            'team_id' => $fixture['westBromDuplicateId'],
            'alias' => 'West Brom',
        ]);
    }

    public function test_merges_duplicates_and_reattaches_clubs_without_touching_coventry(): void
    {
        $fixture = $this->seedClubs();

        $this->artisan('oracle:fix-team-leagues')
            ->expectsOutputToContain('Après (relu en base)')
            ->assertSuccessful();

        // Le club canonique absorbe matchs, statistiques et alias du doublon.
        $this->assertDatabaseHas('teams', ['id' => $fixture['westBromId'], 'league_id' => $fixture['elcId']]);
        $this->assertDatabaseMissing('teams', ['id' => $fixture['westBromDuplicateId']]);
        $this->assertDatabaseHas('matches', ['id' => $fixture['duplicateMatchId'], 'home_team_id' => $fixture['westBromId']]);
        $this->assertDatabaseHas('team_match_stats', ['match_id' => $fixture['duplicateMatchId'], 'team_id' => $fixture['westBromId']]);
        $this->assertDatabaseHas('team_aliases', ['team_id' => $fixture['westBromId'], 'alias' => 'West Brom']);
        $this->assertSame(3, DB::table('matches')
            ->where(fn ($query) => $query->where('home_team_id', $fixture['westBromId'])->orWhere('away_team_id', $fixture['westBromId']))
            ->count());

        // Watford n'a pas de doublon : seule l'étiquette change, ses matchs
        // historiques gardent la ligue de la rencontre.
        $this->assertDatabaseHas('teams', ['id' => $fixture['watfordId'], 'league_id' => $fixture['elcId']]);
        $this->assertDatabaseHas('matches', ['id' => $fixture['watfordPlMatchId'], 'league_id' => $fixture['plId']]);

        // Coventry reste en Premier League avec son match 2026-27.
        $this->assertDatabaseHas('teams', ['id' => $fixture['coventryId'], 'league_id' => $fixture['plId']]);
        $this->assertDatabaseHas('matches', ['id' => $fixture['coventryMatchId'], 'league_id' => $fixture['plId']]);

        // Les autres clubs du plan sont rattachés au Championship.
        foreach (['norwichId', 'stokeId', 'swanseaId', 'burnleyId', 'southamptonId', 'westHamId', 'wolvesId'] as $key) {
            $this->assertDatabaseHas('teams', ['id' => $fixture[$key], 'league_id' => $fixture['elcId']]);
        }
    }

    /**
     * @return array<string, int>
     */
    private function seedClubs(): array
    {
        $pl = League::create([
            'name' => 'Premier League',
            'code' => 'PL',
            'country' => 'England',
            'tier' => '1',
            'is_active' => true,
        ]);
        $elc = League::create([
            'name' => 'Championship',
            'code' => 'ELC',
            'country' => 'England',
            'tier' => '2',
            'is_active' => true,
        ]);

        $plSeason = Season::create([
            'league_id' => $pl->id,
            'name' => '2026-2027',
            'year_start' => 2026,
            'year_end' => 2027,
            'is_current' => true,
        ]);
        $elcSeason = Season::create([
            'league_id' => $elc->id,
            'name' => '2026-2027',
            'year_start' => 2026,
            'year_end' => 2027,
            'is_current' => true,
        ]);

        $team = fn (string $name, int $leagueId): int => DB::table('teams')->insertGetId([
            'league_id' => $leagueId,
            'name' => $name,
            'short_name' => substr($name, 0, 10),
            'country' => 'England',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $match = function (int $leagueId, int $seasonId, int $homeId, int $awayId, string $suffix): int {
            return DB::table('matches')->insertGetId([
                'external_id' => 'fix-leagues-'.$suffix,
                'data_source' => 'test',
                'league_id' => $leagueId,
                'season_id' => $seasonId,
                'home_team_id' => $homeId,
                'away_team_id' => $awayId,
                'match_date_utc' => Carbon::parse('2026-09-01 14:00:00'),
                'status' => 'FINISHED',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };

        $plOpponent = $team('Arsenal Test', $pl->id);
        $elcOpponent = $team('Leeds Test', $elc->id);

        $watford = $team('Watford', $pl->id);
        $westBrom = $team('West Bromwich Albion', $pl->id);
        $westBromDuplicate = $team('West Brom', $elc->id);
        $norwich = $team('Norwich City', $pl->id);
        $team('Norwich', $elc->id);
        $stoke = $team('Stoke City', $pl->id);
        $team('Stoke', $elc->id);
        $swansea = $team('Swansea City', $pl->id);
        $team('Swansea', $elc->id);
        $coventry = $team('Coventry City FC', $pl->id);
        $burnley = $team('Burnley', $pl->id);
        $southampton = $team('Southampton', $pl->id);
        $westHam = $team('West Ham United', $pl->id);
        $wolves = $team('Wolves', $pl->id);

        $watfordPlMatch = $match($pl->id, $plSeason->id, $watford, $plOpponent, 'watford-pl');
        $match($elc->id, $elcSeason->id, $watford, $elcOpponent, 'watford-elc');

        $match($pl->id, $plSeason->id, $westBrom, $plOpponent, 'wba-pl');
        $duplicateMatch = $match($elc->id, $elcSeason->id, $westBromDuplicate, $elcOpponent, 'wba-elc-home');
        $match($elc->id, $elcSeason->id, $elcOpponent, $westBromDuplicate, 'wba-elc-away');

        $coventryMatch = $match($pl->id, $plSeason->id, $coventry, $plOpponent, 'coventry-pl');

        DB::table('team_match_stats')->insert([
            [
                'match_id' => $duplicateMatch,
                'team_id' => $westBromDuplicate,
                'is_home' => true,
                'shots' => 12,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('team_aliases')->insert([
            [
                'team_id' => $westBrom,
                'alias' => 'West Bromwich Albion',
                'source' => 'auto_resolver',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'team_id' => $westBromDuplicate,
                'alias' => 'West Brom',
                'source' => 'auto_resolver',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return [
            'plId' => $pl->id,
            'elcId' => $elc->id,
            'watfordId' => $watford,
            'westBromId' => $westBrom,
            'westBromDuplicateId' => $westBromDuplicate,
            'norwichId' => $norwich,
            'stokeId' => $stoke,
            'swanseaId' => $swansea,
            'coventryId' => $coventry,
            'burnleyId' => $burnley,
            'southamptonId' => $southampton,
            'westHamId' => $westHam,
            'wolvesId' => $wolves,
            'watfordPlMatchId' => $watfordPlMatch,
            'duplicateMatchId' => $duplicateMatch,
            'coventryMatchId' => $coventryMatch,
        ];
    }
}
