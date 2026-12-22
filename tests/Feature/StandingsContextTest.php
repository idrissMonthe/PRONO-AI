<?php

namespace Tests\Feature;

use App\Console\Commands\GeneratePredictionsCommand;
use App\Models\FootballMatch;
use App\Models\League;
use App\Models\Season;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StandingsContextTest extends TestCase
{
    use RefreshDatabase;

    private League $league;

    private Season $season;

    /** @var array<string, Team> */
    private array $teams = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->league = League::create([
            'code' => 'PL',
            'name' => 'Premier League',
            'country' => 'England',
            'tier' => '1',
            'is_active' => true,
        ]);
        $this->season = Season::create([
            'league_id' => $this->league->id,
            'name' => '2026-2027',
            'year_start' => 2026,
            'year_end' => 2027,
            'is_current' => true,
        ]);
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $this->teams[$name] = Team::create([
                'name' => $name.' FC',
                'short_name' => $name,
                'country' => 'England',
            ]);
        }
    }

    private function finished(string $home, string $away, string $date, int $homeGoals, int $awayGoals): FootballMatch
    {
        return FootballMatch::create([
            'external_id' => 'finished-'.$home.'-'.$away.'-'.$date,
            'data_source' => 'football-data.org',
            'league_id' => $this->league->id,
            'season_id' => $this->season->id,
            'home_team_id' => $this->teams[$home]->id,
            'away_team_id' => $this->teams[$away]->id,
            'match_date_utc' => Carbon::parse($date, 'UTC'),
            'status' => 'FINISHED',
            'home_score' => $homeGoals,
            'away_score' => $awayGoals,
        ]);
    }

    private function upcoming(string $home, string $away, string $date): FootballMatch
    {
        return FootballMatch::create([
            'external_id' => 'upcoming-'.$home.'-'.$away.'-'.$date,
            'data_source' => 'football-data.org',
            'league_id' => $this->league->id,
            'season_id' => $this->season->id,
            'home_team_id' => $this->teams[$home]->id,
            'away_team_id' => $this->teams[$away]->id,
            'match_date_utc' => Carbon::parse($date, 'UTC'),
            'status' => 'SCHEDULED',
        ]);
    }

    private function context(GeneratePredictionsCommand $command, FootballMatch $match): ?array
    {
        $method = new \ReflectionMethod(GeneratePredictionsCommand::class, 'standingsContext');

        return $method->invoke($command, $match);
    }

    public function test_standings_context_returns_position_points_and_home_away_splits(): void
    {
        $this->finished('A', 'B', '2026-08-01', 2, 0);
        $this->finished('C', 'D', '2026-08-01', 1, 1);
        foreach (['2026-08-08', '2026-08-15'] as $date) {
            $this->finished('B', 'C', $date, 1, 0);
            $this->finished('D', 'A', $date, 0, 3);
            $this->finished('C', 'D', $date, 2, 2);
        }
        // Match postérieur aux rencontres : A et B ont chacun 3 matchs.
        $target = $this->upcoming('A', 'B', '2026-08-22 14:00:00');

        $context = $this->context(new GeneratePredictionsCommand(), $target);

        $this->assertNotNull($context);
        $this->assertSame(1, $context['home_rank']);
        $this->assertSame(2, $context['away_rank']);
        $this->assertSame(4, $context['league_size']);

        $standings = $context['standings'];
        $this->assertSame(1, $standings['home_position']);
        $this->assertSame(2, $standings['away_position']);
        $this->assertSame(4, $standings['league_size']);
        $this->assertEqualsWithDelta(3.0, $standings['home_points_per_match'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $standings['away_points_per_match'], 0.0001);
        $this->assertEqualsWithDelta(8 / 3, $standings['home_goal_diff_per_match'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $standings['away_goal_diff_per_match'], 0.0001);
        $this->assertSame(3, $standings['points_gap']);
        $this->assertSame(3, $standings['min_played']);
        $this->assertEqualsWithDelta(3.0, $standings['home_home_points_per_match'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $standings['away_away_points_per_match'], 0.0001);
    }

    public function test_standings_context_is_null_when_a_team_has_fewer_than_three_matches(): void
    {
        $this->finished('A', 'B', '2026-08-01', 2, 0);
        $this->finished('B', 'A', '2026-08-08', 1, 1);
        $this->finished('C', 'D', '2026-08-01', 1, 1);
        $target = $this->upcoming('A', 'B', '2026-08-22 14:00:00');

        $this->assertNull($this->context(new GeneratePredictionsCommand(), $target));

        // Un troisième match pour A et B suffit ; une équipe qui reste à 2 non.
        $this->finished('C', 'D', '2026-08-08', 0, 0);
        $this->finished('C', 'D', '2026-08-15', 0, 0);
        $this->finished('A', 'C', '2026-08-15', 1, 0);
        $this->finished('B', 'D', '2026-08-15', 1, 0);

        $this->assertNotNull($this->context(new GeneratePredictionsCommand(), $target));
    }

    public function test_standings_context_is_null_when_the_league_exceeds_the_rank_bound(): void
    {
        // 31 équipes présentes dans la table : au-delà de la borne de 30.
        $teamIds = [];
        for ($i = 0; $i < 31; $i++) {
            $teamIds[] = Team::create(['name' => 'Club '.$i, 'short_name' => 'C'.$i, 'country' => 'England'])->id;
        }
        foreach (['2026-08-01', '2026-08-08', '2026-08-15'] as $date) {
            for ($i = 0; $i < 31; $i++) {
                FootballMatch::create([
                    'external_id' => 'big-'.$i.'-'.$date,
                    'data_source' => 'football-data.org',
                    'league_id' => $this->league->id,
                    'season_id' => $this->season->id,
                    'home_team_id' => $teamIds[$i],
                    'away_team_id' => $teamIds[($i + 1) % 31],
                    'match_date_utc' => Carbon::parse($date, 'UTC'),
                    'status' => 'FINISHED',
                    'home_score' => 1,
                    'away_score' => 0,
                ]);
            }
        }
        $target = FootballMatch::create([
            'external_id' => 'upcoming-big',
            'data_source' => 'football-data.org',
            'league_id' => $this->league->id,
            'season_id' => $this->season->id,
            'home_team_id' => $teamIds[0],
            'away_team_id' => $teamIds[1],
            'match_date_utc' => Carbon::parse('2026-08-22 14:00:00', 'UTC'),
            'status' => 'SCHEDULED',
        ]);

        $this->assertNull($this->context(new GeneratePredictionsCommand(), $target));
    }

    public function test_standings_cache_is_bounded_to_the_match_date(): void
    {
        $this->finished('A', 'B', '2026-08-01', 2, 0);
        $this->finished('C', 'D', '2026-08-01', 1, 1);
        $this->finished('B', 'C', '2026-08-08', 1, 0);
        $this->finished('D', 'A', '2026-08-08', 0, 3);

        $early = $this->upcoming('A', 'B', '2026-08-12 14:00:00');
        $late = $this->upcoming('A', 'B', '2026-08-22 14:00:00');
        $this->finished('A', 'D', '2026-08-15', 4, 0);
        $this->finished('B', 'C', '2026-08-15', 2, 1);

        $command = new GeneratePredictionsCommand();
        // Avant la 3e journée : A et B n'ont que 2 matchs, aucune feature.
        $this->assertNull($this->context($command, $early));

        // Le cache de la première date ne doit pas être réutilisé pour la
        // seconde : A et B ont maintenant 3 matchs et des features valides.
        $lateContext = $this->context($command, $late);
        $this->assertNotNull($lateContext);
        $this->assertSame(3, $lateContext['standings']['min_played']);
        $this->assertEqualsWithDelta(3.0, $lateContext['standings']['home_goal_diff_per_match'], 0.0001);
        $this->assertSame(1, $lateContext['standings']['home_position']);
    }
}
