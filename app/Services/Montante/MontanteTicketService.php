<?php

namespace App\Services\Montante;

use App\Models\FootballMatch;
use App\Models\MontanteTicket;
use App\Services\Parlay\ParlayResultsService;
use App\Services\Prediction\PredictionRevisionService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Garde chaque coupon Montante proposé avec le palier qui l'a produit.
 *
 * Le palier n'est pas décoratif : le règlement réutilise les mêmes règles que
 * les combinés, puis le rapport compare taux de réussite et profit par palier.
 *
 * Les jambes réglées servent aussi à l'apprentissage : par famille de marché,
 * l'écart entre réussite réelle et probabilité annoncée produit un facteur
 * borné, appliqué aux propositions suivantes (voir legCalibration()).
 */
class MontanteTicketService
{
    /** Échantillon minimal avant de corriger une famille de marché. */
    public const CALIBRATION_MIN_SAMPLE = 15;

    /** Poids du prior dans le facteur : plus l'échantillon grandit, plus il pèse. */
    public const CALIBRATION_PRIOR = 20;

    /** Part maximale de l'écart mesuré appliquée. */
    public const CALIBRATION_MAX_STRENGTH = 0.5;

    /** Bornes du facteur appliqué à la probabilité d'une jambe. */
    public const CALIBRATION_MIN_FACTOR = 0.80;
    public const CALIBRATION_MAX_FACTOR = 1.25;

    public function __construct(private ParlayResultsService $results) {}

    /**
     * Enregistre une proposition. La même proposition (même date, mêmes
     * sélections) n'est écrite qu'une fois : un simple rechargement de page ne
     * crée pas de coupon fictif. Un coupon déjà réglé garde son verdict.
     *
     * La première proposition d'une journée devient le coupon du jour
     * (`is_daily`). Une proposition ultérieure reste une alternative mesurée
     * mais ne remplace pas le coupon affiché tant qu'il n'est pas réglé.
     *
     * @param  array{selections: array<int, array<string, mixed>>, combined_odds: float, combined_probability: float}  $ticket
     */
    public function record(Carbon $date, array $ticket, string $tier, string $signature, bool $isDaily = false): MontanteTicket
    {
        $values = [
            'tier' => $tier,
            'legs_count' => count($ticket['selections']),
            'combined_odds' => $ticket['combined_odds'],
            'combined_probability' => $ticket['combined_probability'],
            'selections_json' => $ticket['selections'],
        ];

        // whereDate évite le décalage entre la date courte et l'horodatage
        // enregistré par le cast : sans lui, un rechargement violait la
        // contrainte unique au lieu de retrouver la proposition.
        $existing = MontanteTicket::query()
            ->whereDate('date_for', $date->toDateString())
            ->where('signature', $signature)
            ->first();

        // Un nouveau coupon du jour remplace l'ancien : une seule proposition
        // quotidienne doit rester marquée comme telle (notamment si l'ancienne
        // ne respecte plus le plancher de cote).
        if ($isDaily) {
            MontanteTicket::query()
                ->whereDate('date_for', $date->toDateString())
                ->where('is_daily', true)
                ->when($existing !== null, fn ($query) => $query->whereKeyNot($existing->id))
                ->update(['is_daily' => false]);
        }

        $dailyExists = MontanteTicket::query()
            ->whereDate('date_for', $date->toDateString())
            ->where('is_daily', true)
            ->when($existing !== null, fn ($query) => $query->whereKeyNot($existing->id))
            ->exists();

        if ($existing === null) {
            return MontanteTicket::create($values + [
                'date_for' => $date->toDateString(),
                'signature' => $signature,
                'is_daily' => $isDaily || ! $dailyExists,
                        ]);
        }

        $values['is_daily'] = $existing->is_daily || ($isDaily && ! $dailyExists);
        $existing->update($values);

        return $existing;
    }

    /**
     * Coupon officiel de la journée, s'il a déjà été proposé et s'il respecte
     * les filtres de fiabilité (pick publié, revue validée, marché calibré).
     * Un ancien coupon enregistré avant ces filtres n'est plus servi : une
     * nouvelle proposition conforme le remplace.
     */
    public function dailyFor(Carbon $date): ?MontanteTicket
    {
        return MontanteTicket::query()
            ->whereDate('date_for', $date->toDateString())
            ->where('is_daily', true)
            ->where('combined_odds', '>=', MontanteProposalService::MIN_COMBINED_ODDS)
            ->orderByDesc('id')
            ->get()
            ->first(fn (MontanteTicket $ticket): bool => $this->isReliableTicket($ticket));
    }

    /**
     * Vérifie que toutes les jambes enregistrées portent les marqueurs de
     * fiabilité produits par MontanteProposalService.
     */
    private function isReliableTicket(MontanteTicket $ticket): bool
    {
        $selections = $ticket->selections_json;
        if (! is_array($selections) || $selections === []) {
            return false;
        }

        foreach ($selections as $selection) {
            if (! is_array($selection)
                || ($selection['published_pick'] ?? false) !== true
                || ($selection['market_calibrated'] ?? false) !== true
                || ! in_array($selection['review_decision'] ?? null, [
                    PredictionRevisionService::STATUS_VALIDATED,
                    PredictionRevisionService::STATUS_VALIDATED_LOCAL,
                ], true)
                || strtolower(trim((string) ($selection['review_confidence'] ?? ''))) !== 'high') {
                return false;
            }
        }

        return true;
    }

    /**
     * Règle les coupons dont tous les matchs sont terminés.
     * Une sélection non couverte par le score final laisse le coupon en attente.
     */
    public function settlePending(): int
    {
        $tickets = MontanteTicket::query()
            ->where('status', 'PENDING')
            ->orderBy('date_for')
            ->get();

        if ($tickets->isEmpty()) {
            return 0;
        }

        $matchIds = $tickets
            ->flatMap(fn (MontanteTicket $ticket): array => collect($ticket->selections_json ?? [])
                ->pluck('match_id')
                ->filter()
                ->all())
            ->unique()
            ->values()
            ->all();

        $matches = FootballMatch::query()
            ->whereIn('id', $matchIds)
            ->get()
            ->keyBy('id');

        $settled = 0;
        foreach ($tickets as $ticket) {
            $status = $this->statusFor($ticket, $matches);
            if ($status === null) {
                continue;
            }

            $updated = MontanteTicket::query()
                ->whereKey($ticket->id)
                ->where('status', 'PENDING')
                ->update([
                    'status' => $status,
                    'settled_at_utc' => now()->utc(),
                    'profit_units' => match ($status) {
                        'WON' => round($ticket->combined_odds - 1.0, 4),
                        'LOST' => -1.0,
                        default => 0.0,
                    },
                ]);

            if ($updated > 0) {
                $settled++;
            }
        }

        return $settled;
    }

    /**
     * Une ligne par palier, prête pour un tableau de commande.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function performanceByTier(): Collection
    {
        return MontanteTicket::query()
            ->orderBy('date_for')
            ->get()
            ->groupBy('tier')
            ->map(function (Collection $tickets, string $tier): array {
                $settled = $tickets->whereIn('status', ['WON', 'LOST']);
                $won = $tickets->where('status', 'WON')->count();
                $settledCount = $settled->count();

                return [
                    'tier' => $tier,
                    'coupons' => $tickets->count(),
                    'settled' => $settledCount,
                    'won' => $won,
                    'lost' => $tickets->where('status', 'LOST')->count(),
                    'void' => $tickets->where('status', 'VOID')->count(),
                    'pending' => $tickets->where('status', 'PENDING')->count(),
                    'hit_rate' => $settledCount > 0 ? (float) $won / $settledCount : null,
                    'average_odds' => $settled->avg('combined_odds'),
                    'profit_per_unit' => $settledCount > 0
                        ? (float) $settled->sum(fn (MontanteTicket $ticket) => (float) $ticket->profit_units) / $settledCount
                        : null,
                ];
            })
            ->sortKeys();
    }

    /**
     * Derniers coupons avec le verdict de chaque jambe, pour dire clairement
     * si le coupon a réussi ou échoué.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function recentTickets(int $limit = 12): Collection
    {
        $tickets = MontanteTicket::query()
            ->orderByDesc('date_for')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($tickets->isEmpty()) {
            return collect();
        }

        $matchIds = $tickets
            ->flatMap(fn (MontanteTicket $ticket): array => collect($ticket->selections_json ?? [])
                ->pluck('match_id')
                ->filter()
                ->all())
            ->unique()
            ->values()
            ->all();

        $matches = FootballMatch::query()
            ->whereIn('id', $matchIds)
            ->get()
            ->keyBy('id');

        return $tickets->map(function (MontanteTicket $ticket) use ($matches): array {
            $legs = collect($ticket->selections_json ?? [])
                ->filter(fn ($selection): bool => is_array($selection))
                ->map(function (array $selection) use ($matches): array {
                    $match = $matches->get((int) ($selection['match_id'] ?? 0));
                    $outcome = $match
                        ? $this->results->settle($selection, $match)
                        : 'PENDING';

                    return [
                        'match_label' => (string) ($selection['match_label'] ?? 'Match'),
                        'league' => (string) ($selection['league'] ?? ''),
                        'selection_label' => (string) ($selection['selection_label'] ?? $selection['selection'] ?? 'Sélection'),
                        'odds' => is_numeric($selection['odds'] ?? null) ? (float) $selection['odds'] : null,
                        'score' => $match && $match->home_score !== null && $match->away_score !== null
                            ? $match->home_score.'–'.$match->away_score
                            : null,
                        'outcome' => $outcome,
                        'outcome_label' => match ($outcome) {
                            'WON' => 'Gagnée',
                            'LOST' => 'Perdue',
                            'VOID' => 'Remboursée',
                            default => 'En attente',
                        },
                    ];
                })
                ->values()
                ->all();

            return [
                'id' => $ticket->id,
                'date' => $ticket->date_for?->format('d/m/Y'),
                'tier' => $ticket->tier,
                'tier_label' => $ticket->tierLabel(),
                'is_daily' => (bool) $ticket->is_daily,
                'odds' => (float) $ticket->combined_odds,
                'probability' => (float) $ticket->combined_probability,
                'status' => $ticket->status,
                'status_label' => $ticket->statusLabel(),
                'profit_units' => $ticket->profit_units !== null ? (float) $ticket->profit_units : null,
                'legs' => $legs,
            ];
        });
    }

    /**
     * Apprentissage par famille de marché à partir des jambes déjà réglées
     * sur les coupons Montante terminés.
     *
     * Le facteur suit la même règle bornée que la calibration des marchés :
     * prior de 20 observations, force maximale 50 % de l'écart, bornes
     * 0,80–1,25. Une famille sans échantillon suffisant garde 1,0.
     *
     * @return array<string, array{n: int, won: int, lost: int, hit_rate: float|null, mean_probability: float|null, factor: float}>
     */
    public function legCalibration(): array
    {
        // Toutes les jambes dont le match est terminé comptent, même sur un
        // coupon encore en attente : c'est le verdict de la jambe qui apprend
        // quelle famille de marché marche, pas le sort du coupon entier.
        $tickets = MontanteTicket::query()->get();

        if ($tickets->isEmpty()) {
            return [];
        }

        $matchIds = $tickets
            ->flatMap(fn (MontanteTicket $ticket): array => collect($ticket->selections_json ?? [])
                ->pluck('match_id')
                ->filter()
                ->all())
            ->unique()
            ->values()
            ->all();

        $matches = FootballMatch::query()
            ->whereIn('id', $matchIds)
            ->get()
            ->keyBy('id');

        $totals = [];
        foreach ($tickets as $ticket) {
            foreach ($ticket->selections_json ?? [] as $selection) {
                if (! is_array($selection)) {
                    continue;
                }
                $match = $matches->get((int) ($selection['match_id'] ?? 0));
                if ($match === null) {
                    continue;
                }
                $outcome = $this->results->settle($selection, $match);
                if (! in_array($outcome, ['WON', 'LOST'], true)) {
                    continue;
                }
                $family = strtolower(trim((string) ($selection['market_family'] ?? $selection['market_group'] ?? 'autre')));
                if ($family === '') {
                    $family = 'autre';
                }
                $totals[$family] ??= ['n' => 0, 'won' => 0, 'probability_sum' => 0.0];
                $totals[$family]['n']++;
                $totals[$family]['won'] += $outcome === 'WON' ? 1 : 0;
                $totals[$family]['probability_sum'] += (float) ($selection['model_prob'] ?? 0.0);
            }
        }

        $result = [];
        foreach ($totals as $family => $total) {
            $n = (int) $total['n'];
            $won = (int) $total['won'];
            $meanProbability = $n > 0 ? (float) $total['probability_sum'] / $n : null;
            $factor = 1.0;
            if ($n >= self::CALIBRATION_MIN_SAMPLE && $meanProbability !== null && $meanProbability > 0.0) {
                $observed = $won / $n;
                $strength = min(self::CALIBRATION_MAX_STRENGTH, $n / ($n + self::CALIBRATION_PRIOR));
                $raw = 1.0 + $strength * (($observed / $meanProbability) - 1.0);
                $factor = round(max(self::CALIBRATION_MIN_FACTOR, min(self::CALIBRATION_MAX_FACTOR, $raw)), 4);
            }

            $result[$family] = [
                'n' => $n,
                'won' => $won,
                'lost' => $n - $won,
                'hit_rate' => $n > 0 ? $won / $n : null,
                'mean_probability' => $meanProbability,
                'factor' => $factor,
            ];
        }

        ksort($result);

        return $result;
    }

    /**
     * Corrige la probabilité de chaque candidat avec le facteur appris sur
     * les jambes Montante déjà réglées. Sans échantillon, la valeur ne bouge pas.
     *
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @param  array<string, array<string, mixed>>|null  $calibration  mesure déjà calculée (évite de relire la base)
     * @return Collection<int, array<string, mixed>>
     */
    public function applyCalibration(Collection $candidates, ?array $calibration = null): Collection
    {
        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $calibration ??= $this->legCalibration();

        return $candidates->map(function (array $candidate) use ($calibration): array {
            $family = strtolower(trim((string) ($candidate['market_family'] ?? $candidate['market_group'] ?? '')));
            $factor = (float) ($calibration[$family]['factor'] ?? 1.0);
            if ($factor === 1.0 || ! is_numeric($candidate['model_prob'] ?? null)) {
                return $candidate;
            }

            $candidate['raw_model_prob'] = (float) $candidate['model_prob'];
            $probability = round(max(0.02, min(0.98, (float) $candidate['model_prob'] * $factor)), 4);
            $candidate['model_prob'] = $probability;
            $candidate['model_prob_pct'] = round($probability * 100, 1);
            if (is_numeric($candidate['odds'] ?? null)) {
                $candidate['ev_pct'] = round((($probability * (float) $candidate['odds']) - 1.0) * 100, 2);
                $candidate['fair_odds'] = round(1.0 / max(0.01, $probability), 2);
            }

            return $candidate;
        });
    }

    /**
     * @param  Collection<int, FootballMatch>  $matches
     */
    private function statusFor(MontanteTicket $ticket, Collection $matches): ?string
    {
        $selections = $ticket->selections_json;
        if (! is_array($selections) || $selections === []) {
            return null;
        }

        $hasPending = false;
        $hasWon = false;
        foreach ($selections as $selection) {
            if (! is_array($selection)) {
                return null;
            }

            $match = $matches->get((int) ($selection['match_id'] ?? 0));
            if ($match === null) {
                return null;
            }

            $outcome = $this->results->settle($selection, $match);
            // Une seule jambe perdue suffit à perdre le coupon : inutile
            // d'attendre les autres matchs pour afficher le verdict.
            if ($outcome === 'LOST') {
                return 'LOST';
            }
            if ($outcome === 'PENDING') {
                $hasPending = true;
                continue;
            }
            if ($outcome === 'WON') {
                $hasWon = true;
            }
        }

        if ($hasPending) {
            return null;
        }

        return $hasWon ? 'WON' : 'VOID';
    }
}
