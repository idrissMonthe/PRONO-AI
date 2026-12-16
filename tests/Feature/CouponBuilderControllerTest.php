<?php

namespace Tests\Feature;

use App\Services\Parlay\ParlayService;
use Carbon\Carbon;
use Tests\TestCase;

class CouponBuilderControllerTest extends TestCase
{
    public function test_coupon_builder_page_displays_the_working_form(): void
    {
        $this->get(route('coupon-builder.index'))
            ->assertOk()
            ->assertSee('Créer un coupon')
            ->assertSee('name="target_odds"', false)
            ->assertSee('name="max_matches"', false)
            ->assertSee('name="date"', false)
            ->assertSee('Générer le coupon')
            ->assertDontSee('Disponible bientôt');
    }

    public function test_generation_returns_exactly_the_requested_number_of_distinct_matches(): void
    {
        $date = Carbon::now('Africa/Douala')->startOfDay()->addDay()->toDateString();
        $this->mock(ParlayService::class)
            ->shouldReceive('bookmakerCandidatesForDate')
            ->once()
            ->andReturn(collect($this->candidateRows($date)));

        $response = $this->post(route('coupon-builder.generate'), [
            'target_odds' => '2.00',
            'max_matches' => 4,
            'date' => $date,
        ]);

        $response->assertRedirect(route('coupon-builder.index', [
            'date' => $date,
            'target_odds' => '2.00',
            'max_matches' => 4,
        ]));

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('4 matchs · cote obtenue 2,07')
            ->assertSee('matchs distincts')
            ->assertDontSee('Disponible bientôt');
    }

    public function test_no_coupon_explains_when_the_candidate_pool_is_empty(): void
    {
        $date = Carbon::now('Africa/Douala')->startOfDay()->toDateString();
        $this->mock(ParlayService::class)
            ->shouldReceive('bookmakerCandidatesForDate')
            ->once()
            ->andReturn(collect());

        $response = $this->post(route('coupon-builder.generate'), [
            'target_odds' => '2.00',
            'max_matches' => 2,
            'date' => $date,
        ]);

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('Aucun coupon conforme trouvé')
            ->assertSee('0 sélection(s) éligible(s) couvrent 0 match(s) distinct(s)')
            ->assertSee('cote bookmaker récente')
            ->assertDontSee('Disponible bientôt');
    }

    public function test_shortage_offers_an_explicit_retry_with_the_available_distinct_match_count(): void
    {
        $date = Carbon::now('Africa/Douala')->startOfDay()->addDay()->toDateString();
        $this->mock(ParlayService::class)
            ->shouldReceive('bookmakerCandidatesForDate')
            ->once()
            ->andReturn(collect($this->candidateRows($date)));

        $response = $this->post(route('coupon-builder.generate'), [
            'target_odds' => '20.00',
            'max_matches' => 5,
            'date' => $date,
        ]);

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('couvrent 4 match(s) distinct(s)')
            ->assertSee('Essayer avec 4 matchs disponibles');
    }

    public function test_regeneration_excludes_the_current_ticket_and_reports_when_options_are_exhausted(): void
    {
        $date = Carbon::now('Africa/Douala')->startOfDay()->addDay()->toDateString();
        $this->mock(ParlayService::class)
            ->shouldReceive('bookmakerCandidatesForDate')
            ->twice()
            ->andReturn(collect($this->candidateRows($date)));

        $generated = $this->post(route('coupon-builder.generate'), [
            'target_odds' => '2.00',
            'max_matches' => 4,
            'date' => $date,
        ]);
        $page = $this->get($generated->headers->get('Location'));
        preg_match('/name="ticket_signature" value="([a-f0-9]{64})"/', $page->getContent(), $matches);
        $this->assertNotEmpty($matches[1] ?? null);

        $regenerated = $this->post(route('coupon-builder.regenerate'), [
            'target_odds' => '2.00',
            'max_matches' => 4,
            'date' => $date,
            'ticket_signature' => $matches[1],
        ]);

        $this->get($regenerated->headers->get('Location'))
            ->assertOk()
            ->assertSee('Toutes les variantes ont été proposées')
            ->assertSee('Générer le coupon');
    }

    /** @return array<int, array<string, mixed>> */
    private function candidateRows(string $date): array
    {
        $kickoff = Carbon::parse($date, 'Africa/Douala')->setTime(12, 0)->utc()->toIso8601String();
        $quotedAt = Carbon::now('UTC')->toIso8601String();

        return collect(range(1, 4))->map(fn (int $id): array => [
            'match_id' => $id,
            'match_label' => "Équipe {$id}A vs Équipe {$id}B",
            'league' => 'Ligue de test',
            'match_date_utc' => $kickoff,
            'selection' => 'HOME',
            'selection_label' => "Victoire équipe {$id}A",
            'market_group' => '1N2',
            'model_prob' => 0.80,
            'odds' => 1.20,
            'odds_source' => 'Bookmaker test',
            'odds_updated_at' => $quotedAt,
            'price_basis' => 'bookmaker',
            'family_calibrated' => true,
        ])->all();
    }
}
