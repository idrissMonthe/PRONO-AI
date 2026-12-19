<?php

namespace App\Console\Commands;

use App\Models\SystemAlert;
use App\Services\Odds\TheOddsApiService;
use Illuminate\Console\Command;
use Throwable;

class SyncOddsCommand extends Command
{
    protected $signature = 'oracle:sync-odds
                                {--date-from= : Date de début Y-m-d}
                                {--date-to= : Date de fin Y-m-d}
                                {--dry-run : Mesure la couverture sans écrire en base}
                                {--sport=* : Clé(s) de sport The Odds API à synchroniser (défaut : toutes)}
                                {--basic : Cotes globales uniquement (h2h, totals, spreads), sans les marchés par événement}
                                {--targeted-event-markets : Demande seulement le marché par événement nécessaire au pronostic publié (1 crédit par événement au plus)}
                                {--event-budget= : Nombre maximum de demandes de marchés par événement pour ce passage}
                                {--event-horizon-hours= : Ne demande les marchés par événement que pour les matchs qui commencent dans N heures}';
    protected $description = 'Synchronise les cotes 1N2 réelles depuis The Odds API.';

    public function handle(TheOddsApiService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! (bool) config('services.the_odds_api.enabled', false)) {
            $this->warn('Cotes désactivées (THE_ODDS_API_ENABLED=false) : aucun appel à The Odds API.');
            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn('Mode DRY-RUN : les appels The Odds API restent réels (quota), aucune écriture en base.');
        }

        try {
            $only = array_values(array_filter((array) $this->option('sport')));
            $eventBudgetOption = $this->option('event-budget');
            $eventBudget = is_numeric($eventBudgetOption) ? max(0, (int) $eventBudgetOption) : null;
            $horizonOption = $this->option('event-horizon-hours');
            $eventHorizon = is_numeric($horizonOption) ? max(1, (int) $horizonOption) : null;
            $result = $service->sync(
                $this->option('date-from'),
                $this->option('date-to'),
                $dryRun,
                $only ?: null,
                (bool) $this->option('basic'),
                (bool) $this->option('targeted-event-markets'),
                $eventBudget,
                $eventHorizon
            );

            if (($result['quota_blocked'] ?? false) === true) {
                $message = sprintf(
                    'The Odds API : quota trop bas (%d crédits restants, minimum %d pour préserver la réserve). Synchronisation ignorée.',
                    (int) $result['quota_remaining'],
                    (int) $result['quota_minimum']
                );
                SystemAlert::raise(
                    'provider.the-odds-api.quota_low',
                    $message,
                    'warning',
                    'the-odds-api',
                    [
                        'remaining' => (int) $result['quota_remaining'],
                        'minimum' => (int) $result['quota_minimum'],
                    ]
                );
                $this->warn($message);

                return self::SUCCESS;
            }

            SystemAlert::resolve('provider.the-odds-api.quota_low');

            if ($dryRun) {
                $rows = [];
                foreach (($result['coverage'] ?? []) as $sport => $coverage) {
                    $rows[] = [
                        $sport,
                        $coverage['events'],
                        $coverage['existing_matches'],
                        $coverage['creatable'],
                        $coverage['leagues_missing'],
                        $coverage['seasons_missing'],
                        $coverage['known_clubs'],
                        $coverage['new_clubs'],
                        implode(', ', array_slice($coverage['missing_clubs'] ?? [], 0, 8)),
                    ];
                }
                $this->table(
                    ['Sport', 'Événements', 'Matchs existants', 'Créables', 'Ligues manquantes', 'Saisons manquantes', 'Clubs connus', 'Clubs à créer', 'Clubs à créer (exemples)'],
                    $rows
                );
                $this->table(['Indicateur', 'Valeur'], [
                    ['Événements reçus', $result['received']],
                    ['Matchs existants', $result['matched']],
                    ['Affiches créables', $result['creatable'] ?? 0],
                    ['Matchs non rapprochés', $result['unmatched']],
                    ['Compétitions en erreur', $result['failed'] ?? 0],
                ]);

                return self::SUCCESS;
            }

            if (($result['failed'] ?? 0) === 0) {
                SystemAlert::resolve('provider.the-odds-api.unavailable');
            } else {
                SystemAlert::raise(
                    'provider.the-odds-api.unavailable',
                    'The Odds API ne répond pas pour au moins une compétition.',
                    ($result['failed'] ?? 0) >= count((array) config('services.the_odds_api.sports', [])) ? 'critical' : 'warning',
                    'the-odds-api',
                    ['failed' => $result['failed'], 'errors' => $result['errors'] ?? []]
                );
            }
            $this->table(['Indicateur', 'Valeur'], [
                ['Événements reçus', $result['received']],
                ['Matchs rapprochés', $result['matched']],
                ['Affiches créées', $result['created'] ?? 0],
                ['Snapshots enregistrés', $result['snapshots']],
                ['Matchs non rapprochés', $result['unmatched']],
                ['Compétitions en erreur', $result['failed'] ?? 0],
            ]);
            if (($result['failed'] ?? 0) > 0) {
                $this->warn('Certaines compétitions n’ont pas répondu ; les autres résultats ont été conservés.');
                foreach (($result['errors'] ?? []) as $sport => $error) {
                    $this->line("- {$sport} : {$error}");
                }
            }
            return ($result['failed'] ?? 0) < count((array) config('services.the_odds_api.sports', []))
                ? self::SUCCESS
                : self::FAILURE;
        } catch (Throwable $exception) {
            // cURL recopie l'URL demandée (donc `apiKey`) dans son message :
            // on le masque avant de l'écrire dans l'alerte et dans la console
            // (dont la sortie est redirigée vers storage/logs/oracle-odds.log).
            $message = TheOddsApiService::redactSecrets($exception->getMessage());
            SystemAlert::raise('provider.the-odds-api.unavailable', 'The Odds API est indisponible : '.$message, 'critical', 'the-odds-api');
            $this->error($message);
            return self::FAILURE;
        }
    }
}
