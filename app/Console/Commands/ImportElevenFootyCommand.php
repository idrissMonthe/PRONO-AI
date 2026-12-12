<?php

namespace App\Console\Commands;

use App\Models\ImportRun;
use App\Services\Import\MultiSourceImporter;
use App\Services\Import\NormalizedMatch;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class ImportElevenFootyCommand extends Command
{
    protected $signature = 'oracle:import-11footy
                            {--file= : JSON produit par ai-service/scripts/prepare_11footy.py, relatif à storage/app}
                            {--dry-run : Simule sans écrire en base}';

    protected $description = 'Importe l’historique Championship et 2. Bundesliga depuis un export 11footy local';

    public function handle(MultiSourceImporter $importer): int
    {
        $relative = trim((string) $this->option('file'));
        if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/') || preg_match('/^[A-Za-z]:/', $relative)) {
            $this->error('Indiquez --file=imports/11footy.json (chemin relatif à storage/app, sans ..).');
            return self::FAILURE;
        }

        $storageRoot = realpath(storage_path('app'));
        $absolute = $storageRoot === false ? false : realpath($storageRoot.DIRECTORY_SEPARATOR.$relative);
        if ($storageRoot === false || $absolute === false
            || ! str_starts_with($absolute, $storageRoot.DIRECTORY_SEPARATOR)
            || ! is_file($absolute)) {
            $this->error("Fichier absent de storage/app/{$relative}.");
            return self::FAILURE;
        }

        try {
            $contents = file_get_contents($absolute);
            if ($contents === false) {
                throw new \RuntimeException('Lecture du fichier impossible.');
            }
            $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            $this->error('JSON invalide : '.$exception->getMessage());
            return self::FAILURE;
        }

        if (($payload['source'] ?? null) !== '11footy'
            || ($payload['licence'] ?? null) !== 'CC BY-NC 4.0'
            || ($payload['attribution'] ?? null) !== '11footy'
            || ! is_array($payload['matches'] ?? null)) {
            $this->error('Métadonnées source/licence/attribution manquantes ou inattendues.');
            return self::FAILURE;
        }

        $records = [];
        foreach ($payload['matches'] as $row) {
            if (! is_array($row) || ! in_array($row['competition_code'] ?? null, ['ELC', 'BL2'], true)
                || ! is_string($row['external_id'] ?? null) || $row['external_id'] === ''
                || ! is_string($row['home_team'] ?? null) || ! is_string($row['away_team'] ?? null)
                || ! isset($row['home_score'], $row['away_score'], $row['kickoff_utc'])) {
                continue;
            }
            try {
                $kickoff = CarbonImmutable::parse((string) $row['kickoff_utc'])->utc();
                $records[] = new NormalizedMatch(
                    source: '11footy',
                    externalId: (string) $row['external_id'],
                    leagueCode: (string) $row['competition_code'],
                    leagueName: (string) $row['competition_name'],
                    country: (string) $row['country'],
                    seasonName: (string) $row['season'],
                    seasonYearStart: (int) $row['season_year_start'],
                    seasonYearEnd: (int) $row['season_year_end'],
                    kickoffUtc: $kickoff,
                    kickoffTimeKnown: (bool) ($row['kickoff_time_known'] ?? false),
                    homeTeam: (string) $row['home_team'],
                    awayTeam: (string) $row['away_team'],
                    homeScore: (int) $row['home_score'],
                    awayScore: (int) $row['away_score'],
                    htHomeScore: isset($row['ht_home_score']) ? (int) $row['ht_home_score'] : null,
                    htAwayScore: isset($row['ht_away_score']) ? (int) $row['ht_away_score'] : null,
                    isNeutralGround: (bool) ($row['is_neutral_ground'] ?? false),
                    round: isset($row['round']) ? (string) $row['round'] : null,
                    metadata: [
                        'stats' => (array) ($row['stats'] ?? []),
                        'players' => (array) ($row['players'] ?? []),
                        'external_team_ids' => (array) ($row['external_team_ids'] ?? []),
                    ],
                    crossLeagueTeamMatch: true,
                );
            } catch (Throwable $exception) {
                $this->warn('Ligne ignorée ('.$exception->getMessage().').');
            }
        }

        if ($records === []) {
            $this->error('Aucun match valide trouvé pour ELC ou BL2.');
            return self::FAILURE;
        }

        $run = ImportRun::begin('11footy', 'ELC,BL2', [
            'file' => $relative,
            'dataset_built_at' => $payload['dataset_built_at'] ?? null,
            'attribution' => '11footy',
            'licence' => 'CC BY-NC 4.0',
            'dry_run' => (bool) $this->option('dry-run'),
        ]);

        try {
            $counters = $importer->import($run, $records, (bool) $this->option('dry-run'));
            $absenceCounters = $importer->importAbsences(
                (array) ($payload['absences'] ?? []),
                (bool) $this->option('dry-run')
            );
            $counters['absence_rows'] = $absenceCounters['imported'];
            $counters['absence_skipped'] = $absenceCounters['skipped'];
            $run->finish('success', $counters);
        } catch (Throwable $exception) {
            $run->finish('failed', ['received' => count($records)], $exception->getMessage());
            $this->error('Import interrompu : '.$exception->getMessage());
            return self::FAILURE;
        }

        $this->table(['Reçus', 'Importés', 'Mis à jour', 'Rejetés', 'Divergents', 'Stats équipe', 'Lignes joueurs', 'Absences reliées'], [[
            $counters['received'], $counters['imported'], $counters['updated'],
            $counters['rejected'], $counters['divergent'], $counters['stats_rows'],
            $counters['player_stats_rows'] ?? 0, $counters['absence_rows'] ?? 0,
        ]]);
        $this->line('Attribution conservée : 11footy (CC BY-NC 4.0).');
        return self::SUCCESS;
    }
}
