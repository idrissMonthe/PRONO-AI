<?php

namespace App\Services\Odds;

use App\Models\FootballMatch;
use App\Models\Market;

/**
 * Retrouve la cote décimale bookmaker réellement enregistrée pour une
 * sélection publiée (ou un marché simple du tableau de bord).
 *
 * Aucune cote n'est estimée ni inventée : sans relevé correspondant, la
 * méthode renvoie null et le coupon affiche « Cote indisponible ».
 */
class PublishedPickOddsResolver
{
    /** @var array<string, int|null> */
    private array $marketIds = [];

    /**
     * @return array{odds: float, source: string, updated_at: string|null}|null
     */
    public function resolve(FootballMatch $match, string $market, string $selection, ?float $line = null): ?array
    {
        $target = $this->target($market, $selection, $line);
        if ($target === null) {
            return null;
        }

        $marketId = $this->marketId($target['code']);
        if ($marketId === null) {
            return null;
        }

        $snapshots = $match->relationLoaded('oddsSnapshots')
            ? $match->oddsSnapshots
            : $match->oddsSnapshots()->with('bookmaker')->get();

        $quote = $snapshots
            ->where('market_id', $marketId)
            ->filter(function ($odd) use ($target): bool {
                if (strtoupper((string) $odd->selection) !== $target['selection']) {
                    return false;
                }
                if ($target['line'] === null) {
                    return true;
                }

                return $odd->line !== null && abs((float) $odd->line - $target['line']) < 0.01;
            })
            ->sortByDesc(fn ($odd): int => $odd->snapshot_time_utc?->timestamp ?? 0)
            ->first();

        if ($quote === null || (float) $quote->decimal_odds <= 1.0) {
            return null;
        }

        if (! $quote->relationLoaded('bookmaker') && $quote->bookmaker_id) {
            $quote->load('bookmaker');
        }

        return [
            'odds' => round((float) $quote->decimal_odds, 3),
            'source' => $quote->bookmaker->name ?? 'Bookmaker non identifié',
            'updated_at' => $quote->snapshot_time_utc?->toIso8601String(),
        ];
    }

    /**
     * @return array{code: string, selection: string, line: float|null}|null
     */
    private function target(string $market, string $selection, ?float $line): ?array
    {
        $market = strtolower(trim($market));
        $selection = trim($selection);
        $lower = strtolower($selection);

        if (in_array($market, ['1n2', '1x2', 'match_result'], true)) {
            return in_array($lower, ['home', 'draw', 'away'], true)
                ? ['code' => '1N2', 'selection' => strtoupper($lower), 'line' => null]
                : null;
        }

        if (in_array($market, ['totals', 'total_goals', 'total'], true)) {
            $direction = null;
            $threshold = $line;
            if (preg_match('/^(over|under)[_:](\d+(?:[._]\d+)?)$/', $lower, $parts)) {
                $direction = strtoupper($parts[1]);
                $threshold = (float) str_replace('_', '.', $parts[2]);
            } elseif (in_array($lower, ['over', 'under'], true) && $line !== null) {
                $direction = strtoupper($lower);
                $threshold = $line;
            }

            return $direction !== null && $threshold !== null
                ? ['code' => 'totals', 'selection' => $direction, 'line' => $threshold]
                : null;
        }

        if ($market === 'btts') {
            if (in_array($lower, ['yes', 'no'], true)) {
                return ['code' => 'btts', 'selection' => strtoupper($lower), 'line' => null];
            }
            if (str_starts_with($lower, 'btts_')) {
                $value = substr($lower, 5);

                return in_array($value, ['yes', 'no'], true)
                    ? ['code' => 'btts', 'selection' => strtoupper($value), 'line' => null]
                    : null;
            }

            return null;
        }

        if ($market === 'double_chance') {
            $value = strtoupper(preg_replace('/^dc_/', '', $lower));

            return in_array($value, ['1X', 'X2', '12'], true)
                ? ['code' => 'double_chance', 'selection' => $value, 'line' => null]
                : null;
        }

        if ($market === 'asian_handicap') {
            $raw = strtoupper($selection);
            if (preg_match('/^AH_(HOME|AWAY)_(-?\d+(?:\.\d+)?)$/', $raw, $parts)) {
                return ['code' => 'asian_handicap', 'selection' => $parts[1], 'line' => (float) $parts[2]];
            }
            if (in_array(strtolower($raw), ['home', 'away'], true) && $line !== null) {
                return ['code' => 'asian_handicap', 'selection' => $raw, 'line' => $line];
            }

            return null;
        }

        if ($market === 'half_time_result' || $market === 'ht_1x2') {
            return in_array($lower, ['home', 'draw', 'away'], true)
                ? ['code' => 'half_time_result', 'selection' => strtoupper($lower), 'line' => null]
                : null;
        }

        if (in_array($market, ['team_totals', 'team_total_goals'], true)) {
            if (preg_match('/^(home|away)[_:](over|under)[_:]?(\d+(?:[._]\d+)?)$/i', $selection, $parts)) {
                return [
                    'code' => 'team_totals',
                    'selection' => strtoupper($parts[1]).'_'.strtoupper($parts[2]),
                    'line' => (float) str_replace('_', '.', $parts[3]),
                ];
            }

            return null;
        }

        return null;
    }

    private function marketId(string $code): ?int
    {
        if (! array_key_exists($code, $this->marketIds)) {
            $this->marketIds[$code] = Market::where('code', $code)->value('id');
        }

        return $this->marketIds[$code] !== null ? (int) $this->marketIds[$code] : null;
    }
}
