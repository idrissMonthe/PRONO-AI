<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class FixTeamLeaguesCommand extends Command
{
    protected $signature = 'oracle:fix-team-leagues
                            {--dry-run : Affiche le plan et les compteurs sans écrire en base}';

    protected $description = 'Rattache les clubs mal étiquetés à leur ligue réelle et fusionne les doublons créés par le résolveur (Watford, WBA, Norwich, Stoke, Swansea).';

    /**
     * Plan de correction validé :
     * - le club canonique garde son identifiant et absorbe le doublon créé par
     *   le résolveur dans l'autre ligue (mêmes matchs, mêmes statistiques) ;
     * - Watford n'a pas de doublon : seule son étiquette de ligue change.
     *
     * Coventry est volontairement absent : ses matchs 2026-27 sont bien en
     * Premier League, seul son historique Championship est ancien.
     *
     * Burnley, Southampton, West Ham et Wolves sont relégués en 2026-27 :
     * une seule ligne chacun, donc aucun doublon à fusionner.
     */
    private const PLAN = [
        ['canonical' => 'Watford', 'duplicates' => [], 'league' => 'ELC'],
        ['canonical' => 'West Bromwich Albion', 'duplicates' => ['West Brom'], 'league' => 'ELC'],
        ['canonical' => 'Norwich City', 'duplicates' => ['Norwich'], 'league' => 'ELC'],
        ['canonical' => 'Stoke City', 'duplicates' => ['Stoke'], 'league' => 'ELC'],
        ['canonical' => 'Swansea City', 'duplicates' => ['Swansea'], 'league' => 'ELC'],
        ['canonical' => 'Burnley', 'duplicates' => [], 'league' => 'ELC'],
        ['canonical' => 'Southampton', 'duplicates' => [], 'league' => 'ELC'],
        ['canonical' => 'West Ham United', 'duplicates' => [], 'league' => 'ELC'],
        ['canonical' => 'Wolves', 'duplicates' => [], 'league' => 'ELC'],
    ];

    /**
     * Tables portant un `team_id` à réaffecter avant de supprimer un doublon.
     */
    private const TEAM_TABLES = [
        'team_match_stats',
        'player_match_stats',
        'player_availabilities',
        'team_ratings',
    ];

    private const COUNTER_HEADERS = [
        'Matchs',
        'Stats équipe',
        'Stats joueurs',
        'Dispo.',
        'Ratings',
        'Alias',
        'Maps',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $this->info($dryRun
            ? 'Mode DRY-RUN : plan affiché, aucune écriture en base.'
            : 'Mode réel : fusion des doublons et réaffectation des ligues.');

        $leagueCodes = DB::table('leagues')->pluck('code', 'id')->all();
        $problems = [];
        $groups = [];

        foreach (self::PLAN as $entry) {
            $target = DB::table('leagues')->where('code', $entry['league'])->first();
            if (! $target) {
                $problems[] = "Ligue introuvable : {$entry['league']}.";

                continue;
            }

            $canonicalCandidates = $this->teamsByName($entry['canonical']);
            if ($canonicalCandidates->isEmpty()) {
                $problems[] = "Équipe canonique introuvable : {$entry['canonical']}.";

                continue;
            }
            if ($canonicalCandidates->count() > 1) {
                $problems[] = "Nom canonique ambigu ({$canonicalCandidates->count()} lignes) : {$entry['canonical']}.";

                continue;
            }

            $canonical = $canonicalCandidates->first();
            $duplicates = [];
            $missing = [];

            foreach ($entry['duplicates'] as $name) {
                $found = $this->teamsByName($name);
                if ($found->isEmpty()) {
                    $missing[] = $name;

                    continue;
                }
                if ($found->count() > 1) {
                    $problems[] = "Nom de doublon ambigu ({$found->count()} lignes) : {$name}.";

                    continue 2;
                }
                if ((int) $found->first()->id !== (int) $canonical->id) {
                    $duplicates[(int) $found->first()->id] = $found->first();
                }
            }

            $alreadyInTarget = (int) $canonical->league_id === (int) $target->id;
            if ($missing !== [] && ! $alreadyInTarget) {
                $problems[] = "Doublon(s) introuvable(s) pour {$entry['canonical']} : ".implode(', ', $missing).'.';

                continue;
            }

            $duplicates = array_values($duplicates);
            $group = $this->buildGroup($canonical, $duplicates, $target);

            if ($group['duplicate_ids'] !== []) {
                $group['conflicts'] = $this->conflicts($group);
                foreach ($group['conflicts'] as $conflict) {
                    $problems[] = $conflict;
                }
            }

            $groups[] = $group;
        }

        $this->printPlan($groups, $leagueCodes);

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->error($problem);
            }
            $this->error('Plan interrompu : aucune écriture effectuée.');

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->newLine();
            $this->warn('DRY-RUN : aucune écriture en base.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($groups): void {
                foreach ($groups as $group) {
                    if ($group['status'] === 'already') {
                        continue;
                    }

                    $this->merge($group);
                    $this->assertApplied($group);
                }
            });
        } catch (Throwable $exception) {
            $this->error('Correction annulée : '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Après (relu en base) :');
        $this->printCounters($groups, $leagueCodes, after: true);

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, object>
     */
    private function teamsByName(string $name): Collection
    {
        return DB::table('teams')->where('name', $name)->get(['id', 'name', 'league_id']);
    }

    /**
     * @param  array<int, object>  $duplicates
     * @return array<string, mixed>
     */
    private function buildGroup(object $canonical, array $duplicates, object $target): array
    {
        $canonicalId = (int) $canonical->id;
        $duplicateIds = array_map(fn (object $team): int => (int) $team->id, $duplicates);
        $ids = array_merge([$canonicalId], $duplicateIds);

        $before = $this->counters($canonicalId);
        $incoming = [];
        foreach ($duplicateIds as $duplicateId) {
            $incoming[$duplicateId] = $this->counters($duplicateId);
        }

        $projected = $before;
        foreach ($incoming as $counters) {
            foreach ($counters as $key => $value) {
                if ($key !== 'aliases') {
                    $projected[$key] += $value;
                }
            }
        }
        $projected['aliases'] = DB::table('team_aliases')->whereIn('team_id', $ids)->distinct()->count('alias');
        $duplicateAliases = DB::table('team_aliases')
            ->whereIn('team_id', $duplicateIds)
            ->distinct()
            ->pluck('alias')
            ->all();

        return [
            'canonical' => $canonical,
            'duplicates' => $duplicates,
            'duplicate_ids' => $duplicateIds,
            'duplicate_aliases' => $duplicateAliases,
            'target' => $target,
            'before' => $before,
            'incoming' => $incoming,
            'projected' => $projected,
            'status' => $duplicateIds === [] && (int) $canonical->league_id === (int) $target->id
                ? 'already'
                : 'merge',
            'conflicts' => [],
        ];
    }

    /**
     * Contrôles qui empêchent une fusion de perdre ou d'écraser des données.
     *
     * @param  array<string, mixed>  $group
     * @return array<int, string>
     */
    private function conflicts(array $group): array
    {
        $canonicalId = (int) $group['canonical']->id;
        $duplicateIds = $group['duplicate_ids'];
        $ids = array_merge([$canonicalId], $duplicateIds);
        $label = $group['canonical']->name;
        $problems = [];

        $internal = DB::table('matches')
            ->whereIn('home_team_id', $ids)
            ->whereIn('away_team_id', $ids)
            ->count();
        if ($internal > 0) {
            $problems[] = "{$label} : {$internal} match(s) opposent deux équipes du même groupe (match contre soi-même).";
        }

        $statCollisions = DB::table('team_match_stats')
            ->whereIn('team_id', $ids)
            ->select('match_id')
            ->groupBy('match_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();
        if ($statCollisions > 0) {
            $problems[] = "{$label} : {$statCollisions} match(s) auraient deux lignes de statistiques d'équipe après fusion.";
        }

        $ratingCollisions = DB::table('team_ratings')
            ->whereIn('team_id', $ids)
            ->select('as_of_date')
            ->groupBy('as_of_date')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();
        if ($ratingCollisions > 0) {
            $problems[] = "{$label} : {$ratingCollisions} date(s) auraient deux ratings après fusion.";
        }

        $playerCollisions = DB::table('player_match_stats')
            ->whereIn('team_id', $ids)
            ->select('match_id', 'provider', 'external_player_id')
            ->groupBy('match_id', 'provider', 'external_player_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();
        if ($playerCollisions > 0) {
            $problems[] = "{$label} : {$playerCollisions} identité(s) de joueur en double après fusion.";
        }

        return $problems;
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     * @param  array<int, string>  $leagueCodes
     */
    private function printPlan(array $groups, array $leagueCodes): void
    {
        $this->newLine();
        $this->line('Plan de correction ('.count(self::PLAN).' club(s)) :');

        $this->printCounters($groups, $leagueCodes);

        $merged = 0;
        $movedMatches = 0;
        $simple = 0;

        foreach ($groups as $group) {
            if ($group['status'] === 'already') {
                continue;
            }
            if ($group['duplicate_ids'] === []) {
                $simple++;
            }
            $merged += count($group['duplicate_ids']);
            $movedMatches += $group['projected']['matches'] - $group['before']['matches'];
        }

        $this->line(sprintf(
            '%d réaffectation(s) simple(s), %d doublon(s) absorbé(s), %d match(s) réaffecté(s).',
            $simple,
            $merged,
            $movedMatches
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     * @param  array<int, string>  $leagueCodes
     */
    private function printCounters(array $groups, array $leagueCodes, bool $after = false): void
    {
        $rows = [];

        foreach ($groups as $group) {
            $canonical = $group['canonical'];
            $from = $leagueCodes[$canonical->league_id] ?? '—';

            if ($group['status'] === 'already') {
                $rows[] = [
                    $this->label($canonical).' (déjà conforme)',
                    $from,
                    ...array_values($group['before']),
                ];

                continue;
            }

            if (! $after) {
                $rows[] = [
                    $this->label($canonical),
                    $from.' → '.$group['target']->code,
                    ...array_values($group['before']),
                ];
                foreach ($group['duplicates'] as $duplicate) {
                    $rows[] = [
                        '  + '.$this->label($duplicate),
                        $leagueCodes[$duplicate->league_id] ?? '—',
                        ...array_values($group['incoming'][(int) $duplicate->id]),
                    ];
                }
            }

            $rows[] = [
                ($after ? '' : '  = après').($after ? $this->label($canonical) : ''),
                $group['target']->code,
                ...array_values($after ? $this->counters((int) $canonical->id) : $group['projected']),
            ];
        }

        $this->table(['Club', 'Ligue', ...self::COUNTER_HEADERS], $rows);
    }

    private function label(object $team): string
    {
        return $team->name.' (#'.$team->id.')';
    }

    /**
     * @return array{matches: int, stats: int, players: int, availabilities: int, ratings: int, aliases: int, maps: int}
     */
    private function counters(int $teamId): array
    {
        return [
            'matches' => DB::table('matches')
                ->where(fn ($query) => $query->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId))
                ->count(),
            'stats' => DB::table('team_match_stats')->where('team_id', $teamId)->count(),
            'players' => DB::table('player_match_stats')->where('team_id', $teamId)->count(),
            'availabilities' => DB::table('player_availabilities')->where('team_id', $teamId)->count(),
            'ratings' => DB::table('team_ratings')->where('team_id', $teamId)->count(),
            'aliases' => DB::table('team_aliases')->where('team_id', $teamId)->count(),
            'maps' => DB::table('provider_entity_maps')
                ->where('entity_type', 'team')
                ->where('internal_id', $teamId)
                ->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $group
     */
    private function merge(array $group): void
    {
        $canonicalId = (int) $group['canonical']->id;
        $duplicateIds = $group['duplicate_ids'];

        // Les alias du doublon sont transférés : la clé unique (alias, source)
        // est globale, une copie entrerait en conflit avec la ligne d'origine.
        foreach ($duplicateIds as $duplicateId) {
            foreach (DB::table('team_aliases')->where('team_id', $duplicateId)->get() as $alias) {
                $alreadyKnown = DB::table('team_aliases')
                    ->where('team_id', $canonicalId)
                    ->where('alias', $alias->alias)
                    ->where('source', $alias->source)
                    ->exists();
                if ($alreadyKnown) {
                    DB::table('team_aliases')->where('id', $alias->id)->delete();

                    continue;
                }

                DB::table('team_aliases')->where('id', $alias->id)->update([
                    'team_id' => $canonicalId,
                    'updated_at' => now(),
                ]);
            }
        }

        DB::table('matches')
            ->whereIn('home_team_id', $duplicateIds)
            ->update(['home_team_id' => $canonicalId, 'updated_at' => now()]);
        DB::table('matches')
            ->whereIn('away_team_id', $duplicateIds)
            ->update(['away_team_id' => $canonicalId, 'updated_at' => now()]);

        foreach (self::TEAM_TABLES as $table) {
            DB::table($table)
                ->whereIn('team_id', $duplicateIds)
                ->update(['team_id' => $canonicalId, 'updated_at' => now()]);
        }

        DB::table('provider_entity_maps')
            ->where('entity_type', 'team')
            ->whereIn('internal_id', $duplicateIds)
            ->update(['internal_id' => $canonicalId, 'updated_at' => now()]);

        DB::table('teams')
            ->where('id', $canonicalId)
            ->update(['league_id' => $group['target']->id, 'updated_at' => now()]);

        foreach (self::TEAM_TABLES as $table) {
            if (DB::table($table)->whereIn('team_id', $duplicateIds)->exists()) {
                throw new RuntimeException("Réaffectation incomplète dans {$table}, doublon conservé.");
            }
        }
        if (DB::table('team_aliases')->whereIn('team_id', $duplicateIds)->exists()) {
            throw new RuntimeException('Réaffectation incomplète des alias, doublon conservé.');
        }

        DB::table('teams')->whereIn('id', $duplicateIds)->delete();
    }

    /**
     * Contrôle exécuté dans la transaction : un écart annule tout le lot.
     *
     * @param  array<string, mixed>  $group
     */
    private function assertApplied(array $group): void
    {
        $canonicalId = (int) $group['canonical']->id;
        $label = $group['canonical']->name;

        $after = $this->counters($canonicalId);
        if ($after['matches'] !== $group['projected']['matches']) {
            throw new RuntimeException(
                "{$label} : {$after['matches']} match(s) après fusion au lieu de {$group['projected']['matches']}."
            );
        }

        $leagueId = (int) DB::table('teams')->where('id', $canonicalId)->value('league_id');
        if ($leagueId !== (int) $group['target']->id) {
            throw new RuntimeException("{$label} : ligue non appliquée.");
        }

        if (DB::table('teams')->whereIn('id', $group['duplicate_ids'])->exists()) {
            throw new RuntimeException("{$label} : doublon toujours présent.");
        }

        foreach ($group['duplicate_aliases'] as $alias) {
            $kept = DB::table('team_aliases')
                ->where('team_id', $canonicalId)
                ->where('alias', $alias)
                ->exists();
            if (! $kept) {
                throw new RuntimeException("{$label} : alias « {$alias} » perdu pendant la fusion.");
            }
        }
    }
}
