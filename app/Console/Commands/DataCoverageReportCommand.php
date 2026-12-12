<?php

namespace App\Console\Commands;

use App\Services\Deduplication\TeamIdentityAuditor;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rapport de couverture des données, en lecture seule.
 *
 * Pour chaque compétition et chaque saison : nombre de matchs, matchs avec xG,
 * tirs et tirs cadrés des deux côtés, couverture en pourcentage, première et
 * dernière date, équipes concernées, sources, doublons, divergences de score et
 * lignes rejetées. Une section dédiée audite le Championship (ELC).
 *
 * Aucune donnée n'est inventée ni écrite en base : seule une copie JSON du
 * rapport est produite.
 */
class DataCoverageReportCommand extends Command
{
    protected $signature = 'oracle:data-coverage
        {--output=storage/app/backtest/data-coverage.json : Chemin du rapport JSON}
        {--competition=ELC : Compétition auditée en détail}';

    protected $description = 'Audit la couverture des données par championnat et par saison, sans modifier la base';

    public function handle(TeamIdentityAuditor $auditor): int
    {
        $focus = Str::upper(trim((string) $this->option('competition'))) ?: 'ELC';

        $groups = DB::select(<<<'SQL'
            SELECT l.code AS code, l.name AS league_name, COALESCE(s.name, 'unknown') AS season,
                   COALESCE(s.year_start, 0) AS year_start, COALESCE(s.year_end, 0) AS year_end,
                   COUNT(*) AS matches,
                   SUM(hs.xg IS NOT NULL AND aw.xg IS NOT NULL) AS xg_complete,
                   SUM(hs.xg IS NOT NULL) AS xg_home,
                   SUM(aw.xg IS NOT NULL) AS xg_away,
                   SUM(hs.shots IS NOT NULL AND aw.shots IS NOT NULL) AS shots_complete,
                   SUM(hs.shots_on_target IS NOT NULL AND aw.shots_on_target IS NOT NULL) AS shots_on_target_complete,
                   MIN(DATE(m.match_date_utc)) AS first_date,
                   MAX(DATE(m.match_date_utc)) AS last_date
            FROM matches m
            JOIN leagues l ON l.id = m.league_id
            LEFT JOIN seasons s ON s.id = m.season_id
            LEFT JOIN team_match_stats hs ON hs.match_id = m.id AND hs.team_id = m.home_team_id
            LEFT JOIN team_match_stats aw ON aw.match_id = m.id AND aw.team_id = m.away_team_id
            WHERE m.status = 'FINISHED' AND m.home_score IS NOT NULL AND m.away_score IS NOT NULL
            GROUP BY l.code, l.name, season, year_start, year_end
            ORDER BY l.code, season
        SQL);

        $sources = $this->keyed(DB::select(<<<'SQL'
            SELECT l.code AS code, COALESCE(s.name, 'unknown') AS season, m.data_source AS source, COUNT(*) AS matches
            FROM matches m
            JOIN leagues l ON l.id = m.league_id
            LEFT JOIN seasons s ON s.id = m.season_id
            WHERE m.status = 'FINISHED' AND m.home_score IS NOT NULL AND m.away_score IS NOT NULL
            GROUP BY l.code, season, m.data_source
        SQL), fn ($row) => $row->code.'|'.$row->season);

        $xgProviders = $this->keyed(DB::select(<<<'SQL'
            SELECT l.code AS code, COALESCE(s.name, 'unknown') AS season,
                   COALESCE(tms.xg_provider, tms.provider) AS provider, COUNT(*) AS rows_with_xg
            FROM team_match_stats tms
            JOIN matches m ON m.id = tms.match_id
            JOIN leagues l ON l.id = m.league_id
            LEFT JOIN seasons s ON s.id = m.season_id
            WHERE tms.xg IS NOT NULL
            GROUP BY l.code, season, COALESCE(tms.xg_provider, tms.provider)
        SQL), fn ($row) => $row->code.'|'.$row->season);

        $teams = $this->keyed(DB::select(<<<'SQL'
            SELECT code, season, COUNT(DISTINCT team_id) AS teams FROM (
                SELECT l.code AS code, COALESCE(s.name, 'unknown') AS season, m.home_team_id AS team_id
                FROM matches m JOIN leagues l ON l.id = m.league_id LEFT JOIN seasons s ON s.id = m.season_id
                WHERE m.status = 'FINISHED'
                UNION ALL
                SELECT l.code AS code, COALESCE(s.name, 'unknown') AS season, m.away_team_id AS team_id
                FROM matches m JOIN leagues l ON l.id = m.league_id LEFT JOIN seasons s ON s.id = m.season_id
                WHERE m.status = 'FINISHED'
            ) t GROUP BY code, season
        SQL), fn ($row) => $row->code.'|'.$row->season);

        $duplicates = $this->duplicates();
        $rejected = $this->rejectedRows();
        $importRuns = DB::table('import_runs')
            ->orderByDesc('id')
            ->limit(30)
            ->get(['source', 'scope', 'status', 'received', 'imported', 'updated', 'rejected', 'divergent', 'started_at_utc'])
            ->map(fn ($row) => (array) $row)
            ->all();

        $competitions = [];
        foreach ($groups as $row) {
            $key = $row->code.'|'.$row->season;
            $matches = (int) $row->matches;
            $xgComplete = (int) $row->xg_complete;
            $competitions[$row->code]['code'] = $row->code;
            $competitions[$row->code]['name'] = $row->league_name;
            $competitions[$row->code]['seasons'][] = [
                'season' => $row->season,
                'matches' => $matches,
                'matches_with_xg_complete' => $xgComplete,
                'matches_with_xg_home_only' => (int) $row->xg_home - $xgComplete,
                'matches_with_xg_away_only' => (int) $row->xg_away - $xgComplete,
                'matches_with_shots' => (int) $row->shots_complete,
                'matches_with_shots_on_target' => (int) $row->shots_on_target_complete,
                'xg_coverage_pct' => $this->pct($xgComplete, $matches),
                'shots_coverage_pct' => $this->pct((int) $row->shots_complete, $matches),
                'shots_on_target_coverage_pct' => $this->pct((int) $row->shots_on_target_complete, $matches),
                'first_date' => $row->first_date,
                'last_date' => $row->last_date,
                'teams' => (int) ($teams[$key][0]['teams'] ?? 0),
                'sources' => $sources[$key] ?? [],
                'xg_providers' => $xgProviders[$key] ?? [],
                'duplicate_fixtures' => $duplicates[$key]['groups'] ?? 0,
                'duplicate_rows' => $duplicates[$key]['extra_rows'] ?? 0,
                'score_divergences' => $duplicates[$key]['score_divergences'] ?? 0,
                'rejected_finished_without_score' => $rejected['finished_without_score'][$row->code] ?? 0,
                'rejected_past_not_finished' => $rejected['past_not_finished'][$row->code] ?? 0,
            ];
        }
        $competitions = array_values($competitions);
        foreach ($competitions as &$competition) {
            usort($competition['seasons'], fn ($a, $b) => strcmp($a['season'], $b['season']));
        }
        unset($competition);

        $leagueId = DB::table('leagues')->where('code', $focus)->value('id');
        $identity = $auditor->audit($leagueId === null ? null : (int) $leagueId);
        $championship = $leagueId === null ? null : $this->championshipAudit((int) $leagueId, $focus, $identity, $competitions);

        $payload = [
            'generated_at' => now()->utc()->toIso8601String(),
            'source' => 'prono-ia database (lecture seule)',
            'database_matches' => DB::table('matches')->count(),
            'database_team_match_stats' => DB::table('team_match_stats')->count(),
            'coverage_definition' => [
                'xg_complete' => 'les deux lignes team_match_stats du match portent une valeur xg mesurée',
                'shots' => 'les deux lignes du match portent un nombre de tirs',
                'shots_on_target' => 'les deux lignes du match portent des tirs cadrés',
                'rejected' => 'matchs FINISHED sans score (inutilisables) + matchs passés encore non terminés',
            ],
            'competitions' => $competitions,
            'import_runs' => $importRuns,
            'team_identity' => $identity,
            'championship_audit' => $championship,
        ];

        $path = (string) $this->option('output');
        $absolute = preg_match('/^[A-Za-z]:/', $path) || str_starts_with($path, DIRECTORY_SEPARATOR)
            ? $path
            : base_path($path);
        if (! is_dir(dirname($absolute)) && ! mkdir(dirname($absolute), 0775, true) && ! is_dir(dirname($absolute))) {
            $this->error('Impossible de créer '.dirname($absolute));

            return self::FAILURE;
        }
        file_put_contents($absolute, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        $this->renderSummary($competitions, $focus, $championship, $identity, $absolute);

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, mixed>>  $competitions
     * @param  array<string, mixed>|null  $championship
     * @param  array{verified: array, rejected: array}  $identity
     */
    private function renderSummary(array $competitions, string $focus, ?array $championship, array $identity, string $path): void
    {
        $rows = [];
        foreach ($competitions as $competition) {
            foreach ($competition['seasons'] as $season) {
                $rows[] = [
                    $competition['code'],
                    $season['season'],
                    $season['matches'],
                    $season['matches_with_xg_complete'],
                    $season['xg_coverage_pct'].' %',
                    $season['shots_coverage_pct'].' %',
                    $season['first_date'].' → '.$season['last_date'],
                    $season['teams'],
                    $season['duplicate_rows'],
                    $season['score_divergences'],
                ];
            }
        }
        $this->table(
            ['Ligue', 'Saison', 'Matchs', 'xG 2 côtés', 'xG %', 'Tirs %', 'Période', 'Équipes', 'Doublons', 'Diverg. score'],
            $rows
        );

        if ($championship !== null) {
            $this->line('--- Audit '.$focus.' ---');
            $this->line('Saisons sans xG : '.($championship['seasons_without_xg'] === []
                ? 'aucune'
                : implode(', ', $championship['seasons_without_xg'])));
            $this->line('Libellés de saison en double : '.($championship['season_label_variants'] === []
                ? 'aucun'
                : implode(' | ', array_map(
                    fn ($variant) => implode(' = ', $variant),
                    $championship['season_label_variants']
                ))));
            $this->line('Matchs anormaux : '.$championship['anomalies']['total']);
            $this->line('Doublons d\'affiche (après rapprochement) : '.$championship['duplicate_fixtures_after_merge']['groups']
                .' groupes, '.$championship['duplicate_fixtures_after_merge']['extra_rows'].' lignes en trop'
                .' · '.$championship['duplicate_fixtures_after_merge']['enrichable_matches'].' matchs enrichissables');
            $this->line('Identités d\'équipe vérifiées : '.count($identity['verified'])
                .' · rejetées (affiches le même jour) : '.count($identity['rejected']));
        }

        $this->info('Rapport écrit : '.$path);
    }

    private function pct(int $part, int $total): float
    {
        return $total > 0 ? round(100 * $part / $total, 2) : 0.0;
    }

    /**
     * @param  array<int, object>  $rows
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function keyed(array $rows, callable $key): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$key($row)][] = (array) $row;
        }

        return $grouped;
    }

    /**
     * @return array<string, array{groups:int, extra_rows:int, score_divergences:int}>
     */
    private function duplicates(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT l.code AS code, COALESCE(s.name, 'unknown') AS season,
                   DATE(m.match_date_utc) AS day, m.home_team_id, m.away_team_id,
                   COUNT(*) AS repeats,
                   GROUP_CONCAT(CONCAT(COALESCE(m.home_score, 'NA'), '-', COALESCE(m.away_score, 'NA'))) AS scores
            FROM matches m
            JOIN leagues l ON l.id = m.league_id
            LEFT JOIN seasons s ON s.id = m.season_id
            GROUP BY code, season, day, m.home_team_id, m.away_team_id
            HAVING repeats > 1
        SQL);

        $summary = [];
        foreach ($rows as $row) {
            $key = $row->code.'|'.$row->season;
            $summary[$key] ??= ['groups' => 0, 'extra_rows' => 0, 'score_divergences' => 0];
            $summary[$key]['groups']++;
            $summary[$key]['extra_rows'] += (int) $row->repeats - 1;
            $scores = array_values(array_unique(explode(',', (string) $row->scores)));
            if (count($scores) > 1) {
                $summary[$key]['score_divergences']++;
            }
        }

        return $summary;
    }

    /**
     * @return array{finished_without_score: array<string,int>, past_not_finished: array<string,int>}
     */
    private function rejectedRows(): array
    {
        $finished = [];
        foreach (DB::select(<<<'SQL'
            SELECT l.code AS code, COUNT(*) AS n FROM matches m JOIN leagues l ON l.id = m.league_id
            WHERE m.status = 'FINISHED' AND (m.home_score IS NULL OR m.away_score IS NULL)
            GROUP BY l.code
        SQL) as $row) {
            $finished[$row->code] = (int) $row->n;
        }

        $past = [];
        foreach (DB::select(<<<'SQL'
            SELECT l.code AS code, COUNT(*) AS n FROM matches m JOIN leagues l ON l.id = m.league_id
            WHERE m.status <> 'FINISHED' AND m.match_date_utc < (UTC_TIMESTAMP() - INTERVAL 6 HOUR)
            GROUP BY l.code
        SQL) as $row) {
            $past[$row->code] = (int) $row->n;
        }

        return ['finished_without_score' => $finished, 'past_not_finished' => $past];
    }

    /**
     * Audit détaillé du Championship : saisons sans xG, trous de calendrier,
     * anomalie de date/score, identités d'équipe et matchs enrichissables.
     *
     * @param  array{verified: array, rejected: array}  $identity
     * @param  array<int, array<string, mixed>>  $competitions
     * @return array<string, mixed>
     */
    private function championshipAudit(int $leagueId, string $code, array $identity, array $competitions): array
    {
        $seasonByLeague = [];
        foreach ($competitions as $competition) {
            if ($competition['code'] !== $code) {
                continue;
            }
            foreach ($competition['seasons'] as $season) {
                $seasonByLeague[$season['season']] = $season;
            }
        }

        $labels = [];
        foreach (array_keys($seasonByLeague) as $label) {
            if (preg_match('~^(\d{4})[-/](\d{2}|\d{4})$~', (string) $label, $match) !== 1) {
                continue;
            }
            $start = $match[1];
            $end = strlen($match[2]) === 4 ? substr($match[2], 2) : $match[2];
            $labels[$start.'-'.$end][] = $label;
        }
        $variants = array_values(array_filter($labels, fn ($values) => count($values) > 1));

        $rows = DB::select(<<<'SQL'
            SELECT m.id, DATE(m.match_date_utc) AS day, m.match_date_utc, m.home_team_id, m.away_team_id,
                   m.home_score, m.away_score, m.ht_home_score, m.ht_away_score, m.status, m.data_source,
                   COALESCE(s.name, 'unknown') AS season, COALESCE(s.year_start, 0) AS year_start,
                   COALESCE(s.year_end, 0) AS year_end,
                   ht.name AS home_name, at.name AS away_name,
                   (hs.xg IS NOT NULL AND aw.xg IS NOT NULL) AS xg_complete
            FROM matches m
            JOIN teams ht ON ht.id = m.home_team_id
            JOIN teams at ON at.id = m.away_team_id
            LEFT JOIN seasons s ON s.id = m.season_id
            LEFT JOIN team_match_stats hs ON hs.match_id = m.id AND hs.team_id = m.home_team_id
            LEFT JOIN team_match_stats aw ON aw.match_id = m.id AND aw.team_id = m.away_team_id
            WHERE m.league_id = ?
        SQL, [$leagueId]);

        // Identités vérifiées : la même affiche peut être stockée sous deux
        // identifiants d'équipe. La clé de doublon utilise l'identifiant
        // canonique, jamais la ressemblance des noms.
        $canonicalTeam = [];
        foreach ($identity['verified'] as $pair) {
            $canonicalTeam[(int) $pair['decision']['merge_team_id']] = (int) $pair['decision']['keep_team_id'];
        }
        $resolve = function (int $teamId) use (&$canonicalTeam, &$resolve): int {
            $guard = 0;
            while (isset($canonicalTeam[$teamId]) && $guard++ < 5) {
                $teamId = $canonicalTeam[$teamId];
            }

            return $teamId;
        };

        $anomalies = [
            'same_team_home_and_away' => [],
            'finished_without_score' => [],
            'finished_in_the_future' => [],
            'impossible_score' => [],
            'half_time_above_full_time' => [],
            'date_outside_season' => [],
            'missing_season' => [],
        ];
        $months = [];
        $byName = [];
        $now = Carbon::now('UTC');

        foreach ($rows as $row) {
            if ((int) $row->home_team_id === (int) $row->away_team_id) {
                $anomalies['same_team_home_and_away'][] = (int) $row->id;
            }
            if ($row->status === 'FINISHED' && ($row->home_score === null || $row->away_score === null)) {
                $anomalies['finished_without_score'][] = (int) $row->id;
            }
            if ($row->status === 'FINISHED' && Carbon::parse($row->match_date_utc, 'UTC')->greaterThan($now)) {
                $anomalies['finished_in_the_future'][] = (int) $row->id;
            }
            if ($row->home_score !== null && ($row->home_score < 0 || $row->home_score > 15
                || $row->away_score < 0 || $row->away_score > 15)) {
                $anomalies['impossible_score'][] = (int) $row->id;
            }
            if ($row->ht_home_score !== null && $row->home_score !== null
                && ((int) $row->ht_home_score > (int) $row->home_score || (int) $row->ht_away_score > (int) $row->away_score)) {
                $anomalies['half_time_above_full_time'][] = (int) $row->id;
            }
            if ((int) $row->year_start > 0) {
                $start = Carbon::create((int) $row->year_start, 7, 1, 0, 0, 0, 'UTC');
                $end = Carbon::create((int) $row->year_end, 6, 30, 0, 0, 0, 'UTC');
                $kickoff = Carbon::parse($row->match_date_utc, 'UTC');
                if ($kickoff->lessThan($start) || $kickoff->greaterThan($end)) {
                    $anomalies['date_outside_season'][] = (int) $row->id;
                }
            } else {
                $anomalies['missing_season'][] = (int) $row->id;
            }

            $months[substr((string) $row->day, 0, 7)] = ($months[substr((string) $row->day, 0, 7)] ?? 0) + 1;

            $homeId = $resolve((int) $row->home_team_id);
            $awayId = $resolve((int) $row->away_team_id);
            $key = $row->day.'|'.$homeId.'|'.$awayId;
            $byName[$key][] = $row;
        }

        // Trous de calendrier : mois sans aucun match entre la première et la
        // dernière date de la saison concernée.
        $gaps = [];
        foreach ($seasonByLeague as $season => $info) {
            if (! $info['first_date'] || ! $info['last_date']) {
                continue;
            }
            $cursor = Carbon::parse($info['first_date'], 'UTC')->startOfMonth();
            $last = Carbon::parse($info['last_date'], 'UTC')->startOfMonth();
            $missing = [];
            while ($cursor->lessThanOrEqualTo($last)) {
                $month = $cursor->format('Y-m');
                if (($months[$month] ?? 0) === 0) {
                    $missing[] = $month;
                }
                $cursor->addMonth();
            }
            if ($missing !== []) {
                $gaps[$season] = $missing;
            }
        }

        $duplicateGroups = [];
        $enrichable = [];
        foreach ($byName as $key => $group) {
            if (count($group) < 2) {
                continue;
            }
            $ids = array_map(fn ($row) => (int) $row->id, $group);
            $withXg = array_filter($group, fn ($row) => (bool) $row->xg_complete);
            $withoutXg = array_filter($group, fn ($row) => ! $row->xg_complete);
            $duplicateGroups[] = [
                'date' => $group[0]->day,
                    'teams' => [$group[0]->home_name, $group[0]->away_name],
                'canonical_team_ids' => [$resolve((int) $group[0]->home_team_id), $resolve((int) $group[0]->away_team_id)],
                'match_ids' => $ids,
                'sources' => array_values(array_unique(array_map(fn ($row) => $row->data_source, $group))),
                'scores' => array_values(array_unique(array_map(
                    fn ($row) => $row->home_score.':'.$row->away_score,
                    $group
                ))),
            ];
            if ($withXg !== [] && $withoutXg !== []) {
                $enrichable = array_merge($enrichable, array_map(fn ($row) => (int) $row->id, $withoutXg));
            }
        }

        // Doublons inter-sources décalés : les deux fournisseurs ne datent pas
        // toujours la même affiche le même jour. Une fenêtre de 7 jours autour
        // de la même affiche canonique signale le recouvrement sans supprimer
        // aucune ligne.
        $byFixture = [];
        foreach ($rows as $row) {
            $home = $resolve((int) $row->home_team_id);
            $away = $resolve((int) $row->away_team_id);
            $byFixture[min($home, $away).'-'.max($home, $away)][] = $row;
        }
        $nearGroups = 0;
        $nearExtra = 0;
        foreach ($byFixture as $fixtures) {
            if (count($fixtures) < 2) {
                continue;
            }
            usort($fixtures, fn ($a, $b) => strcmp((string) $a->day, (string) $b->day));
            $cluster = [];
            foreach ($fixtures as $fixture) {
                $previous = $cluster === [] ? null : $cluster[array_key_last($cluster)];
                if ($previous !== null
                    && Carbon::parse($previous->day)->diffInDays(Carbon::parse($fixture->day)) > 7) {
                    if (count($cluster) > 1 && count(array_unique(array_map(fn ($item) => $item->data_source, $cluster))) > 1) {
                        $nearGroups++;
                        $nearExtra += count($cluster) - 1;
                    }
                    $cluster = [];
                }
                $cluster[] = $fixture;
            }
            if (count($cluster) > 1 && count(array_unique(array_map(fn ($item) => $item->data_source, $cluster))) > 1) {
                $nearGroups++;
                $nearExtra += count($cluster) - 1;
            }
        }

        $seasonsWithoutXg = [];
        foreach ($seasonByLeague as $season => $info) {
            if ((int) $info['matches_with_xg_complete'] === 0) {
                $seasonsWithoutXg[] = $season;
            }
        }

        // Écart de score entre deux lignes de la même affiche : divergence.
        $scoreDivergences = array_values(array_filter(
            $duplicateGroups,
            fn (array $group): bool => count($group['scores']) > 1
        ));

        return [
            'competition' => $code,
            'matches' => count($rows),
            'seasons_without_xg' => $seasonsWithoutXg,
            'season_label_variants' => $variants,
            'monthly_matches' => $months,
            'calendar_gaps' => $gaps,
            'anomalies' => [
                'counts' => array_map('count', $anomalies),
                'total' => array_sum(array_map('count', $anomalies)),
                'samples' => array_map(fn ($ids) => array_slice($ids, 0, 10), $anomalies),
            ],
            'duplicate_fixtures_after_merge' => [
                'groups' => count($duplicateGroups),
                'extra_rows' => count($duplicateGroups) === 0 ? 0 : array_sum(array_map(
                    fn (array $group): int => count($group['match_ids']) - 1,
                    $duplicateGroups
                )),
                'enrichable_matches' => count(array_unique($enrichable)),
                'enrichable_match_ids' => array_slice(array_values(array_unique($enrichable)), 0, 20),
                'samples' => array_slice($duplicateGroups, 0, 10),
            ],
            'cross_source_duplicates_within_7_days' => [
                'groups' => $nearGroups,
                'extra_rows' => $nearExtra,
            ],
            'score_divergences' => [
                'groups' => count($scoreDivergences),
                'samples' => array_slice($scoreDivergences, 0, 10),
            ],
            'team_identity' => [
                'verified_pairs' => count($identity['verified']),
                'rejected_pairs' => count($identity['rejected']),
            ],
        ];
    }

}
