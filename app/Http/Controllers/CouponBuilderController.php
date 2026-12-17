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
        $states = [0 => [0 => [[
            'odds' => 1.0,
            'log_probability' => 0.0,
            'calibrated_count' => 0,
            'market_group_counts' => [],
            'selections' => [],
        ]]]];

        foreach ($candidates->groupBy('match_id') as $matchOptions) {
            $next = $states;
            foreach ($states as $count => $buckets) {
                if ($count >= $matchCount) {
                    continue;
                }
                foreach ($buckets as $bucketStates) {
                    foreach ($bucketStates as $state) {
                        foreach ($matchOptions as $option) {
                            $combinedOdds = $state['odds'] * (float) $option['odds'];
                            if (round($combinedOdds, 2) > $upperOdds) {
                                continue;
                            }

                            $selections = [...$state['selections'], $option];
                            $marketGroupCounts = $state['market_group_counts'];
                            $marketGroup = (string) ($option['market_group'] ?? 'Autre');
                            $marketGroupCounts[$marketGroup] = ($marketGroupCounts[$marketGroup] ?? 0) + 1;
                            $newState = [
                                'odds' => $combinedOdds,
                                'log_probability' => $state['log_probability'] + log((float) $option['model_prob']),
                                'calibrated_count' => $state['calibrated_count'] + (! empty($option['family_calibrated']) ? 1 : 0),
                                'market_group_counts' => $marketGroupCounts,
                                'selections' => $selections,
                            ];
                            $newCount = $count + 1;
                            if ($newCount === $matchCount
                                && in_array($this->ticketSignature($selections), $excluded, true)) {
                                continue;
                            }
                            $newBucket = (int) round(log($combinedOdds) * self::ODDS_BIN_PRECISION);
                            $this->retainState($next, $newCount, $newBucket, $newState, $target, $matchCount, $excluded);
                        }
                    }
                }
            }
            $states = $next;
        }

        $best = null;
        foreach ($states as $count => $buckets) {
            // Le nombre saisi est le nombre exact de matchs, pas un plafond :
            // sinon l'optimisation favorise mécaniquement les tickets plus courts.
            if ($count !== $matchCount) {
                continue;
            }
            foreach ($buckets as $bucketStates) {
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
                        count($state['market_group_counts']),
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

    private function retainState(
        array &$states,
        int $count,
        int $bucket,
        array $candidate,
        float $target,
        int $matchCount,
        array $excluded
    ): void
    {
        $statesForBucket = $states[$count][$bucket] ?? [];
        $signature = $this->ticketSignature($candidate['selections']);
        if ($count === $matchCount && in_array($signature, $excluded, true)) {
            return;
        }

        foreach ($statesForBucket as $existing) {
            if ($this->ticketSignature($existing['selections']) === $signature) {
                return;
            }
        }

        $statesForBucket[] = $candidate;
        usort($statesForBucket, function (array $left, array $right) use ($target): int {
            $diversityOrder = count($right['market_group_counts']) <=> count($left['market_group_counts']);
            if ($diversityOrder !== 0) {
                return $diversityOrder;
            }

            $probabilityOrder = $right['log_probability'] <=> $left['log_probability'];
            if ($probabilityOrder !== 0) {
                return $probabilityOrder;
            }
            $calibrationOrder = $right['calibrated_count'] <=> $left['calibrated_count'];

            return $calibrationOrder !== 0
                ? $calibrationOrder
                : abs($left['odds'] - $target) <=> abs($right['odds'] - $target);
        });

        $states[$count][$bucket] = array_slice($statesForBucket, 0, self::BEAM_PER_STATE);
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
