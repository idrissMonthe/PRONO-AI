<?php

namespace App\Services\Parlay;

use App\Models\FootballMatch;
use App\Models\Parlay;

/**
 * Règle les combinés dont tous les matchs sont terminés.
 *
 * Le verdict de chaque sélection vient de ParlayResultsService : seuls les
 * marchés qu'un score final détermine entièrement sont réglés. Une sélection
 * sans verdict garde le combiné en attente.
 *
 * Statuts possibles dans la table : PENDING, WON, LOST, VOID, EXPIRED.
 * Un combiné déjà réglé n'est jamais réécrit.
 */
class ParlaySettlementService
{
    public function __construct(private ParlayResultsService $results) {}

    /**
     * @return array{settled: int, won: int, lost: int, void: int, waiting: int}
     */
    public function settleFinishedParlays(): array
    {
        $counts = ['settled' => 0, 'won' => 0, 'lost' => 0, 'void' => 0, 'waiting' => 0];

        $parlays = Parlay::query()
            ->where('status', 'PENDING')
            ->orderBy('date_for')
            ->get();

        if ($parlays->isEmpty()) {
            return $counts;
        }

        $matchIds = $parlays
            ->flatMap(fn (Parlay $parlay): array => collect($parlay->selections_json ?? [])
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

        foreach ($parlays as $parlay) {
            $status = $this->statusFor($parlay, $matches);

            if ($status === null) {
                $counts['waiting']++;

                continue;
            }

            // Le filtre sur PENDING protège un combiné réglé entre-temps.
            $updated = Parlay::query()
                ->whereKey($parlay->id)
                ->where('status', 'PENDING')
                ->update(['status' => $status]);

            if ($updated === 0) {
                continue;
            }

            $counts['settled']++;
            $counts[match ($status) {
                'WON' => 'won',
                'LOST' => 'lost',
                default => 'void',
            }]++;
        }

        return $counts;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, FootballMatch>  $matches
     */
    private function statusFor(Parlay $parlay, $matches): ?string
    {
        $selections = $parlay->selections_json;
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
