<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Models\ImportRun;
use App\Models\League;
use App\Services\FootballData\FootballDataService;
use App\Services\Import\TheSportsDbConnector;
use Illuminate\Console\Command;
use Throwable;

/**
 * Complète les heures de coup d'envoi inconnues (00:00) avec TheSportsDB.
 *
 * La source publie un horodatage UTC ; une heure déjà connue n'est jamais
 * remplacée, une rencontre déplacée d'un jour n'est jamais déplacée par
 * cette commande, et un match sans heure publiée reste à 00:00.
 */
class SyncTheSportsDbKickoffsCommand extends Command
{
    protected $signature = 'oracle:sync-thesportsdb-kickoffs
                            {--league=* : Code de compétition interne, ex. ELC (défaut : toutes)}
                            {--refresh : Retélécharge les journées au lieu du cache local}
                            {--dry-run : Simule sans écrire en base}';

    protected $description = 'Complète les heures de coup d\'envoi inconnues avec les horaires UTC de TheSportsDB';

    public function handle(FootballDataService $footballData): int
    {
        if (! config('imports.thesportsdb.enabled', false)) {
            $this->warn('Source TheSportsDB désactivée (THESPORTSDB_ENABLED=false).');

            return self::SUCCESS;
        }

        $connector = TheSportsDbConnector::fromConfig();
        $plan = $connector->plan(array_filter((array) $this->option('league')) ?: null);

        if ($plan === []) {
            $this->error('Aucune compétition configurée pour TheSportsDB.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $run = ImportRun::begin(TheSportsDbConnector::SOURCE, 'kickoff-times', [
            'leagues' => array_column($plan, 'key'),
            'dry_run' => $dryRun,
        ]);

        $counters = [
            'received' => 0,
            'updated' => 0,
            'skipped' => 0,
            'rejected' => 0,
            'metadata' => [
                'already_known' => 0,
                'without_match' => [],
                'date_shifted' => [],
                'unknown_teams' => [],
            ],
        ];

        $failures = [];

        foreach ($plan as $entry) {
            $league = League::where('code', $entry['key'])->first();
            if (! $league) {
                $failures[] = "Compétition {$entry['key']} absente de la base.";

                continue;
            }

            try {
                $events = $connector->fetchKickoffs($entry, null, (bool) $this->option('refresh'));
            } catch (Throwable $exception) {
                $failures[] = $exception->getMessage();
                $this->warn('⚠️  '.$exception->getMessage());

                continue;
            }

            $this->line("· {$entry['key']} : ".count($events).' horaire(s) publié(s)');

            foreach ($events as $event) {
                $counters['received']++;

                $home = $footballData->findKnownTeam($event['home'], $league, false, false);
                $away = $footballData->findKnownTeam($event['away'], $league, false, false);
                if (! $home || ! $away) {
                    // Une équipe inconnue n'est jamais créée depuis un horaire.
                    $counters['rejected']++;
                    if (count($counters['metadata']['unknown_teams']) < 50) {
                        $counters['metadata']['unknown_teams'][] = [
                            'fixture' => $event['home'].' - '.$event['away'],
                            'home' => $home?->name,
                            'away' => $away?->name,
                        ];
                    }

                    continue;
                }

                $candidates = FootballMatch::where('league_id', $league->id)
                    ->where('home_team_id', $home->id)
                    ->where('away_team_id', $away->id)
                    ->whereBetween('match_date_utc', [
                        $event['kickoff_utc']->startOfDay()->subDay(),
                        $event['kickoff_utc']->endOfDay()->addDay(),
                    ])
                    ->get();

                if ($candidates->isEmpty()) {
                    if (count($counters['metadata']['without_match']) < 50) {
                        $counters['metadata']['without_match'][] = [
                            'fixture' => $home->name.' - '.$away->name,
                            'kickoff' => $event['kickoff_utc']->toIso8601String(),
                        ];
                    }

                    continue;
                }

                $sameDay = $candidates->first(
                    fn (FootballMatch $match): bool => $match->match_date_utc->startOfDay()->equalTo($event['kickoff_utc']->startOfDay())
                );

                if (! $sameDay) {
                    // Rencontre déplacée d'un jour dans la source : l'heure
                    // ne s'applique pas à la date stockée, elle n'est pas
                    // écrite et la date n'est pas déplacée.
                    if (count($counters['metadata']['date_shifted']) < 50) {
                        $counters['metadata']['date_shifted'][] = [
                            'match_id' => $candidates->first()->id,
                            'stored' => $candidates->first()->match_date_utc->toIso8601String(),
                            'published' => $event['kickoff_utc']->toIso8601String(),
                        ];
                    }

                    continue;
                }

                if ($sameDay->status !== 'SCHEDULED'
                    || $sameDay->match_date_utc->format('H:i:s') !== '00:00:00') {
                    $counters['metadata']['already_known']++;

                    continue;
                }

                if ($dryRun) {
                    $counters['updated']++;

                    continue;
                }

                $sameDay->forceFill(['match_date_utc' => $event['kickoff_utc']])->saveQuietly();
                $counters['updated']++;
            }
        }

        $status = $failures === [] ? 'success' : 'partial';
        $run->finish($status, [
            'received' => $counters['received'],
            'updated' => $counters['updated'],
            'skipped' => $counters['skipped'],
            'rejected' => $counters['rejected'],
            'metadata' => $counters['metadata'],
        ], $failures === [] ? null : implode(' | ', $failures));

        $this->table(
            ['Publiés', 'Heures écrites', 'Déjà connues', 'Sans match', 'Équipes inconnues', 'Jour décalé'],
            [[
                $counters['received'],
                $counters['updated'],
                $counters['metadata']['already_known'],
                count($counters['metadata']['without_match']),
                count($counters['metadata']['unknown_teams']),
                count($counters['metadata']['date_shifted']),
            ]]
        );

        return $status === 'success' ? self::SUCCESS : self::FAILURE;
    }
}
