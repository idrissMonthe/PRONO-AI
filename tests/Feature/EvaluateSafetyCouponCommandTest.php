<?php

namespace Tests\Feature;

use App\Console\Commands\EvaluateSafetyCouponCommand;
use App\Models\Bookmaker;
use App\Models\FootballMatch;
use App\Models\League;
use App\Models\Market;
use App\Models\ModelVersion;
use App\Models\OddsSnapshot;
use App\Models\Prediction;
use App\Models\Season;
use App\Models\Team;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class EvaluateSafetyCouponCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $output = 'storage/app/testing/safety-coupon-test.json';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        // Les autres matchs terminés fausseraient les comptes.
        FootballMatch::where('status', 'FINISHED')->update([
            'status' => 'SCHEDULED',
            'match_date_utc' => Carbon::now()->utc()->addDays(90),
        ]);
    }

    public function test_it_measures_the_threshold_and_the_hit_rate(): void
    {
        $league = League::firstOrCreate(
            ['code' => 'TEST_SAFETY'],
            ['name' => 'Ligue test', 'country' => 'France', 'external_id' => 'TEST_SAFETY']
        );
        $season = Season::firstOrCreate(
            ['league_id' => $league->id, 'name' => '2026-2027'],
            ['year_start' => 2026, 'year_end' => 2027, 'is_current' => true]
        );
        $model = ModelVersion::firstOrCreate(
            ['version_name' => 'TEST_DIXON_COLES'],
            ['algorithm' => 'dixon_coles', 'status' => 'champion']
        );
        $bookmaker = Bookmaker::first() ?? Bookmaker::create(['name' => 'Bookmaker test', 'code' => 'TESTBOOK']);
        $h2h = Market::where('code', '1N2')->value('id');
        $totals = Market::firstOrCreate(['code' => 'totals'], ['name' => 'Total buts'])->id;

        // Jour 1 : deux favoris à 70 % et 66 %, tous deux gagnants.
        $this->makeMatch($league, $season, $model, $bookmaker, $h2h, $totals, 'day1-a', '2026-11-01 15:00', 2, 0, 0.70, 1.42);
        $this->makeMatch($league, $season, $model, $bookmaker, $h2h, $totals, 'day1-b', '2026-11-01 18:00', 1, 0, 0.66, 1.50);

        // Jour 2 : un favori gagnant, un favori perdant à 57 % (sous le seuil 60 %).
        $this->makeMatch($league, $season, $model, $bookmaker, $h2h, $totals, 'day2-a', '2026-11-02 15:00', 3, 0, 0.66, 1.50, 0.72, 1.38);
        $this->makeMatch($league, $season, $model, $bookmaker, $h2h, $totals, 'day2-b', '2026-11-02 18:00', 0, 0, 0.57, 1.70, 0.70, 1.42);

        $this->artisan('oracle:evaluate-safety-coupon', ['--output' => $this->output, '--min-matches' => 4])->assertSuccessful();

        $report = json_decode(File::get(base_path($this->output)), true);

        $this->assertSame(4, $report['matches']);

        // Règle A (60 %, 1N2) : le 57 % du jour 2 est exclu, donc un seul coupon.
        $this->assertSame(1, $report['rules']['A_60_1x2']['coupons']);
        $this->assertSame(2, $report['rules']['A_60_1x2']['selections']);
        $this->assertEqualsWithDelta(1.0, $report['rules']['A_60_1x2']['coupon_hit_rate'], 0.0001);
        $this->assertEqualsWithDelta(0.462, $report['rules']['A_60_1x2']['mean_probability'], 0.0005);

        // Règle B (55 %, 1N2) : deux coupons, dont un perdu.
        $this->assertSame(2, $report['rules']['B_55_1x2']['coupons']);
        $this->assertSame(4, $report['rules']['B_55_1x2']['selections']);
        $this->assertEqualsWithDelta(0.5, $report['rules']['B_55_1x2']['coupon_hit_rate'], 0.0001);

        // Règle C (55 %, 1N2 + buts) : les deux « plus de 2,5 buts » passent devant.
        $this->assertSame(2, $report['rules']['C_55_1x2_buts']['coupons']);
        $this->assertEqualsWithDelta(0.5, $report['rules']['C_55_1x2_buts']['coupon_hit_rate'], 0.0001);

        File::delete(base_path($this->output));
    }

    public function test_it_never_takes_two_selections_from_the_same_match(): void
    {
        $chosen = EvaluateSafetyCouponCommand::pickSelections([
            ['match_id' => 5, 'group' => '1X2', 'prob' => 0.70],
            ['match_id' => 5, 'group' => 'Over/Under', 'prob' => 0.68],
            ['match_id' => 6, 'group' => 'Over/Under', 'prob' => 0.66],
        ], 2);

        $this->assertSame([5, 6], array_column($chosen, 'match_id'));
    }

    public function test_it_caps_selections_per_market(): void
    {
        $chosen = EvaluateSafetyCouponCommand::pickSelections([
            ['match_id' => 1, 'group' => 'Over/Under', 'prob' => 0.80],
            ['match_id' => 2, 'group' => 'Over/Under', 'prob' => 0.78],
            ['match_id' => 3, 'group' => 'Over/Under', 'prob' => 0.76],
            ['match_id' => 4, 'group' => '1X2', 'prob' => 0.60],
        ], 3);

        $this->assertCount(3, $chosen);
        $this->assertSame(['Over/Under', 'Over/Under', '1X2'], array_column($chosen, 'group'));
        $this->assertSame([1, 2, 4], array_column($chosen, 'match_id'));
    }

    private function makeMatch(
        League $league,
        Season $season,
        ModelVersion $model,
        Bookmaker $bookmaker,
        int $h2h,
        int $totals,
        string $externalId,
        string $kickoff,
        int $homeGoals,
        int $awayGoals,
        float $homeProbability,
        float $homeOdds,
        ?float $overProbability = null,
        ?float $overOdds = null
    ): FootballMatch {
        $home = Team::firstOrCreate(['name' => 'Dom '.$externalId], ['country' => 'France']);
        $away = Team::firstOrCreate(['name' => 'Ext '.$externalId], ['country' => 'France']);

        $match = FootballMatch::create([
            'external_id' => 'safety-'.$externalId,
            'data_source' => 'test',
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => Carbon::parse($kickoff, 'Africa/Douala')->utc(),
            'status' => 'FINISHED',
            'home_score' => $homeGoals,
            'away_score' => $awayGoals,
            'quality_score' => 95,
            'quality_tier' => 'usable',
        ]);

        Prediction::create([
            'match_id' => $match->id,
            'model_version_id' => $model->id,
            'content_hash' => hash('sha256', 'safety-'.$externalId),
            'is_official' => true,
            'is_abstained' => false,
            'prob_home' => $homeProbability,
            'prob_draw' => 0.20,
            'prob_away' => round(1 - $homeProbability - 0.20, 4),
            'home_lambda' => 1.6,
            'away_lambda' => 0.9,
            'confidence_tier' => 'high',
            'quality_score' => 95,
            'truncated_residual_mass' => 0.000001,
            'warnings_json' => [],
            'derived_markets_json' => [
                '1N2' => [
                    'home' => $homeProbability,
                    'draw' => 0.20,
                    'away' => round(1 - $homeProbability - 0.20, 4),
                ],
                'totals' => [
                    'over_2_5' => $overProbability ?? 0.50,
                    'under_2_5' => round(1 - ($overProbability ?? 0.50), 4),
                ],
            ],
        ]);

        foreach (['HOME' => $homeOdds, 'DRAW' => 4.50, 'AWAY' => 5.50] as $selection => $price) {
            OddsSnapshot::create([
                'match_id' => $match->id,
                'bookmaker_id' => $bookmaker->id,
                'market_id' => $h2h,
                'selection' => $selection,
                'decimal_odds' => $price,
                'snapshot_time_utc' => Carbon::now()->subMinutes(30),
                'source' => 'test',
            ]);
        }

        if ($overProbability !== null && $overOdds !== null) {
            OddsSnapshot::create([
                'match_id' => $match->id,
                'bookmaker_id' => $bookmaker->id,
                'market_id' => $totals,
                'selection' => 'OVER',
                'line' => 2.5,
                'decimal_odds' => $overOdds,
                'snapshot_time_utc' => Carbon::now()->subMinutes(30),
                'source' => 'test',
            ]);
        }

        return $match;
    }
}
