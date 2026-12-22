<?php

namespace App\Console\Commands;

use App\Services\Odds\BzzoiroOddsService;
use Illuminate\Console\Command;

class SyncBzzoiroOddsCommand extends Command
{
    protected $signature = 'oracle:sync-bzzoiro-odds
                                {--date-from= : Date de début Y-m-d}
                                {--date-to= : Date de fin Y-m-d}
                                {--dry-run : Mesure le rapprochement sans écrire en base}';

    protected $description = 'Synchronise les cotes consensus Bzzoiro (optionnel, clé BZZOIRO_API_KEY requise).';

    public function handle(BzzoiroOddsService $service): int
    {
        if (blank((string) config('services.bzzoiro.api_key'))) {
            $this->warn('BZZOIRO_API_KEY absente : aucune cote Bzzoiro importée.');
            $this->line('Ajoutez la clé dans .env pour activer cette source optionnelle.');

            return self::SUCCESS;
        }

        if (! (bool) config('services.bzzoiro.enabled', true)) {
            $this->warn('Bzzoiro désactivé (BZZOIRO_ENABLED=false) : aucune cote importée.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->warn('Mode DRY-RUN : appels Bzzoiro réels, aucune écriture en base.');
        }

        $result = $service->sync(
            $this->option('date-from'),
            $this->option('date-to'),
            (bool) $this->option('dry-run')
        );

        if (($result['skipped'] ?? null) !== null) {
            $this->warn('Synchronisation Bzzoiro ignorée : '.$result['skipped'].'.');

            return self::SUCCESS;
        }

        $this->table(['Indicateur', 'Valeur'], [
            ['Événements reçus', $result['events'] ?? 0],
            ['Matchs rapprochés', $result['matched'] ?? 0],
            ['Matchs non rapprochés', $result['unmatched'] ?? 0],
            ['Nouveaux snapshots', $result['snapshots'] ?? 0],
            ['Erreurs', $result['failed'] ?? 0],
        ]);

        if (! empty($result['markets'])) {
            $this->line('Répartition par marché :');
            foreach ($result['markets'] as $market => $count) {
                $this->line("  - {$market} : {$count}");
            }
        }

        if (! empty($result['errors'])) {
            foreach (array_slice($result['errors'], 0, 5) as $error) {
                $this->warn('Erreur : '.$error);
            }
        }

        return self::SUCCESS;
    }
}
