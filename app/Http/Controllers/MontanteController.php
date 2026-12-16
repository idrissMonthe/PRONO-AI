<?php

namespace App\Http\Controllers;

use App\Services\Montante\MontanteTicketService;
use App\Services\Parlay\ParlayService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class MontanteController extends Controller
{
    private const TIMEZONE = 'Africa/Douala';

    // 24 jambes suffisent : au-delà, le nombre de combinaisons explose sans
    // améliorer la proposition (les jambes sont triées par probabilité).
    private const MAX_CANDIDATES = 24;

    /**
     * Paliers successifs. Le premier qui trouve une combinaison gagne : une
     * proposition stricte reste prioritaire, et le repli n'est utilisé que
     * lorsque la journée ne contient aucune combinaison conforme. Chaque
     * palier est affiché avec ses seuils réels, jamais présenté comme strict.
     */
    private const TIERS = [
        'strict' => [
            'name' => 'critères stricts',
            'min_prob' => 0.60,
            'min_odds' => 2.02,
            'max_odds' => 2.80,
            'max_age_hours' => 24,
        ],
        'elargi' => [
            'name' => 'critères élargis',
            'min_prob' => 0.50,
            'min_odds' => 1.80,
            'max_odds' => 3.60,
            'max_age_hours' => 48,
        ],
        'repli' => [
            'name' => 'critères de repli',
            'min_prob' => 0.40,
            'min_odds' => 1.50,
            'max_odds' => 5.00,
            'max_age_hours' => 96,
        ],
    ];

    public function index(
        Request $request,
        ParlayService $parlayService,
        MontanteTicketService $ticketService
    ) {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        $today = Carbon::now(self::TIMEZONE)->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $date = Carbon::parse($request->get('date', $today->toDateString()), self::TIMEZONE)->startOfDay();
        abort_unless($date->isSameDay($today) || $date->isSameDay($tomorrow), 404);
        $now = Carbon::now('UTC');

        // Le bassin complet des cotes bookmaker de la journée, et non les seules
        // sélections déjà retenues dans les coupons : un coupon n'offre que
        // quelques jambes, trop peu pour trouver une combinaison chaque jour.
        $candidates = $parlayService->bookmakerCandidatesForDate($date);

        // Calcul paresseux : un palier n'est préparé que si le précédent n'a
        // rien donné. Inutile de filtrer les trois paliers quand le strict
        // trouve un coupon.
        $legsByTier = [];
        $legsFor = function (string $key) use (&$legsByTier, $candidates, $date, $now): Collection {
            return $legsByTier[$key] ??= $this->eligibleLegs($candidates, $date, $now, self::TIERS[$key]);
        };

        $sessionKey = 'montante.excluded.'.$date->toDateString();
        $excluded = $request->session()->get($sessionKey, []);

        $best = null;
        $tierUsed = null;
        $alternativesExhausted = false;
        foreach (self::TIERS as $key => $tier) {
            $best = $this->findBestTicket($legsFor($key), $excluded, $tier);
            if ($best !== null) {
                $tierUsed = $key;
                break;
            }
        }

        if ($best === null && $excluded !== []) {
            $request->session()->forget($sessionKey);
            foreach (self::TIERS as $key => $tier) {
                $best = $this->findBestTicket($legsFor($key), [], $tier);
                if ($best !== null) {
                    $tierUsed = $key;
                    break;
                }
            }
            $alternativesExhausted = true;
        }

        // Chaque proposition part avec son palier : sans cet enregistrement,
        // aucun taux de réussite par palier ne serait mesurable plus tard.
        $signature = $best ? $this->ticketSignature($best['selections']) : null;
        if ($best !== null && $tierUsed !== null && $signature !== null) {
            $ticketService->record($date, $best, $tierUsed, $signature);
        }

        return view('montante.index', [
            'date' => $date,
            'today' => $today,
            'tomorrow' => $tomorrow,
            'ticket' => $best,
            'ticketSignature' => $signature,
            'eligibleLegs' => collect($legsByTier)->map->count()->max() ?? 0,
            'tier' => $tierUsed !== null ? self::TIERS[$tierUsed] : null,
            'tierIsStrict' => $tierUsed === 'strict',
            'alternativesExhausted' => $alternativesExhausted,
            // Mesure réelle des coupons déjà réglés, pour lire le résultat
            // de chaque palier sans passer par la commande.
            'performance' => $ticketService->performanceByTier(),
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

    /**
     * Jambes vérifiables d'un palier : cote bookmaker réelle et fraîche, match
     * du jour encore à jouer, probabilité modèle au-dessus du seuil du palier.
     *
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @return Collection<int, array<string, mixed>>
     */
    private function eligibleLegs(Collection $candidates, Carbon $date, Carbon $now, array $tier): Collection
    {
        $oldestAcceptedPrice = $now->copy()->subHours($tier['max_age_hours']);

        return $candidates
            ->filter(function (array $selection) use ($date, $now, $oldestAcceptedPrice, $tier): bool {
                if (($selection['price_basis'] ?? null) !== 'bookmaker'
                    || ! is_numeric($selection['match_id'] ?? null)
                    || ! is_numeric($selection['odds'] ?? null)
                    || (float) $selection['odds'] <= 1.0
                    || ! is_numeric($selection['model_prob'] ?? null)
                    || (float) $selection['model_prob'] < $tier['min_prob']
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
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $legs
     * @return array<string, mixed>|null
     */
    private function findBestTicket(Collection $legs, array $excluded, array $tier): ?array
    {
        // Tri par cote croissante : dès qu'un produit dépasse la cote maximale,
        // toutes les combinaisons suivantes le dépassent aussi. Les boucles
        // s'arrêtent donc au lieu de parcourir des dizaines de milliers de
        // combinaisons impossibles.
        $sorted = $legs
            ->sortBy(fn (array $selection): float => (float) $selection['odds'])
            ->values()
            ->all();
        $best = null;
        $count = count($sorted);
        $max = (float) $tier['max_odds'];

        for ($i = 0; $i < $count; $i++) {
            $oi = (float) $sorted[$i]['odds'];
            if ($oi > $max) {
                break;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                $oij = $oi * (float) $sorted[$j]['odds'];
                if ($oij > $max) {
                    break;
                }
                $this->consider([$sorted[$i], $sorted[$j]], $best, $excluded, $tier);
                for ($k = $j + 1; $k < $count; $k++) {
                    $oijk = $oij * (float) $sorted[$k]['odds'];
                    if ($oijk > $max) {
                        break;
                    }
                    $this->consider([$sorted[$i], $sorted[$j], $sorted[$k]], $best, $excluded, $tier);
                    for ($m = $k + 1; $m < $count; $m++) {
                        $oijkm = $oijk * (float) $sorted[$m]['odds'];
                        if ($oijkm > $max) {
                            break;
                        }
                        $this->consider([$sorted[$i], $sorted[$j], $sorted[$k], $sorted[$m]], $best, $excluded, $tier);
                    }
                }
            }
        }

        return $best;
    }

    private function consider(array $selections, ?array &$best, array $excluded, array $tier): void
    {
        $matchIds = array_column($selections, 'match_id');
        if (count(array_unique($matchIds)) !== count($selections)) {
            return;
        }

        $odds = array_product(array_map(fn (array $selection) => (float) $selection['odds'], $selections));
        if ($odds < $tier['min_odds'] || $odds > $tier['max_odds']) {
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
