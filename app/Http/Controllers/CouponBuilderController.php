<?php

namespace App\Http\Controllers;

use App\Services\Parlay\ParlayService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class CouponBuilderController extends Controller
{
    private const TIMEZONE = 'Africa/Douala';
    private const MAX_OVER_TARGET_RATIO = 1.05;
    private const MAX_OPTIONS_PER_MATCH = 16;
    private const BEAM_PER_STATE = 8;
    private const ODDS_BIN_PRECISION = 200;
    private const ODDS_AGE_TIERS_HOURS = [24, 48, 72];

    public function index(Request $request)
    {
        $today = Carbon::now(self::TIMEZONE)->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $query = $request->validate([
            'target_odds' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:1.30', 'max:1000'],
            'max_matches' => ['sometimes', 'required', 'integer', 'min:2', 'max:20'],
            'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ]);
        $targetOdds = (string) ($query['target_odds'] ?? '30');
        $maxMatches = (string) ($query['max_matches'] ?? '10');
        $date = $this->resolveDate($query['date'] ?? $today->toDateString(), $today, $tomorrow);
        $result = $request->session()->get($this->resultKey($date, (float) $targetOdds, (int) $maxMatches));

        return view('coupon-builder.index', [
            'today' => $today,
            'tomorrow' => $tomorrow,
            'date' => $date,
            'targetOdds' => $targetOdds,
            'maxMatches' => $maxMatches,
            'maximumOdds' => $this->maximumCouponOdds((float) $targetOdds),
            'ticket' => $result['ticket'] ?? null,
            'ticketSignature' => $result['ticket']['signature'] ?? null,
            'candidateCount' => $result['candidate_count'] ?? null,
            'candidateMatchCount' => $result['candidate_match_count'] ?? null,
            'minimumCombinedOdds' => $result['minimum_combined_odds'] ?? null,
            'alternativesExhausted' => $result['alternatives_exhausted'] ?? false,
            'generated' => is_array($result),
        ]);
    }

    public function generate(Request $request, ParlayService $parlayService)
    {
        $data = $this->validatedInput($request, false);
        $date = Carbon::parse($data['date'], self::TIMEZONE)->startOfDay();
        $key = $this->sessionKey($date, (float) $data['target_odds'], (int) $data['max_matches']);
        $request->session()->forget($key);

        return $this->buildCoupon($request, $parlayService, $data, [], false);
    }

    public function regenerate(Request $request, ParlayService $parlayService)
    {
        $data = $this->validatedInput($request, true);
        $date = Carbon::parse($data['date'], self::TIMEZONE)->startOfDay();
        $key = $this->sessionKey($date, (float) $data['target_odds'], (int) $data['max_matches']);
        $excluded = $request->session()->get($key, []);
        $signature = $data['ticket_signature'];
        $currentResult = $request->session()->get($this->resultKey($date, (float) $data['target_odds'], (int) $data['max_matches']));
        $currentSignature = $currentResult['ticket']['signature'] ?? null;
        if (! is_string($currentSignature) || ! hash_equals($currentSignature, $signature)) {
            return redirect()->route('coupon-builder.index', [
                'date' => $date->toDateString(),
                'target_odds' => $data['target_odds'],
                'max_matches' => $data['max_matches'],
            ])->withErrors(['ticket_signature' => 'Cette proposition a expiré. Génère un nouveau coupon avant de le régénérer.']);
        }

        if (! in_array($signature, $excluded, true)) {
            $excluded[] = $signature;
        }

        return $this->buildCoupon($request, $parlayService, $data, $excluded, true);
    }

    private function validatedInput(Request $request, bool $requireSignature): array
    {
        $rules = [
            'target_odds' => ['required', 'numeric', 'decimal:0,2', 'min:1.30', 'max:1000'],
            'max_matches' => ['required', 'integer', 'min:2', 'max:20'],
            'date' => ['required', 'date_format:Y-m-d'],
        ];
        if ($requireSignature) {
            $rules['ticket_signature'] = ['required', 'regex:/^[a-f0-9]{64}$/i'];
        }

        $data = $request->validate($rules);
        $today = Carbon::now(self::TIMEZONE)->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $this->resolveDate($data['date'], $today, $tomorrow);

        return $data;
    }

    private function resolveDate(string $date, Carbon $today, Carbon $tomorrow): Carbon
    {
        $resolved = Carbon::parse($date, self::TIMEZONE)->startOfDay();
        abort_unless($resolved->isSameDay($today) || $resolved->isSameDay($tomorrow), 404);

        return $resolved;
    }

    private function buildCoupon(
        Request $request,
        ParlayService $parlayService,
        array $data,
        array $excluded,
        bool $isRegeneration
    ) {
        $date = Carbon::parse($data['date'], self::TIMEZONE)->startOfDay();
        $target = (float) $data['target_odds'];
        $limit = (int) $data['max_matches'];
        $candidates = $this->eligibleCandidates($parlayService->bookmakerCandidatesForDate($date), $date, $limit);
        $ticket = $this->findBestCoupon($candidates, $target, $limit, $excluded);
        $minimumCombinedOdds = $this->minimumCombinedOdds($candidates, $limit);
        $alternativesExhausted = false;
        $key = $this->sessionKey($date, $target, $limit);

        if ($ticket === null && $isRegeneration && $excluded !== []) {
            // Ne pas présenter silencieusement un coupon déjà refusé comme
            // une nouvelle proposition lorsque le bassin est épuisé.
            $alternativesExhausted = true;
        }

        if ($ticket !== null) {
            $excluded[] = $ticket['signature'];
        }
        $request->session()->put($key, array_values(array_unique(array_slice($excluded, -100))));
        $request->session()->put($this->resultKey($date, $target, $limit), [
            'ticket' => $ticket,
            'candidate_count' => $candidates->count(),
            'candidate_match_count' => $candidates->pluck('match_id')->unique()->count(),
            'minimum_combined_odds' => $minimumCombinedOdds,
            'alternatives_exhausted' => $alternativesExhausted,
        ]);

        // Post/Redirect/Get : un rafraîchissement navigateur ne renvoie pas
        // une seconde fois la génération ni ne perd la proposition affichée.
        return redirect()->route('coupon-builder.index', [
            'date' => $date->toDateString(),
            'target_odds' => $data['target_odds'],
            'max_matches' => $data['max_matches'],
        ]);
    }

    private function eligibleCandidates(Collection $candidates, Carbon $date, int $minMatches = 1): Collection
    {
        $now = Carbon::now('UTC');

        $structurallyValid = $candidates->filter(function (array $candidate) use ($date, $now): bool {
            if (($candidate['price_basis'] ?? null) !== 'bookmaker'
                || ! is_numeric($candidate['match_id'] ?? null)
                || ! is_numeric($candidate['odds'] ?? null)
                || (float) $candidate['odds'] <= 1.0
                || ! is_numeric($candidate['model_prob'] ?? null)
                || (float) $candidate['model_prob'] <= 0.0
                || (float) $candidate['model_prob'] >= 1.0
                || ! is_string($candidate['match_date_utc'] ?? null)
                || ! is_string($candidate['odds_updated_at'] ?? null)
                || trim((string) ($candidate['odds_source'] ?? '')) === ''
                || ($candidate['odds_source'] ?? '') === 'Bookmaker non identifié') {
                return false;
            }

            try {
                $kickoff = Carbon::parse($candidate['match_date_utc'], 'UTC');
                $priceTime = Carbon::parse($candidate['odds_updated_at'], 'UTC');
            } catch (\Throwable) {
                return false;
            }

            return $kickoff->timezone(self::TIMEZONE)->toDateString() === $date->toDateString()
                && $kickoff->greaterThan($now)
                && $priceTime->lessThanOrEqualTo($now);
        })->values();

        // Privilégier les cotes les plus fraîches (24 h), puis élargir par paliers
        // jusqu'à 72 h lorsque la synchronisation bookmaker est plus espacée.
        $freshCandidates = collect();
        foreach (self::ODDS_AGE_TIERS_HOURS as $maxAgeHours) {
            $oldestPrice = $now->copy()->subHours($maxAgeHours);
            $freshCandidates = $structurallyValid->filter(function (array $candidate) use ($oldestPrice): bool {
                $priceTime = Carbon::parse($candidate['odds_updated_at'], 'UTC');

                return $priceTime->greaterThanOrEqualTo($oldestPrice);
            })->values();

            if ($freshCandidates->pluck('match_id')->unique()->count() >= $minMatches) {
                break;
            }
        }

        return $freshCandidates->groupBy(fn (array $candidate) => implode(':', [
            $candidate['match_id'],
            $candidate['market_group'] ?? '',
            $candidate['selection'] ?? '',
        ]))->map(function (Collection $quotes): array {
            // Pour une même sélection, utiliser le meilleur prix réellement
            // disponible et encore frais, puis départager par calibration et fraîcheur.
            return $quotes->sort(function (array $left, array $right): int {
                $oddsOrder = (float) $right['odds'] <=> (float) $left['odds'];
                if ($oddsOrder !== 0) {
                    return $oddsOrder;
                }

                $rightCalibrated = (int) ! empty($right['family_calibrated']);
                $leftCalibrated = (int) ! empty($left['family_calibrated']);
                $calibrationOrder = $rightCalibrated <=> $leftCalibrated;
                if ($calibrationOrder !== 0) {
                    return $calibrationOrder;
                }

                return strcmp((string) $right['odds_updated_at'], (string) $left['odds_updated_at']);
            })->first();
        })->filter()->values()->groupBy('match_id')
            ->flatMap(fn (Collection $options) => $this->limitOptionsForMatch($options))
            ->values();
    }

    private function limitOptionsForMatch(Collection $options): Collection
    {
        $chosen = $options->sortByDesc(fn (array $option) => (float) $option['model_prob'])->take(8);
        $priceBands = $options->groupBy(function (array $option): int {
            $odds = (float) $option['odds'];

            return $odds < 1.50 ? 0 : ($odds < 2.00 ? 1 : ($odds < 3.00 ? 2 : 3));
        });
        foreach ($priceBands as $band) {
            $chosen = $chosen->merge($band->sortByDesc(fn (array $option) => (float) $option['model_prob'])->take(2));
        }

        return $chosen->unique(fn (array $option) => implode(':', [
            $option['market_group'] ?? '',
            $option['selection'] ?? '',
        ]))->take(self::MAX_OPTIONS_PER_MATCH)->values();
    }

    /**
     * Faisceau dynamique sur les cotes logarithmiques : on garde les meilleures
     * probabilités pour chaque nombre de matchs et palier de cote cumulée.
     */
    private function findBestCoupon(Collection $candidates, float $target, int $matchCount, array $excluded): ?array
    {
        if ($candidates->count() < 2) {
            return null;
        }

        // Cote du ticket affichée au centième : le plafond est lui aussi
        // ramené au centième inférieur pour ne jamais dépasser les 5 % annoncés.
        $upperOdds = $this->maximumCouponOdds($target);

        // Préparer les options une fois : le calcul ne doit pas refaire de
        // conversions ni de hachages à chaque transition (dépassement des
        // 30 s de PHP-FPM les jours à beaucoup de matchs).
        $matchesOptions = [];
        $minLogOddsByMatch = [];
        $maxLogOddsByMatch = [];
        $groupBits = [];
        foreach ($candidates->groupBy('match_id')->values() as $options) {
            $prepared = [];
            foreach ($options as $option) {
                $odds = (float) ($option['odds'] ?? 0);
                $probability = (float) ($option['model_prob'] ?? 0);
                if ($odds <= 1.0 || $probability <= 0.0 || $probability >= 1.0) {
                    continue;
                }
                $marketGroup = (string) ($option['market_group'] ?? 'Autre');
                $groupBits[$marketGroup] ??= 1 << count($groupBits);
                $prepared[] = [
                    'odds' => $odds,
                    'log_odds' => log($odds),
                    'log_probability' => log($probability),
                    'calibrated' => ! empty($option['family_calibrated']) ? 1 : 0,
                    'group_bit' => $groupBits[$marketGroup],
                    'option' => $option,
                    'key' => implode(':', [
                        $option['match_id'] ?? '',
                        $option['market_group'] ?? '',
                        $option['selection'] ?? '',
                    ]),
                ];
            }
            if ($prepared !== []) {
                $matchesOptions[] = $prepared;
                $logOdds = array_column($prepared, 'log_odds');
                $minLogOddsByMatch[] = min($logOdds);
                $maxLogOddsByMatch[] = max($logOdds);
            }
        }
        $totalMatches = count($matchesOptions);
        if ($totalMatches < $matchCount) {
            return null;
        }

        // Bornes de suffisance : depuis un état, le produit des cotes restant
        // à choisir ne peut ni rester sous la cible ni dépasser le plafond.
        // Sans elles, un jour à 20 matchs dépassait les 30 s de PHP-FPM.
        $minSuffix = [];
        $maxSuffix = [];
        for ($i = $totalMatches; $i >= 0; $i--) {
            for ($r = 0; $r <= $matchCount; $r++) {
                if ($i === $totalMatches) {
                    $minSuffix[$i][$r] = $r === 0 ? 0.0 : INF;
                    $maxSuffix[$i][$r] = $r === 0 ? 0.0 : -INF;
                    continue;
                }
                $minInclude = $r > 0 && is_finite($minSuffix[$i + 1][$r - 1])
                    ? $minLogOddsByMatch[$i] + $minSuffix[$i + 1][$r - 1]
                    : INF;
                $minExclude = $minSuffix[$i + 1][$r];
                $minSuffix[$i][$r] = min($minInclude, $minExclude);
                $maxInclude = $r > 0 && is_finite($maxSuffix[$i + 1][$r - 1])
                    ? $maxLogOddsByMatch[$i] + $maxSuffix[$i + 1][$r - 1]
                    : -INF;
                $maxExclude = $maxSuffix[$i + 1][$r];
                $maxSuffix[$i][$r] = max($maxInclude, $maxExclude);
            }
        }
        $logTargetSafe = log(max(0.01, $target - 0.01));
        $logUpperSafe = log($upperOdds + 0.01);
        $canStillReach = function (float $logOdds, int $nextIndex, int $remaining) use ($minSuffix, $maxSuffix, $logTargetSafe, $logUpperSafe): bool {
            $minAdd = $minSuffix[$nextIndex][$remaining] ?? INF;
            $maxAdd = $maxSuffix[$nextIndex][$remaining] ?? -INF;
            if (! is_finite($minAdd) || ! is_finite($maxAdd)) {
                return false;
            }

            return ($logOdds + $maxAdd) >= $logTargetSafe
                && ($logOdds + $minAdd) <= $logUpperSafe;
        };

        // Chaque état garde le meilleur score par (nombre de matchs, palier de
        // cote). La clé de sélections remplace le hachage pour dédoublonner.
        $states = [0 => [0 => [[
            'odds' => 1.0,
            'log_odds' => 0.0,
            'log_probability' => 0.0,
            'calibrated_count' => 0,
            'diversity' => 0,
            'group_mask' => 0,
            'selections' => [],
            'key' => '',
        ]]]];

        foreach ($matchesOptions as $index => $matchOptions) {
            $remainingAfter = $totalMatches - $index - 1;
            $next = [];
            foreach ($states as $count => $buckets) {
                // Un état qui ne peut plus atteindre le nombre exact de matchs
                // est abandonné : cela réduit fortement les jours chargés.
                if ($count + $remainingAfter + 1 < $matchCount) {
                    continue;
                }
                foreach ($buckets as $bucket => $bucketStates) {
                    foreach ($bucketStates as $state) {
                        $neededIfSkipped = $matchCount - $count;
                        if ($count + $remainingAfter >= $matchCount
                            && $canStillReach($state['log_odds'], $index + 1, $neededIfSkipped)) {
                            $next[$count][$bucket][] = $state;
                        }
                        if ($count >= $matchCount) {
                            continue;
                        }
                        $newCount = $count + 1;
                        $neededAfterPick = $matchCount - $newCount;
                        if ($newCount + $remainingAfter < $matchCount) {
                            continue;
                        }
                        foreach ($matchOptions as $option) {
                            $combinedOdds = $state['odds'] * $option['odds'];
                            if (round($combinedOdds, 2) > $upperOdds) {
                                continue;
                            }

                            // Masque de groupes de marchés (entier) au lieu de
                            // recopier un tableau à chaque transition.
                            $isNewGroup = ($state['group_mask'] & $option['group_bit']) === 0;
                            $logOdds = $state['log_odds'] + $option['log_odds'];
                            if (! $canStillReach($logOdds, $index + 1, $neededAfterPick)) {
                                continue;
                            }
                            $newState = [
                                'odds' => $combinedOdds,
                                'log_odds' => $logOdds,
                                'log_probability' => $state['log_probability'] + $option['log_probability'],
                                'calibrated_count' => $state['calibrated_count'] + $option['calibrated'],
                                'diversity' => $state['diversity'] + ($isNewGroup ? 1 : 0),
                                'group_mask' => $state['group_mask'] | $option['group_bit'],
                                'selections' => [...$state['selections'], $option['option']],
                                'key' => $state['key'] === '' ? $option['key'] : $state['key'].'|'.$option['key'],
                            ];
                            $newBucket = (int) round($logOdds * self::ODDS_BIN_PRECISION);
                            $this->retainState($next, $newCount, $newBucket, $newState, $target);
                        }
                    }
                }
            }
            $states = $next;
        }

        $best = null;
        foreach (($states[$matchCount] ?? []) as $bucketStates) {
            foreach ($bucketStates as $state) {
                $displayOdds = round($state['odds'], 2);
                if ($displayOdds < $target || $displayOdds > $upperOdds) {
                    continue;
                }
                $signature = $this->ticketSignature($state['selections']);
                if (in_array($signature, $excluded, true)) {
                    continue;
                }

                $score = [
                    $state['diversity'],
                    $state['log_probability'],
                    $state['calibrated_count'],
                    -abs($state['odds'] - $target),
                ];
                if ($best === null || $score > $best['score']) {
                    $best = [
                        'selections' => $state['selections'],
                        'combined_odds' => $displayOdds,
                        'combined_probability' => exp($state['log_probability']),
                        'calibrated_count' => $state['calibrated_count'],
                        'score' => $score,
                        'signature' => $signature,
                    ];
                }
            }
        }

        return $best;
    }

    private function maximumCouponOdds(float $target): float
    {
        $targetCents = (int) round($target * 100);

        return intdiv($targetCents * (int) round(self::MAX_OVER_TARGET_RATIO * 100), 100) / 100;
    }

    /** Cote la plus basse possible avec le nombre exact de matchs demandé. */
    private function minimumCombinedOdds(Collection $candidates, int $matchCount): ?float
    {
        $lowestOddsByMatch = $candidates->groupBy('match_id')
            ->map(fn (Collection $options): float => (float) $options->min(fn (array $option) => (float) $option['odds']))
            ->sort()
            ->take($matchCount)
            ->values();

        if ($lowestOddsByMatch->count() < $matchCount) {
            return null;
        }

        return round($lowestOddsByMatch->reduce(fn (float $product, float $odds): float => $product * $odds, 1.0), 2);
    }

    private function retainState(array &$states, int $count, int $bucket, array $candidate, float $target): void
    {
        $statesForBucket = $states[$count][$bucket] ?? [];
        foreach ($statesForBucket as $existing) {
            if ($existing['key'] === $candidate['key']) {
                return;
            }
        }

        // Insertion triée dans un faisceau de 8 éléments : pas de usort complet
        // ni de nouveau hachage à chaque transition.
        $statesForBucket[] = $candidate;
        for ($i = count($statesForBucket) - 1; $i > 0; $i--) {
            if (! $this->stateIsBetter($statesForBucket[$i], $statesForBucket[$i - 1], $target)) {
                break;
            }
            [$statesForBucket[$i - 1], $statesForBucket[$i]] = [$statesForBucket[$i], $statesForBucket[$i - 1]];
        }
        if (count($statesForBucket) > self::BEAM_PER_STATE) {
            array_pop($statesForBucket);
        }

        $states[$count][$bucket] = $statesForBucket;
    }

    /** Même ordre de préférence que l'ancien tri : diversité, probabilité, calibration, proximité de la cible. */
    private function stateIsBetter(array $left, array $right, float $target): bool
    {
        if ($left['diversity'] !== $right['diversity']) {
            return $left['diversity'] > $right['diversity'];
        }
        if ($left['log_probability'] !== $right['log_probability']) {
            return $left['log_probability'] > $right['log_probability'];
        }
        if ($left['calibrated_count'] !== $right['calibrated_count']) {
            return $left['calibrated_count'] > $right['calibrated_count'];
        }

        return abs($left['odds'] - $target) < abs($right['odds'] - $target);
    }

    private function ticketSignature(array $selections): string
    {
        $legs = array_map(fn (array $selection) => implode(':', [
            $selection['match_id'] ?? '',
            $selection['market_group'] ?? '',
            $selection['selection'] ?? '',
        ]), $selections);
        sort($legs);

        return hash('sha256', implode('|', $legs));
    }

    private function sessionKey(Carbon $date, float $target, int $maxMatches): string
    {
        return 'coupon-builder.excluded.'.hash('sha256', implode('|', [
            $date->toDateString(),
            number_format($target, 2, '.', ''),
            $maxMatches,
        ]));
    }

    private function resultKey(Carbon $date, float $target, int $maxMatches): string
    {
        return 'coupon-builder.result.'.hash('sha256', implode('|', [
            $date->toDateString(),
            number_format($target, 2, '.', ''),
            $maxMatches,
        ]));
    }
}
