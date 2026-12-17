<?php

namespace App\Services\Parlay;

use App\Models\FootballMatch;
use App\Models\OddsSnapshot;
use App\Models\Parlay;
use App\Models\Prediction;
use App\Services\Prediction\PredictionRevisionService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class ParlayService
{
    /** @var array<string, int|null> */
    private array $marketIdCache = [];

    public function __construct(
        protected PredictionRevisionService $revisionService,
        protected MarketDiversitySelector $diversitySelector
    ) {}

    /**
     * Récupère ou génère les combinés du jour (fuseau Africa/Douala - UTC+1).
     */
    public function getOrGenerateDailyParlays(?Carbon $date = null): Collection
    {
        $tz = 'Africa/Douala';
        $targetDate = $date ? $date->copy()->timezone($tz)->startOfDay() : Carbon::now($tz)->startOfDay();

        $existing = Parlay::whereDate('date_for', $targetDate->toDateString())->orderBy('id', 'asc')->get();
        if ($existing->isNotEmpty()) {
            // Une visite de page ne doit pas écrire à chaque ouverture : le
            // rafraîchissement des cotes et la complétion passent au plus une
            // fois toutes les 10 minutes pour une date donnée.
            $throttleKey = 'oracle:parlays.refresh:'.$targetDate->toDateString();

            if (\Illuminate\Support\Facades\Cache::add($throttleKey, true, now()->addMinutes(10))) {
                // Les coupons du matin doivent suivre les cotes publiées plus
                // tard dans la journée. Les sélections restent les mêmes.
                $this->refreshPendingParlays($targetDate);

                // Une journée complète ensuite ses coupons manquants : un
                // coupon qui n'a pas pu se former le matin peut apparaître plus
                // tard. Les jours passés ne sont pas complétés.
                if ($targetDate->greaterThanOrEqualTo(Carbon::now($tz)->startOfDay())) {
                    $this->completeMissingCoupons($targetDate);
                }
            }

            return Parlay::whereDate('date_for', $targetDate->toDateString())->orderBy('id', 'asc')->get();
        }

        return $this->generateDailyParlays($targetDate);
    }

    /**
     * Remplace les cotes des coupons encore ouverts par le relevé le plus
     * récent du même marché et de la même sélection. Les sélections ne
     * changent jamais : seuls les prix, l'EV et l'indice de risque suivent.
     */
    public function refreshPendingParlays(?Carbon $date = null): int
    {
        $tz = 'Africa/Douala';
        $targetDate = $date ? $date->copy()->timezone($tz)->startOfDay() : Carbon::now($tz)->startOfDay();

        $updated = 0;
        $parlays = Parlay::whereDate('date_for', $targetDate->toDateString())
            ->where('status', 'PENDING')
            ->get();

        foreach ($parlays as $parlay) {
            if ($this->refreshParlayPrices($parlay)) {
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Crée les coupons standard absent de la journée. Les matchs déjà pris et
     * les titres déjà publiés sont écartés, donc rien n'est dupliqué.
     */
    private function completeMissingCoupons(Carbon $targetDate): void
    {
        $titles = [
            'Combiné Sécurité & Confiance (2 Sélections)',
            'Combiné Équilibré Valeur (3 Sélections)',
            'Combiné Audacieux Rendement (3 Sélections)',
        ];

        $existing = Parlay::whereDate('date_for', $targetDate->toDateString())->get();
        $present = $existing->pluck('title')->all();
        $missing = array_values(array_filter(
            $titles,
            fn (string $title): bool => ! in_array($title, $present, true)
        ));

        if ($missing === []) {
            return;
        }

        $candidates = $this->generateDailyParlays($targetDate, true)->all();
        if ($candidates === []) {
            return;
        }

        $usedMatchIds = [];
        foreach ($existing as $parlay) {
            foreach ($parlay->selections_json ?? [] as $selection) {
                $usedMatchIds[] = (int) ($selection['match_id'] ?? 0);
            }
        }

        $created = $this->createStandardCoupons($candidates, $targetDate, $present, $usedMatchIds);

        if ($created->isNotEmpty()) {
            Log::info('ParlayService: coupons complétés en cours de journée', [
                'target_date' => $targetDate->toDateString(),
                'titles' => $created->pluck('title')->all(),
            ]);
        }
    }

    private function refreshParlayPrices(Parlay $parlay): bool
    {
        $selections = $parlay->selections_json ?? [];
        if ($selections === []) {
            return false;
        }

        $matchIds = array_values(array_unique(array_filter(array_map(
            fn (array $selection): int => (int) ($selection['match_id'] ?? 0),
            $selections
        ))));
        $matches = FootballMatch::with('oddsSnapshots.bookmaker')
            ->whereIn('id', $matchIds)
            ->get()
            ->keyBy('id');

        $changed = false;
        foreach ($selections as $index => $selection) {
            if (($selection['price_basis'] ?? 'bookmaker') !== 'bookmaker') {
                continue;
            }

            $match = $matches[(int) ($selection['match_id'] ?? 0)] ?? null;
            if ($match === null) {
                continue;
            }

            $quote = $this->freshestQuote($match, $selection);
            if ($quote === null || $quote->snapshot_time_utc === null) {
                continue;
            }

            $stored = ! empty($selection['odds_updated_at']) ? Carbon::parse($selection['odds_updated_at']) : null;
            if ($stored !== null && $quote->snapshot_time_utc->lessThanOrEqualTo($stored)) {
                continue;
            }

            $selections[$index]['odds'] = round((float) $quote->decimal_odds, 2);
            $selections[$index]['odds_source'] = $quote->bookmaker->name ?? $selection['odds_source'] ?? 'Bookmaker non identifié';
            $selections[$index]['odds_updated_at'] = $quote->snapshot_time_utc->toIso8601String();
            $selections[$index]['ev_pct'] = round((((float) $selection['model_prob'] * (float) $quote->decimal_odds) - 1.0) * 100, 2);
            $changed = true;
        }

        if (! $changed) {
            return false;
        }

        $modelPriced = collect($selections)->every(
            fn (array $selection): bool => ($selection['price_basis'] ?? 'bookmaker') === 'model_fair'
        );

        $combinedProb = 1.0;
        $combinedOdds = 1.0;
        foreach ($selections as $selection) {
            $combinedProb *= (float) $selection['model_prob'];
            $combinedOdds *= (float) $selection['odds'];
        }
        $combinedProb = round($combinedProb, 4);
        $combinedOdds = round($combinedOdds, 2);
        $expectedValue = $modelPriced ? null : round(($combinedProb * $combinedOdds) - 1.0, 4);
        $riskScore = max(1.0, min(9.9, round(10.0 * (1.0 - $combinedProb), 1)));

        $parlay->update([
            'selections_json' => $selections,
            'combined_odds' => $combinedOdds,
            'combined_prob' => $combinedProb,
            'expected_value' => $expectedValue,
            'risk_score' => $riskScore,
        ]);

        try {
            app(\App\Services\Prediction\PredictionHistoryService::class)->recordCombination($parlay->refresh());
        } catch (\Throwable $exception) {
            report($exception);
        }

        return true;
    }

    /**
     * Relevé le plus récent pour la sélection d'une sélection déjà publiée.
     */
    private function freshestQuote(FootballMatch $match, array $selection): ?OddsSnapshot
    {
        $code = match ((string) ($selection['market_group'] ?? '')) {
            '1N2' => '1N2',
            'Total buts' => 'totals',
            'BTTS' => 'btts',
            'Double chance' => 'double_chance',
            'Handicap' => 'asian_handicap',
            default => null,
        };
        if ($code === null) {
            return null;
        }

        $marketId = $this->marketId($code);
        if ($marketId === null) {
            return null;
        }

        $target = $this->quoteTarget((string) ($selection['selection'] ?? ''));
        if ($target === null) {
            return null;
        }

        return ($match->oddsSnapshots ?? collect())
            ->where('market_id', $marketId)
            ->filter(fn ($odd): bool => strtoupper((string) $odd->selection) === $target['selection']
                && ($target['line'] === null
                    || ($odd->line !== null && abs((float) $odd->line - $target['line']) < 0.01)))
            ->sortByDesc(fn ($odd): int => $odd->snapshot_time_utc?->timestamp ?? 0)
            ->first();
    }

    /**
     * Décompose la clé stockée dans un coupon en sélection bookmaker et ligne.
     *
     * @return array{selection: string, line: float|null}|null
     */
    private function quoteTarget(string $raw): ?array
    {
        $raw = strtoupper(trim($raw));
        if ($raw === '') {
            return null;
        }

        if (in_array($raw, ['HOME', 'DRAW', 'AWAY'], true)) {
            return ['selection' => $raw, 'line' => null];
        }

        $parts = explode('_', $raw);
        $last = end($parts);
        $line = is_numeric($last) ? (float) $last : null;

        if (str_starts_with($raw, 'DC_')) {
            return ['selection' => $parts[1] ?? '', 'line' => null];
        }
        if (str_starts_with($raw, 'BTTS_')) {
            return ['selection' => $parts[1] ?? '', 'line' => null];
        }
        if (str_starts_with($raw, 'AH_')) {
            return ['selection' => $parts[1] ?? '', 'line' => $line];
        }
        if ($line !== null && in_array($parts[0], ['OVER', 'UNDER'], true)) {
            return ['selection' => $parts[0], 'line' => $line];
        }

        return null;
    }

    /**
     * Retourne tout le bassin de sélections bookmaker pour une journée précise,
     * sans créer de coupons enregistrés ni élargir la recherche aux jours suivants.
     */
    public function bookmakerCandidatesForDate(Carbon $date, bool $requireValidatedInitialPick = true): Collection
    {
        // Même filtre d'éligibilité que les combinés de la page principale
        // (revue non refusée) : la Montante et le constructeur de coupon ne
        // doivent pas publier un match que l'accueil écarte.
        return $this->generateDailyParlays($date, true, true, $requireValidatedInitialPick)
            ->filter(fn (array $candidate): bool => ($candidate['price_basis'] ?? null) === 'bookmaker')
            ->values();
    }

    /**
     * Génère les combinés pour une date donnée à partir des prédictions réelles.
     * Règle de transparence stricte : aucun match fictif ou passé.
     */
    public function generateDailyParlays(
        ?Carbon $date = null,
        bool $returnCandidates = false,
        bool $sameDayOnly = false,
        bool $requireValidatedInitialPick = true
    ): Collection
    {
        $tz = 'Africa/Douala';
        $targetDate = $date ? $date->copy()->timezone($tz)->startOfDay() : Carbon::now($tz)->startOfDay();

        $startOfDayUtc = $targetDate->copy()->startOfDay()->utc();
        $endOfDayUtc   = $targetDate->copy()->endOfDay()->utc();
        $nowUtc        = Carbon::now()->utc();

        // Une date future ne doit pas prendre des matchs avant elle. Le repli
        // part donc du début de la journée cible, jamais avant.
        $earliestUtc = $startOfDayUtc->greaterThan($nowUtc) ? $startOfDayUtc : $nowUtc;

        // 1. Recherche prioritaire : matchs programmés du jour même en Africa/Douala
        $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league', 'officialPrediction.modelVersion', 'oddsSnapshots.bookmaker'])
            ->whereIn('status', ['SCHEDULED', 'TIMED'])
            ->where('match_date_utc', '>=', $nowUtc)
            ->whereBetween('match_date_utc', [$startOfDayUtc, $endOfDayUtc])
            ->whereHas('officialPrediction', function ($q) {
                $q->where('is_official', true)->where('is_abstained', false);
            })
            ->orderBy('match_date_utc', 'asc')
            ->get();

        // Si moins de 2 matchs sur la journée exacte, étendre aux 3 prochains jours futurs
        if (! $sameDayOnly && $matches->count() < 2) {
            $windowEndUtc = $targetDate->copy()->addDays(3)->endOfDay()->utc();

            $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league', 'officialPrediction.modelVersion', 'oddsSnapshots.bookmaker'])
                ->whereIn('status', ['SCHEDULED', 'TIMED'])
                ->where('match_date_utc', '>=', $earliestUtc)
                ->where('match_date_utc', '<=', $windowEndUtc)
                ->whereHas('officialPrediction', function ($q) {
                    $q->where('is_official', true)
                        ->when(
                            ! (bool) config('services.prediction.allow_limited_data', true),
                            fn ($sub) => $sub->where('is_abstained', false)
                        );
                })
                ->orderBy('match_date_utc', 'asc')
                ->take(12)
                ->get();
        }

        // Si toujours moins de 2 matchs (ex: trêve internationale ou pause), étendre aux 10 prochains jours
        if (! $sameDayOnly && $matches->count() < 2) {
            $windowEndUtc = $targetDate->copy()->addDays(10)->endOfDay()->utc();

            $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league', 'officialPrediction.modelVersion', 'oddsSnapshots.bookmaker'])
                ->whereIn('status', ['SCHEDULED', 'TIMED'])
                ->where('match_date_utc', '>=', $earliestUtc)
                ->where('match_date_utc', '<=', $windowEndUtc)
                ->whereHas('officialPrediction', function ($q) {
                    $q->where('is_official', true)
                        ->when(
                            ! (bool) config('services.prediction.allow_limited_data', true),
                            fn ($sub) => $sub->where('is_abstained', false)
                        );
                })
                ->orderBy('match_date_utc', 'asc')
                ->take(16)
                ->get();
        }

        // 2. Extraire les sélections fiables de tous les marchés (1N2, Totaux Over/Under, Double Chance, BTTS)
        // en associant systématiquement les VRAIES COTES BOOKMAKERS de The Odds API aux probabilités du modèle Python.
        $candidates = [];

        foreach ($matches as $match) {
            $pred = $match->officialPrediction;
            if (! $pred || $pred->is_abstained) {
                continue;
            }
            if ($requireValidatedInitialPick && ! $this->revisionService->pythonPickEligibleForParlay($pred)) {
                continue;
            }

            $derived = $pred->derived_markets_json ?? [];

            // Les cotes sont lues PAR MARCHÉ : « HOME » existe aussi bien en
            // 1N2 qu'en handicap, et mélanger les deux produisait des prix
            // incohérents avec la probabilité affichée.
            $h2hOdds = $this->oddsFor($match, '1N2');
            $pHome = (float) ($derived['1N2']['home'] ?? $pred->prob_home);
            $pDraw = (float) ($derived['1N2']['draw'] ?? $pred->prob_draw);
            $pAway = (float) ($derived['1N2']['away'] ?? $pred->prob_away);

            $homeDisplay = $this->displayTeamName($match->homeTeam->name ?? $match->homeTeam->short_name);
            $awayDisplay = $this->displayTeamName($match->awayTeam->name ?? $match->awayTeam->short_name);
            $matchLabel = "{$homeDisplay} vs {$awayDisplay}";

            // A. Marché 1N2 : garder tous les snapshots admissibles pour que
            // le coupon puisse choisir le meilleur prix frais par sélection.
            foreach ([
                'HOME' => ['probability' => $pHome, 'label' => "Victoire {$homeDisplay}", 'minimum' => 0.35],
                'DRAW' => ['probability' => $pDraw, 'label' => 'Match nul', 'minimum' => 0.20],
                'AWAY' => ['probability' => $pAway, 'label' => "Victoire {$awayDisplay}", 'minimum' => 0.35],
            ] as $selection => $market) {
                foreach ($h2hOdds->where('selection', $selection) as $odd) {
                    $probability = (float) $market['probability'];
                    $odds = (float) $odd->decimal_odds;
                    if ($probability < $market['minimum'] || $odds <= 1.15
                        || ! $this->modelAgreesWithMarket($probability, $odds)) {
                        continue;
                    }

                    $candidates[] = [
                        'match_id' => $match->id,
                        'match_label' => $matchLabel,
                        'league' => $match->league->name ?? 'Ligue',
                        'match_date_utc' => $match->match_date_utc->toIso8601String(),
                        'selection' => $selection,
                        'selection_label' => $market['label'],
                        'market_group' => '1N2',
                        'model_prob' => round($probability, 4),
                        'model_prob_pct' => round($probability * 100, 1),
                        'model_version' => $pred->modelVersion->version_name ?? 'M3_MARKET_SPECIALISTS_v6',
                        'odds' => round($odds, 2),
                        'odds_source' => $odd->bookmaker->name ?? 'Bookmaker non identifié',
                        'odds_updated_at' => $odd->snapshot_time_utc?->toIso8601String(),
                        'fair_odds' => round(1.0 / max(0.01, $probability), 2),
                        'ev_pct' => round((($probability * $odds) - 1.0) * 100, 2),
                        'price_basis' => 'bookmaker',
                    ];
                }
            }

            // B. Marché Totaux de Buts (Over / Under avec vraies cotes bookmakers The Odds API)
            $totalsOdds = $this->oddsFor($match, 'totals')
                ->filter(fn ($odd) => in_array($odd->selection, ['OVER', 'UNDER'], true) && $odd->line !== null);
            foreach ($totalsOdds as $tOdd) {
                $line = (float) $tOdd->line;
                if ($line <= 0.0) continue;
                $key = ($tOdd->selection === 'OVER' ? 'over_' : 'under_') . str_replace('.', '_', (string) $line);
                $p = $derived['totals'][$key] ?? null;
                if (! is_numeric($p) && floor($line) == $line) {
                    $direction = strtolower($tOdd->selection) === 'over' ? 'over' : 'under';
                    $p = $derived['asian_totals'][(string) (int) $line][$direction]['win'] ?? null;
                }
                if (! is_numeric($p) || (float) $p <= 0.0 || (float) $p >= 1.0) {
                    continue;
                }
                // Quart de ligne (3,75 par exemple) : remboursement partiel
                // possible, donc jamais réglable par un score final. Écarté,
                // sinon le coupon reste en attente pour toujours.
                if (fmod(abs((float) $line) * 2, 1.0) !== 0.0) {
                    continue;
                }

                $p = (float) $p;
                if ($p >= 0.40 && (float)$tOdd->decimal_odds > 1.15
                    && $this->modelAgreesWithMarket($p, (float) $tOdd->decimal_odds)) {
                    $o = (float) $tOdd->decimal_odds;
                    $prefix = $tOdd->selection === 'OVER' ? '+' : '-';
                    $candidates[] = [
                        'match_id'        => $match->id,
                        'match_label'     => $matchLabel,
                        'league'          => $match->league->name ?? 'Ligue',
                        'match_date_utc'  => $match->match_date_utc->toIso8601String(),
                        'selection'       => $tOdd->selection . '_' . $line,
                        'selection_label' => "{$prefix}{$line} Buts",
                        'market_group'    => 'Total buts',
                        'model_prob'      => round($p, 4),
                        'model_prob_pct'  => round($p * 100, 1),
                        'model_version'   => $pred->modelVersion->version_name ?? 'M3_MARKET_SPECIALISTS_v6',
                        'odds'            => round($o, 2),
                        'odds_source'     => $tOdd->bookmaker->name ?? 'Bookmaker non identifié',
                        'odds_updated_at' => $tOdd->snapshot_time_utc?->toIso8601String(),
                        'fair_odds'       => round(1.0 / max(0.01, $p), 2),
                        'ev_pct'          => round((($p * $o) - 1.0) * 100, 2),
                        'price_basis'     => 'bookmaker',
                    ];
                }
            }

            // B2. Handicap asiatique (cotes bookmakers réelles)
            foreach ($this->oddsFor($match, 'asian_handicap') as $hOdd) {
                if (! in_array($hOdd->selection, ['HOME', 'AWAY'], true) || $hOdd->line === null) {
                    continue;
                }
                $rawLine = (float) $hOdd->line;
                $homeLine = $hOdd->selection === 'HOME' ? $rawLine : -$rawLine;
                $entry = $derived['asian_handicap'][$this->handicapKey($homeLine)] ?? null;
                if (! $entry) {
                    continue;
                }
                $side = $hOdd->selection === 'HOME' ? 'home' : 'away';
                // Quart de ligne : la cote unique ne peut pas représenter une
                // demi-victoire. Le produit des probabilités serait faux, donc
                // la sélection est écartée du combiné.
                $halfMass = (float) ($entry[$side]['half_win'] ?? 0) + (float) ($entry[$side]['half_loss'] ?? 0);
                if ($halfMass > 0.0) {
                    continue;
                }
                $p = (float) ($entry[$side]['win'] ?? 0) + 0.5 * (float) ($entry[$side]['half_win'] ?? 0);
                $o = (float) $hOdd->decimal_odds;
                // On ne retient que les handicaps lisibles : ni quasi-certitude,
                // ni scénario improbable déguisé en cote attractive.
                if ($p < 0.45 || $p > 0.80 || $o < 1.25 || $o > 3.20
                    || ! $this->modelAgreesWithMarket($p, $o)) {
                    continue;
                }
                $teamLabel = $hOdd->selection === 'HOME' ? $homeDisplay : $awayDisplay;
                $lineLabel = ($rawLine > 0 ? '+' : '') . rtrim(rtrim(number_format($rawLine, 2, ',', ''), '0'), ',');
                $candidates[] = [
                    'match_id'        => $match->id,
                    'match_label'     => $matchLabel,
                    'league'          => $match->league->name ?? 'Ligue',
                    'match_date_utc'  => $match->match_date_utc->toIso8601String(),
                    'selection'       => 'AH_' . $hOdd->selection . '_' . $rawLine,
                    'selection_label' => "{$teamLabel} handicap {$lineLabel}",
                    'market_group'    => 'Handicap',
                    'model_prob'      => round($p, 4),
                    'model_prob_pct'  => round($p * 100, 1),
                    'model_version'   => $pred->modelVersion->version_name ?? 'M3_MARKET_SPECIALISTS_v6',
                    'odds'            => round($o, 2),
                    'odds_source'     => $hOdd->bookmaker->name ?? 'Bookmaker non identifié',
                    'odds_updated_at' => $hOdd->snapshot_time_utc?->toIso8601String(),
                    'fair_odds'       => round(1.0 / max(0.01, $p), 2),
                    'ev_pct'          => round((($p * $o) - 1.0) * 100, 2),
                    'price_basis'     => 'bookmaker',
                ];
            }

            // C. Double chance : exige une cote directement publiée pour 1X/X2/12.
            // L'estimation issue des cotes 1N2 n'est pas un prix bookmaker réel.
            $doubleChanceProbabilities = [
                '1X' => (float) ($derived['double_chance']['1X'] ?? ($pHome + $pDraw)),
                'X2' => (float) ($derived['double_chance']['X2'] ?? ($pDraw + $pAway)),
                '12' => (float) ($derived['double_chance']['12'] ?? ($pHome + $pAway)),
            ];
            $doubleChanceLabels = [
                '1X' => "{$homeDisplay} ou Nul (1X)",
                'X2' => "Nul ou {$awayDisplay} (X2)",
                '12' => 'Pas de nul (12)',
            ];
            foreach ($this->oddsFor($match, 'double_chance') as $doubleChanceOdd) {
                $selection = strtoupper((string) $doubleChanceOdd->selection);
                $probability = $doubleChanceProbabilities[$selection] ?? null;
                $odds = (float) $doubleChanceOdd->decimal_odds;
                if ($probability === null || $probability < 0.55 || $odds <= 1.15
                    || ! $this->modelAgreesWithMarket($probability, $odds)) {
                    continue;
                }

                $candidates[] = [
                    'match_id' => $match->id,
                    'match_label' => $matchLabel,
                    'league' => $match->league->name ?? 'Ligue',
                    'match_date_utc' => $match->match_date_utc->toIso8601String(),
                    'selection' => 'DC_'.$selection,
                    'selection_label' => $doubleChanceLabels[$selection],
                    'market_group' => 'Double chance',
                    'model_prob' => round($probability, 4),
                    'model_prob_pct' => round($probability * 100, 1),
                    'model_version' => $pred->modelVersion->version_name ?? 'M3_MARKET_SPECIALISTS_v6',
                    'odds' => round($odds, 2),
                    'odds_source' => $doubleChanceOdd->bookmaker->name ?? 'Bookmaker non identifié',
                    'odds_updated_at' => $doubleChanceOdd->snapshot_time_utc?->toIso8601String(),
                    'fair_odds' => round(1.0 / max(0.01, $probability), 2),
                    'ev_pct' => round((($probability * $odds) - 1.0) * 100, 2),
                    'price_basis' => 'bookmaker',
                ];
            }

            // D. Marché BTTS si cote disponible
            $bttsOdds = $this->oddsFor($match, 'btts')
                ->filter(fn ($odd) => in_array($odd->selection, ['YES', 'NO'], true));
            foreach ($bttsOdds as $bOdd) {
                $key = strtolower($bOdd->selection) === 'yes' ? 'yes' : 'no';
                $p = (float) ($derived['btts'][$key] ?? 0);
                if ($p >= 0.40 && (float)$bOdd->decimal_odds > 1.15 && $this->modelAgreesWithMarket($p, (float) $bOdd->decimal_odds)) {
                    $o = (float) $bOdd->decimal_odds;
                    $label = $key === 'yes' ? 'Les 2 équipes marquent' : 'Au moins une équipe ne marque pas';
                    $candidates[] = [
                        'match_id'        => $match->id,
                        'match_label'     => $matchLabel,
                        'league'          => $match->league->name ?? 'Ligue',
                        'match_date_utc'  => $match->match_date_utc->toIso8601String(),
                        'selection'       => 'BTTS_' . strtoupper($key),
                        'selection_label' => $label,
                        'market_group'    => 'BTTS',
                        'model_prob'      => round($p, 4),
                        'model_prob_pct'  => round($p * 100, 1),
                        'model_version'   => $pred->modelVersion->version_name ?? 'M3_MARKET_SPECIALISTS_v6',
                        'odds'            => round($o, 2),
                        'odds_source'     => $bOdd->bookmaker->name ?? 'Bookmaker non identifié',
                        'odds_updated_at' => $bOdd->snapshot_time_utc?->toIso8601String(),
                        'fair_odds'       => round(1.0 / max(0.01, $p), 2),
                        'ev_pct'          => round((($p * $o) - 1.0) * 100, 2),
                        'price_basis'     => 'bookmaker',
                    ];
                }
            }

            foreach ($this->oddsFor($match, 'team_totals') as $teamOdd) {
                $rawSelection = strtoupper((string) $teamOdd->selection);
                $side = str_contains($rawSelection, 'AWAY') ? 'away' : (str_contains($rawSelection, 'HOME') ? 'home' : null);
                $direction = str_contains($rawSelection, 'UNDER') ? 'under' : (str_contains($rawSelection, 'OVER') ? 'over' : null);
                if ($side === null || $direction === null || $teamOdd->line === null) {
                    continue;
                }
                $line = (float) $teamOdd->line;
                $key = $direction.'_'.str_replace('.', '_', (string) $line);
                $p = $derived['team_totals'][$side][$key] ?? null;
                if (! is_numeric($p)) {
                    continue;
                }
                $o = (float) $teamOdd->decimal_odds;
                if ((float) $p < 0.40 || $o <= 1.15 || ! $this->modelAgreesWithMarket((float) $p, $o)) {
                    continue;
                }
                $teamLabel = $side === 'home' ? $homeDisplay : $awayDisplay;
                $prefix = $direction === 'over' ? 'plus de ' : 'moins de ';
                $candidates[] = [
                    'match_id'        => $match->id,
                    'match_label'     => $matchLabel,
                    'league'          => $match->league->name ?? 'Ligue',
                    'match_date_utc'  => $match->match_date_utc->toIso8601String(),
                    'selection'       => strtoupper($side).'_'.$teamOdd->selection.'_'.$line,
                    'selection_label' => "{$teamLabel} {$prefix}{$line} but",
                    'market_group'    => 'Buts par équipe',
                    'model_prob'      => round((float) $p, 4),
                    'model_prob_pct'  => round((float) $p * 100, 1),
                    'model_version'   => $pred->modelVersion->version_name ?? 'M3_MARKET_SPECIALISTS_v6',
                    'odds'            => round($o, 2),
                    'odds_source'     => $teamOdd->bookmaker->name ?? 'Bookmaker non identifié',
                    'odds_updated_at' => $teamOdd->snapshot_time_utc?->toIso8601String(),
                    'fair_odds'       => round(1.0 / max(0.01, (float) $p), 2),
                    'ev_pct'          => round((((float) $p * $o) - 1.0) * 100, 2),
                    'price_basis'     => 'bookmaker',
                ];
            }

            // E. Familles étendues (corners, cartons, tirs). Une sélection
            // n'entre dans un combiné que si une cote bookmaker réelle existe
            // pour la même ligne : aucune cote n'est estimée ici.
            foreach ($this->extendedMarketCandidates($match, $pred, $homeDisplay, $awayDisplay) as $extendedCandidate) {
                $candidates[] = $extendedCandidate;
            }
        }

        $candidates = array_map(function (array $candidate): array {
            $candidate['market_family'] = $this->parlayFamily(
                (string) ($candidate['market_group'] ?? ''),
                (string) ($candidate['selection'] ?? '')
            );

            return $candidate;
        }, $candidates);

        if ($returnCandidates) {
            $calibratedFamilies = collect($candidates)
                ->pluck('market_family')
                ->filter()
                ->unique()
                ->mapWithKeys(fn (string $family): array => [
                    $family => $this->revisionService->familyCalibrated($family),
                ]);

            return collect($candidates)->map(function (array $candidate) use ($calibratedFamilies): array {
                $candidate['family_calibrated'] = (bool) ($calibratedFamilies[$candidate['market_family'] ?? ''] ?? false);

                return $candidate;
            });
        }

        if (count($candidates) < 2) {
            Log::info('ParlayService: moins de 2 candidats valides pour la date', [
                'target_date' => $targetDate->toDateString(),
                'candidates'  => count($candidates),
            ]);
        }

        $createdParlays = $this->createStandardCoupons($candidates, $targetDate);

        if ($createdParlays->isEmpty()) {
            return $this->generateModelMarketParlays($targetDate);
        }

        return $createdParlays;
    }

    /**
     * Construit les trois coupons standard à partir d'un bassin de candidats.
     * Les titres déjà publiés et les matchs déjà utilisés sont ignorés : une
     * journée peut ainsi compléter ses coupons manquants sans doublon.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<int, string>  $skipTitles
     * @param  array<int, int>  $excludedMatchIds
     */
    private function createStandardCoupons(
        array $candidates,
        Carbon $targetDate,
        array $skipTitles = [],
        array $excludedMatchIds = []
    ): Collection {
        $createdParlays = collect();

        // Helper pour garantir qu'aucune sélection ne provient du même match
        $pickDistinctMatches = function (array $pool, int $count, callable $sortFn, int $maxPerMarket = 2): array {
            $sorted = collect($pool)->sort($sortFn)->values();
            $chosen = [];
            $usedMatches = [];
            $usedGroups = [];
            foreach ($sorted as $cand) {
                if (in_array($cand['match_id'], $usedMatches, true)) {
                    continue;
                }
                $group = $cand['market_group'] ?? 'autre';
                if (($usedGroups[$group] ?? 0) >= $maxPerMarket) {
                    continue;
                }
                $chosen[] = $cand;
                $usedMatches[] = $cand['match_id'];
                $usedGroups[$group] = ($usedGroups[$group] ?? 0) + 1;
                if (count($chosen) >= $count) {
                    break;
                }
            }
            return $chosen;
        };

        // Un même match ne doit pas apparaître dans deux coupons du même jour :
        // deux coupons qui portent le même prono doublent l'exposition.
        $usedMatchIds = array_values(array_map('intval', $excludedMatchIds));
        $withoutUsedMatches = function (array $pool) use (&$usedMatchIds): array {
            return array_values(array_filter(
                $pool,
                fn (array $candidate): bool => ! in_array((int) ($candidate['match_id'] ?? 0), $usedMatchIds, true)
            ));
        };
        $rememberMatches = function (array $selections) use (&$usedMatchIds): void {
            foreach ($selections as $selection) {
                $usedMatchIds[] = (int) ($selection['match_id'] ?? 0);
            }
        };

        // Le coupon présenté comme le plus fiable exige une calibration historique.
        // Une probabilité élevée, y compris sur le BTTS Non, ne suffit pas.
        $moderatePool = collect($candidates)
            ->where('model_prob', '>=', 0.60)
            ->filter(fn (array $candidate): bool => $this->revisionService->familyCalibrated((string) ($candidate['market_family'] ?? '')))
            ->all();
        $moderateCandidates = $pickDistinctMatches($withoutUsedMatches($moderatePool), 2, fn ($a, $b) => $b['model_prob'] <=> $a['model_prob']);

        if (count($moderateCandidates) >= 2 && ! in_array('Combiné Sécurité & Confiance (2 Sélections)', $skipTitles, true)) {
            $createdParlays->push($this->createParlayRecord(
                'Combiné Sécurité & Confiance (2 Sélections)',
                $targetDate,
                'MODERE',
                $moderateCandidates
            ));
            $rememberMatches($moderateCandidates);
        }

        // 2. COMBINÉ ÉQUILIBRÉ VALEUR (EQUILIBRE, 3 sélections avec forte espérance mathématique +EV)
        $balancedPool = collect($candidates)
            ->where('model_prob', '>=', 0.40)
            ->where('odds', '>=', 1.40)
            ->where('odds', '<=', 3.50)
            ->all();
        if (count($balancedPool) < 3) {
            // Repli borné : on ne descend pas jusqu'aux cotes quasi certaines
            // ni aux sélections improbables pour remplir le coupon.
            $balancedPool = collect($candidates)
                ->where('model_prob', '>=', 0.28)
                ->where('odds', '>=', 1.25)
                ->all();
        }
        $balancedCandidates = $pickDistinctMatches($withoutUsedMatches($balancedPool), 3, fn ($a, $b) => ($b['ev_pct'] * 0.6 + $b['model_prob_pct'] * 0.4) <=> ($a['ev_pct'] * 0.6 + $a['model_prob_pct'] * 0.4));

        if (count($balancedCandidates) >= 3 && ! in_array('Combiné Équilibré Valeur (3 Sélections)', $skipTitles, true)) {
            $createdParlays->push($this->createParlayRecord(
                'Combiné Équilibré Valeur (3 Sélections)',
                $targetDate,
                'EQUILIBRE',
                $balancedCandidates
            ));
            $rememberMatches($balancedCandidates);
        }

        // 3. COMBINÉ AUDACIEUX RENDEMENT (AUDACIEUX, 3 sélections à cote dynamique)
        // Une sélection audacieuse reste un scénario plausible : probabilité
        // encadrée et écart modèle/marché borné pour écarter les cotes
        // incohérentes (données mal appariées) ou les quasi-impossibles.
        $audaciousPool = collect($candidates)
            ->where('model_prob', '>=', 0.28)
            ->where('model_prob', '<=', 0.55)
            ->where('odds', '>=', 1.70)
            ->where('odds', '<=', 4.50)
            ->where('ev_pct', '>=', -10)
            ->where('ev_pct', '<=', 35)
            ->all();
        if (count($audaciousPool) < 3) {
            $audaciousPool = collect($candidates)
                ->where('model_prob', '>=', 0.25)
                ->where('model_prob', '<=', 0.55)
                ->where('odds', '>=', 1.60)
                ->where('odds', '<=', 4.50)
                ->all();
        }
        $audaciousCandidates = $pickDistinctMatches($withoutUsedMatches($audaciousPool), 3, fn ($a, $b) => ($b['odds'] * 0.4 + $b['ev_pct'] * 0.6) <=> ($a['odds'] * 0.4 + $a['ev_pct'] * 0.6));

        if (count($audaciousCandidates) >= 3 && ! in_array('Combiné Audacieux Rendement (3 Sélections)', $skipTitles, true)) {
            $createdParlays->push($this->createParlayRecord(
                'Combiné Audacieux Rendement (3 Sélections)',
                $targetDate,
                'AUDACIEUX',
                $audaciousCandidates
            ));
            $rememberMatches($audaciousCandidates);
        }

        return $createdParlays;
    }

    /**
     * Génère les marchés modélisés manquants sans dupliquer les coupons déjà enregistrés.
     */
    public function generateModelMarketParlays(Carbon $targetDate): Collection
    {
        $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league', 'officialPrediction.modelVersion'])
            ->whereIn('status', ['SCHEDULED', 'TIMED'])
            ->where('match_date_utc', '>=', Carbon::now()->utc())
            ->whereBetween('match_date_utc', [
                $targetDate->copy()->startOfDay()->utc(),
                $targetDate->copy()->addDays(3)->endOfDay()->utc(),
            ])
            ->whereHas('officialPrediction', fn ($query) => $query
                ->where('is_official', true)
                ->where('is_abstained', false))
            ->orderBy('match_date_utc')
            // Un coupon de dix sélections exige un bassin d'au moins dix
            // matchs exploitables : le limiter à douze rendait le gros
            // combiné structurellement impossible.
            ->take(40)
            ->get();

        if ($matches->count() < 2) {
            $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league', 'officialPrediction.modelVersion'])
                ->whereIn('status', ['SCHEDULED', 'TIMED'])
                ->where('match_date_utc', '>=', Carbon::now()->utc())
                ->whereBetween('match_date_utc', [
                    $targetDate->copy()->startOfDay()->utc(),
                    $targetDate->copy()->addDays(10)->endOfDay()->utc(),
                ])
                ->whereHas('officialPrediction', fn ($query) => $query
                    ->where('is_official', true)
                    ->when(
                        ! (bool) config('services.prediction.allow_limited_data', true),
                        fn ($sub) => $sub->where('is_abstained', false)
                    ))
                ->orderBy('match_date_utc')
                ->take(60)
                ->get();
        }

        $modelCandidates = $matches->flatMap(
            fn (FootballMatch $match): array => $match->officialPrediction
                ? $this->buildModelMarketCandidates($match, $match->officialPrediction)
                : []
        )->all();

        return $this->createModelMarketParlays($modelCandidates, $targetDate);
    }

    /**
     * Produit uniquement des sélections dérivées des marchés présents dans la matrice de scores.
     */
    private function buildModelMarketCandidates(FootballMatch $match, Prediction $prediction): array
    {
        $isAiEstimate = $prediction->prediction_origin === 'AI_ESTIMATE';
        $allowLimited = (bool) config('services.prediction.allow_limited_data', true);
        $allowedTiers = $allowLimited ? ['low', 'medium', 'high'] : ['medium', 'high'];
        $minQuality   = $allowLimited ? 30 : 70;

        if ($prediction->is_abstained
            || ($isAiEstimate && ! (bool) config('services.hybrid_prediction.allow_ai_in_parlays', true))
            || (! $isAiEstimate && ! in_array($prediction->confidence_tier, $allowedTiers, true))
            || (! $isAiEstimate && (float) $prediction->quality_score < $minQuality)
            || ($isAiEstimate && ! $prediction->published_market)
            || (float) $prediction->home_lambda <= 0
            || (float) $prediction->away_lambda <= 0
            || (float) $prediction->truncated_residual_mass > 0.01) {
            return [];
        }

        $pythonEligible = $this->revisionService->pythonPickEligibleForParlay($prediction);
        $reviewAlternative = $this->revisionService->alternativeForParlay($prediction);
        if (! $pythonEligible && $reviewAlternative === null) {
            return [];
        }

        $warnings = $prediction->warnings_json ?? [];
        if (collect($warnings)->contains(fn ($warning): bool => str_starts_with((string) $warning, 'model_not_trained')
            || str_starts_with((string) $warning, 'untrained_poisson_fallback')
            || str_starts_with((string) $warning, 'unknown_or_promoted_team:')
            || $warning === 'expected_goals_clamped')) {
            return [];
        }

        $limitedTeamHistory = collect($warnings)->contains(
            fn ($warning): bool => str_starts_with((string) $warning, 'low_sample_team:')
                || $warning === 'market_backed_prediction_with_limited_team_history'
        );
        $markets = $prediction->derived_markets_json ?? [];
        $home = $this->displayTeamName($match->homeTeam->name ?? $match->homeTeam->short_name);
        $away = $this->displayTeamName($match->awayTeam->name ?? $match->awayTeam->short_name);
        $options = [];

        $add = function (string $key, string $label, string $market, $probability) use (
            &$options,
            $match,
            $home,
            $away,
            $prediction,
            $limitedTeamHistory,
            $isAiEstimate
        ): void {
            if (! is_numeric($probability)) {
                return;
            }

            if (\App\Services\Prediction\MarketNormalizationService::isRetiredMarket($market)) {
                return;
            }

            $probability = (float) $probability;
            if ($probability <= 0.0 || $probability >= 1.0) {
                return;
            }

            $fairOdds = round(1.0 / $probability, 2);
            $options[] = [
                'match_id' => $match->id,
                'match_label' => "{$home} vs {$away}",
                'league' => $match->league->name ?? 'Ligue',
                'match_date_utc' => $match->match_date_utc->toIso8601String(),
                'selection' => 'MODEL_'.$key,
                'selection_label' => $label,
                'market_group' => $market,
                'model_prob' => round($probability, 4),
                'model_prob_pct' => round($probability * 100, 1),
                'model_version' => $prediction->modelVersion->version_name ?? 'M3_DIXON_COLES',
                'odds' => $fairOdds,
                'odds_source' => 'Cote juste modèle — indicative',
                'odds_updated_at' => $prediction->freeze_time_utc?->toIso8601String(),
                'fair_odds' => $fairOdds,
                'ev_pct' => null,
                'price_basis' => 'model_fair',
                'confidence_tier' => $prediction->confidence_tier,
                'source' => $prediction->prediction_origin,
                'is_ai_estimate' => $isAiEstimate,
                'limited_team_history' => $limitedTeamHistory,
            ];
        };

        if (! $pythonEligible && is_array($reviewAlternative)) {
            $probability = ($reviewAlternative['origin'] ?? '') === 'AI_ESTIMATE'
                ? ($reviewAlternative['ai_probability'] ?? null)
                : ($reviewAlternative['probability'] ?? null);
            $add(
                (string) ($reviewAlternative['selection'] ?? 'alternative'),
                (string) ($reviewAlternative['label'] ?? 'Alternative du modèle'),
                (string) ($reviewAlternative['market'] ?? 'alternative'),
                $probability
            );
            if ($options !== []) {
                $options[0]['source'] = ($reviewAlternative['origin'] ?? '') === 'AI_ESTIMATE' ? 'AI_ESTIMATE' : 'PYTHON_ESTIMATE';
                $options[0]['is_ai_estimate'] = ($reviewAlternative['origin'] ?? '') === 'AI_ESTIMATE';
                $options[0]['review_status'] = PredictionRevisionService::STATUS_WITH_ALTERNATIVE;
            }

            return $options;
        }

        // Les coupons intègrent la sélection Python officielle si elle existe et ne
        // relève pas d'un marché secondaire (cartons, corners), tout en laissant les
        // autres marchés multimarchés participer au combiné.
        if ($pythonEligible && $prediction->published_market && $prediction->published_selection) {
            if (! \App\Services\Prediction\MarketNormalizationService::isLowPriorityMarket($prediction->published_market, $prediction->published_family ?? null)
                && ! \App\Services\Prediction\MarketNormalizationService::isRetiredMarket($prediction->published_market, $prediction->published_family ?? null)) {
                $published = collect($this->revisionService->candidatesFromResult([
                    'markets' => $markets,
                    'top_scores' => $prediction->top_scores_json ?? [],
                ]))->first(fn (array $candidate): bool => $candidate['market'] === $prediction->published_market
                    && $candidate['selection'] === $prediction->published_selection);
                if ($published) {
                    $label = $published['label'];
                    if ($published['market'] === '1N2') {
                        $label = match ($published['selection']) {
                            'home' => "Victoire {$home}",
                            'away' => "Victoire {$away}",
                            'draw' => 'Match Nul',
                            default => $published['label'],
                        };
                    } elseif ($published['market'] === 'double_chance') {
                        $label = match ($published['selection']) {
                            '1X' => "{$home} ou Nul",
                            'X2' => "Nul ou {$away}",
                            '12' => "Pas de nul",
                            default => $published['label'],
                        };
                    }

                    $add($published['selection'], $label, $published['market'], $published['probability']);
                }
            }
        }

        foreach ([1.5, 2.5, 3.5, 4.5] as $threshold) {
            $key = str_replace('.', '_', (string) $threshold);
            $line = str_replace('.', ',', (string) $threshold);
            $add("total_over_{$key}", "Plus de {$line} buts", 'Total buts', $markets['totals']["over_{$key}"] ?? null);
            $add("total_under_{$key}", "Moins de {$line} buts", 'Total buts', $markets['totals']["under_{$key}"] ?? null);
        }

        $add('btts_yes', 'Les deux équipes marquent', 'BTTS', $markets['btts']['yes'] ?? null);
        $add('btts_no', 'Au moins une équipe ne marque pas', 'BTTS', $markets['btts']['no'] ?? null);

        foreach ([
            '1X' => "{$home} ou nul",
            'X2' => "Nul ou {$away}",
            '12' => 'Pas de match nul',
        ] as $key => $label) {
            $add('double_chance_'.$key, $label, 'Double chance', $markets['double_chance'][$key] ?? null);
        }

        foreach (($markets['exact_totals'] ?? []) as $goals => $probability) {
            $add('exact_total_'.$goals, 'Total exact '.$goals.' but'.((int) $goals === 1 ? '' : 's'), 'Total exact', $probability);
        }

        foreach (['home' => $home, 'away' => $away] as $side => $team) {
            foreach ([0.5, 1.5, 2.5, 3.5] as $threshold) {
                $key = str_replace('.', '_', (string) $threshold);
                $line = str_replace('.', ',', (string) $threshold);
                $add(
                    "{$side}_over_{$key}",
                    "{$team} marque plus de {$line} but",
                    'Buts par équipe',
                    $markets['team_totals'][$side]["over_{$key}"] ?? null
                );
                $add(
                    "{$side}_under_{$key}",
                    "{$team} marque moins de {$line} but",
                    'Buts par équipe',
                    $markets['team_totals'][$side]["under_{$key}"] ?? null
                );
            }

            $add(
                "{$side}_clean_sheet",
                "{$team} ne concède pas de but",
                'Clean sheet',
                $markets['clean_sheet'][$side] ?? null
            );
        }

        foreach ([2, 3] as $margin) {
            foreach (['home' => $home, 'away' => $away] as $side => $team) {
                $key = "{$side}_by_{$margin}_plus";
                $add(
                    $key,
                    "{$team} gagne par {$margin} buts ou plus",
                    'Marge de buts',
                    $markets['goal_margin'][$key] ?? null
                );
            }
        }

        foreach ([
            'home_win_over_2_5' => "Victoire {$home} + plus de 2,5 buts",
            'away_win_over_2_5' => "Victoire {$away} + plus de 2,5 buts",
            'home_win_btts_yes' => "Victoire {$home} + les deux équipes marquent",
            'away_win_btts_yes' => "Victoire {$away} + les deux équipes marquent",
        ] as $key => $label) {
            $add($key, $label, 'Combiné', $markets['combos'][$key] ?? null);
        }

        return $options;
    }

    /**
     * Les seuils de sélection sont renforcés quand l'historique des équipes est limité.
     */
    private function createModelMarketParlays(array $candidates, Carbon $targetDate): Collection
    {
        $byMatch = collect($candidates)->groupBy('match_id');
        $created = collect();
        $tiers = [
            [
                'title' => 'Gros combiné — 10 sélections diversifiées',
                'risk' => 'GROS_COMBINE',
                'minimum_matches' => 10,
                'minimum' => 0.55,
                'limited_minimum' => 0.62,
                'maximum' => 1.0,
                'limited_maximum' => 1.0,
                'target' => 0.72,
                'limited_target' => 0.76,
            ],
            [
                'title' => 'Scénario modèle prudent (marchés de buts)',
                'risk' => 'MODERE',
                'minimum_matches' => 2,
                'minimum' => 0.72,
                'limited_minimum' => 0.78,
                'maximum' => 1.0,
                'target' => 0.85,
            ],
            [
                'title' => 'Scénario modèle équilibré (marchés variés)',
                'risk' => 'EQUILIBRE',
                'minimum_matches' => 3,
                'minimum' => 0.50,
                'limited_minimum' => 0.60,
                'maximum' => 0.72,
                'limited_maximum' => 0.78,
                'target' => 0.60,
                'limited_target' => 0.68,
            ],
            [
                'title' => 'Scénario modèle audacieux (marchés de buts)',
                'risk' => 'AUDACIEUX',
                'minimum_matches' => 3,
                'minimum' => 0.18,
                'limited_minimum' => 0.25,
                'maximum' => 0.50,
                'limited_maximum' => 0.60,
                'target' => 0.40,
                'limited_target' => 0.48,
            ],
        ];

        foreach ($tiers as $tier) {
            $selectionLimit = $tier['risk'] === 'GROS_COMBINE' ? 10 : ($tier['risk'] === 'MODERE' ? 2 : 3);
            $selections = $this->selectModelMarketSelections($byMatch, $tier, $selectionLimit);

            if (count($selections) < $tier['minimum_matches']) {
                continue;
            }

            if (Parlay::whereDate('date_for', $targetDate->toDateString())
                ->where('title', $tier['title'])
                ->exists()) {
                continue;
            }

            $created->push($this->createParlayRecord(
                $tier['title'],
                $targetDate,
                $tier['risk'],
                $selections,
                true
            ));
        }

        return $created;
    }

    /**
     * Construit les sélections d'un palier de combiné modèle. Chaque match
     * propose plusieurs marchés proches de la cible du palier (au lieu du seul
     * plus proche) : la sélection finale peut ainsi rester diverse au lieu de
     * reproduire la même famille sur tous les matchs.
     */
    private function selectModelMarketSelections(Collection $byMatch, array $tier, int $limit): array
    {
        $pool = $byMatch->flatMap(function (Collection $matchOptions) use ($tier): array {
            $limited = (bool) ($matchOptions->first()['limited_team_history'] ?? false);
            $minimum = $limited ? $tier['limited_minimum'] : $tier['minimum'];
            $maximum = $limited ? ($tier['limited_maximum'] ?? $tier['maximum']) : $tier['maximum'];
            $target = $limited ? ($tier['limited_target'] ?? $tier['target']) : $tier['target'];

            return $matchOptions
                ->filter(fn (array $option): bool => (float) $option['model_prob'] >= $minimum
                    && (float) $option['model_prob'] < $maximum)
                ->sortBy(fn (array $option): float => abs((float) $option['model_prob'] - $target))
                ->take(6)
                ->map(fn (array $option): array => array_merge($option, ['tier_target' => $target]))
                ->values()
                ->all();
        });

        $pool = $pool
            ->sortBy(fn (array $option): float => abs((float) $option['model_prob'] - (float) $option['tier_target']))
            ->values()
            ->all();

        return $this->diversifySelections($pool, $limit);
    }

    /**
     * Réduit la corrélation d’un combiné via le sélecteur de diversité partagé
     * avec le dashboard : plafonds par famille, plafond cumulé des marchés de
     * résultat, plafond par type de sélection et trois choix par championnat.
     *
     * @param  array<int, array<string, mixed>>  $selections
     * @return array<int, array<string, mixed>>
     */
    private function diversifySelections(array $selections, int $limit): array
    {
        $candidates = [];
        foreach ($selections as $selection) {
            $group = (string) ($selection['market_group'] ?? '');
            $teams = array_filter(array_map(
                'trim',
                preg_split('/\s+vs\s+/u', (string) ($selection['match_label'] ?? '')) ?: []
            ));
            $family = $this->diversitySelector->family($group);
            $type = $this->diversitySelector->selectionType(
                $group,
                (string) ($selection['selection_label'] ?? ''),
                $teams
            );

            $candidates[] = [
                'match' => $selection['match_id'] ?? null,
                'family' => $family,
                'type' => $type,
                'league' => (string) ($selection['league'] ?? 'unknown'),
                'payload' => array_merge($selection, [
                    'market_family' => $family,
                    'selection_type' => $type,
                ]),
            ];
        }

        return $this->diversitySelector->select($candidates, $limit, ['league_cap' => 3]);
    }

    /**
     * Crée et enregistre un enregistrement Parlay avec probabilités conjointes et analyse IA.
     */
    protected function createParlayRecord(
        string $title,
        Carbon $dateFor,
        string $riskLevel,
        array $selections,
        bool $modelPriced = false
    ): Parlay {
        $leagueCounts = [];
        foreach ($selections as $sel) {
            $league = (string) ($sel['league'] ?? '');
            if ($league !== '') {
                $leagueCounts[$league] = ($leagueCounts[$league] ?? 0) + 1;
            }
        }
        $sharedLeagues = array_keys(array_filter($leagueCounts, fn (int $count): bool => $count > 1));
        $independence = $sharedLeagues === []
            ? 'Produit des probabilités sous hypothèse d’indépendance. Aucune ligue n’est répétée.'
            : 'Produit des probabilités sous hypothèse d’indépendance, pas une probabilité jointe exacte : sélections partageant une ligue ('.implode(', ', $sharedLeagues).').';

        // Calculs probabilistes stricts sous hypothèse d'indépendance conditionnelle
        $combinedProb = 1.0;
        $combinedOdds = 1.0;

        foreach ($selections as $sel) {
            $combinedProb *= (float) $sel['model_prob'];
            $combinedOdds *= (float) $sel['odds'];
        }

        $combinedProb = round($combinedProb, 4);
        $combinedOdds = round($combinedOdds, 2);
        $expectedValue = $modelPriced ? null : round(($combinedProb * $combinedOdds) - 1.0, 4);

        // Score de risque objectif basé sur la probabilité conjointe :
        // P = 0.50 -> Risque 5.0/10 | P = 0.20 -> Risque 8.0/10 | P = 0.10 -> Risque 9.0/10
        $riskScore = max(1.0, min(9.9, round(10.0 * (1.0 - $combinedProb), 1)));

        $modelVersion = $selections[0]['model_version'] ?? 'M3_DIXON_COLES';

        // Contexte de l'analyse textuelle du combiné
        $context = [
            'parlay_title'            => $title,
            'risk_level'              => $riskLevel,
            'risk_score'              => $riskScore,
            'combined_odds'           => $combinedOdds,
            'combined_prob'           => $combinedProb,
            'expected_value_ev'       => $expectedValue === null
                ? 'non calculée : aucune cote bookmaker pour ces marchés'
                : round($expectedValue * 100, 2) . '%',
            'pricing_basis'           => $modelPriced ? 'cotes justes indicatives du modèle' : 'cotes bookmaker réelles',
            'selections'              => $selections,
            'independence_assumption' => $independence,
        ];

        $aiText = $this->deterministicParlayAnalysis($context);

        $attributes = [
            'risk_level'      => $riskLevel,
            'risk_score'      => $riskScore,
            'combined_odds'   => $combinedOdds,
            'combined_prob'   => $combinedProb,
            'expected_value'  => $expectedValue,
            'selections_json' => $selections,
            'model_version'   => $modelVersion,
            'ai_analysis'     => $aiText,
            'ai_model_used'   => 'deterministic_template',
        ];

        // Un seul coupon par date et par titre : deux exécutions rapprochées
        // (planificateur et page) mettent à jour le même coupon au lieu de
        // créer un doublon. Un coupon déjà réglé n'est jamais réécrit.
        $existing = Parlay::whereDate('date_for', $dateFor->toDateString())
            ->where('title', $title)
            ->first();

        if ($existing !== null) {
            if ($existing->status !== 'PENDING') {
                return $existing;
            }

            $existing->update($attributes);
            $parlay = $existing->refresh();
        } else {
            try {
                $parlay = Parlay::create($attributes + [
                    'title'    => $title,
                    'date_for' => $dateFor->toDateString(),
                    'status'   => 'PENDING',
                ]);
            } catch (\Illuminate\Database\QueryException $exception) {
                // La contrainte unique (date_for, title) protège d'une course
                // entre deux exécutions : on relit le coupon déjà créé.
                $parlay = Parlay::whereDate('date_for', $dateFor->toDateString())
                    ->where('title', $title)
                    ->first();

                if ($parlay === null) {
                    throw $exception;
                }
            }
        }

        // Historisation immuable : le combiné publié reste identique à ce qui
        // a été montré, même si le moteur en régénère un autre plus tard.
        try {
            app(\App\Services\Prediction\PredictionHistoryService::class)->recordCombination($parlay);
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $parlay;
    }

    /**
     * Analyse textuelle déterministe du combiné, construite uniquement à
     * partir des probabilités et des cotes déjà calculées.
     */
    private function deterministicParlayAnalysis(array $context): string
    {
        $combOdds = $context['combined_odds'] ?? 2.0;
        $combProb = round(($context['combined_prob'] ?? 0.35) * 100, 1);
        $riskScore = $context['risk_score'] ?? 6.5;
        $count = count($context['selections'] ?? []);
        $modelPriced = ($context['pricing_basis'] ?? null) === 'cotes justes indicatives du modèle';
        $pricingNote = $modelPriced
            ? 'La cote cumulée est une cote juste théorique déduite des probabilités du modèle, pas une cote bookmaker ; aucune EV n’est calculée.'
            : 'Les cotes répertoriées proviennent des relevés des bookmakers indiqués.';

        return "### Analyse Statistique du Combiné ({$count} sélections)\n\n"
            . "Ce combiné présente une cote totale cumulée de **{$combOdds}** pour une probabilité produit de **{$combProb}%** (hypothèse d’indépendance, indice de risque : **{$riskScore}/10**).\n\n"
            . "**Hypothèse d’indépendance** : ce pourcentage est le produit des probabilités, pas une probabilité jointe exacte lorsque des sélections partagent une ligue ou un même week-end. " . ($context['independence_assumption'] ?? '') . "\n\n"
            . "> **Transparence éthique** : {$pricingNote} Ce combiné est un outil d'observation statistique pédagogique sans garantie de résultat.";
    }

    /**
     * Écarte les sélections où le modèle et le marché sont en contradiction
     * flagrante (ex. 76 % face à une cote de 2,44 → 41 % implicite) : un tel
     * écart signale une donnée de match mal appariée, pas une valeur exploitable.
     */
    private function modelAgreesWithMarket(float $modelProbability, float $decimalOdds): bool
    {
        if ($decimalOdds <= 1.0) {
            return false;
        }

        $implied = 1.0 / $decimalOdds;

        return abs($modelProbability - $implied) <= 0.22;
    }

    /**
     * Retourne les cotes d'un match pour un marché donné, la source la plus
     * fiable (The Odds API) et la plus récente d'abord.
     */
    private function oddsFor(FootballMatch $match, string $code): Collection
    {
        $marketId = $this->marketId($code);
        if ($marketId === null) {
            return collect();
        }

        return ($match->oddsSnapshots ?? collect())
            ->where('market_id', $marketId)
            ->sortByDesc(fn ($odd) => ($odd->source === 'the-odds-api' ? 1e10 : 0) + ($odd->snapshot_time_utc?->timestamp ?? 0))
            ->values();
    }

    private function marketId(string $code): ?int
    {
        if (! array_key_exists($code, $this->marketIdCache)) {
            $this->marketIdCache[$code] = \App\Models\Market::where('code', $code)->value('id');
        }

        return $this->marketIdCache[$code];
    }

    /**
     * Candidats issus des familles étendues calculées par le moteur Python.
     * Le prix doit provenir d'un snapshot bookmaker de la même ligne :
     * sans prix réel, la sélection est écartée du combiné.
     */
    private function extendedMarketCandidates(
        FootballMatch $match,
        Prediction $prediction,
        string $homeDisplay,
        string $awayDisplay
    ): array {
        $definitions = [
            'total_corners' => ['codes' => ['corners_total', 'total_corners'], 'group' => 'Corners', 'unit' => 'corners'],
            'total_yellow_cards' => ['codes' => ['cards_yellow_total', 'total_yellow_cards'], 'group' => 'Cartons jaunes', 'unit' => 'cartons jaunes'],
            'total_shots' => ['codes' => ['shots_total', 'total_shots'], 'group' => 'Tirs', 'unit' => 'tirs'],
            'shots_on_target' => ['codes' => ['shots_on_target_total', 'shots_on_target'], 'group' => 'Tirs cadrés', 'unit' => 'tirs cadrés'],
        ];
        $items = $prediction->derived_markets_json['market_predictions'] ?? [];
        if (! is_array($items)) {
            return [];
        }

        $candidates = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $marketId = (string) ($item['market_id'] ?? '');
            if (\App\Services\Prediction\MarketNormalizationService::isRetiredMarket($marketId, $item['family'] ?? null)) {
                continue;
            }
            if (! isset($definitions[$marketId]) || ! isset($item['line'])) {
                continue;
            }
            $line = (float) $item['line'];
            $selection = strtoupper((string) ($item['selection'] ?? ''));
            $direction = str_starts_with($selection, 'OVER') ? 'OVER' : (str_starts_with($selection, 'UNDER') ? 'UNDER' : null);
            if ($direction === null) {
                continue;
            }
            $probability = (float) ($item['probability'] ?? 0);
            $reliability = (float) ($item['reliability'] ?? 0);
            $coverage = (string) ($item['coverage'] ?? 'none');
            if ($probability < 0.40 || $reliability < 0.60 || ! in_array($coverage, ['full', 'partial'], true)) {
                continue;
            }

            $quotes = collect();
            foreach ($definitions[$marketId]['codes'] as $code) {
                $quotes = $quotes->merge($this->oddsFor($match, $code)->filter(
                    fn ($candidate) => strtoupper((string) $candidate->selection) === $direction
                        && $candidate->line !== null
                        && abs((float) $candidate->line - $line) < 0.01
                ));
            }
            $prefix = $direction === 'OVER' ? 'Plus de ' : 'Moins de ';
            foreach ($quotes->unique('id') as $quote) {
                $odd = (float) $quote->decimal_odds;
                if ($odd <= 1.15 || ! $this->modelAgreesWithMarket($probability, $odd)) {
                    continue;
                }

                $candidates[] = [
                    'match_id' => $match->id,
                    'match_label' => "{$homeDisplay} vs {$awayDisplay}",
                    'league' => $match->league->name ?? 'Ligue',
                    'match_date_utc' => $match->match_date_utc->toIso8601String(),
                    'selection' => $marketId.'_'.$direction.'_'.$line,
                    'selection_label' => $prefix.rtrim(rtrim(number_format($line, 2, ',', ''), '0'), ',').' '.$definitions[$marketId]['unit'],
                    'market_group' => $definitions[$marketId]['group'],
                    'model_prob' => round($probability, 4),
                    'model_prob_pct' => round($probability * 100, 1),
                    'model_version' => $prediction->modelVersion->version_name ?? 'M3_MARKET_SPECIALISTS_v6',
                    'odds' => round($odd, 2),
                    'odds_source' => $quote->bookmaker->name ?? 'Bookmaker non identifié',
                    'odds_updated_at' => $quote->snapshot_time_utc?->toIso8601String(),
                    'fair_odds' => round(1.0 / max(0.01, $probability), 2),
                    'ev_pct' => round((($probability * $odd) - 1.0) * 100, 2),
                    'price_basis' => 'bookmaker',
                    'market_id' => $marketId,
                    'reliability' => round($reliability, 4),
                    'coverage' => $coverage,
                ];
            }
        }

        return $candidates;
    }

    private function parlayFamily(string $group, string $selection): string
    {
        return match ($group) {
            '1N2' => '1X2',
            'Double chance' => str_contains($selection, '12') ? '12' : '1X2',
            'Total buts' => 'Over/Under',
            'Buts par équipe' => 'Buts équipe',
            'BTTS' => str_ends_with($selection, 'NO') ? 'BTTS Non' : 'BTTS Oui',
            'Handicap' => 'Ligne asiatique',
            default => $group,
        };
    }

    /**
     * Convertit une ligne de handicap côté domicile en clé du modèle
     * (`-0.5` → `m0_5`, `0` → `0_0`, `+0.5` → `0_5`).
     */
    private function handicapKey(float $line): string
    {
        $body = str_replace('.', '_', (string) abs($line));
        if (! str_contains($body, '_')) {
            $body .= '_0';
        }

        return $line < 0 ? 'm' . $body : $body;
    }

    /**
     * Nettoie et formate les noms d'équipes sans couper les mots.
     */
    public function displayTeamName(?string $name): string
    {
        if (! $name) return '';
        // Supprime les acronymes ou suffixes génériques qui polluent sans couper les mots
        $cleaned = preg_replace('/\b(FC|CF|SSC|AC|US|SV\s*07|1\.\s*FSV|1\.\s*FC)\b/i', '', $name);
        $cleaned = trim(preg_replace('/\s+/', ' ', $cleaned));
        return $cleaned ?: $name;
    }
}
