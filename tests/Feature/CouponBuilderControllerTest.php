<?php

namespace Tests\Feature;

use App\Services\Parlay\ParlayService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CouponBuilderControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_coupon_builder_page_displays_the_working_form(): void
    {
        $this->get(route('coupon-builder.index'))
            ->assertOk()
            ->assertSee('Créer un coupon')
            ->assertSee('name="target_odds"', false)
            ->assertSee('name="max_matches"', false)
            ->assertSee('name="date"', false)
            ->assertSee('Générer le coupon')
            ->assertSee('Taça de Portugal')
            ->assertSee('excluent les matchs sans cote bookmaker récente')
            ->assertDontSee('Disponible bientôt');
    }

    public function test_montante_page_states_that_matches_without_odds_are_excluded(): void
    {
        $this->get(route('montante.index'))
            ->assertOk()
            ->assertSee('Taça de Portugal')
            ->assertSee('exclus de la Montante')
            ->assertSee('les critères ne sont pas assouplis');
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

    public function test_multiple_regenerations_do_not_hit_heavy_rate_limit_or_session_collision(): void
    {
        $date = Carbon::now('Africa/Douala')->startOfDay()->addDay()->toDateString();
        $kickoff = Carbon::parse($date, 'Africa/Douala')->setTime(15, 0)->utc()->toIso8601String();
        $quotedAt = Carbon::now('UTC')->toIso8601String();

        $rows = collect(range(1, 3))->flatMap(fn (int $id): array => [
            [
                'match_id' => $id,
                'match_label' => "Équipe {$id}A vs Équipe {$id}B",
                'league' => 'Ligue de test',
                'match_date_utc' => $kickoff,
                'selection' => 'HOME',
                'selection_label' => "Victoire équipe {$id}A",
                'market_group' => '1N2',
                'model_prob' => 0.72,
                'odds' => 1.24,
                'odds_source' => 'Bookmaker test',
                'odds_updated_at' => $quotedAt,
                'price_basis' => 'bookmaker',
                'family_calibrated' => true,
            ],
            [
                'match_id' => $id,
                'match_label' => "Équipe {$id}A vs Équipe {$id}B",
                'league' => 'Ligue de test',
                'match_date_utc' => $kickoff,
                'selection' => 'OVER_1_5',
                'selection_label' => 'Plus de 1,5 buts',
                'market_group' => 'Totaux',
                'model_prob' => 0.70,
                'odds' => 1.26,
                'odds_source' => 'Bookmaker test',
                'odds_updated_at' => $quotedAt,
                'price_basis' => 'bookmaker',
                'family_calibrated' => true,
            ],
        ])->all();

        $this->mock(ParlayService::class)
            ->shouldReceive('bookmakerCandidatesForDate')
            ->times(6)
            ->andReturn(collect($rows));

        $response = $this->post(route('coupon-builder.generate'), [
            'target_odds' => '1.90',
            'max_matches' => 3,
            'date' => $date,
        ]);
        $response->assertRedirect();
        $page = $this->get($response->headers->get('Location'))->assertOk();

        for ($i = 0; $i < 5; $i++) {
            preg_match('/name="ticket_signature" value="([a-f0-9]{64})"/', $page->getContent(), $matches);
            $this->assertNotEmpty($matches[1] ?? null);

            $regen = $this->post(route('coupon-builder.regenerate'), [
                'target_odds' => '1.90',
                'max_matches' => 3,
                'date' => $date,
                'ticket_signature' => $matches[1],
            ]);
            $regen->assertRedirect();
            $page = $this->get($regen->headers->get('Location'))->assertOk();
        }
    }

    public function test_rounding_boundary_allows_product_rounding_to_maximum_odds_and_displays_exact_ceiling(): void
    {
        $date = Carbon::now('Africa/Douala')->startOfDay()->addDay()->toDateString();
        $kickoff = Carbon::parse($date, 'Africa/Douala')->setTime(16, 0)->utc()->toIso8601String();
        $quotedAt = Carbon::now('UTC')->toIso8601String();

        // 1.45 * 1.45 = 2.1025, qui s'arrondit à 2.10 (dans le plafond de 2.00 * 1.05 = 2.10)
        $rows = collect([1, 2])->map(fn (int $id): array => [
            'match_id' => $id,
            'match_label' => "Équipe {$id}A vs Équipe {$id}B",
            'league' => 'Ligue de test',
            'match_date_utc' => $kickoff,
            'selection' => 'HOME',
            'selection_label' => "Victoire équipe {$id}A",
            'market_group' => '1N2',
            'model_prob' => 0.68,
            'odds' => 1.45,
            'odds_source' => 'Bookmaker test',
            'odds_updated_at' => $quotedAt,
            'price_basis' => 'bookmaker',
            'family_calibrated' => true,
        ])->all();

        $this->mock(ParlayService::class)
            ->shouldReceive('bookmakerCandidatesForDate')
            ->once()
            ->andReturn(collect($rows));

        $generated = $this->post(route('coupon-builder.generate'), [
            'target_odds' => '2.00',
            'max_matches' => 2,
            'date' => $date,
        ]);
        $generated->assertRedirect();

        $this->get($generated->headers->get('Location'))
            ->assertOk()
            ->assertSee('Maximum autorisé : 2,10.')
            ->assertSee('2,10');

        // Vérifier aussi que target_odds = 2.10 affiche 2,20 (intdiv(210*105, 100)/100) et non 2,21
        $this->get(route('coupon-builder.index', ['target_odds' => '2.10', 'max_matches' => 2, 'date' => $date]))
            ->assertOk()
            ->assertSee('Maximum autorisé : 2,20.');
    }

    public function test_tiered_odds_freshness_accepts_36h_odds_and_rejects_over_72h(): void
    {
        $date = Carbon::now('Africa/Douala')->startOfDay()->addDay()->toDateString();
        $kickoff = Carbon::parse($date, 'Africa/Douala')->setTime(18, 0)->utc()->toIso8601String();
        $hours36Ago = Carbon::now('UTC')->subHours(36)->toIso8601String();
        $hours80Ago = Carbon::now('UTC')->subHours(80)->toIso8601String();

        $rows = [
            [
                'match_id' => 1,
                'match_label' => 'Équipe 1A vs Équipe 1B',
                'league' => 'Ligue de test',
                'match_date_utc' => $kickoff,
                'selection' => 'HOME',
                'selection_label' => 'Victoire équipe 1A',
                'market_group' => '1N2',
                'model_prob' => 0.72,
                'odds' => 1.45,
                'odds_source' => 'Pinnacle',
                'odds_updated_at' => $hours36Ago,
                'price_basis' => 'bookmaker',
                'family_calibrated' => true,
            ],
            [
                'match_id' => 2,
                'match_label' => 'Équipe 2A vs Équipe 2B',
                'league' => 'Ligue de test',
                'match_date_utc' => $kickoff,
                'selection' => 'HOME',
                'selection_label' => 'Victoire équipe 2A',
                'market_group' => '1N2',
                'model_prob' => 0.72,
                'odds' => 1.45,
                'odds_source' => 'Pinnacle',
                'odds_updated_at' => $hours36Ago,
                'price_basis' => 'bookmaker',
                'family_calibrated' => true,
            ],
            [
                'match_id' => 3,
                'match_label' => 'Équipe 3A vs Équipe 3B',
                'league' => 'Ligue de test',
                'match_date_utc' => $kickoff,
                'selection' => 'HOME',
                'selection_label' => 'Victoire équipe 3A',
                'market_group' => '1N2',
                'model_prob' => 0.90,
                'odds' => 1.45,
                'odds_source' => 'Pinnacle',
                'odds_updated_at' => $hours80Ago,
                'price_basis' => 'bookmaker',
                'family_calibrated' => true,
            ],
        ];

        $this->mock(ParlayService::class)
            ->shouldReceive('bookmakerCandidatesForDate')
            ->once()
            ->andReturn(collect($rows));

        $generated = $this->post(route('coupon-builder.generate'), [
            'target_odds' => '2.00',
            'max_matches' => 2,
            'date' => $date,
        ]);
        $generated->assertRedirect();

        $this->get($generated->headers->get('Location'))
            ->assertOk()
            ->assertSee('Équipe 1A vs Équipe 1B')
            ->assertSee('Équipe 2A vs Équipe 2B')
            ->assertDontSee('Équipe 3A vs Équipe 3B');
    }

    public function test_a_busy_day_with_many_matches_returns_a_valid_coupon(): void
    {
        $date = Carbon::now('Africa/Douala')->startOfDay()->addDay()->toDateString();
        $kickoff = Carbon::parse($date, 'Africa/Douala')->setTime(18, 0)->utc()->toIso8601String();
        $quotedAt = Carbon::now('UTC')->toIso8601String();

        $rows = [];
        for ($match = 1; $match <= 14; $match++) {
            for ($option = 0; $option < 12; $option++) {
                $rows[] = [
                    'match_id' => $match,
                    'match_label' => "Équipe {$match}A vs Équipe {$match}B",
                    'league' => 'Ligue de test',
                    'match_date_utc' => $kickoff,
                    'selection' => 'S'.$option,
                    'selection_label' => 'Sélection '.$option,
                    'market_group' => 'Groupe '.($option % 4),
                    'model_prob' => round(0.82 - 0.025 * $option, 4),
                    'odds' => round(1.20 + 0.22 * $option, 2),
                    'odds_source' => 'Bookmaker test',
                    'odds_updated_at' => $quotedAt,
                    'price_basis' => 'bookmaker',
                    'family_calibrated' => $option % 2 === 0,
                ];
            }
        }

        $this->mock(ParlayService::class)
            ->shouldReceive('bookmakerCandidatesForDate')
            ->once()
            ->andReturn(collect($rows));

        $response = $this->post(route('coupon-builder.generate'), [
            'target_odds' => '30.00',
            'max_matches' => 10,
            'date' => $date,
        ]);
        $response->assertRedirect();

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('10 matchs · cote obtenue')
            ->assertDontSee('Aucun coupon conforme trouvé');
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
