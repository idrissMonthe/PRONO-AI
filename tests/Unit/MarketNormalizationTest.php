<?php

namespace Tests\Unit;

use App\Services\Prediction\MarketNormalizationService;
use App\Services\Prediction\PredictionRevisionService;
use PHPUnit\Framework\TestCase;

class MarketNormalizationTest extends TestCase
{
    public function test_normalizes_python_market_ids_to_canonical_laravel_names(): void
    {
        $this->assertSame('1N2', MarketNormalizationService::normalizeMarketId('1x2'));
        $this->assertSame('totals', MarketNormalizationService::normalizeMarketId('total_goals'));
        // Le marché Draw No Bet a été retiré : son ancien identifiant n'est
        // plus normalisé ni reconnu.
        $this->assertSame('draw_no_bet', MarketNormalizationService::normalizeMarketId('draw_no_bet'));
        $this->assertSame('team_totals', MarketNormalizationService::normalizeMarketId('team_total_goals'));
        $this->assertSame('half_time_result', MarketNormalizationService::normalizeMarketId('ht_1x2'));
        $this->assertSame('half_time_totals', MarketNormalizationService::normalizeMarketId('ht_total_goals'));
        $this->assertSame('corners_total', MarketNormalizationService::normalizeMarketId('total_corners'));
        $this->assertSame('cards_total', MarketNormalizationService::normalizeMarketId('total_cards'));
    }

    public function test_identifies_cards_and_discipline_markets_strictly(): void
    {
        $this->assertTrue(MarketNormalizationService::isCardsMarket('total_yellow_cards', 'cards'));
        $this->assertTrue(MarketNormalizationService::isCardsMarket('total_cards', 'discipline'));
        $this->assertTrue(MarketNormalizationService::isCardsMarket('team_total_cards', 'cards'));
        $this->assertTrue(MarketNormalizationService::isCardsMarket(null, 'yellow_cards'));
        $this->assertTrue(MarketNormalizationService::isCardsMarket('cards_handicap'));

        $this->assertFalse(MarketNormalizationService::isCardsMarket('1N2', 'result'));
        $this->assertFalse(MarketNormalizationService::isCardsMarket('totals', 'goals'));
        $this->assertFalse(MarketNormalizationService::isCardsMarket('btts', 'goals'));
        $this->assertFalse(MarketNormalizationService::isCardsMarket('corners_total', 'corners'));
    }

    public function test_identifies_corners_as_low_priority_markets(): void
    {
        $this->assertTrue(MarketNormalizationService::isCornersMarket('total_corners', 'corners'));
        $this->assertTrue(MarketNormalizationService::isCornersMarket('corners_handicap'));
        $this->assertTrue(MarketNormalizationService::isCornersMarket(null, 'corners'));
        $this->assertFalse(MarketNormalizationService::isCornersMarket('1N2', 'result'));
        $this->assertFalse(MarketNormalizationService::isCornersMarket('totals', 'goals'));

        $this->assertTrue(MarketNormalizationService::isLowPriorityMarket('total_corners', 'corners'));
        $this->assertTrue(MarketNormalizationService::isLowPriorityMarket('total_yellow_cards', 'cards'));
        $this->assertFalse(MarketNormalizationService::isLowPriorityMarket('totals', 'goals'));
        $this->assertFalse(MarketNormalizationService::isLowPriorityMarket('1N2', 'result'));

        // Les marchés de période restent disponibles, mais ils ne doivent plus
        // être la sélection publiée en premier.
        $this->assertTrue(MarketNormalizationService::isSecondaryMarket('sh_total_goals', 'periods'));
        $this->assertTrue(MarketNormalizationService::isSecondaryMarket('ht_total_goals', 'periods'));
        $this->assertTrue(MarketNormalizationService::isSecondaryMarket('ht_double_chance', 'periods'));
        $this->assertTrue(MarketNormalizationService::isSecondaryMarket('btts_first_half', 'goals'));
        $this->assertTrue(MarketNormalizationService::isSecondaryMarket('htft_combo', 'combos'));
        // Handicaps (européen et asiatique) : dépriorisés, mais les buts par
        // équipe et les marchés de match restent publiables.
        $this->assertTrue(MarketNormalizationService::isSecondaryMarket('european_handicap', 'handicap'));
        $this->assertTrue(MarketNormalizationService::isSecondaryMarket('asian_handicap', 'handicap'));
        $this->assertFalse(MarketNormalizationService::isSecondaryMarket('team_totals', 'goals'));
        $this->assertFalse(MarketNormalizationService::isSecondaryMarket('totals', 'goals'));
        $this->assertFalse(MarketNormalizationService::isSecondaryMarket('btts', 'goals'));
        $this->assertFalse(MarketNormalizationService::isSecondaryMarket('1N2', 'result'));
    }

    public function test_formats_user_friendly_selection_labels(): void
    {
        $label1 = MarketNormalizationService::getSelectionLabel('1N2', 'home', 'Paris SG', 'Marseille');
        $this->assertSame('Victoire Paris SG', $label1);

        $label2 = MarketNormalizationService::getSelectionLabel('totals', 'over_2_5');
        $this->assertSame('Plus de 2,5 buts', $label2);

        $this->assertNull(MarketNormalizationService::getSelectionLabel('dnb', 'away', 'Paris SG', 'Marseille'));

        $label4 = MarketNormalizationService::getSelectionLabel('btts', 'yes');
        $this->assertSame('Les deux équipes marquent', $label4);
    }

    public function test_formats_labels_for_markets_published_by_the_engine(): void
    {
        $this->assertSame(
            'Moins de 2,5 buts en 2e mi-temps',
            MarketNormalizationService::getSelectionLabel('sh_total_goals', 'under_2_5')
        );
        $this->assertSame(
            'Au moins une équipe ne marque pas en 1re mi-temps',
            MarketNormalizationService::getSelectionLabel('btts_first_half', 'no')
        );
        $this->assertSame(
            'Marseille +2,5 corners',
            MarketNormalizationService::getSelectionLabel('corners_handicap', 'away:2.5', 'Paris SG', 'Marseille')
        );
        $this->assertSame(
            'Moins de 2,5 buts — Marseille',
            MarketNormalizationService::getSelectionLabel('team_totals', 'away:under_2_5', 'Paris SG', 'Marseille')
        );
        // `2:home` = ligne +2 sur la différence de buts, `m2:away` = −2.
        $this->assertSame(
            'Paris SG +2',
            MarketNormalizationService::getSelectionLabel('european_handicap', '2:home', 'Paris SG', 'Marseille')
        );
        $this->assertSame(
            'Marseille +2',
            MarketNormalizationService::getSelectionLabel('european_handicap', 'm2:away', 'Paris SG', 'Marseille')
        );
        $this->assertSame(
            'Plus de 25 tirs',
            MarketNormalizationService::getSelectionLabel('total_shots', 'over:25.0')
        );
        $this->assertSame(
            'Moins de 9 tirs — Marseille',
            MarketNormalizationService::getSelectionLabel('team_total_shots', 'away:under:9.0', 'Paris SG', 'Marseille')
        );
        $this->assertSame(
            'Plus de 2,75 corners — Paris SG',
            MarketNormalizationService::getSelectionLabel('team_total_corners', 'home:over:2.75', 'Paris SG', 'Marseille')
        );
        $this->assertSame(
            'Moins de 2,5 cartons — Marseille',
            MarketNormalizationService::getSelectionLabel('team_total_cards', 'away:under:2.5', 'Paris SG', 'Marseille')
        );
    }

    public function test_formats_french_labels_for_result_and_goals_combos(): void
    {
        $this->assertSame(
            'Victoire FC Barcelone + plus de 1,5 but',
            MarketNormalizationService::getSelectionLabel('result_total_combo', 'away_win_over_1_5', 'Zaragoza', 'FC Barcelone')
        );
        $this->assertSame(
            'Victoire Zaragoza + moins de 2,5 buts',
            MarketNormalizationService::getSelectionLabel('result_total_combo', 'home_win_under_2_5', 'Zaragoza', 'FC Barcelone')
        );
        $this->assertSame(
            'Victoire Zaragoza + les deux marquent',
            MarketNormalizationService::getSelectionLabel('result_btts_combo', 'home_win_btts_yes', 'Zaragoza', 'FC Barcelone')
        );
        $this->assertSame(
            'Victoire FC Barcelone + plus de 1,5 but',
            MarketNormalizationService::getSelectionLabel('combos', 'away_win_over_1_5', 'Zaragoza', 'FC Barcelone')
        );
        $this->assertNull(MarketNormalizationService::getSelectionLabel('result_total_combo', 'n_importe_quoi', 'Zaragoza', 'FC Barcelone'));
    }

    public function test_candidates_from_result_excludes_none_coverage_and_insufficient_status(): void
    {
        $service = new PredictionRevisionService();

        $pythonResult = [
            'market_predictions' => [
                [
                    'market_id' => 'player_carded',
                    'selection' => 'player_1',
                    'probability' => 0.65,
                    'coverage' => 'none', // DOIT ÊTRE EXCLU
                    'market_status' => 'supported',
                ],
                [
                    'market_id' => 'total_corners',
                    'selection' => 'over_8_5',
                    'probability' => 0.68,
                    'coverage' => 'full',
                    'market_status' => 'insufficient', // DOIT ÊTRE EXCLU
                ],
                [
                    'market_id' => 'total_goals',
                    'selection' => 'over_2_5',
                    'probability' => 0.62,
                    'coverage' => 'full',
                    'market_status' => 'supported', // DOIT ÊTRE CONSERVÉ
                    'reliability' => 0.72,
                ],
            ],
            'markets' => [
                '1N2' => ['home' => 0.58, 'draw' => 0.24, 'away' => 0.18],
            ],
        ];

        $candidates = $service->candidatesFromResult($pythonResult);

        $keys = array_column($candidates, 'candidate_key');
        $this->assertNotContains('player_carded:player_1', $keys);
        $this->assertNotContains('total_corners:over_8_5', $keys);
        $this->assertContains('total_goals:over_2_5', $keys);
        $this->assertContains('1N2:home', $keys);
    }
}
