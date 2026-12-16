<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Models\Market;
use App\Models\Parlay;
use App\Services\Parlay\ParlayResultsService;
use App\Services\Prediction\PredictionRevisionService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * Mesure les règles de coupon sur les matchs finis :
 *   A : seuil 60 %, marché 1N2 seulement (règle actuelle du coupon sécurité) ;
 *   B : seuil 55 %, marché 1N2 seulement ;
 *   C : seuil 55 %, marché 1N2 et marchés de buts ;
 *   Équilibré : 3 sélections, proba >= 40 %, cote 1,40 à 3,50 ;
 *   Audacieux : 3 sélections, proba 28 à 55 %, cote 1,70 à 4,50, EV -10 à +35 %.
 *
 * Le coupon suit la même construction que le service : un match par sélection,
 * 2 sélections maximum par marché, tri par probabilité. La valeur est la mise
 * de 1 unité par coupon : (cote combinée - 1) si gagné, -1 si perdu.
 *
 * Usage : php artisan oracle:evaluate-safety-coupon
 */
class EvaluateSafetyCouponCommand extends Command
{
    protected $signature = 'oracle:evaluate-safety-coupon
                            {--output=storage/app/backtest/safety-coupon-rules.json : Fichier JSON de sortie.}
                            {--min-matches=30 : Nombre minimum de matchs terminés pour lancer la mesure.}
                            {--markets=1N2,totals,double_chance,btts,asian_handicap : Marchés du vivier, séparés par des virgules.}';

    protected $description = 'Mesure les coupons sécurité, équilibré et audacieux sur les matchs déjà terminés.';

    public function handle(PredictionRevisionService $revision, ParlayResultsService $results): int
    {
        // Mêmes marchés que le service : la mesure doit voir le même vivier.
        $wanted = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('markets')))));
        $marketIds = Market::whereIn('code', $wanted)->pluck('id', 'code');
        if (! isset($marketIds['1N2'])) {
            $this->error('Marché 1N2 introuvable.');

            return self::FAILURE;
        }

        $matches = FootballMatch::with(['officialPrediction', 'oddsSnapshots'])
            ->where('status', 'FINISHED')
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->whereHas('officialPrediction', fn ($query) => $query->where('is_official', true)->where('is_abstained', false))
            ->orderBy('match_date_utc')
            ->get();

        $minimum = max(2, (int) $this->option('min-matches'));
        if ($matches->count() < $minimum) {
            $this->error('Pas assez de matchs terminés avec pronostic officiel : '.$matches->count().' (minimum '.$minimum.').');

            return self::FAILURE;
        }

        $candidates = collect();
        foreach ($matches as $match) {
            $prediction = $match->officialPrediction;
            $derived = $prediction->derived_markets_json ?? [];
            $odds = $match->oddsSnapshots ?? collect();

            $home = (int) $match->home_score;
            $away = (int) $match->away_score;
            $total = $home + $away;
            $day = $match->match_date_utc->copy()->timezone('Africa/Douala')->toDateString();

            $base = [
                'day' => $day,
                'match_id' => $match->id,
                'kickoff' => $match->match_date_utc->toIso8601String(),
            ];

            $outcomes = [
                'HOME' => ['prob' => (float) ($derived['1N2']['home'] ?? $prediction->prob_home), 'min' => 0.35, 'won' => $home > $away],
                'DRAW' => ['prob' => (float) ($derived['1N2']['draw'] ?? $prediction->prob_draw), 'min' => 0.20, 'won' => $home === $away],
                'AWAY' => ['prob' => (float) ($derived['1N2']['away'] ?? $prediction->prob_away), 'min' => 0.35, 'won' => $home < $away],
            ];

            foreach ($outcomes as $selection => $row) {
                $quote = $this->freshest($odds, $marketIds['1N2'], $selection);
                if ($quote === null) {
                    continue;
                }

                $probability = $row['prob'];
                $oddsValue = (float) $quote->decimal_odds;
                if ($probability < $row['min'] || $oddsValue <= 1.15 || ! $this->agrees($probability, $oddsValue)) {
                    continue;
                }

                $candidates->push($base + [
                    'group' => '1X2',
                    'pick' => $selection,
                    'label' => 'Victoire '.($selection === 'HOME' ? 'domicile' : ($selection === 'AWAY' ? 'extérieur' : 'nul')),
                    'prob' => round($probability, 4),
                    'odds' => round($oddsValue, 2),
                    'won' => $row['won'],
                ]);
            }

            if (! isset($marketIds['totals'])) {
                continue;
            }

            foreach ($odds->where('market_id', $marketIds['totals']) as $quote) {
                $selection = strtoupper((string) $quote->selection);
                if (! in_array($selection, ['OVER', 'UNDER'], true) || $quote->line === null) {
                    continue;
                }
                $line = (float) $quote->line;
                if (abs($line - round($line)) < 0.001) {
                    continue; // ligne entière : remboursement possible, écartée.
                }

                $key = strtolower($selection).'_'.str_replace('.', '_', (string) $line);
                $probability = (float) ($derived['totals'][$key] ?? 0);
                $oddsValue = (float) $quote->decimal_odds;
                if ($probability < 0.40 || $probability >= 1.0 || $oddsValue <= 1.15 || ! $this->agrees($probability, $oddsValue)) {
                    continue;
                }

                $candidates->push($base + [
                    'group' => 'Over/Under',
                    'pick' => $selection.'_'.$line,
                    'label' => ($selection === 'OVER' ? 'Plus de ' : 'Moins de ').$line.' buts',
                    'prob' => round($probability, 4),
                    'odds' => round($oddsValue, 2),
                    'won' => $selection === 'OVER' ? $total > $line : $total < $line,
                ]);
            }

            // Double chance : probabilité directe des marchés dérivés.
            if (isset($marketIds['double_chance'])) {
                foreach ($odds->where('market_id', $marketIds['double_chance']) as $quote) {
                    $pick = strtoupper((string) $quote->selection);
                    $probability = (float) ($derived['double_chance'][$pick] ?? 0);

                    $this->addMeasuredCandidate(
                        $candidates, $base, $results, $match,
                        'Double chance', 'Double chance '.$pick,
                        $probability, (float) $quote->decimal_odds,
                        'DC_'.$pick, 'Double chance'
                    );
                }
            }

            // Les deux équipes marquent.
            if (isset($marketIds['btts'])) {
                foreach ($odds->where('market_id', $marketIds['btts']) as $quote) {
                    $pick = strtoupper((string) $quote->selection);
                    if (! in_array($pick, ['YES', 'NO'], true)) {
                        continue;
                    }
                    $probability = (float) ($derived['btts'][strtolower($pick)] ?? 0);

                    $this->addMeasuredCandidate(
                        $candidates, $base, $results, $match,
                        'BTTS', $pick === 'YES' ? 'Les deux équipes marquent' : 'Au moins une équipe ne marque pas',
                        $probability, (float) $quote->decimal_odds,
                        'BTTS_'.$pick, 'BTTS'
                    );
                }
            }

            // Handicap asiatique : lignes entières et demi-lignes seulement.
            if (isset($marketIds['asian_handicap'])) {
                foreach ($odds->where('market_id', $marketIds['asian_handicap']) as $quote) {
                    $side = strtoupper((string) $quote->selection);
                    if (! in_array($side, ['HOME', 'AWAY'], true) || $quote->line === null) {
                        continue;
                    }

                    $line = (float) $quote->line;
                    if (fmod(abs($line) * 2, 1.0) !== 0.0) {
                        continue; // quart de ligne : remboursement partiel, écarté.
                    }

                    $key = $this->handicapKey($line, $side);
                    $row = $key === null ? null : ($derived['asian_handicap'][$key][strtolower($side)] ?? null);
                    if (! is_array($row)) {
                        continue;
                    }

                    $probability = (float) ($row['win'] ?? 0) + 0.5 * (float) ($row['half_win'] ?? 0);
                    $oddsValue = (float) $quote->decimal_odds;
                    if ($probability < 0.20 || $probability >= 1.0 || $oddsValue <= 1.15 || ! $this->agrees($probability, $oddsValue)) {
                        continue;
                    }

                    $outcome = $this->settleHandicap($side, $line, $home, $away);
                    if (! in_array($outcome, ['WON', 'LOST'], true)) {
                        continue;
                    }

                    $candidates->push($base + [
                        'group' => 'Handicap',
                        'pick' => 'AH_'.$side.'_'.$line,
                        'label' => 'Handicap '.($side === 'HOME' ? 'domicile' : 'extérieur').' '.$line,
                        'prob' => round($probability, 4),
                        'odds' => round($oddsValue, 2),
                        'won' => $outcome === 'WON',
                    ]);
                }
            }
        }

        $candidates = $candidates
            ->sortBy('prob')
            ->unique(fn (array $candidate): string => $candidate['match_id'].'|'.$candidate['group'].'|'.$candidate['label'])
            ->values();

        $rules = [
            // Variantes du coupon sécurité mesurées précédemment.
            'A_60_1x2' => ['size' => 2, 'select' => fn (Collection $pool): Collection => $pool
                ->where('group', '1X2')
                ->where('prob', '>=', 0.60)],
            'B_55_1x2' => ['size' => 2, 'select' => fn (Collection $pool): Collection => $pool
                ->where('group', '1X2')
                ->where('prob', '>=', 0.55)],
            'C_55_1x2_buts' => ['size' => 2, 'select' => fn (Collection $pool): Collection => $pool
                ->filter(fn (array $candidate): bool => in_array($candidate['group'], ['1X2', 'Over/Under'], true))
                ->where('prob', '>=', 0.55)],

            // Sécurité si Over/Under devenait calibré : même seuil de 60 %.
            'SECURITE_60_buts' => ['size' => 2, 'select' => fn (Collection $pool): Collection => $pool
                ->filter(fn (array $candidate): bool => in_array($candidate['group'], ['1X2', 'Over/Under'], true))
                ->where('prob', '>=', 0.60)],

            // Coupon équilibré : 3 sélections, probabilité >= 40 %, cote 1,40 à 3,50.
            // Repli du service si moins de 3 candidats : proba >= 28 %, cote >= 1,25.
            'EQUILIBRE_40_3' => ['size' => 3, 'select' => function (Collection $pool): Collection {
                $strict = $pool->filter(fn (array $candidate): bool => $candidate['prob'] >= 0.40
                    && $candidate['odds'] >= 1.40 && $candidate['odds'] <= 3.50);

                return $strict->count() >= 3
                    ? $strict
                    : $pool->filter(fn (array $candidate): bool => $candidate['prob'] >= 0.28 && $candidate['odds'] >= 1.25);
            }],

            // Coupon audacieux : 3 sélections, proba 28 à 55 %, cote 1,70 à 4,50,
            // EV de -10 % à +35 %. Repli : proba 25 à 55 %, cote 1,60 à 4,50.
            'AUDACIEUX_28_3' => ['size' => 3, 'select' => function (Collection $pool): Collection {
                $strict = $pool->filter(function (array $candidate): bool {
                    $ev = $candidate['prob'] * $candidate['odds'] - 1.0;

                    return $candidate['prob'] >= 0.28 && $candidate['prob'] <= 0.55
                        && $candidate['odds'] >= 1.70 && $candidate['odds'] <= 4.50
                        && $ev >= -0.10 && $ev <= 0.35;
                });

                return $strict->count() >= 3
                    ? $strict
                    : $pool->filter(fn (array $candidate): bool => $candidate['prob'] >= 0.25 && $candidate['prob'] <= 0.55
                        && $candidate['odds'] >= 1.60 && $candidate['odds'] <= 4.50);
            }],
        ];

        $results = [];
        foreach ($rules as $name => $rule) {
            $results[$name] = $this->evaluate($candidates, $rule['select'], $rule['size']);
        }

        // Même fabrication que le service : trois coupons par jour, dans
        // l'ordre, sans reprendre un match déjà utilisé ce jour-là.
        $results = array_merge($results, $this->simulateProduction($candidates, $revision));

        // Repli de seuil pour les jours sans deux sélections à 60 %.
        $results['REPLI_60_55_1x2'] = $this->evaluateThresholdFallback($candidates, $revision);

        $baseline = $results['A_60_1x2'];
        foreach ($results as $name => $result) {
            $result['gain_vs_A_log_loss'] = round($result['coupon_log_loss'] - $baseline['coupon_log_loss'], 5);
            $results[$name] = $result;
        }

        $report = [
            'generated_at' => now()->toIso8601String(),
            'matches' => $matches->count(),
            'candidates' => $candidates->count(),
            'candidate_groups' => $candidates->groupBy('group')->map->count()->all(),
            'rules' => $results,
            'note' => 'A = règle actuelle du coupon sécurité. gain_vs_A_log_loss < 0 = meilleure calibration que A. profit_per_coupon = valeur moyenne pour 1 unité misée par coupon.',
        ];

        $path = base_path($this->option('output'));
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");

        $this->table(
            ['Règle', 'Coupons', 'Réussite', 'Proba moy.', 'Cote moy.', 'EV moy.', 'Gain par coupon', 'Perte coupon'],
            collect($results)->map(fn (array $result, string $name): array => [
                $name,
                $result['coupons'],
                round($result['coupon_hit_rate'] * 100, 1).' %',
                round($result['mean_probability'] * 100, 1).' %',
                $result['mean_odds'],
                round($result['mean_ev'] * 100, 2).' %',
                $result['profit_per_coupon'],
                $result['coupon_log_loss'],
            ])->values()->all()
        );

        $this->info("Rapport : {$path}");

        return self::SUCCESS;
    }

    private function evaluate(Collection $candidates, callable $select, int $size): array
    {
        $pool = $select($candidates);

        $coupons = collect();
        foreach ($pool->groupBy('day') as $day => $dayCandidates) {
            $sorted = $dayCandidates->sortByDesc('prob')->values()->all();
            $chosen = self::pickSelections($sorted, $size);

            if (count($chosen) !== $size) {
                continue;
            }

            $probability = 1.0;
            $odds = 1.0;
            $won = true;
            foreach ($chosen as $selection) {
                $probability *= (float) $selection['prob'];
                $odds *= (float) $selection['odds'];
                $won = $won && (bool) $selection['won'];
            }

            $coupons->push([
                'day' => $day,
                'probability' => $probability,
                'odds' => $odds,
                'won' => $won,
                'selections' => $chosen,
            ]);
        }

        $selectionLosses = [];
        foreach ($coupons as $coupon) {
            foreach ($coupon['selections'] as $selection) {
                $probability = min(max($selection['prob'], 1e-6), 1 - 1e-6);
                $selectionLosses[] = $selection['won'] ? -log($probability) : -log(1 - $probability);
            }
        }

        $couponLosses = [];
        foreach ($coupons as $coupon) {
            $probability = min(max($coupon['probability'], 1e-6), 1 - 1e-6);
            $couponLosses[] = $coupon['won'] ? -log($probability) : -log(1 - $probability);
        }

        return $this->summarize($coupons, $selectionLosses, $couponLosses, $pool->pluck('day')->unique()->count());
    }

    /**
     * Résumé chiffré d'une liste de coupons.
     *
     * @param  Collection<int, array<string, mixed>>  $coupons
     * @param  array<int, float>  $selectionLosses
     * @param  array<int, float>  $couponLosses
     */
    private function summarize(Collection $coupons, array $selectionLosses, array $couponLosses, int $daysWithPool): array
    {
        // Valeur réelle : mise de 1 unité par coupon. Un coupon gagné rend
        // (cote combinée - 1), un coupon perdu coûte 1.
        $profits = $coupons->map(fn (array $coupon): float => $coupon['won']
            ? $coupon['odds'] - 1.0
            : -1.0);

        return [
            'coupons' => $coupons->count(),
            'selections' => count($selectionLosses),
            'coupon_hit_rate' => $coupons->isEmpty() ? 0.0 : round($coupons->where('won', true)->count() / $coupons->count(), 4),
            'mean_probability' => $coupons->isEmpty() ? 0.0 : round($coupons->avg('probability'), 4),
            'mean_odds' => $coupons->isEmpty() ? 0.0 : round($coupons->avg('odds'), 3),
            'mean_ev' => $coupons->isEmpty() ? 0.0 : round($coupons->avg(fn (array $coupon): float => $coupon['probability'] * $coupon['odds'] - 1.0), 4),
            'profit_per_coupon' => $coupons->isEmpty() ? 0.0 : round($profits->avg(), 4),
            'total_profit' => round($profits->sum(), 4),
            'coupon_log_loss' => $couponLosses === [] ? 0.0 : round(array_sum($couponLosses) / count($couponLosses), 5),
            'selection_log_loss' => $selectionLosses === [] ? 0.0 : round(array_sum($selectionLosses) / count($selectionLosses), 5),
            'days_without_coupon' => max(0, $daysWithPool - $coupons->count()),
        ];
    }

    /**
     * Rejoue la fabrication réelle du service : sécurité, puis équilibré, puis
     * audacieux, dans cet ordre. Un match déjà pris par un coupon du jour ne
     * revient pas dans le suivant. Le coupon sécurité exige la calibration.
     */
    private function simulateProduction(Collection $candidates, PredictionRevisionService $revision, int $maxPerMarket = 2): array
    {
        $buckets = [
            'PROD_SECURITE_60' => collect(),
            'PROD_EQUILIBRE_40' => collect(),
            'PROD_AUDACIEUX_28' => collect(),
        ];

        foreach ($candidates->groupBy('day') as $day => $dayCandidates) {
            $pool = $dayCandidates->values();
            $usedMatches = [];

            // 1. Sécurité : proba >= 60 % et famille calibrée, tri par proba.
            $securityPool = $pool
                ->filter(fn (array $candidate): bool => $candidate['prob'] >= 0.60
                    && $revision->familyCalibrated($this->familyOf($candidate)))
                ->all();

            $chosen = $this->pickForProduction(
                $securityPool, 2, fn (array $a, array $b): int => $b['prob'] <=> $a['prob'], $usedMatches, $maxPerMarket
            );

            if (count($chosen) === 2) {
                $buckets['PROD_SECURITE_60']->push($this->coupon($day, $chosen));
                $usedMatches = array_merge($usedMatches, array_column($chosen, 'match_id'));
            }

            // 2. Équilibré : proba >= 40 %, cote 1,40 à 3,50.
            $balanced = $pool
                ->filter(fn (array $candidate): bool => $candidate['prob'] >= 0.40
                    && $candidate['odds'] >= 1.40 && $candidate['odds'] <= 3.50)
                ->all();
            if (count($balanced) < 3) {
                $balanced = $pool
                    ->filter(fn (array $candidate): bool => $candidate['prob'] >= 0.28 && $candidate['odds'] >= 1.25)
                    ->all();
            }

            $chosen = $this->pickForProduction(
                $balanced, 3,
                fn (array $a, array $b): int => $this->valueScore($b) <=> $this->valueScore($a),
                $usedMatches, $maxPerMarket
            );

            if (count($chosen) === 3) {
                $buckets['PROD_EQUILIBRE_40']->push($this->coupon($day, $chosen));
                $usedMatches = array_merge($usedMatches, array_column($chosen, 'match_id'));
            }

            // 3. Audacieux : proba 28 à 55 %, cote 1,70 à 4,50, EV -10 à +35 %.
            $audacious = $pool
                ->filter(function (array $candidate): bool {
                    $ev = $this->evPct($candidate);

                    return $candidate['prob'] >= 0.28 && $candidate['prob'] <= 0.55
                        && $candidate['odds'] >= 1.70 && $candidate['odds'] <= 4.50
                        && $ev >= -10 && $ev <= 35;
                })
                ->all();
            if (count($audacious) < 3) {
                $audacious = $pool
                    ->filter(fn (array $candidate): bool => $candidate['prob'] >= 0.25 && $candidate['prob'] <= 0.55
                        && $candidate['odds'] >= 1.60 && $candidate['odds'] <= 4.50)
                    ->all();
            }

            $chosen = $this->pickForProduction(
                $audacious, 3,
                fn (array $a, array $b): int => $this->riskScore($b) <=> $this->riskScore($a),
                $usedMatches, $maxPerMarket
            );

            if (count($chosen) === 3) {
                $buckets['PROD_AUDACIEUX_28']->push($this->coupon($day, $chosen));
            }
        }

        $days = $candidates->pluck('day')->unique()->count();
        $results = [];
        foreach ($buckets as $name => $coupons) {
            $results[$name] = $this->summarize(
                $coupons, $this->selectionLosses($coupons), $this->couponLosses($coupons), $days
            );
        }

        return $results;
    }

    /**
     * Repli de seuil : 60 % calibré ; si moins de 2 sélections, 55 % calibré.
     */
    private function evaluateThresholdFallback(Collection $candidates, PredictionRevisionService $revision): array
    {
        $coupons = collect();

        foreach ($candidates->groupBy('day') as $day => $dayCandidates) {
            $pool = $dayCandidates->values();
            $calibrated = $pool->filter(fn (array $candidate): bool => $revision->familyCalibrated($this->familyOf($candidate)));

            $strict = $calibrated->filter(fn (array $candidate): bool => $candidate['prob'] >= 0.60)->all();
            if (count($this->pickSelections($this->sortByProb($strict), 2)) < 2) {
                $strict = $calibrated->filter(fn (array $candidate): bool => $candidate['prob'] >= 0.55)->all();
            }

            $chosen = $this->pickSelections($this->sortByProb($strict), 2);
            if (count($chosen) === 2) {
                $coupons->push($this->coupon($day, $chosen));
            }
        }

        return $this->summarize(
            $coupons, $this->selectionLosses($coupons), $this->couponLosses($coupons), $candidates->pluck('day')->unique()->count()
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $pool
     * @param  array<int, int>  $usedMatches
     * @return array<int, array<string, mixed>>
     */
    private function pickForProduction(array $pool, int $size, callable $sortFn, array $usedMatches, int $maxPerMarket): array
    {
        $available = array_values(array_filter(
            $pool,
            fn (array $candidate): bool => ! in_array($candidate['match_id'], $usedMatches, true)
        ));

        usort($available, $sortFn);

        return self::pickSelections($available, $size, $maxPerMarket);
    }

    /**
     * @param  array<int, array<string, mixed>>  $selections
     */
    private function coupon(string $day, array $selections): array
    {
        $probability = 1.0;
        $odds = 1.0;
        $won = true;
        foreach ($selections as $selection) {
            $probability *= (float) $selection['prob'];
            $odds *= (float) $selection['odds'];
            $won = $won && (bool) $selection['won'];
        }

        return ['day' => $day, 'probability' => $probability, 'odds' => $odds, 'won' => $won, 'selections' => $selections];
    }

    private function selectionLosses(Collection $coupons): array
    {
        $losses = [];
        foreach ($coupons as $coupon) {
            foreach ($coupon['selections'] as $selection) {
                $probability = min(max((float) $selection['prob'], 1e-6), 1 - 1e-6);
                $losses[] = $selection['won'] ? -log($probability) : -log(1 - $probability);
            }
        }

        return $losses;
    }

    private function couponLosses(Collection $coupons): array
    {
        $losses = [];
        foreach ($coupons as $coupon) {
            $probability = min(max((float) $coupon['probability'], 1e-6), 1 - 1e-6);
            $losses[] = $coupon['won'] ? -log($probability) : -log(1 - $probability);
        }

        return $losses;
    }

    /**
     * @param  array<int, array<string, mixed>>  $pool
     * @return array<int, array<string, mixed>>
     */
    private function sortByProb(array $pool): array
    {
        $pool = array_values($pool);
        usort($pool, fn (array $a, array $b): int => $b['prob'] <=> $a['prob']);

        return $pool;
    }

    private function familyOf(array $candidate): string
    {
        $group = (string) ($candidate['group'] ?? '');
        $pick = strtoupper((string) ($candidate['pick'] ?? ''));

        return match ($group) {
            '1X2' => '1X2',
            'Over/Under' => 'Over/Under',
            'Double chance' => str_contains($pick, '12') ? '12' : '1X2',
            'BTTS' => str_ends_with($pick, 'NO') ? 'BTTS Non' : 'BTTS Oui',
            'Handicap' => 'Ligne asiatique',
            default => $group,
        };
    }

    private function evPct(array $candidate): float
    {
        return ((float) $candidate['prob'] * (float) $candidate['odds'] - 1.0) * 100;
    }

    /** Équilibré du service : 60 % d'EV, 40 % de probabilité. */
    private function valueScore(array $candidate): float
    {
        return $this->evPct($candidate) * 0.6 + (float) $candidate['prob'] * 100 * 0.4;
    }

    /** Audacieux du service : 40 % de cote, 60 % d'EV. */
    private function riskScore(array $candidate): float
    {
        return (float) $candidate['odds'] * 0.4 + $this->evPct($candidate) * 0.6;
    }

    /**
     * Choisit les sélections d'un coupon : une par match, au plus
     * $maxPerMarket par marché, dans l'ordre reçu (probabilité décroissante).
     *
     * @param  array<int, array<string, mixed>>  $orderedCandidates
     * @return array<int, array<string, mixed>>
     */
    public static function pickSelections(array $orderedCandidates, int $size, int $maxPerMarket = 2): array
    {
        $chosen = [];
        $usedMatches = [];
        $perMarket = [];

        foreach ($orderedCandidates as $candidate) {
            $matchId = $candidate['match_id'] ?? null;
            if ($matchId === null || in_array($matchId, $usedMatches, true)) {
                continue;
            }

            $market = (string) ($candidate['group'] ?? 'autre');
            if (($perMarket[$market] ?? 0) >= $maxPerMarket) {
                continue;
            }

            $chosen[] = $candidate;
            $usedMatches[] = $matchId;
            $perMarket[$market] = ($perMarket[$market] ?? 0) + 1;

            if (count($chosen) >= $size) {
                break;
            }
        }

        return $chosen;
    }

    /**
     * Ajoute un candidat si son verdict est décidé par le score.
     *
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $base
     */
    private function addMeasuredCandidate(
        Collection $candidates,
        array $base,
        ParlayResultsService $results,
        FootballMatch $match,
        string $group,
        string $label,
        float $probability,
        float $oddsValue,
        string $pick,
        string $marketGroup
    ): void {
        if ($probability < 0.20 || $probability >= 1.0 || $oddsValue <= 1.15 || ! $this->agrees($probability, $oddsValue)) {
            return;
        }

        $outcome = $results->settle(['selection' => $pick, 'market_group' => $marketGroup], $match);
        if (! in_array($outcome, ['WON', 'LOST'], true)) {
            return;
        }

        $candidates->push($base + [
            'group' => $group,
            'pick' => $pick,
            'label' => $label,
            'prob' => round($probability, 4),
            'odds' => round($oddsValue, 2),
            'won' => $outcome === 'WON',
        ]);
    }

    /**
     * Clé de `derived_markets_json['asian_handicap']` pour une ligne et un côté.
     */
    private function handicapKey(float $line, string $side): ?string
    {
        $homeLine = $side === 'HOME' ? $line : -$line;
        // Clés du modèle : « m1_0 » pour -1, « 0_5 » pour +0,5, « 0_0 » pour 0.
        $sign = $homeLine < 0 ? 'm' : '';
        $value = number_format(abs($homeLine), 1, '_', '');

        return $sign.str_replace('.', '_', $value);
    }

    /**
     * Verdict d'une ligne entière ou d'une demi-ligne. « PUSH » = remboursé.
     */
    private function settleHandicap(string $side, float $line, int $home, int $away): ?string
    {
        $margin = $side === 'HOME' ? $home - $away : $away - $home;
        $total = $margin + $line;

        if (abs($total) < 1e-9) {
            return 'PUSH';
        }

        return $total > 0 ? 'WON' : 'LOST';
    }

    private function freshest(Collection $odds, int $marketId, string $selection): ?object
    {
        return $odds
            ->where('market_id', $marketId)
            ->where('selection', $selection)
            ->sortByDesc(fn ($quote): int => $quote->snapshot_time_utc?->timestamp ?? 0)
            ->first();
    }

    private function agrees(float $probability, float $decimalOdds): bool
    {
        if ($decimalOdds <= 1.0) {
            return false;
        }

        return abs($probability - (1.0 / $decimalOdds)) <= 0.22;
    }
}
