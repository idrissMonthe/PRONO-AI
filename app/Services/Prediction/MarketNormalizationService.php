<?php

namespace App\Services\Prediction;

class MarketNormalizationService
{
    /**
     * Alias de normalisation entre les identifiants Python et Laravel.
     */
    public const MARKET_ALIASES = [
        // Résultat
        '1x2' => '1N2',
        '1N2' => '1N2',
        'match_result' => '1N2',
        // Totaux
        'total_goals' => 'totals',
        'totals' => 'totals',
        // Totaux équipe
        'team_total_goals' => 'team_totals',
        'team_totals' => 'team_totals',
        // Mi-temps
        'ht_1x2' => 'half_time_result',
        'half_time_result' => 'half_time_result',
        'ht_total_goals' => 'half_time_totals',
        'half_time_totals' => 'half_time_totals',
        'ht_double_chance' => 'half_time_double_chance',
        // Corners
        'total_corners' => 'corners_total',
        'corners_total' => 'corners_total',
        'team_total_corners' => 'team_corners_total',
        // Cartons
        'total_yellow_cards' => 'cards_yellow_total',
        'total_red_cards' => 'cards_red_total',
        'total_cards' => 'cards_total',
        'cards_total' => 'cards_total',
        'team_total_cards' => 'team_cards_total',
        // Tirs
        'total_shots' => 'shots_total',
        'shots_total' => 'shots_total',
        'total_shots_on_target' => 'shots_on_target_total',
    ];

    /**
     * Familles de marchés considérées comme discipline/cartons.
     */
    public const CARDS_FAMILIES = [
        'cards',
        'discipline',
        'yellow_cards',
        'red_cards',
    ];

    public const CARDS_MARKET_IDS = [
        'total_yellow_cards',
        'total_red_cards',
        'total_cards',
        'cards_total',
        'team_total_cards',
        'cards_handicap',
        'first_team_carded',
        'last_team_carded',
        'player_carded',
        'player_sent_off',
    ];

    /**
     * Familles de marchés considérées comme corners.
     */
    public const CORNERS_FAMILIES = [
        'corners',
    ];

    public const SHOTS_MARKET_IDS = [
        'shots_total',
        'shots_on_target_total',
        'team_total_shots',
        'team_shots_on_target_total',
        'shots_handicap',
        'total_shots',
        'shots_on_target',
    ];

    public const FOULS_MARKET_IDS = [
        'fouls',
        'total_fouls',
        'team_total_fouls',
        'fouls_handicap',
    ];

    /**
     * Marchés mis en avant secondaire : les marchés de période (totaux par
     * mi-temps, BTTS de la 1re mi-temps, résultat/double chance de la mi-temps,
     * HT/FT) et les handicaps. Ils restent calculés, catégorisés et consultables,
     * mais ils ne doivent plus être la sélection publiée tant qu'un marché de
     * match plus lisible (1N2, double chance, BTTS, total de buts, buts par
     * équipe) est présentable.
     *
     * Leur probabilité est mécaniquement plus élevée (une mi-temps concentre
     * moins de buts qu'un match entier, un handicap de +2 sur un favori est
     * presque acquis) : sans cette dépriorisation, ils occupaient presque toutes
     * les cartes.
     */
    public const SECONDARY_MARKET_IDS = [
        'sh_total_goals',
        'second_half_totals',
        // Famille « goals » côté moteur, mais marché de période.
        'btts_first_half',
        // Famille « combos » côté moteur, mais construit sur les deux mi-temps.
        'htft_combo',
    ];

    /** Familles du moteur regroupant les marchés de période et de handicap. */
    public const SECONDARY_FAMILIES = [
        'periods',
        'handicap',
    ];

    public const CORNERS_MARKET_IDS = [
        'total_corners',
        'corners_total',
        'team_total_corners',
        'corners_handicap',
        'most_corners',
        'first_corner',
        'last_corner',
        'corner_intervals',
        'ht_corners',
        'corners_result_combo',
    ];

    /**
     * Normalise un identifiant de marché vers la forme canonique Laravel.
     */
    public static function normalizeMarketId(string $marketId): string
    {
        $cleaned = strtolower(trim($marketId));

        return self::MARKET_ALIASES[$cleaned] ?? self::MARKET_ALIASES[$marketId] ?? $marketId;
    }

    /**
     * Vérifie si un marché ou une famille correspond à des cartons / de la discipline.
     */
    public static function isCardsMarket(?string $marketId, ?string $family = null): bool
    {
        if ($family !== null && in_array(strtolower($family), self::CARDS_FAMILIES, true)) {
            return true;
        }

        if ($marketId !== null) {
            $m = strtolower(trim($marketId));
            if (in_array($m, self::CARDS_MARKET_IDS, true)) {
                return true;
            }
            if (str_contains($m, 'card') || str_contains($m, 'carton')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vérifie si un marché ou une famille correspond à des tirs.
     */
    public static function isShotsMarket(?string $marketId, ?string $family = null): bool
    {
        if ($family !== null && strtolower($family) === 'shots') {
            return true;
        }

        if ($marketId !== null) {
            $m = strtolower(trim($marketId));
            if (in_array($m, self::SHOTS_MARKET_IDS, true)) {
                return true;
            }
            if (str_contains($m, 'shot') || str_contains($m, 'tir')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vérifie si un marché ou une famille correspond à des fautes.
     */
    public static function isFoulsMarket(?string $marketId, ?string $family = null): bool
    {
        if ($family !== null && strtolower($family) === 'fouls') {
            return true;
        }

        if ($marketId !== null) {
            $m = strtolower(trim($marketId));
            if (in_array($m, self::FOULS_MARKET_IDS, true)) {
                return true;
            }
            if (str_contains($m, 'foul') || str_contains($m, 'faute')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Marchés retirés définitivement du catalogue de pronostics.
     */
    public static function isRetiredMarket(?string $marketId, ?string $family = null): bool
    {
        return self::isShotsMarket($marketId, $family)
            || self::isFoulsMarket($marketId, $family)
            || self::isCornersMarket($marketId, $family)
            || self::isCardsMarket($marketId, $family);
    }

    /**
     * Vérifie si un marché ou une famille correspond à des corners.
     */
    public static function isCornersMarket(?string $marketId, ?string $family = null): bool
    {
        if ($family !== null && in_array(strtolower($family), self::CORNERS_FAMILIES, true)) {
            return true;
        }

        if ($marketId !== null) {
            $m = strtolower(trim($marketId));
            if (in_array($m, self::CORNERS_MARKET_IDS, true)) {
                return true;
            }
            if (str_contains($m, 'corner')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Marchés secondaires (cartons, corners) : ils restent disponibles mais ne
     * doivent jamais passer devant un marché de football classique.
     */
    public static function isLowPriorityMarket(?string $marketId, ?string $family = null): bool
    {
        return self::isCardsMarket($marketId, $family) || self::isCornersMarket($marketId, $family);
    }

    /**
     * Marché de période mis en avant secondaire : il reste disponible et
     * publiable, mais un marché de match complet doit lui être préféré.
     */
    public static function isSecondaryMarket(?string $marketId, ?string $family = null): bool
    {
        if ($family !== null && in_array(strtolower(trim($family)), self::SECONDARY_FAMILIES, true)) {
            return true;
        }

        if ($marketId === null) {
            return false;
        }

        return in_array(strtolower(trim($marketId)), self::SECONDARY_MARKET_IDS, true);
    }

    /**
     * Retourne le nom d'affichage lisible d'un marché.
     */
    public static function getMarketDisplayName(string $marketId): string
    {
        $canonical = self::normalizeMarketId($marketId);

        return match ($canonical) {
            '1N2' => 'Résultat du match (1N2)',
            'double_chance' => 'Double chance',
            'totals' => 'Total de buts',
            'btts' => 'Les deux équipes marquent (BTTS)',
            'team_totals' => 'Total de buts par équipe',
            'half_time_result' => 'Résultat à la mi-temps',
            'half_time_totals' => 'Total de buts en 1ère mi-temps',
            'half_time_double_chance' => 'Double chance mi-temps',
            'clean_sheet' => 'Clean sheet',
            'win_to_nil' => 'Victoire sans encaisser',
            'asian_handicap' => 'Handicap asiatique',
            'european_handicap' => 'Handicap européen',
            'corners_total' => 'Total de corners',
            'team_corners_total', 'team_total_corners' => 'Corners par équipe',
            'cards_total', 'cards_yellow_total' => 'Total de cartons',
            'team_cards_total', 'team_total_cards' => 'Cartons par équipe',
            'fouls', 'total_fouls' => 'Fautes',
            'shots_total' => 'Total de tirs',
            'shots_on_target_total' => 'Tirs cadrés',
            'both_halves_over_0_5' => 'But dans les deux mi-temps',
            'highest_scoring_half' => 'Mi-temps avec le plus de buts',
            'combos' => 'Combiné',
            'result_total_combo' => 'Résultat et total de buts',
            'result_btts_combo' => 'Résultat et BTTS',
            default => ucfirst(str_replace('_', ' ', $marketId)),
        };
    }

    /**
     * Génère le libellé utilisateur clair d'une sélection.
     */
    public static function getSelectionLabel(
        string $market,
        string $selection,
        string $home = 'Domicile',
        string $away = 'Extérieur',
        ?float $line = null
    ): ?string {
        $canonical = self::normalizeMarketId($market);

        return match ($canonical) {
            '1N2' => match ($selection) {
                'home' => 'Victoire '.$home,
                'draw' => 'Match nul',
                'away' => 'Victoire '.$away,
                default => null,
            },
            'double_chance' => match ($selection) {
                '1X' => $home.' ou nul',
                'X2' => $away.' ou nul',
                '12' => 'Pas de match nul',
                default => null,
            },
            'btts' => match ($selection) {
                'yes' => 'Les deux équipes marquent',
                'no' => 'Au moins une équipe ne marque pas',
                default => null,
            },
            'totals' => self::formatTotalsLabel($selection, $line),
            'team_totals' => self::formatTeamTotalsLabel($selection, $home, $away),
            'team_total_shots' => self::formatTeamCountLabel('tirs', $selection, $home, $away),
            'european_handicap' => self::formatEuropeanHandicapLabel($selection, $home, $away),
            'corners_handicap' => self::formatCornersHandicapLabel($selection, $home, $away),
            'half_time_result' => match ($selection) {
                'home' => $home.' mène à la mi-temps',
                'draw' => 'Match nul à la mi-temps',
                'away' => $away.' mène à la mi-temps',
                default => null,
            },
            'half_time_totals' => self::formatHalfTimeTotalsLabel($selection, $line),
            'btts_first_half' => match ($selection) {
                'yes' => 'Les deux équipes marquent en 1re mi-temps',
                'no' => 'Au moins une équipe ne marque pas en 1re mi-temps',
                default => null,
            },
            'sh_total_goals' => self::formatSecondHalfTotalsLabel($selection, $line),
            'half_time_double_chance' => match ($selection) {
                '1X' => $home.' ou nul à la mi-temps',
                'X2' => $away.' ou nul à la mi-temps',
                '12' => 'Pas de nul à la mi-temps',
                default => null,
            },
            'clean_sheet' => match ($selection) {
                'home' => $home.' garde sa cage inviolée',
                'away' => $away.' garde sa cage inviolée',
                default => null,
            },
            'win_to_nil' => match ($selection) {
                'home' => $home.' gagne sans encaisser',
                'away' => $away.' gagne sans encaisser',
                default => null,
            },
            'corners_total' => self::formatCountLabel('corners', $selection, $line),
            'team_corners_total', 'team_total_corners' => self::formatTeamCountLabel('corners', $selection, $home, $away),
            'cards_total', 'cards_yellow_total' => self::formatCountLabel('cartons', $selection, $line),
            'team_cards_total', 'team_total_cards' => self::formatTeamCountLabel('cartons', $selection, $home, $away),
            'shots_total' => self::formatCountLabel('tirs', $selection, $line),
            'fouls', 'total_fouls' => self::formatCountLabel('fautes', $selection, $line),
            'shots_on_target_total' => self::formatCountLabel('tirs cadrés', $selection, $line),
            'both_halves_over_0_5' => match ($selection) {
                'yes' => 'Au moins un but dans chaque mi-temps',
                'no' => 'Au moins une mi-temps sans but',
                default => null,
            },
            'highest_scoring_half' => match ($selection) {
                'first' => 'Plus de buts en 1ère mi-temps',
                'second' => 'Plus de buts en 2nde mi-temps',
                'equal' => 'Même nombre de buts dans les deux mi-temps',
                default => null,
            },
            'combos', 'result_total_combo', 'result_btts_combo' => self::formatComboLabel($selection, $home, $away),
            default => null,
        };
    }

    /**
     * Combinés internes du moteur : `home_win_over_1_5`, `away_win_under_2_5`,
     * `home_win_btts_yes`. Sans cette règle, la fiche match affichait la clé
     * anglaise brute (`Away win over 1 5`).
     */
    private static function formatComboLabel(string $selection, string $home, string $away): ?string
    {
        if (preg_match('/^(home|away)_win_btts_yes$/', $selection, $parts)) {
            $team = $parts[1] === 'home' ? $home : $away;

            return 'Victoire '.$team.' + les deux marquent';
        }

        if (preg_match('/^(home|away)_win_(over|under)_(\d+)_(\d+)$/', $selection, $parts)) {
            $team = $parts[1] === 'home' ? $home : $away;
            $threshold = (float) ($parts[3].'.'.$parts[4]);
            $unit = $threshold < 2 ? 'but' : 'buts';

            return 'Victoire '.$team.' + '.($parts[2] === 'over' ? 'plus' : 'moins').' de '.$parts[3].','.$parts[4].' '.$unit;
        }

        return null;
    }

    private static function formatTotalsLabel(string $selection, ?float $line): ?string
    {
        if (preg_match('/^(over|under)_(\d+)_(\d+)$/', $selection, $m)) {
            $prefix = $m[1] === 'over' ? 'Plus de ' : 'Moins de ';

            return $prefix.$m[2].','.$m[3].' buts';
        }
        if (preg_match('/^(over|under)_(\d+(?:\.\d+)?)$/', $selection, $m)) {
            $prefix = $m[1] === 'over' ? 'Plus de ' : 'Moins de ';

            return $prefix.str_replace('.', ',', $m[2]).' buts';
        }
        if ($line !== null && in_array($selection, ['over', 'under'], true)) {
            $prefix = $selection === 'over' ? 'Plus de ' : 'Moins de ';

            return $prefix.str_replace('.', ',', (string) $line).' buts';
        }

        return null;
    }

    private static function formatHalfTimeTotalsLabel(string $selection, ?float $line): ?string
    {
        $base = self::formatTotalsLabel($selection, $line);

        return $base ? $base.' en 1ère mi-temps' : null;
    }

    private static function formatTeamTotalsLabel(string $selection, string $home, string $away): ?string
    {
        if (preg_match('/^(HOME|AWAY|home|away)_(OVER|UNDER|over|under)_(\d+(?:\.\d+)?)$/i', $selection, $parts)) {
            $team = strtoupper($parts[1]) === 'HOME' ? $home : $away;
            $prefix = strtoupper($parts[2]) === 'OVER' ? 'Plus de ' : 'Moins de ';

            return $prefix.str_replace('.', ',', $parts[3]).' buts — '.$team;
        }

        // Les moteurs écrivent aussi la sélection sous la forme `home:over_2_5`.
        if (preg_match('/^(home|away)[:_](over|under)[:_]?(\d+(?:[._]\d+)?)$/i', $selection, $parts)) {
            $team = strtolower($parts[1]) === 'home' ? $home : $away;
            $prefix = strtolower($parts[2]) === 'over' ? 'Plus de ' : 'Moins de ';

            return $prefix.self::formatLineNumber($parts[3]).' buts — '.$team;
        }

        return null;
    }

    private static function formatCountLabel(string $item, string $selection, ?float $line): ?string
    {
        if (preg_match('/^(over|under)[:_](\d+(?:[._]\d+)?)$/', $selection, $m)) {
            $prefix = $m[1] === 'over' ? 'Plus de ' : 'Moins de ';

            return $prefix.self::formatLineNumber($m[2]).' '.$item;
        }
        if ($line !== null && in_array($selection, ['over', 'under'], true)) {
            $prefix = $selection === 'over' ? 'Plus de ' : 'Moins de ';

            return $prefix.str_replace('.', ',', (string) $line).' '.$item;
        }

        return null;
    }

    /** Écriture française d'une ligne : `2_5` et `2.5` deviennent « 2,5 », `25.0` devient « 25 ». */
    private static function formatLineNumber(string $raw): string
    {
        $normalized = str_replace(['_', '.'], ',', $raw);

        return str_contains($normalized, ',') ? rtrim(rtrim($normalized, '0'), ',') : $normalized;
    }

    private static function formatTeamCountLabel(string $item, string $selection, string $home, string $away): ?string
    {
        if (preg_match('/^(home|away)[:_](over|under)[:_]?(\d+(?:[._]\d+)?)$/i', $selection, $parts)) {
            $team = strtolower($parts[1]) === 'home' ? $home : $away;
            $prefix = strtolower($parts[2]) === 'over' ? 'Plus de ' : 'Moins de ';

            return $prefix.self::formatLineNumber($parts[3]).' '.$item.' — '.$team;
        }

        return null;
    }

    private static function formatSecondHalfTotalsLabel(string $selection, ?float $line): ?string
    {
        $base = self::formatTotalsLabel($selection, $line);

        return $base ? $base.' en 2e mi-temps' : null;
    }

    /**
     * Handicap européen : `EH_HOME_-2` ou `2:home` / `m2:away`.
     * La ligne porte sur la différence de buts du domicile, `m2` = −2 :
     * même convention que le règlement des pronostics.
     */
    private static function formatEuropeanHandicapLabel(string $selection, string $home, string $away): ?string
    {
        if (preg_match('/^EH_(HOME|AWAY|DRAW)_(-?\d+)$/', $selection, $parts)) {
            $value = (int) $parts[2];

            return match ($parts[1]) {
                'HOME' => $home.' '.($value >= 0 ? '+' : '').$value.' (handicap européen)',
                'AWAY' => $away.' '.($value >= 0 ? '+' : '').$value.' (handicap européen)',
                default => 'Match nul '.($value >= 0 ? '+' : '').$value.' (handicap européen)',
            };
        }

        if (preg_match('/^(m?\d+(?:_\d+)?):(home|draw|away)$/', $selection, $parts)) {
            $line = (float) str_replace(['m', '_'], ['-', '.'], $parts[1]);

            return match ($parts[2]) {
                'home' => $home.' '.($line >= 0 ? '+' : '').$line,
                'away' => $away.' '.(-$line >= 0 ? '+' : '').(-$line),
                default => 'Handicap nul '.($line >= 0 ? '+' : '').$line,
            };
        }

        return null;
    }

    private static function formatCornersHandicapLabel(string $selection, string $home, string $away): ?string
    {
        if (preg_match('/^(home|away):(-?\d+(?:\.\d+)?)$/', $selection, $parts)) {
            return ($parts[1] === 'home' ? $home : $away).' '.($parts[2] >= 0 ? '+' : '').str_replace('.', ',', $parts[2]).' corners';
        }

        return null;
    }
}
