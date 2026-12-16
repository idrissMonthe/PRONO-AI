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

class ParlayGenerationReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SampleMatchesSeeder::class);
    }

    public function test_the_same_coupon_is_updated_instead_of_duplicated(): void
    {
        $service = app(ParlayService::class);
        $date = Carbon::now('Africa/Douala')->startOfDay();

        $selections = [[
            'match_id' => 1,
            'match_label' => 'Equipe A vs Equipe B',
            'league' => 'Ligue test',
            'selection_label' => 'Victoire Equipe A',
            'model_prob' => 0.70,
            'odds' => 1.50,
            'price_basis' => 'bookmaker',
        ]];

        $method = new \ReflectionMethod(ParlayService::class, 'createParlayRecord');
        $method->setAccessible(true);

        $first = $method->invoke($service, 'Coupon test', $date, 'MODERE', $selections);
        $second = $method->invoke($service, 'Coupon test', $date, 'MODERE', $selections);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Parlay::count());
    }

    public function test_a_settled_coupon_is_never_rewritten(): void
    {
        $service = app(ParlayService::class);
        $date = Carbon::now('Africa/Douala')->startOfDay();

        $selections = [[
            'match_id' => 2,
            'match_label' => 'Equipe C vs Equipe D',
            'league' => 'Ligue test',
            'selection_label' => 'Victoire Equipe C',
            'model_prob' => 0.60,
            'odds' => 1.70,
            'price_basis' => 'bookmaker',
        ]];

        $method = new \ReflectionMethod(ParlayService::class, 'createParlayRecord');
        $method->setAccessible(true);

        $parlay = $method->invoke($service, 'Coupon regle', $date, 'EQUILIBRE', $selections);
        $parlay->update(['status' => 'WON']);

        $selections[0]['model_prob'] = 0.95;
        $again = $method->invoke($service, 'Coupon regle', $date, 'EQUILIBRE', $selections);

        $this->assertSame('WON', $again->status);
        $this->assertSame(0.6, (float) $again->selections_json[0]['model_prob']);
        $this->assertSame(1, Parlay::count());
    }

    public function test_the_database_refuses_two_coupons_with_the_same_date_and_title(): void
    {
        $date = Carbon::now('Africa/Douala')->toDateString();
        $attributes = [
            'title' => 'Coupon unique',
            'date_for' => $date,
            'risk_level' => 'MODERE',
            'risk_score' => 5.0,
            'combined_odds' => 2.0,
            'combined_prob' => 0.5,
            'selections_json' => [],
            'status' => 'PENDING',
        ];

        Parlay::create($attributes);
        $this->expectException(\Illuminate\Database\QueryException::class);
        Parlay::create($attributes);
    }

    public function test_the_migration_keeps_one_coupon_and_the_settled_status(): void
    {
        $date = Carbon::now('Africa/Douala')->toDateString();

        // On retire la contrainte pour recréer l'état d'avant la migration.
        \Illuminate\Support\Facades\Schema::table('parlays', function ($table): void {
            $table->dropUnique('parlays_date_for_title_unique');
        });

        $attributes = [
            'title' => 'Coupon double',
            'date_for' => $date,
            'risk_level' => 'EQUILIBRE',
            'risk_score' => 6.0,
            'combined_odds' => 3.0,
            'combined_prob' => 0.4,
            'selections_json' => [],
        ];

        $pending = Parlay::create($attributes + ['status' => 'PENDING']);
        $settled = Parlay::create($attributes + ['status' => 'WON']);
        $third = Parlay::create($attributes + ['status' => 'PENDING']);

        $migration = require database_path('migrations/2026_12_13_000001_add_unique_date_title_to_parlays_table.php');
        $migration->up();

        $rows = Parlay::whereDate('date_for', $date)->where('title', 'Coupon double')->get();

        $this->assertCount(1, $rows);
        $this->assertSame($settled->id, $rows->first()->id);
        $this->assertSame('WON', $rows->first()->status);
        $this->assertNull(Parlay::find($pending->id));
        $this->assertNull(Parlay::find($third->id));
    }

    public function test_a_day_completes_the_missing_safety_coupon_later(): void
    {
        $target = Carbon::now('Africa/Douala')->copy()->addDays(5)->startOfDay();
        FootballMatch::whereIn('status', ['SCHEDULED', 'TIMED'])
            ->update(['match_date_utc' => $target->copy()->addDays(60)]);

        $baseMatch = FootballMatch::with('officialPrediction')->whereHas('officialPrediction')->firstOrFail();
        $marketId = Market::where('code', '1N2')->value('id');
        $bookmaker = Bookmaker::firstOrFail();
        $matchIds = [];

        foreach (range(0, 2) as $index) {
            $match = FootballMatch::create([
                'external_id' => 'complete-day-'.$index,
                'data_source' => 'test',
                'league_id' => $baseMatch->league_id,
                'season_id' => $baseMatch->season_id,
                'home_team_id' => $baseMatch->home_team_id,
                'away_team_id' => $baseMatch->away_team_id,
                'match_date_utc' => $target->copy()->addHours(15 + $index)->utc(),
                'status' => 'SCHEDULED',
                'quality_score' => 95,
                'quality_tier' => 'usable',
            ]);

            $prediction = $baseMatch->officialPrediction->replicate();
            $prediction->match_id = $match->id;
            $prediction->is_official = true;
            $prediction->is_abstained = false;
            $prediction->confidence_tier = 'high';
            $prediction->quality_score = 95;
            $prediction->home_lambda = 1.8;
            $prediction->away_lambda = 0.9;
            $prediction->truncated_residual_mass = 0.000001;
            $prediction->warnings_json = [];
            $prediction->derived_markets_json = array_merge($prediction->derived_markets_json ?? [], [
                '1N2' => ['home' => 0.62, 'draw' => 0.22, 'away' => 0.16],
                'double_chance' => ['1X' => 0.84, 'X2' => 0.38, '12' => 0.78],
            ]);
            $prediction->save();

            foreach (['HOME' => 1.60, 'DRAW' => 4.20, 'AWAY' => 6.00] as $selection => $price) {
                OddsSnapshot::create([
                    'match_id' => $match->id,
                    'bookmaker_id' => $bookmaker->id,
                    'market_id' => $marketId,
                    'selection' => $selection,
                    'decimal_odds' => $price,
                    'snapshot_time_utc' => Carbon::now()->subMinutes(20),
                    'source' => 'test',
                ]);
            }

            $matchIds[] = $match->id;
        }

        // Le coupon sécurité exige une famille calibrée : 30 évaluations réglées.
        $evaluated = \App\Models\Prediction::where('match_id', $matchIds[0])->firstOrFail();
        foreach (range(1, 30) as $index) {
            \App\Models\PredictionEvaluation::create([
                'prediction_id' => $evaluated->id,
                'match_id' => $matchIds[0],
                'market_group' => '1X2',
                'market_key' => 'calibration-'.$index,
                'predicted_label' => 'Victoire domicile',
                'predicted_probability' => 0.60,
                'actual_label' => 'Victoire domicile',
                'status' => $index % 2 === 0 ? 'WON' : 'LOST',
                'evaluated_at_utc' => Carbon::now()->subDays(2),
            ]);
        }

        // La journée contient déjà un coupon audacieux, mais pas le coupon sécurité.
        $existing = Parlay::create([
            'title' => 'Combiné Audacieux Rendement (3 Sélections)',
            'date_for' => $target->toDateString(),
            'risk_level' => 'AUDACIEUX',
            'risk_score' => 7.5,
            'combined_odds' => 9.0,
            'combined_prob' => 0.12,
            'selections_json' => [[
                'match_id' => $matchIds[0],
                'match_label' => 'Equipe A vs Equipe B',
                'league' => 'Ligue test',
                'selection_label' => 'Victoire Equipe A',
                'model_prob' => 0.40,
                'odds' => 2.50,
                'price_basis' => 'bookmaker',
            ]],
            'status' => 'PENDING',
        ]);

        $parlays = app(ParlayService::class)->getOrGenerateDailyParlays($target);

        $titles = $parlays->pluck('title');
        $this->assertTrue($titles->contains('Combiné Sécurité & Confiance (2 Sélections)'), 'Le coupon sécurité devait être complété.');
        $this->assertSame($titles->count(), $titles->unique()->count());
        $this->assertSame($existing->id, Parlay::where('title', 'Combiné Audacieux Rendement (3 Sélections)')->first()->id);

        $safety = $parlays->firstWhere('title', 'Combiné Sécurité & Confiance (2 Sélections)');
        $this->assertCount(2, $safety->selections_json);
        $this->assertNotContains($matchIds[0], collect($safety->selections_json)->pluck('match_id')->all());
    }

    public function test_a_coupon_for_a_future_date_keeps_only_matches_from_that_date_or_later(): void
    {
        $target = Carbon::now('Africa/Douala')->copy()->addDays(5)->startOfDay();
        $startUtc = $target->copy()->startOfDay()->utc();

        // Les matchs du seeder sortent de la fenêtre : seuls nos cas comptent.
        FootballMatch::whereIn('status', ['SCHEDULED', 'TIMED'])
            ->update(['match_date_utc' => $target->copy()->addDays(60)]);

        $baseMatch = FootballMatch::with('officialPrediction')->whereHas('officialPrediction')->firstOrFail();
        $marketId = Market::where('code', '1N2')->value('id');
        $bookmaker = Bookmaker::firstOrFail();

        $makeMatch = function (Carbon $kickoff, string $tag) use ($baseMatch, $marketId, $bookmaker): FootballMatch {
            $match = FootballMatch::create([
                'external_id' => 'future-parlay-'.$tag,
                'data_source' => 'test',
                'league_id' => $baseMatch->league_id,
                'season_id' => $baseMatch->season_id,
                'home_team_id' => $baseMatch->home_team_id,
                'away_team_id' => $baseMatch->away_team_id,
                'match_date_utc' => $kickoff->copy()->utc(),
                'status' => 'SCHEDULED',
                'quality_score' => 95,
                'quality_tier' => 'usable',
            ]);

            $prediction = $baseMatch->officialPrediction->replicate();
            $prediction->match_id = $match->id;
            $prediction->is_official = true;
            $prediction->is_abstained = false;
            $prediction->confidence_tier = 'high';
            $prediction->quality_score = 95;
            $prediction->home_lambda = 1.6;
            $prediction->away_lambda = 1.1;
            $prediction->truncated_residual_mass = 0.000001;
            $prediction->warnings_json = [];
            // Proba proche des cotes pour passer le contrôle modèle/marché.
            $prediction->derived_markets_json = array_merge($prediction->derived_markets_json ?? [], [
                '1N2' => ['home' => 0.45, 'draw' => 0.28, 'away' => 0.27],
                'double_chance' => ['1X' => 0.73, 'X2' => 0.55, '12' => 0.72],
                'totals' => ['over_2_5' => 0.55, 'under_2_5' => 0.45],
            ]);
            $prediction->save();

            foreach (['HOME' => 2.10, 'DRAW' => 3.40, 'AWAY' => 3.30] as $selection => $price) {
                OddsSnapshot::create([
                    'match_id' => $match->id,
                    'bookmaker_id' => $bookmaker->id,
                    'market_id' => $marketId,
                    'selection' => $selection,
                    'decimal_odds' => $price,
                    'snapshot_time_utc' => Carbon::now()->subMinutes(30),
                    'source' => 'test',
                ]);
            }

            // Un second marché permet un coupon à 3 sélections malgré le
            // plafond de deux sélections par marché.
            OddsSnapshot::create([
                'match_id' => $match->id,
                'bookmaker_id' => $bookmaker->id,
                'market_id' => Market::where('code', 'totals')->value('id'),
                'selection' => 'OVER',
                'line' => 2.5,
                'decimal_odds' => 1.90,
                'snapshot_time_utc' => Carbon::now()->subMinutes(30),
                'source' => 'test',
            ]);

            return $match;
        };

        $beforeIds = [
            $makeMatch($target->copy()->subDays(4)->setTime(18, 0), 'before-a')->id,
            $makeMatch($target->copy()->subDay()->setTime(20, 0), 'before-b')->id,
        ];
        $afterIds = [
            $makeMatch($target->copy()->setTime(18, 0), 'after-a')->id,
            $makeMatch($target->copy()->addDay()->setTime(19, 0), 'after-b')->id,
            $makeMatch($target->copy()->addDays(2)->setTime(20, 0), 'after-c')->id,
        ];

        $parlays = app(ParlayService::class)->generateDailyParlays($target);

        $this->assertNotEmpty($parlays, 'Un coupon était attendu pour la date future.');

        foreach ($parlays as $parlay) {
            foreach ($parlay->selections_json as $selection) {
                $kickoff = Carbon::parse($selection['match_date_utc']);
                $this->assertTrue(
                    $kickoff->greaterThanOrEqualTo($startUtc),
                    "Le coupon {$parlay->title} contient un match antérieur à la date demandée : {$selection['match_date_utc']}."
                );
                $this->assertNotContains((int) $selection['match_id'], $beforeIds);
            }
        }

        $usedIds = $parlays->flatMap(fn (Parlay $parlay) => collect($parlay->selections_json)->pluck('match_id'))
            ->map(fn ($id) => (int) $id)
            ->unique();
        $this->assertTrue($usedIds->intersect($afterIds)->isNotEmpty(), 'Aucun match de la date cible n’a été utilisé.');
    }

    public function test_an_open_coupon_takes_the_freshest_odds(): void
    {
        $match = FootballMatch::whereIn('status', ['SCHEDULED', 'TIMED'])->firstOrFail();
        $marketId = Market::where('code', '1N2')->value('id');
        $bookmaker = Bookmaker::firstOrFail();
        $date = Carbon::now('Africa/Douala')->startOfDay();

        // On isole le match : les cotes du seeder ne doivent pas interférer.
        OddsSnapshot::where('match_id', $match->id)->where('market_id', $marketId)->delete();

        $oldSnapshot = OddsSnapshot::create([
            'match_id' => $match->id,
            'bookmaker_id' => $bookmaker->id,
            'market_id' => $marketId,
            'selection' => 'HOME',
            'decimal_odds' => 2.00,
            'snapshot_time_utc' => Carbon::now()->subHours(3),
            'source' => 'test',
        ]);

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
            'odds' => 2.00,
            'price_basis' => 'bookmaker',
            'odds_updated_at' => $oldSnapshot->snapshot_time_utc->toIso8601String(),
        ]]);

        $this->assertSame(2.0, (float) $parlay->combined_odds);

        OddsSnapshot::create([
            'match_id' => $match->id,
            'bookmaker_id' => $bookmaker->id,
            'market_id' => $marketId,
            'selection' => 'HOME',
            'decimal_odds' => 2.50,
            'snapshot_time_utc' => Carbon::now(),
            'source' => 'test',
        ]);

        $this->assertSame(1, $service->refreshPendingParlays($date));

        $parlay->refresh();
        $this->assertSame(2.5, (float) $parlay->combined_odds);
        $this->assertSame(2.5, (float) $parlay->selections_json[0]['odds']);
        $this->assertSame(0.5, (float) $parlay->expected_value);
        $this->assertNotSame(
            $oldSnapshot->snapshot_time_utc->toIso8601String(),
            $parlay->selections_json[0]['odds_updated_at']
        );
    }

    public function test_generating_the_day_twice_keeps_one_coupon_per_title(): void
    {
        $this->travelTo(Carbon::now('Africa/Douala')->startOfDay()->addHours(12));
        $date = Carbon::now('Africa/Douala')->copy()->startOfDay();
        $service = app(ParlayService::class);

        $service->generateDailyParlays($date);
        $afterFirst = Parlay::whereDate('date_for', $date->toDateString())->count();

        $service->generateDailyParlays($date);
        $afterSecond = Parlay::whereDate('date_for', $date->toDateString())->count();

        $this->assertSame($afterFirst, $afterSecond);

        $titles = Parlay::whereDate('date_for', $date->toDateString())->pluck('title');
        $this->assertSame($titles->count(), $titles->unique()->count());
        $this->travelBack();
    }
}
