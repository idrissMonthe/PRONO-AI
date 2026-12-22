<?php

namespace App\Console\Commands;

use App\Models\SystemAlert;
use App\Services\FootballData\EspnResultSyncService;
use App\Services\FootballData\FootballDataService;
use App\Services\FootballData\ScoreSourceStatusService;
use App\Services\Montante\MontanteTicketService;
use App\Services\Prediction\PredictionSettlementService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

class SyncLiveScoresCommand extends Command
{
    protected $signature = 'oracle:sync-live-scores {--days-back=1 : Nombre de jours à rattraper avant aujourd\'hui (1 à 14)}';
    protected $description = 'Actualise les statuts et scores récents depuis football-data.org, avec repli ESPN par compétition.';

    public function handle(FootballDataService $service, EspnResultSyncService $fallback): int
    {
        // Fenêtre glissante : un match qui se termine après minuit, ou dont
        // le score n'était pas encore publié, doit être actualisé le
        // lendemain. Le passage quotidien de rattrapage utilise
        // `--days-back=7` pour récupérer les jours manqués sans alourdir
        // l'appel toutes les minutes.
        $daysBack = max(1, min(14, (int) $this->option('days-back')));
        $now = Carbon::now('Africa/Douala');

        $primaryError = null;
        $imported = 0;
        $coveredCompetitions = [];
        try {
            $result = $service->syncFromFootballDataOrg(
                $now->copy()->subDays($daysBack)->toDateString(),
                $now->copy()->addDay()->toDateString()
            );
            $imported = (int) ($result['imported'] ?? 0);
            // Compétitions réellement couvertes par l'abonnement : une
            // compétition hors plan (ex. EL) passe tout de suite au repli.
            $coveredCompetitions = array_values(array_diff(
                (array) ($result['competitions'] ?? []),
                (array) ($result['unavailable_competitions'] ?? [])
            ));
        } catch (Throwable $exception) {
            $primaryError = $exception->getMessage();
        }

        // Repli par compétition : ESPN ne relit que les compétitions mappées
        // dans `services.espn_live.leagues` qui ne viennent pas d'être
        // traitées par football-data.org.
        $fallbackResult = $fallback->sync(
            $daysBack,
            $primaryError === null ? $coveredCompetitions : []
        );
        $fallbackUpdated = (int) ($fallbackResult['updated'] ?? 0);

        // État par compétition pour le Centre de diagnostic : source
        // principale réellement couvrante et activité du repli ESPN.
        app(ScoreSourceStatusService::class)->markRun(
            $primaryError === null,
            $coveredCompetitions,
            (array) config('services.football_data.competitions', []),
            array_keys((array) config('services.espn_live.leagues', [])),
            $primaryError
        );

        app(PredictionSettlementService::class)->settleFinishedPredictions();
        if ($fallbackUpdated > 0) {
            app(MontanteTicketService::class)->settlePending();
        }

        if ($primaryError === null) {
            SystemAlert::resolve('provider.football-data.org.live_stale');
            $this->info("Scores live actualisés : {$imported} match(s) par football-data.org, {$fallbackUpdated} par le repli ESPN.");
            return self::SUCCESS;
        }

        $fallbackWorks = ($fallbackResult['available'] ?? false) && empty($fallbackResult['errors']);
        if ($fallbackWorks) {
            SystemAlert::raise(
                'provider.football-data.org.live_stale',
                'football-data.org est indisponible ; les scores sont relus par le repli ESPN : '.$primaryError,
                'warning',
                'football-data.org'
            );
            $this->warn("football-data.org indisponible ({$primaryError}) : repli ESPN, {$fallbackUpdated} match(s) clôturé(s).");
            return self::SUCCESS;
        }

        SystemAlert::raise(
            'provider.football-data.org.live_stale',
            'Les scores live ne peuvent plus être actualisés : '.$primaryError,
            'critical',
            'football-data.org'
        );
        $this->error($primaryError);

        return self::FAILURE;
    }
}
