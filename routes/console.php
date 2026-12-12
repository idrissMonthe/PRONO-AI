<?php

use App\Console\Commands\GenerateParlaysCommand;
use App\Console\Commands\ImportFootballDataUkCommand;
use App\Console\Commands\ImportOpenFootballWorldCommand;
use App\Console\Commands\ImportOpenLigaDbCommand;
use App\Console\Commands\SyncOpenLigaDbLiveCommand;
use App\Console\Commands\SyncMatchesCommand;
use App\Console\Commands\TrainPredictionModelCommand;
use App\Console\Commands\GeneratePredictionsCommand;
use App\Console\Commands\SyncOddsCommand;
use App\Console\Commands\SyncFootballDataUkFixturesCommand;
use App\Console\Commands\SyncLiveScoresCommand;
use App\Console\Commands\SyncTheSportsDbKickoffsCommand;
use App\Console\Commands\SyncApiFootballCommand;
use App\Console\Commands\SettlePredictionsCommand;
use App\Console\Commands\MonitorOracleCommand;
use App\Console\Commands\EvaluatePredictionPerformanceCommand;
use App\Console\Commands\UpdateOddsMovementCommand;
use App\Console\Commands\RecalculateQualityCommand;
use App\Console\Commands\ReportForwardPredictionBacktestCommand;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ─────────────────────────────────────────────────────────────────────────────
// ORACLE FOOT — Tâches planifiées
// Fuseau horaire : Africa/Douala (UTC+1)
//
// Sur un hébergement mutualisé (DOM Cloud Free), les processus détachés sont
// tués : `SCHEDULER_RUN_IN_BACKGROUND=false` exécute alors chaque tâche dans le
// processus de `schedule:run`. En local/Docker, la valeur par défaut reste true.
// ─────────────────────────────────────────────────────────────────────────────

$runInBackground = (bool) config('services.scheduler.run_in_background', true);

/**
 * Applique `runInBackground()` uniquement si l'hébergeur l'autorise.
 */
$task = function (Event $event) use ($runInBackground): Event {
    if ($runInBackground) {
        $event->runInBackground();
    }

    return $event;
};

/**
 * Génération déclenchée dans la foulée d'un import de calendrier.
 *
 * Le cron de quinze minutes laisse passer jusqu'à 15 min : un match importé
 * peu avant son coup d'envoi pouvait ainsi rester sans pronostic officiel.
 * Le verrou évite de doubler une génération déjà en cours (cron ou autre
 * import simultané) : la suivante reprendra le travail restant.
 */
$generatePredictionsAfterImport = function (): void {
    $lock = Cache::lock('oracle:generate-predictions.after-import', 900);

    if (! $lock->get()) {
        Log::info('oracle:generate-predictions (post-import) ignoré : une génération est déjà en cours.');

        return;
    }

    try {
        $exitCode = Artisan::call(GeneratePredictionsCommand::class);
        Log::info('oracle:generate-predictions (post-import) terminé', [
            'exit_code' => $exitCode,
            'output' => mb_substr(trim(Artisan::output()), 0, 2000),
        ]);
    } catch (Throwable $exception) {
        // L'import reste réussi : la génération sera retentée par le cron.
        Log::error('oracle:generate-predictions (post-import) échoué', [
            'exception' => $exception->getMessage(),
        ]);
    } finally {
        $lock->release();
    }
};

// Synchronisation quotidienne des matchs football-data.org
// 3 fois par jour pour capturer les mises à jour de statuts et d'horaires
$task(Schedule::command(SyncMatchesCommand::class)
    ->dailyAt('06:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-sync.log'));

// The Odds API : 3 passages par jour (08:00, 14:00, 20:00). Un run coûte
// 18 crédits (6 compétitions × 3 marchés × 1 région), soit 54 crédits/jour
// ≈ 1 620/mois : compatible avec le plan 20K, mais l'offre gratuite (500)
// n'en couvre que ~27 runs, soit moins d'un par jour (la cadence de 30 min
// en brûlait ~26 000).
// La tâche ne s'exécute que si THE_ODDS_API_ENABLED=true.
$task(Schedule::command(SyncOddsCommand::class)
    ->cron('0 8,14,20 * * *')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('services.the_odds_api.enabled', false))
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-odds.log'));

// Cotes 1N2 des matchs à venir, sans clé ni quota : `fixtures.csv` est publié
// le vendredi après-midi et le mardi midi (heure de Londres). Deux passages
// quotidiens couvrent les deux publications et gardent les prix frais.
$task(Schedule::command(SyncFootballDataUkFixturesCommand::class)
    ->cron('30 13,18 * * *')
    ->timezone('Europe/London')
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-odds-fixtures.log'));

// Calendrier du Championship 2026-27 (openfootball/england) : le fichier
// contient les 552 rencontres de la saison, jouées et à venir. Un passage
// quotidien alimente les matchs futurs, puis leurs pronostics sont générés.
$task(Schedule::command(ImportOpenFootballWorldCommand::class, ['--league' => ['championship-2026-27']])
    ->dailyAt('04:40')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-openfootball.log'));

// Calendriers récents et historiques des ligues européennes sous-couvertes.
$europeanCurrentSchedules = [
    'belgium-pro-2026-27', 'netherlands-eredivisie-2026-27', 'portugal-primeira-liga-2026-27',
];
$task(Schedule::command(ImportOpenFootballWorldCommand::class, ['--league' => $europeanCurrentSchedules])
    ->dailyAt('04:50')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-european-leagues.log'));

// OpenLigaDB apporte le calendrier de 2. Bundesliga et ses scores officiels.
$task(Schedule::command(ImportOpenLigaDbCommand::class)
    ->dailyAt('05:10')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-openligadb.log'));

// TheSportsDB complète les heures absentes du calendrier OpenFootball. Cette
// tâche passe après l'import du calendrier et ne déplace jamais un match d'un
// jour ni ne remplace une heure déjà connue.
$task(Schedule::command(SyncTheSportsDbKickoffsCommand::class, ['--league' => ['ELC']])
    ->dailyAt('05:30')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('imports.thesportsdb.enabled', false))
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-thesportsdb.log'));

// Résultats des divisions non couvertes par football-data.org (Eredivisie,
// Primeira Liga, Pro League, Süper Lig, Super League) : le fichier de
// résultats de Football-Data.co.uk est réimporté chaque soir pour que ces
// rencontres passent de « programmées » à « terminées » avec leur score.
$task(Schedule::command(ImportFootballDataUkCommand::class, ['--season' => ['2627']])
    ->dailyAt('22:15')
    ->timezone('Europe/London')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-football-data-uk.log'));

$task(Schedule::command(UpdateOddsMovementCommand::class)
    ->everyTenMinutes()
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-odds-movement.log'));

// Fait décroître la qualité lorsque les sources ou les cotes deviennent anciennes.
$task(Schedule::command(RecalculateQualityCommand::class)
    ->hourly()
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-quality.log'));

// Scores et statuts live : un appel par minute, côté serveur.
$task(Schedule::command(SyncLiveScoresCommand::class)
    ->everyMinute()
    ->timezone('Africa/Douala')
    // Verrou court : un conteneur tué ne bloque pas le live pendant 24 h.
    ->withoutOverlapping(5))
    ->appendOutputTo(storage_path('logs/oracle-live.log'));

// Scores OpenLigaDB des matchs proches du coup d'envoi : une requête par
// rencontre toutes les deux minutes, avec un plafond prudent pour respecter
// la limite publique du fournisseur.
$task(Schedule::command(SyncOpenLigaDbLiveCommand::class)
    ->everyTwoMinutes()
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('imports.openligadb.enabled', false))
    ->withoutOverlapping(3))
    ->appendOutputTo(storage_path('logs/oracle-openligadb-live.log'));

// API-Football : une requête live globale toutes les 30 minutes pour rester
// sous le quota gratuit de 100 requêtes/jour.
// Option booléenne : passer un tableau associatif produisait `--live=1`,
// que Symfony refuse (l'option n'accepte aucune valeur).
$task(Schedule::command(SyncApiFootballCommand::class, ['--live'])
    ->everyThirtyMinutes()
    ->timezone('Africa/Douala')
    // Sans clé API le fournisseur ne peut rien renvoyer : ne pas l'appeler
    // évite une alerte critique toutes les 30 minutes.
    ->when(fn (): bool => filled(config('services.api_football.api_key')))
    ->withoutOverlapping(20))
    ->appendOutputTo(storage_path('logs/oracle-api-football-live.log'));

// Fixtures complémentaires (CAN, compétitions internationales, championnats
// non couverts par football-data.org) : synchronisation quotidienne séparée
// du flux live.
$task(Schedule::command(SyncApiFootballCommand::class)
    ->dailyAt('06:30')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => filled(config('services.api_football.api_key')))
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-api-football.log'));

$task(Schedule::command(SettlePredictionsCommand::class)
    ->everyTenMinutes()
    ->timezone('Africa/Douala')
    ->withoutOverlapping(15))
    ->appendOutputTo(storage_path('logs/oracle-settlement.log'));

$task(Schedule::command(MonitorOracleCommand::class)
    ->everyTenMinutes()
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-monitor.log'));

// Entraîne chaque composante Python (Dixon-Coles, Elo et spécialistes) sur l'historique actualisé.
$task(Schedule::command(TrainPredictionModelCommand::class)
    ->dailyAt('23:55')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-training.log'));

$task(Schedule::command(EvaluatePredictionPerformanceCommand::class)
    ->dailyAt('00:10')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-performance.log'));

// Évaluation prospective figée depuis le 12/12/2026 : uniquement les
// snapshots de probabilités et de cotes enregistrés avant les coups d'envoi.
$task(Schedule::command(ReportForwardPredictionBacktestCommand::class)
    ->dailyAt('00:20')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-forward-backtest.log'));

$task(Schedule::command(GeneratePredictionsCommand::class)
    ->everyFifteenMinutes()
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-predictions.log'));

$task(Schedule::command(SyncMatchesCommand::class)
    ->dailyAt('12:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-sync.log'));

$task(Schedule::command(SyncMatchesCommand::class)
    ->dailyAt('18:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-sync.log'));

// Génération quotidienne des combinés (après la sync du matin)
$task(Schedule::command(GenerateParlaysCommand::class)
    ->dailyAt('07:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-parlays.log'));

// ─────────────────────────────────────────────────────────────────────────────
// Windows Task Scheduler (développement local)
// Dans PowerShell Admin, exécuter :
//
//   $trigger = New-ScheduledTaskTrigger -RepetitionInterval (New-TimeSpan -Minutes 1) -Once -At (Get-Date)
//   $action  = New-ScheduledTaskAction -Execute "php" -Argument "c:\Users\Idriss Monthe\Desktop\PronoIA\artisan schedule:run" -WorkingDirectory "c:\Users\Idriss Monthe\Desktop\PronoIA"
//   Register-ScheduledTask -Action $action -Trigger $trigger -TaskName "OracleFootScheduler" -RunLevel Highest
//
// Pour production Linux/Mac ou DOM Cloud (cron utilisateur, voir
// deployment/domcloud/README.md) :
//   * * * * * cd ~/public_html && php artisan schedule:run >> ~/logs/scheduler.log 2>&1
// ─────────────────────────────────────────────────────────────────────────────
