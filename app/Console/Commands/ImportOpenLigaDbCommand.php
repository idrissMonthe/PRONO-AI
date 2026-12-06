<?php

namespace App\Console\Commands;

use App\Models\ImportRun;
use App\Services\Import\MultiSourceImporter;
use App\Services\Import\OpenLigaDbConnector;
use Illuminate\Console\Command;
use Throwable;

class ImportOpenLigaDbCommand extends Command
{
    protected $signature = 'oracle:import-openligadb {--dry-run : Simule sans écrire en base}';
    protected $description = 'Importe le calendrier et les résultats de 2. Bundesliga depuis OpenLigaDB';

    public function handle(MultiSourceImporter $importer): int
    {
        $config = (array) config('imports.openligadb', []);
        if (! ($config['enabled'] ?? false)) {
            $this->warn('OpenLigaDB désactivé.');
            return self::SUCCESS;
        }

        $connector = new OpenLigaDbConnector();
        $records = [];
        foreach ((array) ($config['leagues'] ?? []) as $shortcut => $league) {
            foreach ((array) ($league['seasons'] ?? []) as $season) {
                try {
                    $batch = $connector->fetch((string) ($league['shortcut'] ?? $shortcut), (int) $season, $league);
                    $records = array_merge($records, $batch);
                    $this->line("· {$league['name']} {$season}-".((int) $season + 1).': '.count($batch).' match(s)');
                } catch (Throwable $exception) {
                    $this->error($exception->getMessage());
                    return self::FAILURE;
                }
            }
        }
        if ($records === []) {
            $this->error('OpenLigaDB n’a fourni aucun match.');
            return self::FAILURE;
        }

        $run = ImportRun::begin(OpenLigaDbConnector::SOURCE, 'configured-leagues', ['received' => count($records), 'dry_run' => (bool) $this->option('dry-run')]);
        try {
            $counters = $importer->import($run, $records, (bool) $this->option('dry-run'));
            $run->finish('success', $counters);
        } catch (Throwable $exception) {
            $run->finish('failed', ['received' => count($records)], $exception->getMessage());
            $this->error('Import interrompu : '.$exception->getMessage());
            return self::FAILURE;
        }
        $this->table(['Reçus', 'Importés', 'Mis à jour', 'Rejetés'], [[$counters['received'], $counters['imported'], $counters['updated'], $counters['rejected']]]);
        return self::SUCCESS;
    }
}
