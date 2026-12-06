<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Services\Import\OpenLigaDbConnector;
use App\Services\Prediction\PredictionSettlementService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncOpenLigaDbLiveCommand extends Command
{
    protected $signature = 'oracle:sync-openligadb-live';
    protected $description = 'Actualise les scores des matchs OpenLigaDB proches du coup d’envoi.';

    public function handle(OpenLigaDbConnector $connector): int
    {
        if (! (bool) config('imports.openligadb.enabled', false)) {
            $this->info('OpenLigaDB désactivé.');

            return self::SUCCESS;
        }

        $now = Carbon::now('UTC');
        $matches = FootballMatch::query()
            ->where('data_source', OpenLigaDbConnector::SOURCE)
            ->whereIn('status', ['SCHEDULED', 'TIMED', 'LIVE', 'IN_PLAY', 'PAUSED'])
            ->whereBetween('match_date_utc', [
                $now->copy()->subHours((int) config('imports.openligadb.live_lookback_hours', 4)),
                $now->copy()->addMinutes((int) config('imports.openligadb.live_lead_minutes', 10)),
            ])
            ->where('external_id', 'like', OpenLigaDbConnector::SOURCE.':%')
            ->orderBy('match_date_utc')
            ->limit(max(1, min(30, (int) config('imports.openligadb.live_match_limit', 30))))
            ->get();

        $updated = 0;
        $failures = 0;
        $finishedMatchIds = [];

        foreach ($matches as $match) {
            $matchId = (int) substr((string) $match->external_id, strlen(OpenLigaDbConnector::SOURCE) + 1);
            if ($matchId < 1) {
                continue;
            }

            try {
                $providerMatch = $connector->fetchMatchData(
                    $matchId,
                    max(2, min(10, (int) config('imports.openligadb.live_timeout', 5))),
                );
                $score = $connector->liveScoreUpdate($providerMatch);
                if ($score === null) {
                    continue;
                }

                $changed = $match->status !== $score['status']
                    || $match->home_score !== $score['home_score']
                    || $match->away_score !== $score['away_score']
                    || $match->ht_home_score !== $score['ht_home_score']
                    || $match->ht_away_score !== $score['ht_away_score'];

                if (! $changed) {
                    continue;
                }

                $match->forceFill([
                    ...$score,
                    'last_synced_at' => now()->utc(),
                ])->saveQuietly();
                $updated++;
                if ($score['status'] === 'FINISHED') {
                    $finishedMatchIds[] = $match->id;
                }
            } catch (Throwable $exception) {
                $failures++;
                Log::warning('OpenLigaDB live match refresh failed.', [
                    'match_id' => $match->id,
                    'provider_match_id' => $matchId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($finishedMatchIds !== []) {
            $settlement = app(PredictionSettlementService::class);
            foreach ($finishedMatchIds as $finishedMatchId) {
                $settlement->settleFinishedMatch((int) $finishedMatchId);
            }
        }

        $this->info(sprintf(
            'OpenLigaDB live : %d match(s) vérifié(s), %d score(s)/statut(s) actualisé(s), %d erreur(s).',
            $matches->count(),
            $updated,
            $failures,
        ));

        return $failures > 0 && $updated === 0 ? self::FAILURE : self::SUCCESS;
    }
}
