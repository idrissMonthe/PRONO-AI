<?php

namespace Tests\Unit;

use App\Models\Prediction;
use App\Services\Prediction\PredictionRevisionService;
use Tests\TestCase;

class PredictionRevisionServiceTest extends TestCase
{
    private function service(): PredictionRevisionService
    {
        return new PredictionRevisionService();
    }

    private function predictionResult(array $markets): array
    {
        return ['markets' => $markets, 'top_scores' => []];
    }

    public function test_btts_with_real_bookmaker_odds_stays_available_without_replacing_python(): void
    {
        $review = $this->service()->review($this->predictionResult([
            '1N2' => ['home' => 0.55, 'draw' => 0.25, 'away' => 0.20],
            'btts' => ['yes' => 0.58, 'no' => 0.42],
        ]), [
            'match_id' => 'match-1',
            'quality_score' => 85,
            'odds_context' => [
                '1N2' => ['home' => 2.00, 'draw' => 3.40, 'away' => 4.00],
                'btts' => ['yes' => 1.75, 'no' => 2.10],
            ],
        ]);

        // La victoire sèche à 55 % reste le pronostic Python, mais la revue
        // lui préfère le BTTS déjà calculé avec sa cote réelle.
        $this->assertSame(PredictionRevisionService::STATUS_WITH_ALTERNATIVE, $review['review_status']);
        $this->assertSame('1N2', $review['python_candidate']['market']);
        $this->assertSame($review['python_candidate'], $review['final_candidate']);
        $btts = collect($review['candidates'])->firstWhere('market', 'btts');
        $this->assertSame('bookmaker', $btts['odds_source']);
        $this->assertSame(1.75, $btts['odds']);
        $this->assertSame('btts', $review['alternative']['market']);
        $this->assertSame(0.58, $review['alternative']['probability']);
        $this->assertSame('bookmaker', $review['alternative']['odds_source']);
    }

    public function test_asian_handicap_candidate_requires_a_bookmaker_price(): void
    {
        $candidates = $this->service()->candidatesFromResult([
            'markets' => [
                '1N2' => ['home' => 0.55, 'draw' => 0.25, 'away' => 0.20],
                'asian_handicap' => [
                    'm0_5' => ['home' => ['win' => 0.62, 'half_win' => 0.06], 'away' => ['win' => 0.32, 'half_win' => 0.06]],
                ],
            ],
        ], [
            'home_team' => 'Équipe A',
            'away_team' => 'Équipe B',
            'handicap' => [['selection' => 'HOME', 'line' => -0.5, 'odds' => 1.88]],
        ]);

        $handicap = collect($candidates)->firstWhere('market', 'asian_handicap');
        $this->assertNotNull($handicap);
        $this->assertSame('AH_HOME_-0.5', $handicap['selection']);
        $this->assertSame('bookmaker', $handicap['odds_source']);
        $this->assertSame(1.88, $handicap['odds']);
    }

    public function test_market_disagreement_discards_the_candidate(): void
    {
        $candidates = $this->service()->candidatesFromResult([
            'markets' => [
                '1N2' => ['home' => 0.55, 'draw' => 0.25, 'away' => 0.20],
                'asian_handicap' => [
                    '1_5' => ['home' => ['win' => 0.90, 'half_win' => 0.02], 'away' => ['win' => 0.08, 'half_win' => 0.02]],
                ],
            ],
        ], [
            'home_team' => 'Équipe A',
            'away_team' => 'Équipe B',
            'handicap' => [['selection' => 'HOME', 'line' => 1.5, 'odds' => 2.04]],
        ]);

        // 91 % contre une cote qui n'implique que 49 % : trop d'écart.
        $this->assertNull(collect($candidates)->firstWhere('market', 'asian_handicap'));
    }

    public function test_validated_review_keeps_the_python_probability(): void
    {
        $review = $this->service()->review(
            $this->predictionResult(['btts' => ['yes' => 0.65, 'no' => 0.35]]),
            ['quality_score' => 85]
        );

        $this->assertSame(PredictionRevisionService::STATUS_VALIDATED, $review['review_status']);
        $this->assertSame('btts', $review['python_candidate']['market']);
        $this->assertSame(0.65, $review['python_candidate']['probability']);
        $this->assertSame('PYTHON', $review['python_candidate']['origin']);
        $this->assertNull($review['alternative']);
        $this->assertTrue($review['parlay_eligible']);
        $this->assertSame('local_review_rules', $review['provider']);
    }

    public function test_dry_win_below_the_threshold_gets_a_calculated_alternative(): void
    {
        $review = $this->service()->review($this->predictionResult([
            '1N2' => ['home' => 0.55, 'draw' => 0.25, 'away' => 0.20],
            'btts' => ['yes' => 0.52, 'no' => 0.48],
        ]), ['quality_score' => 85]);

        $this->assertSame(PredictionRevisionService::STATUS_WITH_ALTERNATIVE, $review['review_status']);
        $this->assertSame('1N2', $review['python_candidate']['market']);
        $this->assertSame('btts', $review['alternative']['market']);
        $this->assertSame(0.52, $review['alternative']['probability']);
        $this->assertSame('PYTHON', $review['alternative']['origin']);
        $this->assertFalse($review['parlay_eligible']);
    }

    public function test_python_pick_is_never_replaced_by_the_review(): void
    {
        $markets = ['1N2' => ['home' => 0.57, 'draw' => 0.24, 'away' => 0.19]];

        $review = $this->service()->review($this->predictionResult($markets), ['quality_score' => 85]);

        $this->assertSame('home', $review['python_candidate']['selection']);
        $this->assertSame('home', $review['final_candidate']['selection']);
        $this->assertSame(0.57, $review['python_candidate']['probability']);
    }

    public function test_low_quality_keeps_the_candidate_in_limited_data_mode(): void
    {
        config()->set('services.prediction.allow_limited_data', true);

        $review = $this->service()->review(
            $this->predictionResult(['btts' => ['yes' => 0.66, 'no' => 0.34]]),
            ['quality_score' => 40]
        );

        $this->assertSame(PredictionRevisionService::STATUS_VALIDATED, $review['review_status']);
        $this->assertSame('btts', $review['final_candidate']['market']);
        $this->assertContains('limited_data_mode', $review['risk_factors']);
    }

    public function test_insufficient_data_decision_when_no_market_is_calculable(): void
    {
        $review = $this->service()->review($this->predictionResult([]), ['quality_score' => 90]);

        $this->assertSame(PredictionRevisionService::STATUS_INSUFFICIENT, $review['review_status']);
        $this->assertNull($review['python_candidate']);
        $this->assertFalse($review['parlay_eligible']);
    }

    public function test_parlays_follow_the_validation_status(): void
    {
        $service = $this->service();
        $validated = new Prediction(['review_decision' => PredictionRevisionService::STATUS_VALIDATED]);
        $refused = new Prediction([
            'review_decision' => PredictionRevisionService::STATUS_WITHOUT_ALTERNATIVE,
            'published_market' => '1N2',
            'published_selection' => 'home',
        ]);
        $withAlternative = new Prediction([
            'review_decision' => PredictionRevisionService::STATUS_WITH_ALTERNATIVE,
            'market_metrics_json' => [
                'review' => [
                    'alternative' => [
                        'market' => 'btts',
                        'selection' => 'yes',
                        'label' => 'Les deux équipes marquent',
                        'origin' => 'PYTHON',
                        'probability' => 0.57,
                        'technically_valid' => true,
                        'market_recognized' => true,
                    ],
                ],
            ],
        ]);
        $aiAlternative = new Prediction([
            'review_decision' => PredictionRevisionService::STATUS_WITH_ALTERNATIVE,
            'market_metrics_json' => [
                'review' => [
                    'alternative' => [
                        'market' => 'btts',
                        'selection' => 'yes',
                        'origin' => 'AI_ESTIMATE',
                        'probability' => null,
                        'ai_probability' => 0.61,
                        'technically_valid' => false,
                        'market_recognized' => true,
                    ],
                ],
            ],
        ]);

        $this->assertTrue($service->pythonPickEligibleForParlay($validated));
        $this->assertTrue($service->pythonPickEligibleForParlay(new Prediction([
            'review_decision' => PredictionRevisionService::STATUS_VALIDATED_LOCAL,
        ])));
        $this->assertFalse($service->pythonPickEligibleForParlay($refused));
        $this->assertFalse($service->pythonPickEligibleForParlay(new Prediction([
            'review_decision' => PredictionRevisionService::STATUS_FAILED,
        ])));
        $this->assertSame('btts', $service->alternativeForParlay($withAlternative)['market']);

        config()->set('services.hybrid_prediction.allow_ai_in_parlays', false);
        $this->assertNull($service->alternativeForParlay($aiAlternative));
        config()->set('services.hybrid_prediction.allow_ai_in_parlays', true);
        $this->assertSame('AI_ESTIMATE', $service->alternativeForParlay($aiAlternative)['origin']);
    }

    public function test_history_payload_keeps_python_decision_and_alternative_apart(): void
    {
        $review = $this->service()->review($this->predictionResult([
            '1N2' => ['home' => 0.55, 'draw' => 0.25, 'away' => 0.20],
            'btts' => ['yes' => 0.52, 'no' => 0.48],
        ]), ['quality_score' => 85]);
        $stored = $this->service()->storedReview($review);

        $this->assertSame(PredictionRevisionService::STATUS_WITH_ALTERNATIVE, $stored['status']);
        $this->assertSame('1N2', $stored['python']['market']);
        $this->assertSame('btts', $stored['alternative']['market']);
        $this->assertSame('PYTHON', $stored['alternative']['origin']);
        $this->assertSame('1N2', $stored['published_selection']['market']);
        $this->assertSame('Non validé (alternative proposée)', $stored['status_label']);
    }

    public function test_validated_prediction_publishes_the_python_pick_not_the_alternative(): void
    {
        $service = $this->service();
        $review = $service->review($this->predictionResult([
            '1N2' => ['home' => 0.55, 'draw' => 0.25, 'away' => 0.20],
            'btts' => ['yes' => 0.52, 'no' => 0.48],
        ]), ['quality_score' => 85]);

        // Une revue validée ne doit jamais publier l'alternative proposée.
        $review['review_status'] = PredictionRevisionService::STATUS_VALIDATED;
        $published = $service->publishedCandidate($review);

        $this->assertSame('1N2', $published['market']);
        $this->assertSame('home', $published['selection']);
        $this->assertSame('1N2', $service->storedReview($review)['published_selection']['market']);
    }

    public function test_validated_prediction_publishes_the_primary_classified_selection(): void
    {
        $result = $this->predictionResult([
            '1N2' => ['home' => 0.62, 'draw' => 0.22, 'away' => 0.16],
        ]);
        $result['market_categories'] = [
            'prudent' => [[
                'market_id' => 'double_chance',
                'market_name' => 'Double chance',
                'family' => 'result',
                'selection' => '1X',
                'selection_label' => 'Domicile ou nul',
                'probability' => 0.78,
                'coverage' => 'full',
                'reliability' => 0.78,
                'market_status' => 'supported',
            ]],
            'equilibre' => [],
            'audacieux' => [],
        ];

        $service = $this->service();
        $review = $service->review($result, ['quality_score' => 85]);

        $this->assertSame(PredictionRevisionService::STATUS_VALIDATED, $review['review_status']);
        $this->assertSame('double_chance', $service->publishedCandidate($review)['market']);
        $this->assertSame('Domicile ou nul', $service->storedReview($review)['published_selection']['label']);
        // Le candidat Python d'origine reste consultable séparément.
        $this->assertSame('1N2', $service->storedReview($review)['python']['market']);
    }

    public function test_status_labels_never_mention_a_provider(): void
    {
        $this->assertSame('Validé par le moteur local', PredictionRevisionService::statusLabel(PredictionRevisionService::STATUS_VALIDATED));
        $this->assertSame('Non validé', PredictionRevisionService::statusLabel(PredictionRevisionService::STATUS_WITHOUT_ALTERNATIVE));
        $this->assertSame('Non évalué (revue indisponible)', PredictionRevisionService::statusLabel(PredictionRevisionService::STATUS_FAILED));
    }

    public function test_trivial_and_over_ceiling_classified_selections_are_skipped_and_under_2_5_team_total_does_not_dominate(): void
    {
        $result = $this->predictionResult([
            '1N2' => ['home' => 0.62, 'draw' => 0.23, 'away' => 0.15],
            'double_chance' => ['1X' => 0.78, 'X2' => 0.38, '12' => 0.77],
            'team_totals' => ['home' => ['under_2_5' => 0.80, 'over_0_5' => 0.75]],
        ]);
        $result['market_categories'] = [
            'prudent' => [
                [
                    'market_id' => 'team_total_goals',
                    'family' => 'goals',
                    'selection' => 'home:over_0_5',
                    'line' => 0.5,
                    'probability' => 0.75,
                    'coverage' => 'full',
                    'reliability' => 0.75,
                    'market_status' => 'supported',
                ],
                [
                    'market_id' => 'totals',
                    'family' => 'goals',
                    'selection' => 'over_1_5',
                    'line' => 1.5,
                    'probability' => 0.84,
                    'coverage' => 'full',
                    'reliability' => 0.75,
                    'market_status' => 'supported',
                ],
                [
                    'market_id' => 'double_chance',
                    'family' => 'result',
                    'selection' => '1X',
                    'probability' => 0.78,
                    'coverage' => 'full',
                    'reliability' => 0.75,
                    'market_status' => 'supported',
                ],
            ],
            'equilibre' => [],
            'audacieux' => [],
        ];

        $service = $this->service();
        $review = $service->review($result, ['quality_score' => 85]);
        $published = $service->publishedCandidate($review);

        $this->assertNotNull($published);
        $this->assertSame('double_chance', $published['market']);
        $this->assertSame('1X', $published['selection']);
        $this->assertLessThanOrEqual(0.82, (float) $published['probability']);
        $this->assertNotSame('team_totals', $review['python_candidate']['market']);
    }
}
