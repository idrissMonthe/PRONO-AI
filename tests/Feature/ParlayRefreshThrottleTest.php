<?php

namespace Tests\Feature;

use App\Models\Bookmaker;
use App\Models\FootballMatch;
use App\Models\Market;
use App\Models\OddsSnapshot;
use App\Models\Parlay;
use App\Services\Parlay\ParlayService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SampleMatchesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ParlayRefreshThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SampleMatchesSeeder::class);
        $this->travelTo(Carbon::now('Africa/Douala')->startOfDay()->addHours(12));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_a_second_visit_within_ten_minutes_does_not_update_the_odds(): void
    {
        [$service, $parlay, $match, $market, $bookmaker] = $this->openCouponWithOdds(2.00);

        $this->assertSame(1, $this->refreshThroughPage($service));

        $parlay->refresh();
        $this->assertSame(2.5, (float) $parlay->combined_odds);

        // Nouvelle cote publiée une minute plus tard : la deuxième visite doit
        // laisser le coupon tel quel, sans écrire.
        $this->snapshot($match, $market, $bookmaker, 3.00, Carbon::now()->addMinute());

        $this->assertSame(2.5, (float) $parlay->fresh()->combined_odds);

        // Après la fenêtre de 10 minutes, la cote fraîche est reprise.
        $this->travel(11)->minutes();
        $service->getOrGenerateDailyParlays(Carbon::now('Africa/Douala'));

        $this->assertSame(3.0, (float) $parlay->fresh()->combined_odds);
    }

    public function test_each_date_has_its_own_window(): void
    {
        [$service, $parlay, $match, $market, $bookmaker] = $this->openCouponWithOdds(2.00);

        $service->getOrGenerateDailyParlays(Carbon::now('Africa/Douala'));
        $this->assertSame(2.5, (float) $parlay->fresh()->combined_odds);

        $this->snapshot($match, $market, $bookmaker, 3.20, Carbon::now()->addMinute());

        // Une autre date n'est pas bloquée par la fenêtre du jour.
        $otherDay = Carbon::now('Africa/Douala')->copy()->addDays(1)->startOfDay();
        $service->getOrGenerateDailyParlays($otherDay);

        $this->assertSame(2.5, (float) $parlay->fresh()->combined_odds);

        // La date du coupon reprend la main dès que sa fenêtre est passée.
        $this->travel(11)->minutes();
        $service->getOrGenerateDailyParlays(Carbon::now('Africa/Douala'));

        $this->assertSame(3.2, (float) $parlay->fresh()->combined_odds);
    }

    /**
     * @return array{0: ParlayService, 1: Parlay, 2: FootballMatch, 3: int, 4: Bookmaker}
     */
    private function openCouponWithOdds(float $startOdds): array
    {
        $match = FootballMatch::whereIn('status', ['SCHEDULED', 'TIMED'])->firstOrFail();
        $market = (int) Market::where('code', '1N2')->value('id');
        $bookmaker = Bookmaker::firstOrFail();
        $date = Carbon::now('Africa/Douala')->copy()->startOfDay();

        OddsSnapshot::where('match_id', $match->id)->where('market_id', $market)->delete();

        $this->snapshot($match, $market, $bookmaker, $startOdds, Carbon::now()->subHours(3));

        $service = app(ParlayService::class);
        $method = new \ReflectionMethod(ParlayService::class, 'createParlayRecord');
        $method->setAccessible(true);

        $parlay = $method->invoke($service, 'Coupon cotes', $date, 'MODERE', [[
            'match_id' => $match->id,
            'match_label' => 'Equipe A vs Equipe B',
            'league' => 'Ligue test',
            'selection' => 'HOME',
            'selection_label' => 'Victoire Equipe A',
            'market_group' => '1N2',
            'model_prob' => 0.60,
            'odds' => $startOdds,
            'price_basis' => 'bookmaker',
            'odds_updated_at' => Carbon::now()->subHours(3)->toIso8601String(),
        ]]);

        // Cote plus fraîche, prête pour la première visite.
        $this->snapshot($match, $market, $bookmaker, 2.50);

        return [$service, $parlay, $match, $market, $bookmaker];
    }

    private function refreshThroughPage(ParlayService $service): int
    {
        $before = (float) Parlay::where('title', 'Coupon cotes')->firstOrFail()->combined_odds;
        $service->getOrGenerateDailyParlays(Carbon::now('Africa/Douala'));
        $after = (float) Parlay::where('title', 'Coupon cotes')->firstOrFail()->combined_odds;

        return $before === $after ? 0 : 1;
    }

    private function snapshot(FootballMatch $match, int $market, Bookmaker $bookmaker, float $odds, ?Carbon $at = null): void
    {
        OddsSnapshot::create([
            'match_id' => $match->id,
            'bookmaker_id' => $bookmaker->id,
            'market_id' => $market,
            'selection' => 'HOME',
            'decimal_odds' => $odds,
            'snapshot_time_utc' => $at ?? Carbon::now(),
            'source' => 'test',
        ]);
    }
}
