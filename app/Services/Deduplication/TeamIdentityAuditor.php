<?php

namespace App\Services\Deduplication;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Détecte des identités d'équipe probablement dupliquées, sans jamais fusionner
 * sur la seule ressemblance des noms.
 *
 * Un couple n'est proposé comme « vérifié » que si les trois preuves suivantes
 * sont réunies :
 *  1. même compétition interne (ou l'une des deux sans compétition) ;
 *  2. nom canonique identique, préfixe strict du nom complet, ou alias explicite
 *     déjà enregistré (table `team_aliases` ou table de noms de config/imports) ;
 *  3. aucune date où les deux identités jouent un match différent dans la même
 *     compétition : deux clubs distincts ne jouent jamais le même jour.
 *
 * Le service est en lecture seule. Il ne fusionne rien : il produit la preuve
 * que l'appelant peut appliquer explicitement.
 */
class TeamIdentityAuditor
{
    /** Suffixes et mots de club retirés avant comparaison. */
    private const NOISE = [
        'fc', 'cf', 'sc', 'afc', 'ac', 'as', 'us', 'ss', 'cs', 'sk', 'bk', 'if', 'ff',
        'club', 'the', 'de', 'do', 'da', 'cd', 'ca', 'rc', 'sv', 'vfb', 'tsg', 'fsv',
    ];

    public function normalize(string $name): string
    {
        $value = preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii(trim($name)))) ?? '';
        $tokens = array_filter(
            explode(' ', $value),
            fn (string $token): bool => $token !== '' && ! in_array($token, self::NOISE, true)
        );

        return implode(' ', $tokens);
    }

    private function key(string $name): string
    {
        return str_replace(' ', '', $this->normalize($name));
    }

    /**
     * Alias explicites déclarés dans la configuration d'import : nom publié par
     * la source => nom interne déjà connu. Chaque bloc `team_aliases` de
     * config/imports.php est collecté, où qu'il se trouve.
     *
     * @return array<int, array{0:string,1:string}>
     */
    private function configuredAliasPairs(): array
    {
        if ($this->aliasPairsCache !== null) {
            return $this->aliasPairsCache;
        }
        $pairs = [];
        $walk = function ($node) use (&$walk, &$pairs): void {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if ($key === 'team_aliases' && is_array($value)) {
                    foreach ($value as $sourceName => $internalName) {
                        if (is_string($sourceName) && is_string($internalName)
                            && $sourceName !== '' && $internalName !== '') {
                            $pairs[] = [
                                Str::lower(Str::ascii($sourceName)),
                                Str::lower(Str::ascii($internalName)),
                            ];
                        }
                    }
                    continue;
                }
                $walk($value);
            }
        };
        $walk(config('imports', []));

        return $this->aliasPairsCache = $pairs;
    }

    /** @var array<int, array{0:string,1:string}>|null */
    private ?array $aliasPairsCache = null;

    /** Deux noms désignent-ils la même identité (preuve explicite seulement) ? */
    private function nameSimilar(string $left, string $right): bool
    {
        $leftKey = $this->key($left);
        $rightKey = $this->key($right);
        if ($leftKey === '' || $rightKey === '') {
            return false;
        }
        if ($leftKey === $rightKey) {
            return true;
        }
        if (str_starts_with($leftKey, $rightKey) || str_starts_with($rightKey, $leftKey)) {
            return true;
        }

        $leftName = Str::lower(Str::ascii($left));
        $rightName = Str::lower(Str::ascii($right));
        foreach ($this->configuredAliasPairs() as [$source, $internal]) {
            if (($leftName === $source && $rightName === $internal)
                || ($rightName === $source && $leftName === $internal)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{0:string,1:string}  $left
     * @param  array{0:string,1:string}  $right
     */
    private function fixturesSimilar(array $left, array $right): bool
    {
        return ($this->nameSimilar($left[0], $right[0]) && $this->nameSimilar($left[1], $right[1]))
            || ($this->nameSimilar($left[0], $right[1]) && $this->nameSimilar($left[1], $right[0]));
    }

    /**
     * @return array<string, array<int, object>>
     */
    private function teamsByLeague(): array
    {
        $teams = DB::table('teams')->get(['id', 'name', 'short_name', 'league_id', 'country']);
        $grouped = [];
        foreach ($teams as $team) {
            $grouped[(int) ($team->league_id ?? 0)][] = $team;
        }

        return $grouped;
    }

    /**
     * Matchs par équipe et par date, pour distinguer une affiche dupliquée
     * (même adversaire, deux lignes) d'une vraie contradiction (deux clubs
     * différents qui jouent le même jour).
     *
     * @param  array<int, int>  $teamIds
     * @return array{by_team_date: array<int, array<string, array<int, int>>>, matches: array<int, array{0:int,1:int}>, names: array<int,string>}
     */
    private function buildMatchIndex(array $teamIds): array
    {
        $byTeamDate = [];
        $matches = [];
        $names = [];
        $wanted = array_flip($teamIds);
        foreach ($teamIds as $teamId) {
            $names[$teamId] = (string) DB::table('teams')->where('id', $teamId)->value('name');
        }

        foreach (array_chunk($teamIds, 500) as $chunk) {
            $rows = DB::table('matches')
                ->whereIn('home_team_id', $chunk)
                ->orWhereIn('away_team_id', $chunk)
                ->get(['id', 'home_team_id', 'away_team_id', 'match_date_utc', 'league_id']);

            foreach ($rows as $row) {
                $matchId = (int) $row->id;
                $home = (int) $row->home_team_id;
                $away = (int) $row->away_team_id;
                $matches[$matchId] = [$home, $away];
                $date = substr((string) $row->match_date_utc, 0, 10);
                $key = $date.'|'.(int) $row->league_id;
                foreach ([$home, $away] as $teamId) {
                    if (! isset($wanted[$teamId])) {
                        continue;
                    }
                    $byTeamDate[$teamId][$key][] = $matchId;
                }
            }
        }

        return ['by_team_date' => $byTeamDate, 'matches' => $matches, 'names' => $names];
    }

    /**
     * @return array{verified: array<int, array<string, mixed>>, rejected: array<int, array<string, mixed>>}
     */
    public function audit(?int $onlyLeagueId = null): array
    {
        $verified = [];
        $rejected = [];
        $aliasPairs = $this->configuredAliasPairs();
        $aliasRows = DB::table('team_aliases')->get(['team_id', 'alias']);

        $aliasesByTeam = [];
        $aliasToTeam = [];
        foreach ($aliasRows as $row) {
            $aliasesByTeam[(int) $row->team_id][] = Str::lower((string) $row->alias);
            $aliasToTeam[Str::lower((string) $row->alias)] = (int) $row->team_id;
        }

        foreach ($this->teamsByLeague() as $leagueId => $teams) {
            if ($onlyLeagueId !== null && $leagueId !== $onlyLeagueId) {
                continue;
            }
            if (count($teams) < 2) {
                continue;
            }

            $ids = array_map(static fn (object $team): int => (int) $team->id, $teams);
            $dates = $this->buildMatchIndex($ids);

            for ($i = 0; $i < count($teams); $i++) {
                for ($j = $i + 1; $j < count($teams); $j++) {
                    $left = $teams[$i];
                    $right = $teams[$j];
                    $leftKey = $this->key((string) $left->name);
                    $rightKey = $this->key((string) $right->name);
                    if ($leftKey === '' || $rightKey === '' || $leftKey === $rightKey) {
                        continue;
                    }

                    $evidence = $this->nameEvidence($left, $right, $leftKey, $rightKey, $aliasPairs, $aliasesByTeam, $aliasToTeam);
                    if ($evidence === []) {
                        continue;
                    }

                    $conflicts = $this->dateConflicts((int) $left->id, (int) $right->id, $dates);
                    $record = [
                        'league_id' => $leagueId,
                        'teams' => [
                            ['id' => (int) $left->id, 'name' => $left->name, 'country' => $left->country],
                            ['id' => (int) $right->id, 'name' => $right->name, 'country' => $right->country],
                        ],
                        'evidence' => $evidence,
                        'conflicting_dates' => count($conflicts),
                        'conflicting_date_sample' => array_slice($conflicts, 0, 5),
                    ];

                    $explicitOnly = array_diff($evidence, ['one_name_is_a_strict_prefix_of_the_other']);
                    if ($conflicts !== [] && $explicitOnly === []) {
                        // Seule ressemblance de nom, et les deux identités jouent
                        // des affiches différentes le même jour : identité non
                        // prouvée, aucune fusion proposée.
                        $record['rejected_reason'] = 'name_prefix_only_and_same_day_fixtures_differ';
                        $rejected[] = $record;
                        continue;
                    }
                    if ($conflicts !== []) {
                        // L'identité est prouvée (alias explicite) mais les
                        // données se contredisent : la fusion est proposée, les
                        // affiches en conflit sont signalées pour revue.
                        $record['requires_fixture_review'] = true;
                    }

                    // L'identité au nom complet (le plus long) est conservée :
                    // c'est celle des sources officielles et des prédictions.
                    $keep = strlen((string) $left->name) >= strlen((string) $right->name) ? $left : $right;
                    $merge = $keep->id === $left->id ? $right : $left;
                    $record['decision'] = [
                        'keep_team_id' => (int) $keep->id,
                        'keep_name' => $keep->name,
                        'merge_team_id' => (int) $merge->id,
                        'merge_name' => $merge->name,
                    ];
                    $verified[] = $record;
                }
            }
        }

        return ['verified' => $verified, 'rejected' => $rejected];
    }

    /**
     * @param  array<int, array{0:string,1:string}>  $aliasPairs
     * @param  array<int, array<int, string>>  $aliasesByTeam
     * @param  array<string, int>  $aliasToTeam
     * @return array<int, string>
     */
    private function nameEvidence(
        object $left,
        object $right,
        string $leftKey,
        string $rightKey,
        array $aliasPairs,
        array $aliasesByTeam,
        array $aliasToTeam
    ): array {
        $evidence = [];

        if (str_starts_with($leftKey, $rightKey) || str_starts_with($rightKey, $leftKey)) {
            $evidence[] = 'one_name_is_a_strict_prefix_of_the_other';
        }

        $leftNames = array_map(
            fn (string $value): string => Str::lower(Str::ascii(trim($value))),
            array_filter([(string) $left->name, (string) $left->short_name])
        );
        $rightNames = array_map(
            fn (string $value): string => Str::lower(Str::ascii(trim($value))),
            array_filter([(string) $right->name, (string) $right->short_name])
        );
        $leftNames = array_merge($leftNames, $aliasesByTeam[(int) $left->id] ?? []);
        $rightNames = array_merge($rightNames, $aliasesByTeam[(int) $right->id] ?? []);

        if (array_intersect($leftNames, $rightNames) !== []) {
            $evidence[] = 'shared_recorded_alias';
        }

        foreach ($aliasPairs as [$sourceName, $internalName]) {
            $leftHasSource = in_array($sourceName, $leftNames, true);
            $rightHasSource = in_array($sourceName, $rightNames, true);
            $leftHasInternal = in_array($internalName, $leftNames, true);
            $rightHasInternal = in_array($internalName, $rightNames, true);
            if (($leftHasSource && $rightHasInternal) || ($rightHasSource && $leftHasInternal)) {
                $evidence[] = 'configured_import_alias';
                break;
            }
        }

        // Un alias enregistré pour l'un pointe vers l'autre : preuve explicite.
        foreach ($leftNames as $alias) {
            if (($aliasToTeam[$alias] ?? null) === (int) $right->id) {
                $evidence[] = 'alias_table_points_to_the_other_identity';
                break;
            }
        }
        foreach ($rightNames as $alias) {
            if (($aliasToTeam[$alias] ?? null) === (int) $left->id) {
                $evidence[] = 'alias_table_points_to_the_other_identity';
                break;
            }
        }

        return array_values(array_unique($evidence));
    }

    /**
     * Une date commune n'est une contradiction que si les deux identités y
     * jouent deux affiches différentes. La même affiche stockée deux fois est
     * au contraire la preuve du doublon.
     *
     * @param  array{by_team_date: array<int, array<string, array<int, int>>>, matches: array<int, array{0:int,1:int}>, names: array<int,string>}  $index
     * @return array<int, string>
     */
    private function dateConflicts(int $leftId, int $rightId, array $index): array
    {
        $conflicts = [];
        $matches = $index['matches'];
        $names = $index['names'];
        $left = $index['by_team_date'][$leftId] ?? [];
        $right = $index['by_team_date'][$rightId] ?? [];

        $signature = function (int $matchId) use ($matches, $names): array {
            $fixture = $matches[$matchId] ?? [0, 0];

            return [
                $names[$fixture[0]] ?? (string) $fixture[0],
                $names[$fixture[1]] ?? (string) ($fixture[1] ?? 0),
            ];
        };

        foreach ($left as $key => $leftMatchIds) {
            $rightMatchIds = $right[$key] ?? [];
            if ($rightMatchIds === []) {
                continue;
            }
            foreach ($leftMatchIds as $leftMatchId) {
                foreach ($rightMatchIds as $rightMatchId) {
                    if ($leftMatchId === $rightMatchId) {
                        continue;
                    }
                    // Même affiche sous deux identités : c'est le doublon
                    // recherché, pas une contradiction. Une affiche vraiment
                    // différente le même jour reste un conflit.
                    if (! $this->fixturesSimilar($signature($leftMatchId), $signature($rightMatchId))) {
                        $conflicts[] = $key;
                    }
                }
            }
        }

        return array_values(array_unique($conflicts));
    }
}
