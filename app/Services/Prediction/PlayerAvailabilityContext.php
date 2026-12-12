<?php

namespace App\Services\Prediction;

use App\Models\FootballMatch;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Builds absence penalties from reports known at the requested prediction time. */
class PlayerAvailabilityContext
{
    /** @return array{home: float, away: float} */
    public function penalties(FootballMatch $match, CarbonInterface $asOf): array
    {
        if (! DB::getSchemaBuilder()->hasTable('player_availabilities')) {
            return ['home' => 0.0, 'away' => 0.0];
        }

        $rows = DB::table('player_availabilities')
            ->where('match_id', $match->id)
            ->where('reported_at_utc', '<=', $asOf->copy()->utc())
            ->orderByDesc('reported_at_utc')
            ->get(['team_id', 'player_name', 'status', 'reported_at_utc']);

        $latestByPlayer = $rows->unique(fn ($row) => (int) $row->team_id.'|'.mb_strtolower(preg_replace(
            '/\s+/', ' ', trim((string) $row->player_name)
        )));

        $penalties = ['home' => 0.0, 'away' => 0.0];
        foreach ($latestByPlayer as $row) {
            $side = (int) $row->team_id === (int) $match->home_team_id
                ? 'home'
                : ((int) $row->team_id === (int) $match->away_team_id ? 'away' : null);
            if ($side === null) {
                continue;
            }

            $penalties[$side] += match ($row->status) {
                'confirmed_absent' => 0.05,
                'doubtful' => 0.025,
                default => 0.0,
            };
        }

        return [
            'home' => min(0.30, $penalties['home']),
            'away' => min(0.30, $penalties['away']),
        ];
    }
}
