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
                            {--cup=* : Codes de coupe interne, ex. TDP (défaut : toutes)}
                            {--date-from= : Début de fenêtre Y-m-d (défaut : hier)}
                            {--date-to= : Fin de fenêtre Y-m-d (défaut : aujourd\'hui + 10 jours)}
                            {--dry-run : Simule sans écrire en base}';

    protected $description = 'Importe le calendrier des coupes publiées par l’API ESPN (ex. Taça de Portugal).';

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

        foreach ($plan as $entry) {
            try {
                $events = $connector->fetchFixtures(
                    $entry,
                    $this->option('date-from'),
                    $this->option('date-to')
                );
                $records = array_merge($records, $events);
                $this->line("· {$entry['key']} : ".count($events).' match(s)');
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
