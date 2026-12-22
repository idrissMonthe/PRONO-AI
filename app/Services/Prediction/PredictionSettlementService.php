<?php

namespace App\Services\Prediction;

use App\Models\FootballMatch;
use App\Models\Prediction;
use App\Models\PredictionEvaluation;
use Illuminate\Support\Collection;

class PredictionSettlementService
{
    public function settleFinishedPredictions(): int
    {
        $count = 0;

        FootballMatch::with(['homeTeam', 'awayTeam', 'officialPrediction', 'stats'])
            ->where('status', 'FINISHED')
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            // Un résultat ne peut pas précéder le coup d'envoi : une ligne
            // datée dans le futur ne règle pas un pronostic avant la
            // rencontre (l'import remet déjà ces lignes en SCHEDULED).
            ->where('match_date_utc', '<=', now()->utc())
            // Le marqueur porte sur le règlement complet, pas seulement sur le
            // marché publié : les prédictions historiques ou abstentionnistes
            // peuvent aussi avoir des marchés dérivés à évaluer.
            ->whereHas('officialPrediction', fn ($query) => $query
                ->where('is_official', true)
                ->whereNull('settled_at_utc'))
            ->orderBy('id')
            ->chunkById(100, function (Collection $matches) use (&$count): void {
                foreach ($matches as $match) {
                    $count += $this->settleMatch($match);
                }
            });

        return $count;
    }

    public function settleFinishedMatch(int $matchId): int
    {
        $match = FootballMatch::with(['homeTeam', 'awayTeam', 'officialPrediction', 'stats'])
            ->whereKey($matchId)
            ->where('status', 'FINISHED')
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->where('match_date_utc', '<=', now()->utc())
            ->whereHas('officialPrediction', fn ($query) => $query->where('is_official', true))
            ->first();

        return $match ? $this->settleMatch($match) : 0;
    }

    private function settleMatch(FootballMatch $match): int
    {
        $prediction = $match->officialPrediction;
        if (! $prediction) {
            return 0;
        }

        $home = $match->homeTeam->short_name;
        $away = $match->awayTeam->short_name;
        $homeGoals = (int) $match->home_score;
        $awayGoals = (int) $match->away_score;
        $totalGoals = $homeGoals + $awayGoals;
        $markets = $prediction->derived_markets_json ?? [];
        $rows = [];

        $actualResult = $homeGoals === $awayGoals ? 'draw' : ($homeGoals > $awayGoals ? 'home' : 'away');
        $resultLabels = ['home' => 'Victoire '.$home, 'draw' => 'Match nul', 'away' => 'Victoire '.$away];
        // Mi-temps et corners : nécessaires aux marchés qui ne se déduisent pas
        // du score final. Absents de la base = marché non réglable.
        $context = $this->matchContext($match);
        $published = null;
        if ($prediction->published_market && $prediction->published_selection && $prediction->published_probability !== null) {
            $published = $this->publishedOutcome($prediction, $homeGoals, $awayGoals, $actualResult, $home, $away, $context);
        if (! empty($published['push'])) {
            $this->addEvaluation($rows, $prediction, $match, 'FINAL', 'published', (float) $prediction->published_probability, $published['label'], $published['actual_label'], 'PUSH');
        } elseif ($published) {
            $this->addEvaluation($rows, $prediction, $match, 'FINAL', 'published', (float) $prediction->published_probability, $published['label'], $published['actual_label'], $published['hit'] ? 'WON' : 'LOST');
        }
        if ($published) {
            $family = app(PredictionRevisionService::class)->marketFamily((string) $prediction->published_market, (string) $prediction->published_selection);
            $familyStatus = ! empty($published['push']) ? 'PUSH' : ($published['hit'] ? 'WON' : 'LOST');
            $this->addEvaluation($rows, $prediction, $match, $family, 'family_'.$family, (float) $prediction->published_probability, $published['label'], $published['actual_label'], $familyStatus);
        }
        }
        $alternative = data_get($prediction->market_metrics_json, 'review.alternative');
        if (is_array($alternative) && is_string($alternative['market'] ?? null) && is_string($alternative['selection'] ?? null)) {
            $alternativeProbability = ($alternative['origin'] ?? null) === 'PYTHON'
                ? ($alternative['probability'] ?? null)
                : ($alternative['ai_probability'] ?? null);
            $alternativeOutcome = $this->selectionOutcome($alternative['market'], $alternative['selection'], $homeGoals, $awayGoals, $actualResult, $home, $away, $context);
            if ($alternativeOutcome && is_numeric($alternativeProbability)) {
                $group = ($alternative['origin'] ?? null) === 'AI_ESTIMATE' ? 'REVIEW_ALT_IA' : 'REVIEW_ALT';
                if (! empty($alternativeOutcome['push'])) {
                    $this->addEvaluation($rows, $prediction, $match, $group, 'review_alternative', (float) $alternativeProbability, $alternativeOutcome['label'], $alternativeOutcome['actual_label'], 'PUSH');
                } else {
                    $this->addEvaluation($rows, $prediction, $match, $group, 'review_alternative', (float) $alternativeProbability, $alternativeOutcome['label'], $alternativeOutcome['actual_label'], $alternativeOutcome['hit'] ? 'WON' : 'LOST');
                }
            }
        }
        $oneN2 = $markets['1N2'] ?? [
            'home' => (float) $prediction->prob_home,
            'draw' => (float) $prediction->prob_draw,
            'away' => (float) $prediction->prob_away,
        ];
        $this->addSelected($rows, $prediction, $match, '1N2', 'Résultat', $oneN2, $resultLabels, $actualResult);

        $totals = $markets['totals'] ?? [];
        foreach ($totals as $key => $probability) {
            if (! is_numeric($probability) || ! preg_match('/^(over|under)_(\d+)_(\d+)$/', (string) $key, $parts)) {
                continue;
            }
            $threshold = ((int) $parts[2]) . ',' . $parts[3];
            $actual = $totalGoals > ((int) $parts[2] . '.' . $parts[3]) ? 'over' : 'under';
            $labels = ['over' => 'Plus de '.$threshold.' but', 'under' => 'Moins de '.$threshold.' buts'];
            $selectedSide = $parts[1] === $actual;
            $isRecordedPick = $prediction->published_market === 'totals'
                && $prediction->published_selection === (string) $key;
            $this->addEvaluation(
                $rows,
                $prediction,
                $match,
                $isRecordedPick ? 'Total buts' : 'Calibration totaux',
                (string) $key,
                (float) $probability,
                $labels[$parts[1]] ?? (string) $key,
                $labels[$actual] ?? $actual,
                $isRecordedPick
                    ? ($selectedSide ? 'WON' : 'LOST')
                    : ($selectedSide ? 'HIT' : 'MISS')
            );
        }

        $btts = $markets['btts'] ?? [];
        if (isset($btts['yes'], $btts['no'])) {
            $this->addSelected($rows, $prediction, $match, 'btts', 'BTTS', $btts, [
                'yes' => 'Les deux équipes marquent',
                'no' => 'Au moins une équipe ne marque pas',
            ], ($homeGoals > 0 && $awayGoals > 0) ? 'yes' : 'no');
        }

        $combos = $markets['combos'] ?? [];
        foreach ($combos as $key => $probability) {
            if (! is_numeric($probability)) {
                continue;
            }
            $actual = $this->comboHit((string) $key, $homeGoals, $awayGoals);
            $isRecordedPick = $prediction->published_market === 'combos'
                && $prediction->published_selection === (string) $key;
            $this->addEvaluation(
                $rows,
                $prediction,
                $match,
                $isRecordedPick ? 'Combiné' : 'Calibration combiné',
                (string) $key,
                (float) $probability,
                (string) $key,
                $actual ? 'hit' : 'miss',
                $isRecordedPick
                    ? ($actual ? 'WON' : 'LOST')
                    : ($actual ? 'HIT' : 'MISS')
            );
        }

        $teamTotals = $markets['team_totals'] ?? [];
        foreach (['home' => $homeGoals, 'away' => $awayGoals] as $side => $goals) {
            foreach ($teamTotals[$side] ?? [] as $key => $probability) {
                if (! is_numeric($probability) || ! preg_match('/^(over|under)_(\d+)_(\d+)$/', (string) $key, $parts)) {
                    continue;
                }

                $threshold = (float) ($parts[2].'.'.$parts[3]);
                $actual = $parts[1] === 'over' ? $goals > $threshold : $goals <= $threshold;
                $sideName = $side === 'home' ? $home : $away;
                $label = $sideName.' '.($parts[1] === 'over' ? 'plus de ' : 'moins de ').$parts[2].','.$parts[3].' but';
                $this->addBinaryEvaluation(
                    $rows,
                    $match,
                    'Buts par équipe',
                    "team_total_{$side}_{$key}",
                    (float) $probability,
                    $label,
                    $actual,
                    $sideName.' respecte le seuil',
                    $sideName.' ne respecte pas le seuil'
                );
            }
        }

        $cleanSheet = $markets['clean_sheet'] ?? [];
        foreach (['home' => $awayGoals, 'away' => $homeGoals] as $side => $opponentGoals) {
            if (! is_numeric($cleanSheet[$side] ?? null)) {
                continue;
            }

            $defendingTeam = $side === 'home' ? $home : $away;
            $opponent = $side === 'home' ? $away : $home;
            $this->addBinaryEvaluation(
                $rows,
                $match,
                'Clean sheet',
                "clean_sheet_{$side}",
                (float) $cleanSheet[$side],
                $opponent.' ne marque pas',
                $opponentGoals === 0,
                $defendingTeam.' garde sa cage inviolée',
                $opponent.' marque'
            );
        }

        $goalMargins = $markets['goal_margin'] ?? [];
        foreach ([1, 2, 3] as $margin) {
            foreach (['home' => $homeGoals - $awayGoals, 'away' => $awayGoals - $homeGoals] as $side => $goalDifference) {
                $key = "{$side}_by_{$margin}_plus";
                if (! is_numeric($goalMargins[$key] ?? null)) {
                    continue;
                }

                $teamName = $side === 'home' ? $home : $away;
                $this->addBinaryEvaluation(
                    $rows,
                    $match,
                    'Marge de buts',
                    $key,
                    (float) $goalMargins[$key],
                    $teamName.' gagne par '.$margin.' but'.($margin > 1 ? 's' : '').' ou plus',
                    $goalDifference >= $margin,
                    $teamName.' atteint la marge',
                    $teamName.' n’atteint pas la marge'
                );
            }
        }

        foreach ($rows as $row) {
            PredictionEvaluation::updateOrCreate(
                ['prediction_id' => $prediction->id, 'market_key' => $row['market_key']],
                $row
            );
        }

        $initial = $prediction->supersedes;
        if ($initial) {
            $baselineRows = [];
            $initialOneN2 = [
                'home' => (float) $initial->prob_home,
                'draw' => (float) $initial->prob_draw,
                'away' => (float) $initial->prob_away,
            ];
            $this->addSelected($baselineRows, $initial, $match, 'INITIAL_1N2', 'PYTHON_INITIAL', $initialOneN2, $resultLabels, $actualResult);
            foreach ($baselineRows as $row) {
                PredictionEvaluation::updateOrCreate(
                    ['prediction_id' => $initial->id, 'market_key' => $row['market_key']],
                    $row
                );
            }
        }

        $prediction->forceFill(['settled_at_utc' => now()->utc()])->save();

        return count($rows);
    }

    private function publishedOutcome(Prediction $prediction, int $homeGoals, int $awayGoals, string $actualResult, string $home, string $away, array $context = []): ?array
    {
        return $this->selectionOutcome((string) $prediction->published_market, (string) $prediction->published_selection, $homeGoals, $awayGoals, $actualResult, $home, $away, $context);
    }

    /**
     * Données qui ne se déduisent pas du score final : score à la mi-temps et
     * corners de chaque camp. Une donnée absente n'est pas inventée : la clé
     * n'est simplement pas posée et le marché concerné reste sans verdict.
     */
    public function matchContext(FootballMatch $match): array
    {
        $context = [];

        if ($match->ht_home_score !== null && $match->ht_away_score !== null) {
            $context['ht_home'] = (int) $match->ht_home_score;
            $context['ht_away'] = (int) $match->ht_away_score;
        }

        $stats = $match->relationLoaded('stats') ? $match->stats : $match->stats()->get();
        $corners = $stats->whereNotNull('corners')->keyBy(fn ($stat) => (int) $stat->is_home === 1 ? 'home' : 'away');
        if ($corners->has('home') && $corners->has('away')) {
            $context['corners_home'] = (int) $corners['home']->corners;
            $context['corners_away'] = (int) $corners['away']->corners;
        }

        return $context;
    }

    /**
     * Règle une sélection sur un résultat réel. Public : l'historisation des
     * pronostics réutilise exactement les mêmes règles de règlement.
     */
    public function selectionOutcome(string $market, string $selection, int $homeGoals, int $awayGoals, string $actualResult, string $home, string $away, array $context = []): ?array
    {
        $hit = false;
        $label = $market.' '.$selection;
        $actualLabel = $actualResult;

        // Plusieurs codes publiés désignent un marché déjà réglé sous un autre
        // nom : sans cette correspondance, la sélection restait éternellement
        // « sans verdict » alors qu'un score final suffit à la trancher.
        $market = match (strtolower($market)) {
            'total_goals' => 'totals',
            'team_total_goals' => 'team_totals',
            '1x2' => '1N2',
            default => $market,
        };

        if ($market === '1N2') {
            $hit = $selection === $actualResult;
            $label = ['home' => 'Victoire '.$home, 'draw' => 'Match nul', 'away' => 'Victoire '.$away][$selection] ?? $label;
            $actualLabel = ['home' => 'Victoire '.$home, 'draw' => 'Match nul', 'away' => 'Victoire '.$away][$actualResult] ?? $actualResult;
        } elseif ($market === 'double_chance') {
            $hit = match ($selection) {
                '1X' => in_array($actualResult, ['home', 'draw'], true),
                'X2' => in_array($actualResult, ['draw', 'away'], true),
                '12' => $actualResult !== 'draw',
                default => null,
            };
            if ($hit === null) {
                return null;
            }
            $label = $selection;
            $actualLabel = $actualResult;
        } elseif ($market === 'dnb') {
            if ($homeGoals === $awayGoals) {
                return ['hit' => false, 'label' => 'Draw No Bet '.$selection, 'actual_label' => 'Remboursé (nul)', 'push' => true];
            }
            $winner = $homeGoals > $awayGoals ? 'home' : 'away';
            $hit = $selection === $winner;
            $label = 'Draw No Bet '.($selection === 'home' ? $home : $away);
            $actualLabel = 'Victoire '.($winner === 'home' ? $home : $away);
        } elseif ($market === 'btts') {
            $btts = $homeGoals > 0 && $awayGoals > 0;
            $hit = match ($selection) {
                'yes' => $btts,
                'no' => ! $btts,
                default => null,
            };
            if ($hit === null) {
                return null;
            }
            $label = $selection === 'yes' ? 'Les deux équipes marquent' : 'Au moins une équipe ne marque pas';
            $actualLabel = $btts ? 'BTTS oui' : 'BTTS non';
        } elseif ($market === 'totals' && preg_match('/^(over|under)_(\d+)_(\d+)$/', $selection, $parts)) {
            $threshold = (float) ($parts[2].'.'.$parts[3]);
            $total = $homeGoals + $awayGoals;
            $hit = $parts[1] === 'over' ? $total > $threshold : $total < $threshold;
            $label = ($parts[1] === 'over' ? 'Plus de ' : 'Moins de ').str_replace('.', ',', (string) $threshold).' buts';
            $actualLabel = 'Total réel '.$total;
        } elseif ($market === 'asian_totals' && preg_match('/^(over|under)_(\d+)_(\d+)$/', $selection, $parts)) {
            $line = (float) ($parts[2].'.'.$parts[3]);
            $total = $homeGoals + $awayGoals;
            $label = ($parts[1] === 'over' ? 'Plus de ' : 'Moins de ').str_replace('.', ',', (string) $line).' buts';
            if (abs($total - $line) < 0.001) {
                return ['hit' => false, 'label' => $label, 'actual_label' => 'Remboursé (total '.$total.')', 'push' => true];
            }
            $hit = $parts[1] === 'over' ? $total > $line : $total < $line;
            $actualLabel = 'Total réel '.$total;
        } elseif ($market === 'team_totals' && preg_match('/^(home|away)[:_](over|under)[:_]?(\d+(?:[._]\d+)?)$/i', (string) $selection, $parts)) {
            // Deux écritures coexistent :`HOME_OVER_2_5` (moteur historique) et
            // `home:under_2_5` (sélections publiées par le moteur Python).
            $goals = strtolower($parts[1]) === 'home' ? $homeGoals : $awayGoals;
            $line = (float) str_replace('_', '.', $parts[3]);
            $hit = strtoupper($parts[2]) === 'OVER' ? $goals > $line : $goals < $line;
            $teamName = strtolower($parts[1]) === 'home' ? $home : $away;
            $label = $teamName.' '.(strtoupper($parts[2]) === 'OVER' ? 'plus de ' : 'moins de ').str_replace(['.', '_'], ',', $parts[3]);
            $actualLabel = $teamName.' a marqué '.$goals;
        } elseif ($market === 'asian_team_totals' && preg_match('/^(home|away)_(OVER|UNDER)_(\d+(?:\.\d+)?)$/', (string) $selection, $parts)) {
            $goals = $parts[1] === 'home' ? $homeGoals : $awayGoals;
            $line = (float) $parts[3];
            $teamName = $parts[1] === 'home' ? $home : $away;
            $label = $teamName.' '.($parts[2] === 'OVER' ? 'plus de ' : 'moins de ').str_replace('.', ',', $parts[3]);
            if (abs($goals - $line) < 0.001) {
                return ['hit' => false, 'label' => $label, 'actual_label' => 'Remboursé ('.$goals.' buts)', 'push' => true];
            }
            $hit = strtoupper($parts[2]) === 'OVER' ? $goals > $line : $goals < $line;
            $actualLabel = $teamName.' a marqué '.$goals;
        } elseif (in_array($market, ['combos', 'result_total_combo', 'result_btts_combo'], true)
            && preg_match('/^(home|away)_win_(?:btts_yes|(?:over|under)_\d+_\d+)$/', $selection)) {
            // Combinés « résultat + total de buts » et « résultat + BTTS » :
            // même règle que les clés `combos` de derived_markets_json, pour
            // que la sélection publiée reçoive son verdict comme les autres.
            $hit = $this->comboHit($selection, $homeGoals, $awayGoals);
            $label = MarketNormalizationService::getSelectionLabel($market, $selection, $home, $away) ?? $selection;
            $actualLabel = 'Score final '.$homeGoals.'-'.$awayGoals;
        } elseif ($market === 'exact_score') {
            $actualScore = $homeGoals.'-'.$awayGoals;
            $hit = $selection === $actualScore;
            $label = 'Score exact '.$selection;
            $actualLabel = 'Score exact '.$actualScore;
        } elseif ($market === 'ht_double_chance') {
            if (! isset($context['ht_home'], $context['ht_away'])) {
                return null;
            }
            $htHome = (int) $context['ht_home'];
            $htAway = (int) $context['ht_away'];
            $htResult = $htHome === $htAway ? 'draw' : ($htHome > $htAway ? 'home' : 'away');
            $hit = match ($selection) {
                '1X' => in_array($htResult, ['home', 'draw'], true),
                'X2' => in_array($htResult, ['draw', 'away'], true),
                '12' => $htResult !== 'draw',
                default => null,
            };
            if ($hit === null) {
                return null;
            }
            $label = 'Mi-temps : double chance '.$selection;
            $actualLabel = 'Mi-temps '.$htHome.'-'.$htAway;
        } elseif ($market === 'btts_first_half') {
            if (! isset($context['ht_home'], $context['ht_away'])) {
                return null;
            }
            $htHome = (int) $context['ht_home'];
            $htAway = (int) $context['ht_away'];
            $htBtts = $htHome > 0 && $htAway > 0;
            $hit = match ($selection) {
                'yes' => $htBtts,
                'no' => ! $htBtts,
                default => null,
            };
            if ($hit === null) {
                return null;
            }
            $label = $selection === 'yes'
                ? 'Les deux équipes marquent en 1re mi-temps'
                : 'Au moins une équipe ne marque pas en 1re mi-temps';
            $actualLabel = 'Mi-temps '.$htHome.'-'.$htAway;
        } elseif (in_array($market, ['ht_total_goals', 'sh_total_goals'], true)
            && preg_match('/^(over|under)_(\d+)_(\d+)$/', $selection, $parts)) {
            if (! isset($context['ht_home'], $context['ht_away'])) {
                return null;
            }
            $firstHalf = (int) $context['ht_home'] + (int) $context['ht_away'];
            $periodGoals = $market === 'ht_total_goals' ? $firstHalf : ($homeGoals + $awayGoals) - $firstHalf;
            $threshold = (float) ($parts[2].'.'.$parts[3]);
            $hit = $parts[1] === 'over' ? $periodGoals > $threshold : $periodGoals < $threshold;
            $periodName = $market === 'ht_total_goals' ? '1re mi-temps' : '2e mi-temps';
            $label = ($parts[1] === 'over' ? 'Plus de ' : 'Moins de ').str_replace('.', ',', (string) $threshold).' buts en '.$periodName;
            $actualLabel = $periodGoals.' but(s) en '.$periodName;
        } elseif ($market === 'european_handicap' && preg_match('/^(m?\d+(?:_\d+)?):(home|draw|away)$/', $selection, $parts)) {
            // La ligne s'applique à la différence domicile : `m2` = −2.
            $line = (float) str_replace(['m', '_'], ['-', '.'], $parts[1]);
            $adjusted = ($homeGoals - $awayGoals) + $line;
            $side = $parts[2];
            $hit = $side === 'home' ? $adjusted > 0 : ($side === 'draw' ? abs($adjusted) < 0.001 : $adjusted < 0);
            $label = match ($side) {
                'home' => $home.' '.($line >= 0 ? '+' : '').$line,
                'away' => $away.' '.(-$line >= 0 ? '+' : '').(-$line),
                default => 'Handicap nul '.($line >= 0 ? '+' : '').$line,
            };
            $actualLabel = 'Écart '.$homeGoals.'-'.$awayGoals.' ('.$adjusted.' après handicap)';
        } elseif ($market === 'corners_handicap'
            && preg_match('/^(home|away):(-?\d+(?:\.\d+)?)$/', $selection, $parts)
            && isset($context['corners_home'], $context['corners_away'])) {
            $line = (float) $parts[2];
            $side = $parts[1];
            $difference = $side === 'home'
                ? $context['corners_home'] - $context['corners_away']
                : $context['corners_away'] - $context['corners_home'];
            $margin = $difference + $line;
            $teamName = $side === 'home' ? $home : $away;
            $label = 'Corners '.$teamName.' '.($line >= 0 ? '+' : '').$line;
            $actualLabel = 'Corners '.$context['corners_home'].'-'.$context['corners_away'];
            if (abs($margin) < 0.001) {
                return ['hit' => false, 'label' => $label, 'actual_label' => $actualLabel.' (remboursé)', 'push' => true];
            }
            $hit = $margin > 0;
        } else {
            return null;
        }
        return ['hit' => $hit, 'label' => $label, 'actual_label' => $actualLabel];
    }

    private function addBinaryEvaluation(
        array &$rows,
        FootballMatch $match,
        string $group,
        string $key,
        float $yesProbability,
        string $yesLabel,
        bool $actualYes,
        string $actualYesLabel,
        string $actualNoLabel
    ): void {
        $predictsYes = $yesProbability >= 0.5;
        $this->addEvaluation(
            $rows,
            $match->officialPrediction,
            $match,
            $group,
            $key,
            $predictsYes ? $yesProbability : 1.0 - $yesProbability,
            $predictsYes ? $yesLabel : 'Non : '.$yesLabel,
            $actualYes ? $actualYesLabel : $actualNoLabel,
            $predictsYes === $actualYes ? 'WON' : 'LOST'
        );
    }

    private function addSelected(array &$rows, Prediction $prediction, FootballMatch $match, string $key, string $group, array $probabilities, array $labels, string $actual, bool $single = false): void
    {
        $probabilities = collect($probabilities)->filter(fn ($value) => is_numeric($value));
        if ($probabilities->isEmpty()) {
            return;
        }
        $selectedKey = $probabilities->sortDesc()->keys()->first();
        $predictedLabel = $labels[$selectedKey] ?? $selectedKey;
        $actualLabel = $labels[$actual] ?? $actual;
        $status = $selectedKey === $actual ? 'WON' : 'LOST';
        $this->addEvaluation($rows, $prediction, $match, $group, $key, (float) $probabilities[$selectedKey], $predictedLabel, $actualLabel, $status);
    }

    private function addEvaluation(array &$rows, Prediction $prediction, FootballMatch $match, string $group, string $key, float $probability, string $predictedLabel, string $actualLabel, string $status): void
    {
        $probability = max(0.0001, min(0.9999, $probability));
        $settled = in_array($status, ['WON', 'LOST', 'HIT', 'MISS'], true);
        $hit = in_array($status, ['WON', 'HIT'], true);
        $rows[] = [
            'match_id' => $match->id,
            'market_group' => $group,
            'market_key' => $key,
            'predicted_label' => $predictedLabel,
            'predicted_probability' => round($probability, 4),
            'brier_score' => $settled ? round(($probability - ($hit ? 1.0 : 0.0)) ** 2, 6) : null,
            'log_loss' => $settled ? round(-log($hit ? $probability : (1.0 - $probability)), 6) : null,
            'probability_bucket' => $this->probabilityBucket($probability),
            'actual_label' => $actualLabel,
            'status' => $status,
            'evaluated_at_utc' => now()->utc(),
        ];
    }

    private function probabilityBucket(float $probability): string
    {
        if ($probability < 0.50) return '0-49%';
        if ($probability < 0.60) return '50-59%';
        if ($probability < 0.70) return '60-69%';
        if ($probability < 0.80) return '70-79%';
        if ($probability < 0.90) return '80-89%';
        return '90-100%';
    }

    public function comboHit(string $key, int $homeGoals, int $awayGoals): bool
    {
        $homeWin = $homeGoals > $awayGoals;
        $awayWin = $awayGoals > $homeGoals;
        $btts = $homeGoals > 0 && $awayGoals > 0;
        if ($key === 'home_win_btts_yes') return $homeWin && $btts;
        if ($key === 'away_win_btts_yes') return $awayWin && $btts;
        if (! preg_match('/^(home|away)_win_(over|under)_(\d+)_(\d+)$/', $key, $parts)) return false;
        $win = $parts[1] === 'home' ? $homeWin : $awayWin;
        $threshold = (float) ($parts[3].'.'.$parts[4]);
        $totalCondition = $parts[2] === 'over' ? ($homeGoals + $awayGoals > $threshold) : ($homeGoals + $awayGoals <= $threshold);
        return $win && $totalCondition;
    }
}
