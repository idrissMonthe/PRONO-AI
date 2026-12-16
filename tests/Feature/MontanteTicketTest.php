<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\MontanteTicket;
use App\Services\Montante\MontanteTicketService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SampleMatchesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MontanteTicketTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SampleMatchesSeeder::class);
    }

    public function test_a_proposal_keeps_its_tier_and_is_not_duplicated(): void
    {
        $service = app(MontanteTicketService::class);
        $match = $this->finishedMatch(2, 0);
        $ticket = $this->ticket($match);

        $service->record(Carbon::now('Africa/Douala'), $ticket, 'repli', 'sig-1');
        $service->record(Carbon::now('Africa/Douala'), $ticket, 'repli', 'sig-1');

        $this->assertSame(1, MontanteTicket::count());
        $this->assertSame('repli', MontanteTicket::first()->tier);
        $this->assertSame('PENDING', MontanteTicket::first()->status);
    }

    public function test_settlement_and_performance_are_measured_per_tier(): void
    {
        $service = app(MontanteTicketService::class);
        $won = $this->finishedMatch(2, 0);
        $lost = $this->finishedMatch(1, 1);
        $date = Carbon::now('Africa/Douala');

        // Le palier strict gagne, le palier de repli perd : les deux doivent
        // rester séparés dans le rapport.
        $service->record($date, $this->ticket($won), 'strict', 'sig-strict');
        $service->record($date, $this->ticket($lost), 'repli', 'sig-repli');

        $this->artisan('oracle:montante-performance')
            ->expectsOutputToContain('2 coupon(s) Montante réglé(s).')
            ->assertSuccessful();

        $strict = MontanteTicket::where('tier', 'strict')->first();
        $repli = MontanteTicket::where('tier', 'repli')->first();

        $this->assertSame('WON', $strict->status);
        $this->assertSame(0.5, (float) $strict->profit_units);
        $this->assertSame('LOST', $repli->status);
        $this->assertSame(-1.0, (float) $repli->profit_units);

        $performance = $service->performanceByTier();
        $this->assertSame(1.0, $performance['strict']['hit_rate']);
        $this->assertSame(0.5, $performance['strict']['profit_per_unit']);
        $this->assertSame(0.0, $performance['repli']['hit_rate']);
        $this->assertSame(-1.0, $performance['repli']['profit_per_unit']);
    }

    private function finishedMatch(int $home, int $away): FootballMatch
    {
        $match = FootballMatch::where('status', '!=', 'FINISHED')->orderBy('id')->firstOrFail();
        $match->update(['status' => 'FINISHED', 'home_score' => $home, 'away_score' => $away]);

        return $match->fresh();
    }

    /**
     * @return array{selections: array<int, array<string, mixed>>, combined_odds: float, combined_probability: float}
     */
    private function ticket(FootballMatch $match): array
    {
        return [
            'selections' => [[
                'match_id' => $match->id,
                'market_group' => '1N2',
                'selection' => 'HOME',
                'odds' => 1.5,
            ]],
            'combined_odds' => 1.5,
            'combined_probability' => 0.6,
        ];
    }
}
