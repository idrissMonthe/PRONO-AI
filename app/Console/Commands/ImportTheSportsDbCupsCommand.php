<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Models\ImportRun;
use App\Services\Import\MultiSourceImporter;
use App\Services\Import\TheSportsDbConnector;
use Illuminate\Console\Command;
use Throwable;

class ImportTheSportsDbCupsCommand extends Command
{
    protected $signature = 'oracle:import-thesportsdb-cups
                            {--league=* : Codes de coupe interne, ex. CDR ou CI (défaut : toutes)}
                            {--refresh : Retélécharge tous les tours au lieu du cache local}
                            {--live : Ne relit que les tours avec un match en direct ou dont le coup d\'envoi vient de passer}
                            {--dry-run : Simule sans écrire en base}';

    protected $description = 'Importe le calendrier des coupes nationales (Copa del Rey, Coppa Italia, Türkiye Kupası, Greek Football Cup) depuis TheSportsDB';

    public function handle(MultiSourceImporter $importer): int
    {
        if (! config('imports.thesportsdb.enabled', false)) {
            $this->warn('Source TheSportsDB désactivée (THESPORTSDB_ENABLED=false).');

            return self::SUCCESS;
        }

        $connector = TheSportsDbConnector::fromConfig();
        $plan = $connector->cupPlan(array_filter((array) $this->option('league')) ?: null);

        if ($plan === []) {
            $this->error('Aucune coupe configurée pour TheSportsDB.');

            return self::FAILURE;
        }

        $liveOnly = (bool) $this->option('live');
        if ($liveOnly) {
            $codes = array_column($plan, 'key');
            $now = now('UTC');
            $pending = FootballMatch::query()
                ->whereHas('league', fn ($query) => $query->whereIn('code', $codes))
                ->where(function ($query) use ($now): void {
                    $query->whereIn('status', ['LIVE', 'PAUSED'])
                        ->orWhere(function ($query) use ($now): void {
                            $query->where('status', 'SCHEDULED')
                                ->whereBetween('match_date_utc', [$now->copy()->subHours(4), $now->copy()->addMinutes(5)]);
                        });
                })
                ->exists();

            if (! $pending) {
                $this->info('Aucun match de coupe en direct ou proche du coup d\'envoi à rafraîchir.');

                return self::SUCCESS;
            }
        }

        $dryRun = (bool) $this->option('dry-run');
        $run = ImportRun::begin(TheSportsDbConnector::SOURCE, 'cup-fixtures', [
            'cups' => array_column($plan, 'key'),
            'live_only' => $liveOnly,
            'dry_run' => $dryRun,
        ]);

        $records = [];
        $failures = [];

        foreach ($plan as $entry) {
            try {
                $events = $connector->fetchCupFixtures(
                    $entry,
                    (bool) $this->option('refresh'),
                    function (int $round, int $count) use ($entry): void {
                        $this->line("  · {$entry['key']} tour {$round} : {$count} match(s)");
                    },
                    $liveOnly
                );
                $records = array_merge($records, $events);
                $this->line("· {$entry['key']} : ".count($events).' match(s)');
            } catch (Throwable $exception) {
                $failures[] = $exception->getMessage();
                $this->warn('⚠️  '.$exception->getMessage());
            }
        }

        if ($records === []) {
            $run->finish('failed', ['received' => 0], implode(' | ', $failures) ?: 'Aucun match de coupe récupéré.');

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

        return $status === 'success' ? self::SUCCESS : self::FAILURE;
    }
}
