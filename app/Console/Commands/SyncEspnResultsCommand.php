<?php

namespace App\Console\Commands;

use App\Services\FootballData\EspnLiveScoresService;
use App\Services\FootballData\EspnResultSyncService;
use App\Services\Montante\MontanteTicketService;
use App\Services\Prediction\PredictionSettlementService;
use Illuminate\Console\Command;

/**
 * Écrit en base les scores finaux lus sur le scoreboard public d'ESPN.
 *
 * Plusieurs sources de calendrier (football-data-uk, TheSportsDB,
 * openfootball) ne publient jamais le résultat d'une rencontre. Sans ce
 * passage, ces matchs restaient « SCHEDULED » : les verdicts des coupons
 * Montante restaient « En attente » et l'apprentissage n'avait aucune jambe
 * réglée à lire. Seules les rencontres non clôturées sont mises à jour.
 */
class SyncEspnResultsCommand extends Command
{
    protected $signature = 'oracle:sync-espn-results
        {--days=2 : Jours en arrière à rattraper (1 à 7)}
        {--dry-run : Interroge quand même ESPN et affiche les scores sans rien écrire en base (ni match, ni règlement, ni cache)}';

    protected $description = 'Clôture avec ESPN les rencontres dont la source ne fournit pas le score final.';

    public function handle(EspnResultSyncService $service): int
    {
        if (! app(EspnLiveScoresService::class)->enabled()) {
            $this->info('ESPN est désactivé : aucun score relu.');

            return self::SUCCESS;
        }

        $days = max(1, min(7, (int) $this->option('days')));
        $dryRun = (bool) $this->option('dry-run');
        $result = $service->sync($days, [], $dryRun);

        foreach ($result['matches'] as $row) {
            $this->line("{$row['home']} – {$row['away']} : {$row['home_score']}–{$row['away_score']} (ESPN)");
        }

        if (! $dryRun && $result['updated'] > 0) {
            app(PredictionSettlementService::class)->settleFinishedPredictions();
            app(MontanteTicketService::class)->settlePending();
        }

        if ($result['updated'] === 0 && $result['matches'] === [] && $result['errors'] === []) {
            $this->info('Aucune rencontre ouverte dans les championnats couverts par ESPN.');
        }

        $this->info($dryRun
            ? "{$result['updated']} rencontre(s) auraient été clôturées."
            : "{$result['updated']} rencontre(s) clôturée(s) avec un score ESPN.");

        return self::SUCCESS;
    }
}
