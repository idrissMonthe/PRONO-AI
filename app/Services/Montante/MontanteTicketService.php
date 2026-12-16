<?php

namespace App\Services\Montante;

use App\Models\FootballMatch;
use App\Models\MontanteTicket;
use App\Services\Parlay\ParlayResultsService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Garde chaque coupon Montante proposé avec le palier qui l'a produit.
 *
 * Le palier n'est pas décoratif : le règlement réutilise les mêmes règles que
 * les combinés, puis le rapport compare taux de réussite et profit par palier.
 */
class MontanteTicketService
{
    public function __construct(private ParlayResultsService $results) {}

    /**
     * Enregistre une proposition. La même proposition (même date, mêmes
     * sélections) n'est écrite qu'une fois : un simple rechargement de page ne
     * crée pas de coupon fictif. Un coupon déjà réglé garde son verdict.
     *
     * @param  array{selections: array<int, array<string, mixed>>, combined_odds: float, combined_probability: float}  $ticket
     */
    public function record(Carbon $date, array $ticket, string $tier, string $signature): MontanteTicket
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

        if ($existing === null) {
            return MontanteTicket::create($values + [
                'date_for' => $date->toDateString(),
                'signature' => $signature,
            ]);
        }

        $existing->update($values);

        return $existing;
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
     * @param  Collection<int, FootballMatch>  $matches
     */
    private function statusFor(MontanteTicket $ticket, Collection $matches): ?string
    {
        $selections = $ticket->selections_json;
        if (! is_array($selections) || $selections === []) {
            return null;
        }

        $outcomes = [];
        foreach ($selections as $selection) {
            if (! is_array($selection)) {
                return null;
            }

            $match = $matches->get((int) ($selection['match_id'] ?? 0));
            if ($match === null) {
                return null;
            }

            $outcome = $this->results->settle($selection, $match);
            if ($outcome === 'PENDING') {
                return null;
            }

            $outcomes[] = $outcome;
        }

        if (in_array('LOST', $outcomes, true)) {
            return 'LOST';
        }

        if (in_array('WON', $outcomes, true)) {
            return 'WON';
        }

        return 'VOID';
    }
}
