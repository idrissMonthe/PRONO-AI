<?php

namespace App\Services\Parlay;

use App\Models\FootballMatch;
use App\Models\Parlay;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Rejoue les gros combinés publiés contre les scores réels.
 *
 * Aucune sélection n'est devinée : seuls les marchés qu'un score final déterme
 * entièrement sont réglés. Les marchés à demi-ligne asiatique, les marchés
 * statistiques (tirs, corners, cartons) et les marchés de mi-temps restent
 * « sans verdict » faute de données suffisantes dans cette vue.
 */
class ParlayResultsService
{
    /**
     * @return array{combos: Collection<int, array<string, mixed>>, stats: array<string, int|float|null>}
     */
    public function bigParlays(int $limit = 12): array
    {
        $parlays = Parlay::query()
            ->where('risk_level', 'GROS_COMBINE')
            ->orderByDesc('date_for')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $matchIds = $parlays
            ->flatMap(fn (Parlay $parlay): array => collect($parlay->selections_json ?? [])
                ->pluck('match_id')
                ->filter()
                ->all())
            ->unique()
            ->values()
            ->all();

        $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league'])
            ->whereIn('id', $matchIds)
            ->get()
            ->keyBy('id');

        $combos = $parlays->map(fn (Parlay $parlay): array => $this->buildCombo($parlay, $matches));

        $legs = $combos->flatMap(fn (array $combo): array => $combo['legs']);
        $settled = $legs->whereIn('outcome', ['WON', 'LOST', 'VOID']);
        $decided = $legs->whereIn('outcome', ['WON', 'LOST']);

        return [
            'combos' => $combos,
            'stats' => [
                'combos_total' => $combos->count(),
                'combos_won' => $combos->where('status', 'WON')->count(),
                'combos_lost' => $combos->where('status', 'LOST')->count(),
                'combos_pending' => $combos->whereIn('status', ['PENDING', 'PARTIAL'])->count(),
                'legs_total' => $legs->count(),
                'legs_settled' => $settled->count(),
                'legs_won' => $legs->where('outcome', 'WON')->count(),
                'legs_lost' => $legs->where('outcome', 'LOST')->count(),
                'legs_pending' => $legs->where('outcome', 'PENDING')->count(),
                'hit_rate' => $decided->count() > 0
                    ? round($legs->where('outcome', 'WON')->count() / $decided->count(), 4)
                    : null,
            ],
        ];
    }

    /**
     * @param  Collection<int, FootballMatch>  $matches
     * @return array<string, mixed>
     */
    private function buildCombo(Parlay $parlay, Collection $matches): array
    {
        $legs = collect($parlay->selections_json ?? [])
            ->filter(fn ($selection): bool => is_array($selection))
            ->map(function (array $selection) use ($matches): array {
                $match = $matches->get((int) ($selection['match_id'] ?? 0));
                $outcome = $match ? $this->settle($selection, $match) : 'PENDING';

                return [
                    'match_id' => $selection['match_id'] ?? null,
                    'match_label' => (string) ($selection['match_label'] ?? 'Match inconnu'),
                    'league' => (string) ($selection['league'] ?? ''),
                    'kickoff' => $match
                        ? $match->match_date_utc->timezone('Africa/Douala')->format('d M · H:i')
                        : $this->formatKickoff($selection['match_date_utc'] ?? null),
                    'score' => $match && $match->home_score !== null && $match->away_score !== null
                        ? $match->home_score.'–'.$match->away_score
                        : null,
                    'label' => (string) ($selection['selection_label'] ?? $selection['selection'] ?? 'Sélection'),
                    'probability' => is_numeric($selection['model_prob'] ?? null) ? (float) $selection['model_prob'] : null,
                    'odds' => is_numeric($selection['odds'] ?? null) ? (float) $selection['odds'] : null,
                    'outcome' => $outcome,
                    'verdict_label' => $this->outcomeLabel($outcome),
                ];
            })
            ->values();

        $outcomes = $legs->pluck('outcome');
        $status = 'PENDING';
        if ($outcomes->isEmpty()) {
            $status = 'PENDING';
        } elseif ($outcomes->contains('LOST')) {
            $status = 'LOST';
        } elseif ($outcomes->contains('PENDING')) {
            $status = 'PENDING';
        } elseif ($outcomes->contains('VOID')) {
            $status = 'PARTIAL';
        } else {
            $status = 'WON';
        }

        $decided = $legs->whereIn('outcome', ['WON', 'LOST']);

        return [
            'id' => $parlay->id,
            'date' => Carbon::parse($parlay->date_for)->format('d/m/Y'),
            'title' => (string) $parlay->title,
            'odds' => $parlay->combined_odds !== null ? (float) $parlay->combined_odds : null,
            'probability' => $parlay->combined_prob !== null ? (float) $parlay->combined_prob : null,
            'legs' => $legs->all(),
            'legs_total' => $legs->count(),
            'legs_settled' => $decided->count(),
            'legs_won' => $legs->where('outcome', 'WON')->count(),
            'status' => $status,
            'status_label' => match ($status) {
                'WON' => 'Combiné gagné',
                'LOST' => 'Combiné perdu',
                'PARTIAL' => 'Partiellement remboursé',
                default => 'En attente',
            },
        ];
    }

    /**
     * Verdict d'une sélection sur un match. « PENDING » signifie que le score
     * ne suffit pas (match non fini ou marché non couvert).
     */
    public function settle(array $selection, FootballMatch $match): string
    {
        if ($match->status !== 'FINISHED' || $match->home_score === null || $match->away_score === null) {
            return 'PENDING';
        }

        $home = (int) $match->home_score;
        $away = (int) $match->away_score;
        $total = $home + $away;
        $group = strtolower((string) ($selection['market_group'] ?? ''));
        $pick = strtoupper((string) ($selection['selection'] ?? ''));
        $pick = (string) preg_replace('/^MODEL_/', '', $pick);
        $pick = (string) preg_replace('/(\d)_(\d)/', '$1.$2', $pick);

        $result = $home > $away ? 'HOME' : ($home === $away ? 'DRAW' : 'AWAY');

        if ($group === 'dnb') {
            if (preg_match('/^(HOME|AWAY)$/', $pick, $m)) {
                if ($result === 'DRAW') {
                    return 'VOID';
                }

                return $result === $m[1] ? 'WON' : 'LOST';
            }

            return 'PENDING';
        }

        if (preg_match('/^(?:DC_)?(1X|X2|12)$/', $pick, $m) || $group === 'double chance') {
            $map = [
                '1X' => in_array($result, ['HOME', 'DRAW'], true),
                'X2' => in_array($result, ['AWAY', 'DRAW'], true),
                '12' => $result !== 'DRAW',
            ];
            $key = $m[1] ?? null;

            return $key !== null && isset($map[$key]) ? ($map[$key] ? 'WON' : 'LOST') : 'PENDING';
        }

        // Les coupons stockent « BTTS_NO », le marché stocke « NO ».
        if (str_starts_with($pick, 'BTTS_')) {
            $pick = substr($pick, 5);
        }

        if ($group === 'btts' || in_array($pick, ['YES', 'NO'], true)) {
            if (! in_array($pick, ['YES', 'NO'], true)) {
                return 'PENDING';
            }

            $both = $home > 0 && $away > 0;

            return $pick === 'YES' ? ($both ? 'WON' : 'LOST') : ($both ? 'LOST' : 'WON');
        }

        if (preg_match('/^(HOME|AWAY)_(OVER|UNDER)_(\d+(?:\.\d+)?)$/', $pick, $m)) {
            $line = (float) $m[3];
            if (fmod($line, 0.5) !== 0.0) { // ligne quart : issue partielle non calculée ici
                return 'PENDING';
            }
            $goals = $m[1] === 'HOME' ? $home : $away;
            $over = $goals > $line;

            return $m[2] === 'OVER' ? ($over ? 'WON' : 'LOST') : ($over ? 'LOST' : 'WON');
        }

        // Handicap asiatique : « AH_HOME_-0.5 ». Ligne entière ou demi-ligne.
        // Un quart de ligne (push partiel) reste sans verdict.
        if (preg_match('/^AH_(HOME|AWAY)_(-?\d+(?:\.\d+)?)$/', $pick, $m)) {
            $line = (float) $m[2];
            if (fmod(abs($line) * 2, 1.0) !== 0.0) {
                return 'PENDING';
            }
            $margin = $m[1] === 'HOME' ? $home - $away : $away - $home;
            $total = $margin + $line;
            if (abs($total) < 1e-9) {
                return 'VOID';
            }

            return $total > 0 ? 'WON' : 'LOST';
        }

        if (preg_match('/^(?:TOTAL_)?(OVER|UNDER)_(\d+(?:\.\d+)?)$/', $pick, $m)) {
            $line = (float) $m[2];
            if (fmod($line, 0.5) !== 0.0) { // ligne quart : issue partielle non calculée ici
                return 'PENDING';
            }
            $over = $total > $line;

            return $m[1] === 'OVER' ? ($over ? 'WON' : 'LOST') : ($over ? 'LOST' : 'WON');
        }

        if (preg_match('/^EXACT_TOTAL_(\d+)$/', $pick, $m)) {
            return $total === (int) $m[1] ? 'WON' : 'LOST';
        }

        if (preg_match('/^(HOME|AWAY)_WIN_OVER_(\d+(?:\.\d+)?)$/', $pick, $m)) {
            $line = (float) $m[2];
            if (fmod($line, 0.5) !== 0.0) { // ligne quart : issue partielle non calculée ici
                return 'PENDING';
            }
            $won = $result === $m[1] && $total > $line;

            return $won ? 'WON' : 'LOST';
        }

        if (preg_match('/^(HOME|AWAY)_WIN_BTTS_YES$/', $pick, $m)) {
            $won = $result === $m[1] && $home > 0 && $away > 0;

            return $won ? 'WON' : 'LOST';
        }

        if (in_array($pick, ['HOME', 'DRAW', 'AWAY'], true)) {
            return $pick === $result ? 'WON' : 'LOST';
        }

        return 'PENDING';
    }

    private function outcomeLabel(string $outcome): string
    {
        return match ($outcome) {
            'WON' => 'Gagné',
            'LOST' => 'Perdu',
            'VOID' => 'Remboursé',
            default => 'Sans verdict',
        };
    }

    private function formatKickoff(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }

        try {
            return Carbon::parse($value)->timezone('Africa/Douala')->format('d M · H:i');
        } catch (\Throwable) {
            return '';
        }
    }
}
