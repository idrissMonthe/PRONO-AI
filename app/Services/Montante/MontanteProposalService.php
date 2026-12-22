<?php

namespace App\Services\Montante;

use App\Models\FootballMatch;
use App\Models\Prediction;
use App\Services\Parlay\ParlayService;
use App\Services\Prediction\MarketCalibrationService;
use App\Services\Prediction\PredictionRevisionService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Cherche le coupon Montante d'une journée.
 *
 * Règle de fiabilité : une jambe doit être la sélection publiée du match
 * (pronostic officiel affiché sur l'accueil), validée par la revue avec une
 * confiance haute, porter sur un marché suffisamment calibré par des
 * pronostics réglés et disposer d'une cote bookmaker réelle et fraîche.
 * Aucun repli sur les autres marchés cotés n'est autorisé : sans deux jambes
 * conformes, aucun coupon n'est proposé.
 */
class MontanteProposalService
{
    // 24 jambes suffisent : au-delà, le nombre de combinaisons explose sans
    // améliorer la proposition (les jambes sont triées par probabilité).
    private const MAX_CANDIDATES = 24;

    /** Plancher absolu de la cote totale, quel que soit le palier. */
    public const MIN_COMBINED_ODDS = 2.0;

    /**
     * Paliers successifs. Le premier qui trouve une combinaison gagne : une
     * proposition stricte reste prioritaire, et le repli n'est utilisé que
     * lorsque la journée ne contient aucune combinaison conforme. Chaque
     * palier est affiché avec ses seuils réels, jamais présenté comme strict.
     */
    public const TIERS = [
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
            'min_odds' => 2.00,
            'max_odds' => 3.60,
            'max_age_hours' => 48,
        ],
        'repli' => [
            'name' => 'critères de repli',
            'min_prob' => 0.40,
            'min_odds' => 2.00,
            'max_odds' => 5.00,
            'max_age_hours' => 96,
        ],
    ];

    public function __construct(
        private ParlayService $parlays,
        private MontanteTicketService $tickets,
        private MarketCalibrationService $marketCalibration
    ) {}

    /**
     * @param  array<int, string>  $excluded  signatures déjà proposées à refuser
     * @return array{ticket: array<string, mixed>|null, tier_key: string|null, eligible_legs: int, alternatives_exhausted: bool}
     */
    public function propose(Carbon $date, array $excluded = []): array
    {
        $now = Carbon::now('UTC');

        // Même bassin que les combinés de la page principale : seules les
        // prédictions validées (revue non refusée) entrent dans un coupon.
        $raw = $this->parlays->bookmakerCandidatesForDate($date);
        $calibration = $this->tickets->legCalibration();

        // La probabilité publiée remplace d'abord la probabilité du candidat,
        // puis le facteur appris est appliqué : l'apprentissage ne doit pas
        // être écrasé pour les jambes qui suivent le pronostic publié.
        $published = $this->tickets->applyCalibration($this->onlyPublishedPicks($raw), $calibration);

        $result = $this->search($published, $date, $now, $excluded);
        $alternativesExhausted = false;

        if ($result['ticket'] === null && $excluded !== []) {
            // Toutes les variantes demandées sont épuisées : on repropose la
            // meilleure combinaison conforme, en le signalant à l'affichage.
            $result = $this->search($published, $date, $now, []);
            $alternativesExhausted = $result['ticket'] !== null;
        }

        return [
            'ticket' => $result['ticket'],
            'tier_key' => $result['tier_key'],
            'eligible_legs' => max($result['eligible_legs'], $this->eligibleLegs($published, $date, $now, self::TIERS['strict'])->count()),
            'alternatives_exhausted' => $alternativesExhausted,
        ];
    }

    /**
     * Signature stable d'une combinaison : match, marché et sélection triés.
     *
     * @param  array<int, array<string, mixed>>  $selections
     */
    public function ticketSignature(array $selections): string
    {
        $legs = array_map(fn (array $selection) => implode(':', [
            $selection['match_id'] ?? '',
            $selection['market_group'] ?? '',
            $selection['selection'] ?? '',
        ]), $selections);
        sort($legs);

        return hash('sha256', implode('|', $legs));
    }

    /**
     * @return array{ticket: array<string, mixed>|null, tier_key: string|null, eligible_legs: int}
     */
    private function search(Collection $candidates, Carbon $date, Carbon $now, array $excluded): array
    {
        $best = null;
        $tierUsed = null;
        $eligibleLegs = 0;

        foreach (self::TIERS as $key => $tier) {
            $legs = $this->eligibleLegs($candidates, $date, $now, $tier);
            $eligibleLegs = max($eligibleLegs, $legs->count());
            $best = $this->findBestTicket($legs, $excluded, $tier);
            if ($best !== null) {
                $tierUsed = $key;
                break;
            }
        }

        return ['ticket' => $best, 'tier_key' => $tierUsed, 'eligible_legs' => $eligibleLegs];
    }

    /**
    /**
     * Ne garde que les jambes qui sont exactement le pronostic publié du match,
     * validé par la revue avec une confiance haute, et dont le marché est
     * suffisamment calibré par des pronostics réglés.
     * La probabilité affichée est celle du pronostic publié, pas une autre
     * estimation du même marché : les deux pages montrent le même chiffre.
     *
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @return Collection<int, array<string, mixed>>
     */
    private function onlyPublishedPicks(Collection $candidates): Collection
    {
        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $matchIds = $candidates->pluck('match_id')->filter()->unique()->values()->all();
        $predictions = FootballMatch::with('officialPrediction')
            ->whereIn('id', $matchIds)
            ->get()
            ->mapWithKeys(fn (FootballMatch $match): array => [$match->id => $match->officialPrediction])
            ->filter();
        $calibrationStats = $this->marketCalibration->stats();

        return $candidates
            ->filter(function (array $candidate) use ($predictions, $calibrationStats): bool {
                $prediction = $predictions->get((int) ($candidate['match_id'] ?? 0));
                if (! $prediction instanceof Prediction || $prediction->is_abstained) {
                    return false;
                }

                return $this->predictionIsConfident($prediction)
                    && $this->matchesPublishedPick($candidate, $prediction)
                    && $this->predictionMarketIsCalibrated($prediction, $calibrationStats);
            })
            ->map(function (array $candidate) use ($predictions): array {
                $prediction = $predictions->get((int) $candidate['match_id']);
                if (is_numeric($prediction->published_probability)) {
                    $probability = (float) $prediction->published_probability;
                    if ($probability > 0.0 && $probability < 1.0) {
                        $candidate['raw_model_prob'] = (float) $candidate['model_prob'];
                        $candidate['model_prob'] = round($probability, 4);
                        $candidate['model_prob_pct'] = round($probability * 100, 1);
                        if (is_numeric($candidate['odds'] ?? null)) {
                            $candidate['ev_pct'] = round((($probability * (float) $candidate['odds']) - 1.0) * 100, 2);
                            $candidate['fair_odds'] = round(1.0 / max(0.01, $probability), 2);
                        }
                    }
                }
                $candidate['published_pick'] = true;
                $candidate['review_decision'] = (string) $prediction->review_decision;
                $candidate['review_confidence'] = (string) $prediction->review_confidence;
                $candidate['market_calibrated'] = true;

                return $candidate;
            })
            ->values();
    }

    /**
     * Confiance : la revue doit avoir validé le pronostic avec une
     * confiance haute. Une alternative non validée n'entre pas dans le coupon.
     */
    private function predictionIsConfident(Prediction $prediction): bool
    {
        return in_array($prediction->review_decision, [
            PredictionRevisionService::STATUS_VALIDATED,
            PredictionRevisionService::STATUS_VALIDATED_LOCAL,
        ], true)
            && strtolower(trim((string) $prediction->review_confidence)) === 'high';
    }

    /**
     * Calibration : le marché publié doit avoir au moins 15 résultats réglés
     * dans le service de calibration. Un marché sans mesure est écarté.
     *
     * @param  array<string, array<string, mixed>>  $stats
     */
    private function predictionMarketIsCalibrated(Prediction $prediction, array $stats): bool
    {
        $market = $this->marketCalibration->normalize((string) $prediction->published_market);

        return (int) ($stats[$market]['n'] ?? 0) >= MarketCalibrationService::MIN_SAMPLE_FOR_ADJUSTMENT;
    }

    /**
     * Vérifie qu'une jambe correspond au pronostic officiellement publié :
     * même marché, même sélection et même ligne.
     */
    private function matchesPublishedPick(array $candidate, Prediction $prediction): bool
    {
        $market = strtolower(trim((string) $prediction->published_market));
        $selection = strtolower(trim((string) $prediction->published_selection));
        $line = $prediction->published_line !== null ? (float) $prediction->published_line : null;
        $group = strtolower(trim((string) ($candidate['market_group'] ?? '')));
        $pick = strtoupper(trim((string) ($candidate['selection'] ?? '')));

        if (in_array($market, ['1n2', '1x2', 'match_result'], true)) {
            return $group === '1n2' && in_array($pick, ['HOME', 'DRAW', 'AWAY'], true) && $pick === strtoupper($selection);
        }

        if (in_array($market, ['totals', 'total_goals'], true)) {
            if ($group !== 'total buts') {
                return false;
            }
            if (preg_match('/^(over|under)_(\d+)_(\d+)$/', $selection, $m)) {
                $wanted = strtoupper($m[1]).'_'.$m[2].'.'.$m[3];
            } elseif (preg_match('/^(over|under)_(\d+(?:\.\d+)?)$/', $selection, $m)) {
                $wanted = strtoupper($m[1]).'_'.$m[2];
            } elseif (in_array($selection, ['over', 'under'], true) && $line !== null) {
                $wanted = strtoupper($selection).'_'.$line;
            } else {
                return false;
            }

            return $this->sameSelectionLine($pick, $wanted);
        }

        if ($market === 'double_chance') {
            return $group === 'double chance' && $pick === 'DC_'.strtoupper($selection);
        }

        if ($market === 'btts') {
            return $group === 'btts' && $selection === 'yes' && $pick === 'BTTS_YES';
        }

        if ($market === 'asian_handicap') {
            if ($group !== 'handicap') {
                return false;
            }
            $wanted = strtoupper($selection);
            if (preg_match('/^(home|away)$/', $selection, $m)) {
                // Sans ligne dans la sélection publiée : la ligne vient de published_line.
                if ($line === null) {
                    return false;
                }
                $wanted = 'AH_'.$m[1].'_'.$line;
            }

            return $this->sameSelectionLine($pick, $wanted);
        }

        if (in_array($market, ['team_totals', 'team_total_goals'], true)) {
            if ($group !== 'buts par équipe') {
                return false;
            }
            $wanted = strtoupper(str_replace(':', '_', $selection));
            $wanted = preg_replace('/_(OVER|UNDER)_(\d+)_(\d+)$/', '_$1_$2.$3', $wanted);

            return $this->sameSelectionLine($pick, $wanted);
        }

        // Combinés, score exact, mi-temps : pas de cote bookmaker comparable
        // dans le bassin Montante, donc pas de jambe publiée pour ces marchés.
        return false;
    }

    private function sameSelectionLine(string $left, string $right): bool
    {
        $normalize = function (string $value): ?string {
            if (! preg_match('/^(.*?)(\d+(?:[._]\d+)?)$/', $value, $parts)) {
                return null;
            }
            $number = (float) str_replace('_', '.', $parts[2]);

            return strtoupper(rtrim($parts[1], '_')).'|'.number_format($number, 2, '.', '');
        };

        $a = $normalize($left);
        $b = $normalize($right);

        return $a !== null && $a === $b;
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

                return $matchDate->timezone('Africa/Douala')->toDateString() === $date->toDateString()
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
}
