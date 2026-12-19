<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\MontanteTicket;
use App\Services\Montante\MontanteProposalService;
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
        $this->assertSame(1.1, (float) $strict->profit_units);
        $this->assertSame('LOST', $repli->status);
        $this->assertSame(-1.0, (float) $repli->profit_units);

        $performance = $service->performanceByTier();
        $this->assertSame(1.0, $performance['strict']['hit_rate']);
        $this->assertSame(1.1, $performance['strict']['profit_per_unit']);
        $this->assertSame(0.0, $performance['repli']['hit_rate']);
        $this->assertSame(-1.0, $performance['repli']['profit_per_unit']);
    }

    public function test_first_proposal_is_the_daily_ticket_and_alternatives_stay_separate(): void
    {
        $service = app(MontanteTicketService::class);
        $date = Carbon::now('Africa/Douala');
        $match = $this->finishedMatch(2, 0);

        $first = $service->record($date, $this->ticket($match), 'strict', 'sig-first');
        $second = $service->record($date, $this->ticket($match), 'repli', 'sig-second');

        $this->assertTrue($first->fresh()->is_daily);
        $this->assertFalse($second->fresh()->is_daily);
        $this->assertSame('sig-first', $service->dailyFor($date)?->signature);
    }

    public function test_fallback_tiers_keep_a_two_odds_floor_and_legacy_ticket_is_ignored(): void
    {
        foreach (MontanteProposalService::TIERS as $tier) {
            $this->assertGreaterThanOrEqual(2.0, $tier['min_odds']);
        }

        $service = app(MontanteTicketService::class);
        $date = Carbon::now('Africa/Douala');
        $match = $this->finishedMatch(2, 0);
        $legacy = $this->ticket($match);
        $legacy['combined_odds'] = 1.62;
        $service->record($date, $legacy, 'repli', 'sig-legacy', true);

        $this->assertNull($service->dailyFor($date));

        $valid = $service->record($date, $this->ticket($match), 'repli', 'sig-valid', true);
        $this->assertTrue($valid->is_daily);
        $this->assertSame('sig-valid', $service->dailyFor($date)?->signature);
        $this->assertSame(1, MontanteTicket::whereDate('date_for', $date->toDateString())->where('is_daily', true)->count());
    }

    public function test_recent_tickets_report_won_and_lost_verdicts(): void
    {
        $service = app(MontanteTicketService::class);
        $won = $this->finishedMatch(2, 0);
        $lost = $this->finishedMatch(1, 1);
        $date = Carbon::now('Africa/Douala');

        $service->record($date, $this->ticket($won), 'strict', 'sig-won', true);
        $service->record($date, $this->ticket($lost), 'repli', 'sig-lost', false);
        $service->settlePending();

        $recent = $service->recentTickets(5)->keyBy('status');
        $this->assertSame('Gagné', $recent['WON']['status_label']);
        $this->assertSame('Perdu', $recent['LOST']['status_label']);
        $this->assertSame('Gagnée', $recent['WON']['legs'][0]['outcome_label']);
        $this->assertSame('Perdue', $recent['LOST']['legs'][0]['outcome_label']);
    }

    public function test_settled_legs_train_a_bounded_factor_applied_to_next_legs(): void
    {
        $service = app(MontanteTicketService::class);
        $match = $this->finishedMatch(2, 0);
        $date = Carbon::now('Africa/Douala');

        for ($i = 0; $i < 15; $i++) {
            $ticket = $this->ticket($match);
            $ticket['selections'][0]['market_family'] = '1X2';
            $ticket['selections'][0]['model_prob'] = 0.6;
            $service->record($date, $ticket, 'strict', 'sig-cal-'.$i, true);
        }
        $service->settlePending();

        $calibration = $service->legCalibration();
        $this->assertSame(15, $calibration['1x2']['n']);
        $this->assertSame(15, $calibration['1x2']['won']);
        $this->assertGreaterThan(1.0, $calibration['1x2']['factor']);

        $adjusted = $service->applyCalibration(collect([[
            'market_family' => '1X2',
            'market_group' => '1N2',
            'model_prob' => 0.5,
            'odds' => 1.8,
        ]]))->first();
        $this->assertGreaterThan(0.5, $adjusted['model_prob']);
        $this->assertLessThanOrEqual(0.98, $adjusted['model_prob']);
    }

    public function test_learned_factor_applies_to_published_pick_legs_too(): void
    {
        $service = app(MontanteTicketService::class);
        $match = $this->finishedMatch(2, 0);
        $date = Carbon::now('Africa/Douala');

        // 15 jambes gagnées à 60 % annoncés : le facteur 1X2 doit monter.
        for ($i = 0; $i < 15; $i++) {
            $ticket = $this->ticket($match);
            $ticket['selections'][0]['market_family'] = '1X2';
            $ticket['selections'][0]['model_prob'] = 0.6;
            $service->record($date, $ticket, 'strict', 'sig-pub-'.$i, true);
        }
        $service->settlePending();
        $calibration = $service->legCalibration();

        $this->assertGreaterThan(1.0, $calibration['1x2']['factor']);

        // Deux candidats qui suivent le pronostic publié : la probabilité
        // publiée (0,62) remplace celle du marché, puis le facteur appris doit
        // s'appliquer (elle ne doit pas rester exactement à 0,62).
        $tomorrow = Carbon::now('Africa/Douala')->addDay()->startOfDay();
        $kickoff = $tomorrow->copy()->addHours(15);
        $targets = FootballMatch::with('officialPrediction')->orderBy('id')->take(2)->get();
        $this->assertCount(2, $targets);
        $candidates = [];
        foreach ($targets as $target) {
            $target->update(['status' => 'SCHEDULED', 'match_date_utc' => $kickoff->copy()->utc()]);
            $target->officialPrediction->update([
                'is_abstained' => false,
                'review_decision' => 'VALIDATED',
                'published_market' => '1N2',
                'published_selection' => 'home',
                'published_probability' => 0.62,
            ]);
            $candidates[] = [
                'match_id' => $target->id,
                'match_label' => 'Domicile vs Extérieur',
                'league' => 'Ligue',
                'match_date_utc' => $target->match_date_utc->toIso8601String(),
                'selection' => 'HOME',
                'selection_label' => 'Victoire Domicile',
                'market_group' => '1N2',
                'market_family' => '1X2',
                'model_prob' => 0.55,
                'odds' => 1.6,
                'odds_source' => 'Bookmaker test',
                'odds_updated_at' => Carbon::now('UTC')->subHour()->toIso8601String(),
                'price_basis' => 'bookmaker',
            ];
        }

        $this->mock(\App\Services\Parlay\ParlayService::class, function ($mock) use ($candidates): void {
            $mock->shouldReceive('bookmakerCandidatesForDate')->andReturn(collect($candidates));
        });
        $proposal = app(\App\Services\Montante\MontanteProposalService::class);
        $result = $proposal->propose($tomorrow);

        $this->assertNotNull($result['ticket']);
        $this->assertSame('strict', $result['tier_key']);
        foreach ($result['ticket']['selections'] as $selection) {
            $this->assertTrue((bool) ($selection['published_pick'] ?? false));
            $this->assertGreaterThan(0.62, $selection['model_prob']);
        }
    }

    public function test_daily_proposal_command_keeps_an_existing_daily_ticket(): void
    {
        $service = app(MontanteTicketService::class);
        $date = Carbon::now('Africa/Douala');
        $match = $this->finishedMatch(2, 0);
        $service->record($date, $this->ticket($match), 'strict', 'sig-existing', true);

        $this->artisan('oracle:montante-propose', ['--date' => $date->toDateString()])
            ->expectsOutputToContain('déjà proposé')
            ->assertSuccessful();

        $this->assertSame(1, MontanteTicket::count());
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
                'odds' => 2.1,
            ]],
            'combined_odds' => 2.1,
            'combined_probability' => 0.6,
        ];
    }
}
