<?php

namespace App\Http\Controllers;

use App\Services\Parlay\ParlayService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class MontanteController extends Controller
{
    private const TIMEZONE = 'Africa/Douala';
    private const MIN_COMBINED_ODDS = 2.02;
    private const MAX_COMBINED_ODDS = 2.80;
    private const MIN_LEG_PROBABILITY = 0.60;
    private const MAX_CANDIDATES = 60;
    private const MAX_ODDS_AGE_HOURS = 24;

    public function index(Request $request, ParlayService $parlayService)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        $today = Carbon::now(self::TIMEZONE)->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $date = Carbon::parse($request->get('date', $today->toDateString()), self::TIMEZONE)->startOfDay();
        abort_unless($date->isSameDay($today) || $date->isSameDay($tomorrow), 404);
        $now = Carbon::now('UTC');
        $oldestAcceptedPrice = $now->copy()->subHours(self::MAX_ODDS_AGE_HOURS);

        // Le générateur standard peut conserver des coupons plus larges et des
        // cotes justes estimées. La Montante n'accepte que les jambes vérifiables.
        $legs = $parlayService->getOrGenerateDailyParlays($date)
            ->flatMap(fn ($parlay) => is_array($parlay->selections_json) ? $parlay->selections_json : [])
            ->filter(function (array $selection) use ($date, $now, $oldestAcceptedPrice): bool {
                if (($selection['price_basis'] ?? null) !== 'bookmaker'
                    || ! is_numeric($selection['match_id'] ?? null)
                    || ! is_numeric($selection['odds'] ?? null)
                    || (float) $selection['odds'] <= 1.0
                    || ! is_numeric($selection['model_prob'] ?? null)
                    || (float) $selection['model_prob'] < self::MIN_LEG_PROBABILITY
                    || (float) $selection['model_prob'] >= 1.0
                    || ! is_string($selection['match_date_utc'] ?? null)
                    || ! is_string($selection['odds_updated_at'] ?? null)
                    || trim((string) ($selection['odds_source'] ?? '')) === ''
                    || ($selection['odds_source'] ?? '') === 'Bookmaker non identifié') {
                    return false;
                }

                try {
                    $matchDate = Carbon::parse($selection['match_date_utc'], 'UTC');
                    $priceDate = Carbon::parse($selection['odds_updated_at'], 'UTC');
                } catch (\Throwable) {
                    return false;
                }

                return $matchDate->timezone(self::TIMEZONE)->toDateString() === $date->toDateString()
                    && $matchDate->greaterThan($now)
                    && $priceDate->greaterThanOrEqualTo($oldestAcceptedPrice)
                    && $priceDate->lessThanOrEqualTo($now);
            })
            ->unique(fn (array $selection) => implode(':', [
                $selection['match_id'],
                $selection['market_group'] ?? '',
                $selection['selection'] ?? '',
            ]))
            ->sortByDesc(fn (array $selection) => (float) $selection['model_prob'])
            ->take(self::MAX_CANDIDATES)
            ->values();

        $count = $legs->count();
        $sessionKey = 'montante.excluded.'.$date->toDateString();
        $excluded = $request->session()->get($sessionKey, []);
        $best = $this->findBestTicket($legs, $excluded);
        $alternativesExhausted = false;
        if ($best === null && $excluded !== []) {
            $request->session()->forget($sessionKey);
            $best = $this->findBestTicket($legs, []);
            $alternativesExhausted = true;
        }

        return view('montante.index', [
            'date' => $date,
            'today' => $today,
            'tomorrow' => $tomorrow,
            'ticket' => $best,
            'ticketSignature' => $best ? $this->ticketSignature($best['selections']) : null,
            'eligibleLegs' => $count,
            'alternativesExhausted' => $alternativesExhausted,
        ]);
    }

    public function regenerate(Request $request)
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'ticket_signature' => ['required', 'string', 'size:64'],
        ]);
        $today = Carbon::now(self::TIMEZONE)->startOfDay();
        $date = Carbon::parse($data['date'], self::TIMEZONE)->startOfDay();
        abort_unless($date->isSameDay($today) || $date->isSameDay($today->copy()->addDay()), 404);

        $sessionKey = 'montante.excluded.'.$date->toDateString();
        $excluded = $request->session()->get($sessionKey, []);
        $excluded[] = $data['ticket_signature'];
        $request->session()->put($sessionKey, array_values(array_unique(array_slice($excluded, -100))));

        return redirect()->route('montante.index', ['date' => $date->toDateString()]);
    }

    private function findBestTicket($legs, array $excluded): ?array
    {
        $best = null;
        $count = $legs->count();
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $this->consider([$legs[$i], $legs[$j]], $best, $excluded);
                for ($k = $j + 1; $k < $count; $k++) {
                    $this->consider([$legs[$i], $legs[$j], $legs[$k]], $best, $excluded);
                    for ($m = $k + 1; $m < $count; $m++) {
                        $this->consider([$legs[$i], $legs[$j], $legs[$k], $legs[$m]], $best, $excluded);
                    }
                }
            }
        }

        return $best;
    }

    private function consider(array $selections, ?array &$best, array $excluded): void
    {
        $matchIds = array_column($selections, 'match_id');
        if (count(array_unique($matchIds)) !== count($selections)) {
            return;
        }

        $odds = array_product(array_map(fn (array $selection) => (float) $selection['odds'], $selections));
        if ($odds < self::MIN_COMBINED_ODDS || $odds > self::MAX_COMBINED_ODDS) {
            return;
        }
        if (in_array($this->ticketSignature($selections), $excluded, true)) {
            return;
        }

        // Approximation sous hypothèse d'indépendance des rencontres.
        $probability = array_product(array_map(fn (array $selection) => (float) $selection['model_prob'], $selections));
        $score = [$probability, -abs($odds - 2.0)];

        if ($best === null || $score > $best['score']) {
            $best = [
                'selections' => $selections,
                'combined_odds' => round($odds, 2),
                'combined_probability' => round($probability, 4),
                'score' => $score,
            ];
        }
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
}
