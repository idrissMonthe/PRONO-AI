<?php

namespace App\Console\Commands;

use App\Models\ImportRun;
use App\Services\Import\MultiSourceImporter;
use App\Services\Import\TheSportsDbConnector;
use Illuminate\Console\Command;
use Throwable;

class ImportTheSportsDbLeaguesCommand extends Command
{
    protected $signature = 'oracle:import-thesportsdb-leagues
                            {--league=* : Codes internes, ex. EL1, EL2, SB, FL2 (défaut : tous)}
                            {--refresh : Retélécharge les tours au lieu du cache local}
                            {--dry-run : Simule sans écrire en base}';

    protected $description = 'Importe le calendrier des matchs à venir (League One, League Two, Serie B, Ligue 2) depuis TheSportsDB';

    public function handle(MultiSourceImporter $importer): int
    {
        if (! config('imports.thesportsdb.enabled', false)) {
            $this->warn('Source TheSportsDB désactivée (THESPORTSDB_ENABLED=false).');

            return self::SUCCESS;
        }

        $connector = TheSportsDbConnector::fromConfig();
        $plan = $connector->fixturePlan(array_filter((array) $this->option('league')) ?: null);

        if ($plan === []) {
            $this->error('Aucun championnat configuré pour TheSportsDB (fixture_leagues).');

            return self::FAILURE;
        }

        $run = ImportRun::begin(TheSportsDbConnector::SOURCE, 'league-fixtures', [
            'leagues' => array_column($plan, 'key'),
            'dry_run' => (bool) $this->option('dry-run'),
        ]);

        $records = [];
        $failures = [];

        foreach ($plan as $entry) {
            try {
                $events = $connector->fetchLeagueFixtures(
                    $entry,
                    (bool) $this->option('refresh'),
                    function (int $round, int $count) use ($entry): void {
                        $this->line("  · {$entry['key']} tour {$round} : {$count} match(s)");
                    }
                );
                $records = array_merge($records, $events);
                $this->line("· {$entry['key']} : ".count($events).' match(s) à venir');
            } catch (Throwable $exception) {
                $failures[] = $exception->getMessage();
                $this->warn('⚠️  '.$exception->getMessage());
            }
        }

        if ($records === []) {
            $run->finish('failed', ['received' => 0], implode(' | ', $failures) ?: 'Aucun match à venir récupéré.');

            return self::FAILURE;
        }

        try {
            $counters = $importer->import($run, $records, (bool) $this->option('dry-run'));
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

        return $status === 'success' ? self::SUCCESS : self::FAILURE;
    }
}
