<?php

use App\Console\Commands\GenerateParlaysCommand;
use App\Console\Commands\ImportFootballDataUkCommand;
use App\Console\Commands\ImportOpenFootballWorldCommand;
use App\Console\Commands\ImportTheSportsDbCupsCommand;
use App\Console\Commands\ImportEspnCupsCommand;
use App\Console\Commands\ImportTheSportsDbLeaguesCommand;
use App\Console\Commands\ImportOpenLigaDbCommand;
use App\Console\Commands\SyncOpenLigaDbLiveCommand;
use App\Console\Commands\SyncMatchesCommand;
use App\Console\Commands\TrainPredictionModelCommand;
use App\Console\Commands\GeneratePredictionsCommand;
use App\Console\Commands\SyncOddsCommand;
use App\Console\Commands\SyncBzzoiroOddsCommand;
use App\Console\Commands\SyncFootballDataUkFixturesCommand;
use App\Console\Commands\SyncLiveScoresCommand;
use App\Console\Commands\SyncEspnResultsCommand;
use App\Console\Commands\SyncTheSportsDbKickoffsCommand;
use App\Console\Commands\SyncApiFootballCommand;
use App\Console\Commands\SettleParlaysCommand;
use App\Console\Commands\CalibrateEvaluationsCommand;
use App\Console\Commands\MontantePerformanceCommand;
use App\Console\Commands\ProposeMontanteCommand;
use App\Console\Commands\SettlePredictionsCommand;
use App\Console\Commands\MonitorOracleCommand;
use App\Console\Commands\EvaluatePredictionPerformanceCommand;
use App\Console\Commands\UpdateOddsMovementCommand;
use App\Console\Commands\RecalculateQualityCommand;
use App\Console\Commands\OddsSampleCommand;
use App\Console\Commands\ReportForwardPredictionBacktestCommand;
use App\Console\Commands\ReportClvCommand;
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

// The Odds API : un passage par semaine (lundi 08:00). Un run coûte jusqu'à
// 88 crédits (16 sports × 3 marchés + 8 événements × 5 marchés par
// événement), dont les quatre championnats ajoutés (EL1, EL2, SB, FL2),
// UECL et les coupes nationales.
// Le plan gratuit (500 crédits/mois, 381 restants mesurés le 16/12/2026) ne
// supporte pas plus d'un passage par semaine. Les cotes sont ensuite
// utilisées par une nouvelle génération des pronostics : sans elle, les
// prédictions déjà officielles restaient figées sans cotes.
// La tâche ne s'exécute que si THE_ODDS_API_ENABLED=true.
$task(Schedule::command(SyncOddsCommand::class)
    ->weeklyOn(1, '08:00')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('services.the_odds_api.enabled', false))
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-odds.log'));

// Ligue Conférence UEFA : cotes réelles (h2h, totals, spreads) une fois par
// jour, et marchés par événement ciblés pour les pronostics publiés
// (double chance, buts par équipe, BTTS, mi-temps) uniquement pour les matchs
// qui commencent dans les 24 h. Budget plafonné à 18 événements × 1 marché =
// 18 crédits, plus 3 crédits pour /odds, soit 21 crédits par passage de
// journée de compétition. La réserve de 100 crédits reste protégée par le
// garde-fou du service (minimum + coût estimé du passage).
$task(Schedule::command(SyncOddsCommand::class,     [
        '--sport' => ['soccer_uefa_europa_conference_league'],
        '--targeted-event-markets',
        '--event-budget' => 18,
        '--event-horizon-hours' => 24,
    ])
    ->dailyAt('11:00')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('services.the_odds_api.enabled', false))
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-odds-uecl.log'));

// Coupes absentes de fixtures.csv (Coupe de France, EFL Cup) : relevé ciblé
// tous les deux jours, uniquement pour les matchs proches et le marché publié.
// Coût plafonné : 2 sports × 3 marchés + 10 événements × 1 marché = 16 crédits.
$task(Schedule::command(SyncOddsCommand::class, [
        '--sport' => ['soccer_france_coupe_de_france', 'soccer_england_efl_cup'],
        '--targeted-event-markets',
        '--event-budget' => 10,
        '--event-horizon-hours' => 36,
    ])
    ->cron('0 11 */2 * *')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('services.the_odds_api.enabled', false))
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-odds-cups.log'));

// Bzzoiro (optionnel) : cotes consensus gratuites quand BZZOIRO_API_KEY est
// renseignée. Sans clé, la tâche et la commande ne font aucun appel.
// Quatre passages par jour accumulent plusieurs relevés par match (ouverture,
// intermédiaire, clôture) ; environ 100 requêtes par passage, sous la limite
// de 7 500 requêtes/jour de la clé gratuite.
$task(Schedule::command(SyncBzzoiroOddsCommand::class)
    ->cron('10 0,6,12,18 * * *')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('services.bzzoiro.enabled', true)
        && filled((string) config('services.bzzoiro.api_key')))
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-bzzoiro.log'));

// Taça de Portugal, Coupe de France et Conference League : calendrier et
// résultats publiés par l'API ESPN (sans clé). L'UECL n'est couverte par
// aucune autre source de scores (The Odds API ne fournit que les cotes).
$task(Schedule::command(ImportEspnCupsCommand::class, ['--cup' => ['TDP', 'CDF', 'UECL', 'EFLT']])
    ->dailyAt('05:50')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('imports.espn_cups.enabled', true))
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-espn-cups.log'));

// Second passage ESPN en soirée : les résultats des matchs de coupe terminés
// dans l'après-midi sont disponibles sans attendre le lendemain.
$task(Schedule::command(ImportEspnCupsCommand::class, ['--cup' => ['TDP', 'CDF', 'UECL', 'EFLT']])
    ->dailyAt('22:30')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('imports.espn_cups.enabled', true))
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-espn-cups.log'));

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

// Historique 2020-25 des coupes nationales espagnole et italienne : les
// résultats déjà configurés dans openfootball/espana et openfootball/italy
// enrichissent l'historique d'entraînement sans calendrier à venir.
$openFootballCupHistory = [
    'copadelrey-2020-21', 'copadelrey-2021-22', 'copadelrey-2022-23', 'copadelrey-2023-24', 'copadelrey-2024-25',
    'coppa-2020-21', 'coppa-2021-22', 'coppa-2022-23', 'coppa-2023-24', 'coppa-2024-25',
];
$task(Schedule::command(ImportOpenFootballWorldCommand::class, ['--league' => $openFootballCupHistory])
    ->dailyAt('04:55')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('imports.openfootball_world.enabled', false))
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-openfootball-cups.log'));

// Calendrier des coupes absentes des dépôts openfootball (Copa del Rey,
// Coppa Italia) : TheSportsDB fournit les tours publiés, puis les pronostics
// des rencontres à venir sont générés immédiatement.
$task(Schedule::command(ImportTheSportsDbCupsCommand::class, ['--league' => ['CDR', 'CI', 'TRCUP', 'GRCUP']])
    ->dailyAt('05:40')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('imports.thesportsdb.enabled', false))
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-thesportsdb-cups.log'));

// Calendrier des matchs à venir de League One, League Two, Serie B et Ligue 2 :
// Football-Data.co.uk ne publie que quelques jours dans fixtures.csv. Les
// tours restants viennent de TheSportsDB, puis les pronostics sont générés.
$task(Schedule::command(ImportTheSportsDbLeaguesCommand::class)
    ->dailyAt('05:45')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('imports.thesportsdb.enabled', false))
    ->withoutOverlapping())
    ->then($generatePredictionsAfterImport)
    ->appendOutputTo(storage_path('logs/oracle-thesportsdb-leagues.log'));

// Rafraîchit les matchs de coupe en direct (Copa del Rey, Coppa Italia) :
// la source est relue seulement quand un match est LIVE/PAUSED ou vient de
// commencer, pour respecter le quota de la clé publique TheSportsDB.
// Option booléenne : la passer comme clé associative (`'--live' => true`)
// produit `--live=1`, que Symfony refuse. Elle doit être une valeur simple.
$task(Schedule::command(ImportTheSportsDbCupsCommand::class, ['--league' => ['CDR', 'CI', 'TRCUP', 'GRCUP'], '--live'])
    ->everyFiveMinutes()
    ->timezone('Africa/Douala')
    ->when(fn (): bool => (bool) config('imports.thesportsdb.enabled', false))
    ->withoutOverlapping(5))
    ->appendOutputTo(storage_path('logs/oracle-thesportsdb-cups-live.log'));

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

// Rattrapage du matin : les rencontres de la veille sont relues pour passer
// de SCHEDULED à FINISHED, même si le passage du soir a eu lieu avant la fin
// des matchs. Sans lui, les coupons et pronostics restaient en attente.
$task(Schedule::command(ImportFootballDataUkCommand::class, ['--season' => ['2627']])
    ->dailyAt('06:20')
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

// Rattrapage quotidien des résultats sur 7 jours : récupère les matchs dont
// le score n'était pas encore publié ou dont la synchronisation a été coupée.
$task(Schedule::command(SyncLiveScoresCommand::class, ['--days-back' => 7])
    ->dailyAt('06:10')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-live-catchup.log'));

// Clôture ESPN : plusieurs sources (football-data-uk, TheSportsDB,
// openfootball) ne publient jamais le score final. Sans ce passage, les
// verdicts des jambes Montante restaient « En attente » et l'apprentissage
// n'avait aucune jambe réglée à lire.
$task(Schedule::command(SyncEspnResultsCommand::class, ['--days' => 2])
    ->everyFifteenMinutes()
    ->timezone('Africa/Douala')
    ->withoutOverlapping(10))
    ->appendOutputTo(storage_path('logs/oracle-espn-results.log'));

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
    ->when(fn (): bool => ! app(\App\Services\FootballData\ApiFootballService::class)->isPaused())
    ->withoutOverlapping(20))
    ->appendOutputTo(storage_path('logs/oracle-api-football-live.log'));

// Fixtures complémentaires (CAN, compétitions internationales, championnats
// non couverts par football-data.org) : synchronisation quotidienne séparée
// du flux live.
$task(Schedule::command(SyncApiFootballCommand::class)
    ->dailyAt('06:30')
    ->timezone('Africa/Douala')
    ->when(fn (): bool => filled(config('services.api_football.api_key')))
    ->when(fn (): bool => ! app(\App\Services\FootballData\ApiFootballService::class)->isPaused())
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-api-football.log'));

$task(Schedule::command(SettlePredictionsCommand::class)
    ->everyTenMinutes()
    ->timezone('Africa/Douala')
    ->withoutOverlapping(15))
    ->appendOutputTo(storage_path('logs/oracle-settlement.log'));

// Règle les combinés dont tous les matchs sont terminés. Ils restaient tous
// PENDING, donc aucune performance réelle n'était mesurable.
$task(Schedule::command(SettleParlaysCommand::class)
    ->everyTenMinutes()
    ->timezone('Africa/Douala')
    ->withoutOverlapping(15))
    ->appendOutputTo(storage_path('logs/oracle-settlement.log'));

// Propose le coupon Montante du jour automatiquement, même sans visite de
// la page : un seul coupon officiel par date, enregistré dès qu'une
// combinaison vérifiable existe (la commande ne fait rien si le coupon du
// jour est déjà enregistré).
$task(Schedule::command(ProposeMontanteCommand::class)
    ->hourlyAt(20)
    ->between('06:00', '22:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-montante.log'));

// Règle les coupons Montante terminés toutes les 10 minutes (comme les
// combinés) et garde la mesure par palier à jour (strict, élargi, repli).
$task(Schedule::command(MontantePerformanceCommand::class)
    ->everyTenMinutes()
    ->timezone('Africa/Douala')
    ->withoutOverlapping(15))
    ->appendOutputTo(storage_path('logs/oracle-montante-performance.log'));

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

// Suit la taille de l'échantillon de cotes pré-match, vers la cible de 500
// prédictions nécessaires à un test chronologique significatif.
// Compare chaque jour une calibration Platt 1N2 au modèle servi, en fenêtres
// chronologiques. Le candidat n'est enregistré que s'il gagne, et il n'est
// appliqué qu'à cette condition.
$task(Schedule::command(CalibrateEvaluationsCommand::class, ['--min-test' => 30])
    ->dailyAt('00:40')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-calibration.log'));

$task(Schedule::command(OddsSampleCommand::class)
    ->dailyAt('23:30')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-odds-sample.log'));

// Évaluation prospective figée depuis le 12/12/2026 : uniquement les
// snapshots de probabilités et de cotes enregistrés avant les coups d'envoi.
$task(Schedule::command(ReportForwardPredictionBacktestCommand::class)
    ->dailyAt('00:20')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-forward-backtest.log'));

// Suivi CLV : compare les probabilités figées avant le coup d'envoi et la
// sélection publiée à la ligne de clôture 1N2. Aucune donnée modifiée.
$task(Schedule::command(ReportClvCommand::class)
    ->dailyAt('00:30')
    ->timezone('Africa/Douala')
    ->withoutOverlapping())
    ->appendOutputTo(storage_path('logs/oracle-clv.log'));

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
