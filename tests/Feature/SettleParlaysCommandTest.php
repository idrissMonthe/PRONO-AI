<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\Parlay;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SampleMatchesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettleParlaysCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SampleMatchesSeeder::class);
    }

    public function test_it_settles_coupons_from_the_scores(): void
    {
        [$won, $lost, $unfinished] = $this->preparedMatches();

        $winning = $this->makeParlay('Coupon gagnant', [
            ['match_id' => $won->id, 'selection' => 'HOME', 'market_group' => '1N2', 'odds' => 1.50],
            ['match_id' => $lost->id, 'selection' => 'UNDER_2.5', 'market_group' => 'Total buts', 'odds' => 1.60],
        ]);

        $losing = $this->makeParlay('Coupon perdant', [
            ['match_id' => $won->id, 'selection' => 'HOME', 'market_group' => '1N2', 'odds' => 1.50],
            ['match_id' => $lost->id, 'selection' => 'HOME', 'market_group' => '1N2', 'odds' => 2.10],
        ]);

        $waiting = $this->makeParlay('Coupon en attente', [
            ['match_id' => $unfinished->id, 'selection' => 'HOME', 'market_group' => '1N2', 'odds' => 1.80],
        ]);

        $this->artisan('oracle:settle-parlays')
            ->expectsOutputToContain('2 combiné(s) réglé(s) : 1 gagné(s), 1 perdu(s), 0 remboursé(s).')
            ->assertSuccessful();

        $this->assertSame('WON', $winning->fresh()->status);
        $this->assertSame('LOST', $losing->fresh()->status);
        $this->assertSame('PENDING', $waiting->fresh()->status);
    }

    public function test_a_settled_coupon_is_not_rewritten(): void
    {
        [$won, $lost] = $this->preparedMatches();

        $parlay = $this->makeParlay('Coupon déjà réglé', [
            ['match_id' => $lost->id, 'selection' => 'HOME', 'market_group' => '1N2', 'odds' => 2.10],
        ], 'WON');

        $this->artisan('oracle:settle-parlays')
            ->expectsOutputToContain('0 combiné(s) réglé(s)')
            ->assertSuccessful();

        $this->assertSame('WON', $parlay->fresh()->status);
    }

    public function test_a_draw_on_a_draw_no_bet_leg_refunds_the_coupon(): void
    {
        [$won, $lost] = $this->preparedMatches();

        $parlay = $this->makeParlay('Coupon remboursé', [
            ['match_id' => $lost->id, 'selection' => 'HOME', 'market_group' => 'DNB', 'odds' => 1.90],
        ]);

        $this->artisan('oracle:settle-parlays')
            ->expectsOutputToContain('0 gagné(s), 0 perdu(s), 1 remboursé(s)')
            ->assertSuccessful();

        $this->assertSame('VOID', $parlay->fresh()->status);
    }

    public function test_btts_and_handicap_legs_are_settled(): void
    {
        [$won, $lost] = $this->preparedMatches();

        // 2–0 : « les deux équipes marquent » est perdu.
        $btts = $this->makeParlay('Coupon BTTS', [
            ['match_id' => $won->id, 'selection' => 'BTTS_NO', 'market_group' => 'BTTS', 'odds' => 1.70],
        ]);

        // 1–1 avec handicap domicile -0,5 : perdu.
        $handicap = $this->makeParlay('Coupon handicap', [
            ['match_id' => $lost->id, 'selection' => 'AH_HOME_-0.5', 'market_group' => 'Handicap', 'odds' => 1.90],
        ]);

        $this->artisan('oracle:settle-parlays')
            ->expectsOutputToContain('2 combiné(s) réglé(s) : 1 gagné(s), 1 perdu(s)')
            ->assertSuccessful();

        $this->assertSame('WON', $btts->fresh()->status);
        $this->assertSame('LOST', $handicap->fresh()->status);
    }

    public function test_a_second_run_settles_nothing(): void
    {
        [$won, $lost] = $this->preparedMatches();

        $this->makeParlay('Coupon gagnant', [
            ['match_id' => $won->id, 'selection' => 'HOME', 'market_group' => '1N2', 'odds' => 1.50],
        ]);

        $this->artisan('oracle:settle-parlays')->assertSuccessful();

        $this->artisan('oracle:settle-parlays')
            ->expectsOutputToContain('0 combiné(s) réglé(s)')
            ->assertSuccessful();
    }

    /**
     * @return array{0: FootballMatch, 1: FootballMatch, 2: FootballMatch}
     */
    private function preparedMatches(): array
    {
        $matches = FootballMatch::orderBy('id')->limit(3)->get()->values();
        $this->assertCount(3, $matches);

        $won = $matches[0];
        $won->update(['status' => 'FINISHED', 'home_score' => 2, 'away_score' => 0]);

        $lost = $matches[1];
        $lost->update(['status' => 'FINISHED', 'home_score' => 1, 'away_score' => 1]);

        $unfinished = $matches[2];
        $unfinished->update([
            'status' => 'SCHEDULED',
            'home_score' => null,
            'away_score' => null,
            'match_date_utc' => Carbon::now()->utc()->addDays(3),
        ]);

        return [$won, $lost, $unfinished];
    }

    /**
     * @param  array<int, array<string, mixed>>  $selections
     */
    private function makeParlay(string $title, array $selections, string $status = 'PENDING'): Parlay
    {
        return Parlay::create([
            'title' => $title,
            'date_for' => Carbon::now('Africa/Douala')->toDateString(),
            'risk_level' => 'MODERE',
            'risk_score' => 5.0,
            'combined_odds' => 2.40,
            'combined_prob' => 0.45,
            'expected_value' => 0.08,
            'selections_json' => $selections,
            'status' => $status,
        ]);
    }
}
