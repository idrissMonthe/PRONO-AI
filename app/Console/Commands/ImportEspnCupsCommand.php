<?php

namespace App\Console\Commands;

use App\Models\ImportRun;
use App\Services\Import\EspnCupConnector;
use App\Services\Import\MultiSourceImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportEspnCupsCommand extends Command
{
    protected $signature = 'oracle:import-espn-cups
                            {--cup=* : Codes de coupe interne, ex. TDP, CDF (défaut : toutes)}
                            {--date-from= : Début de fenêtre Y-m-d (défaut : hier)}
                            {--date-to= : Fin de fenêtre Y-m-d (défaut : aujourd\'hui + 10 jours)}
                            {--include-history : Ajoute les dates historiques configurées pour la coupe}
                            {--dry-run : Simule sans écrire en base}';

    protected $description = 'Importe le calendrier des coupes publiées par l’API ESPN (Taça de Portugal, Coupe de France).';

    public function handle(MultiSourceImporter $importer): int
    {
        if (! config('imports.espn_cups.enabled', true)) {
            $this->warn('Source ESPN désactivée (ESPN_CUPS_ENABLED=false).');

            return self::SUCCESS;
        }

        $connector = EspnCupConnector::fromConfig();
        $plan = $connector->plan(array_filter((array) $this->option('cup')) ?: null);

        if ($plan === []) {
            $this->error('Aucune coupe configurée pour ESPN.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $run = ImportRun::begin(EspnCupConnector::SOURCE, 'cup-fixtures', [
            'cups' => array_column($plan, 'key'),
            'dry_run' => $dryRun,
        ]);

        $records = [];
        $failures = [];
        $includeHistory = (bool) $this->option('include-history');

        foreach ($plan as $entry) {
            try {
                $fetched = [];

                if ($includeHistory) {
                    $historyDates = array_values(array_unique((array) ($entry['history_dates'] ?? [])));
                    foreach ($historyDates as $date) {
                        foreach ($connector->fetchFixtures($entry, $date, $date) as $event) {
                            $fetched[$event->externalId] = $event;
                        }
                    }
                }

                $events = $connector->fetchFixtures(
                    $entry,
                    $this->option('date-from'),
                    $this->option('date-to')
                );
                foreach ($events as $event) {
                    $fetched[$event->externalId] = $event;
                }

                $fetched = array_values($fetched);
                $records = array_merge($records, $fetched);
                $line = "· {$entry['key']} : ".count($fetched).' match(s)';
                if ($includeHistory) {
                    $line .= ' (dont '.count((array) ($entry['history_dates'] ?? [])).' date(s) historiques)'; 
                }
                $this->line(rtrim($line));
            } catch (Throwable $exception) {
                $failures[] = $exception->getMessage();
                $this->warn('⚠️  '.$exception->getMessage());
            }
        }

        if ($records === []) {
            $run->finish('failed', ['received' => 0], implode(' | ', $failures) ?: 'Aucun match ESPN récupéré.');

            return self::FAILURE;
        }

        try {
            $counters = $importer->import($run, $records, $dryRun);
        } catch (Throwable $exception) {
            $run->finish('failed', ['received' => count($records)], $exception->getMessage());
            $this->error('Import interrompu : '.$exception->getMessage());

            return self::FAILURE;
        }

        $status = $failures === [] ? 'success' : 'partial';
        $run->finish($status, $counters, $failures === [] ? null : implode(' | ', $failures));

        $this->table(
            ['Reçus', 'Importés', 'Mis à jour', 'Rejetés', 'Divergents'],
            [[$counters['received'], $counters['imported'], $counters['updated'], $counters['rejected'], $counters['divergent']]]
        );

        return self::SUCCESS;
    }
}
