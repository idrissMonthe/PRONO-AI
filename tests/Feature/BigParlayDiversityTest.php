<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\ModelVersion;
use App\Models\Prediction;
use App\Models\Season;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BigParlayDiversityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Teste que les gros combinés (buildBigParlayPicks) ne sont pas dominés par les V1/V2
     * même si les pronostics officiels sont tous des 1N2/home.
     */
    public function test_big_parlay_is_not_dominated_by_1x2_when_multimarket_alternatives_exist(): void
    {
        // Nettoyer les matchs futurs existants pour avoir un environnement contrôlé
        FootballMatch::whereIn('status', ['SCHEDULED', 'TIMED'])
            ->update(['match_date_utc' => now()->utc()->addDays(60)]);

        $league = League::first() ?? League::create(['name' => 'Test League', 'country' => 'France', 'code' => 'FL1_TEST', 'external_id' => 'FL1_TEST']);
        $season = Season::first() ?? Season::create(['league_id' => $league->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $modelVersion = ModelVersion::first() ?? ModelVersion::create(['version_name' => 'M3_MARKET_SPECIALISTS_v6', 'algorithm' => 'dixon_coles', 'status' => 'champion']);

        // Créer 10 matchs avec chacun un pronostic officiel 1N2/home, mais avec des marchés dérivés variés
        for ($i = 1; $i <= 10; $i++) {
            $homeTeam = Team::create(['name' => "Domicile {$i}", 'country' => 'France']);
            $awayTeam = Team::create(['name' => "Exterieur {$i}", 'country' => 'France']);

            $match = FootballMatch::create([
                'external_id' => "big-parlay-div-match-{$i}",
                'data_source' => 'test',
                'league_id' => $league->id,
                'season_id' => $season->id,
                'home_team_id' => $homeTeam->id,
                'away_team_id' => $awayTeam->id,
                'match_date_utc' => now()->utc()->addHours($i),
                'status' => 'SCHEDULED',
                'quality_score' => 90,
                'quality_tier' => 'usable',
            ]);

            Prediction::create([
                'match_id' => $match->id,
                'model_version_id' => $modelVersion->id,
                'content_hash' => hash('sha256', "pred-test-{$i}"),
                'is_official' => true,
                'is_abstained' => false,
                'published_market' => '1N2',
                'published_selection' => 'home',
                'published_probability' => 0.70,
                'prob_home' => 0.70,
                'prob_draw' => 0.20,
                'prob_away' => 0.10,
                'home_lambda' => 2.1,
                'away_lambda' => 0.6,
                'confidence_tier' => 'high',
                'quality_score' => 90,
                'truncated_residual_mass' => 0.0001,
                'warnings_json' => [],
                'derived_markets_json' => [
                    '1N2' => ['home' => 0.70, 'draw' => 0.20, 'away' => 0.10],
                    'double_chance' => ['1X' => 0.90, 'X2' => 0.30, '12' => 0.80],
                    'totals' => ['over_1_5' => 0.85, 'under_3_5' => 0.78, 'over_2_5' => 0.60, 'under_2_5' => 0.40],
                    'btts' => ['yes' => 0.52, 'no' => 0.48],
                    'clean_sheet' => ['home' => 0.45, 'away' => 0.15],
                    'team_totals' => [
                        'home' => ['over_0_5' => 0.88, 'over_1_5' => 0.65, 'under_0_5' => 0.12],
                        'away' => ['over_0_5' => 0.45, 'over_1_5' => 0.18, 'under_0_5' => 0.55],
                    ],
                    'goal_margin' => [
                        'home_by_2_plus' => 0.42,
                        'away_by_2_plus' => 0.05,
                    ],
                    'combos' => [
                        'home_win_over_2_5' => 0.48,
                    ],
                    // Marché de carton qui NE DOIT JAMAIS se retrouver dans le combiné
                    'market_predictions' => [
                        [
                            'market_id' => 'total_yellow_cards',
                            'selection' => 'over_3_5',
                            'probability' => 0.82,
                            'family' => 'cards',
                            'coverage' => 'full',
                            'market_status' => 'supported',
                        ],
                    ],
                ],
            ]);
        }

        $response = $this->get('/');
        $response->assertOk();
        $response->assertViewHas('bigParlayPicks', function (array $tiers): bool {
            foreach (['prudent', 'equilibre', 'audacieux'] as $risk) {
                $picks = $tiers[$risk];
                $this->assertNotEmpty($picks, "Le niveau {$risk} ne doit pas être vide.");

                // 1. Unicité du match : aucun match ne doit apparaître plus d'une fois dans le même combiné
                $matchIds = array_map(fn ($p) => $p['match']->id, $picks);
                $this->assertSame(count($matchIds), count(array_unique($matchIds)), "Doublon de match détecté dans le combiné {$risk}");

                // 2. Soft cap : au maximum 3 sélections de la famille 1X2 par combiné
                $oneX2Count = 0;
                foreach ($picks as $pick) {
                    $market = $pick['market'] ?? '';
                    if (in_array($market, ['1N2', '1X2', 'Résultat'], true)) {
                        $oneX2Count++;
                    }
                }
                $this->assertLessThanOrEqual(3, $oneX2Count, "Le combiné {$risk} contient trop de sélections 1X2 ({$oneX2Count} > 3)");

                // 3. Aucun marché de carton/discipline
                foreach ($picks as $pick) {
                    $this->assertStringNotContainsStringIgnoringCase('carton', $pick['market'] ?? '');
                    $this->assertStringNotContainsStringIgnoringCase('card', $pick['market'] ?? '');
                    $this->assertStringNotContainsStringIgnoringCase('jaune', $pick['label'] ?? '');
                }
            }

            return true;
        });

        // 4. Souveraineté de Python : le pronostic officiel en base n'a JAMAIS été modifié
        $officialPicks = Prediction::where('is_official', true)
            ->where('published_market', '1N2')
            ->where('published_selection', 'home')
            ->count();
        $this->assertSame(10, $officialPicks, "Le pronostic officiel Python ne doit jamais être modifié silencieusement.");
    }

    /**
     * Teste qu'un combiné ne force pas artificiellement 10 sélections lorsque
     * le nombre de matchs fiables disponibles est insuffisant.
     */
    public function test_big_parlay_does_not_artificially_pad_when_fewer_matches_available(): void
    {
        FootballMatch::whereIn('status', ['SCHEDULED', 'TIMED'])
            ->update(['match_date_utc' => now()->utc()->addDays(60)]);

        $league = League::first() ?? League::create(['name' => 'Test League 2', 'country' => 'France', 'code' => 'FL2_TEST', 'external_id' => 'FL2_TEST']);
        $season = Season::first() ?? Season::create(['league_id' => $league->id, 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026, 'is_current' => true]);
        $modelVersion = ModelVersion::first() ?? ModelVersion::create(['version_name' => 'M3_MARKET_SPECIALISTS_v6', 'algorithm' => 'dixon_coles', 'status' => 'champion']);

        // Créer seulement 4 matchs programmés
        for ($i = 1; $i <= 4; $i++) {
            $homeTeam = Team::create(['name' => "Mini Domicile {$i}", 'country' => 'France']);
            $awayTeam = Team::create(['name' => "Mini Exterieur {$i}", 'country' => 'France']);

            $match = FootballMatch::create([
                'external_id' => "mini-match-{$i}",
                'data_source' => 'test',
                'league_id' => $league->id,
                'season_id' => $season->id,
                'home_team_id' => $homeTeam->id,
                'away_team_id' => $awayTeam->id,
                'match_date_utc' => now()->utc()->addHours($i),
                'status' => 'SCHEDULED',
                'quality_score' => 90,
                'quality_tier' => 'usable',
            ]);

            Prediction::create([
                'match_id' => $match->id,
                'model_version_id' => $modelVersion->id,
                'content_hash' => hash('sha256', "pred-test-{$i}"),
                'is_official' => true,
                'is_abstained' => false,
                'published_market' => 'double_chance',
                'published_selection' => '1X',
                'published_probability' => 0.80,
                'prob_home' => 0.55,
                'prob_draw' => 0.25,
                'prob_away' => 0.20,
                'home_lambda' => 1.8,
                'away_lambda' => 0.9,
                'confidence_tier' => 'high',
                'quality_score' => 90,
                'truncated_residual_mass' => 0.0001,
                'warnings_json' => [],
                'derived_markets_json' => [
                    '1N2' => ['home' => 0.55, 'draw' => 0.25, 'away' => 0.20],
                    'double_chance' => ['1X' => 0.80, 'X2' => 0.45],
                    'totals' => ['over_1_5' => 0.80, 'under_3_5' => 0.75],
                ],
            ]);
        }

        $response = $this->get('/');
        $response->assertOk();
        $response->assertViewHas('bigParlayPicks', function (array $tiers): bool {
            foreach ($tiers as $risk => $picks) {
                // Le nombre de sélections doit être <= 4 (pas de duplication ni de remplissage forcé à 10)
                $this->assertLessThanOrEqual(4, count($picks), "Le combiné {$risk} ne doit pas inventer de sélections pour atteindre 10.");
            }

            return true;
        });
    }
}
