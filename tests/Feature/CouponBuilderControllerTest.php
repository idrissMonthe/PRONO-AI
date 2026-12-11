<?php

namespace Tests\Feature;

use App\Services\Parlay\ParlayService;
use Carbon\Carbon;
use Tests\TestCase;

class CouponBuilderControllerTest extends TestCase
{
    public function test_coupon_builder_page_is_marked_available_soon_and_hides_the_form(): void
    {
        $this->get(route('coupon-builder.index'))
            ->assertOk()
            ->assertSee('Disponible bientôt')
            ->assertDontSee('name="target_odds"')
            ->assertDontSee('Générer le coupon');
    }

    public function test_coupon_backend_route_remains_available_while_the_page_is_on_standby(): void
    {
        $this->mock(ParlayService::class)
            ->shouldReceive('bookmakerCandidatesForDate')
            ->once()
            ->andReturn(collect());

        $this->post(route('coupon-builder.generate'), [
            'target_odds' => '2.00',
            'max_matches' => 2,
            'date' => Carbon::now('Africa/Douala')->toDateString(),
        ])->assertOk()
            ->assertSee('Disponible bientôt')
            ->assertDontSee('name="target_odds"');
    }
}
