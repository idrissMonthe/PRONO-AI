<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Models\Market;
use App\Models\OddsSnapshot;
use App\Models\TeamMatchStat;
use App\Services\Odds\OddsService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Exporte un jeu de données chronologique pour le backtest Python.
 *
 * Le fichier ne contient que des matchs terminés, triés par date de coup
 * d'envoi. Les champs xG restent nuls lorsque la source ne les a pas fournis :
 * le backtest doit alors se rabattre sur Dixon-Coles au lieu d'inventer une
 * valeur. Le xG de football-data.co.uk est toujours exporté nul : ses
 * conditions d'utilisation interdisent l'entraînement d'un modèle d'IA.
 *
 * La source xG est choisie par compétition et par saison. Une source licenciée
 * qui ne couvre qu'une ligue garde donc son xG, même si une autre source est
 * majoritaire ailleurs. Dans une même compétition et saison, une seule source
 * est retenue.
 *
 * Le fichier porte aussi les probabilités 1N2 du marché. La règle par défaut
 * prend la dernière série complète strictement antérieure au coup d'envoi,
 * quel que soit le drapeau `is_closing` : c'est la seule règle qui donne le
 * même compte dans tous les rapports. Elles sont dé-vigées comme en production.
 */
class ExportXgDatasetCommand extends Command
{
    protected $signature = 'oracle:export-xg-dataset
                            {--output=storage/app/backtest/dataset.json : Chemin du fichier JSON}
                            {--league= : Code de compétition à exporter}
                            {--market-odds=prematch : Règle de sélection des cotes 1N2 : prematch (dernière série complète strictement avant le coup d\'envoi, règle par défaut), closing (clôture, repli sur la dernière cote) ou live (seulement les cotes marquées non-closing)}
                            {--limit=5000 : Nombre maximal de matchs}';

    protected $description = 'Exporte les matchs terminés (avec xG si disponible) pour le backtest walk-forward';

    public function handle(OddsService $oddsService): int
    {
        $query = FootballMatch::query()
            ->with(['homeTeam:id,name', 'awayTeam:id,name', 'league:id,code', 'season:id,name'])
            ->where('status', 'FINISHED')
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            // La limite garde les matchs les plus récents : un export tronqué
            // doit contenir les saisons actuelles, pas les plus anciennes.
            ->orderByDesc('match_date_utc')
            ->limit(max(10, (int) $this->option('limit')));

        $leagueCode = $this->option('league');
        if (is_string($leagueCode) && $leagueCode !== '') {
            $query->whereHas('league', fn ($builder) => $builder->where('code', $leagueCode));
        }

        // Le fichier reste chronologique, comme attendu par le backtest.
        $matches = $query->get()->sortBy('match_date_utc')->values();
        if ($matches->isEmpty()) {
            $this->error('Aucun match terminé ne correspond à la demande.');

            return self::FAILURE;
        }

        $stats = $this->statsByMatch($matches->pluck('id')->all());

        // Une source par compétition et par saison : deux ligues peuvent venir
        // de deux fournisseurs différents, mais une même poule n'en mélange
        // jamais deux.
        $scopeByMatch = $matches->mapWithKeys(fn (FootballMatch $match): array => [
            $match->id => $this->scopeKey($match->league?->code, $match->season?->name),
        ])->all();
        $xgByScope = TeamMatchStat::trainingXgProvidersByScope(
            $stats->values(),
            fn (TeamMatchStat $stat): string => $scopeByMatch[$stat->match_id] ?? 'inconnu|inconnu',
        );
        foreach ($xgByScope as $scope => $entry) {
            if ($entry['dropped'] !== []) {
                $this->warn("xG de plusieurs sources pour {$scope} : {$entry['provider']} retenu, écarté : ".implode(', ', $entry['dropped']).'.');
            }
        }

        $marketOdds = (string) $this->option('market-odds');
        if (! in_array($marketOdds, ['closing', 'live', 'prematch'], true)) {
            $this->error('Option --market-odds invalide : utiliser closing, live ou prematch.');

            return self::FAILURE;
        }
        $kickoffByMatch = $matches->mapWithKeys(fn (FootballMatch $match): array => [
            $match->id => Carbon::parse($match->match_date_utc)->utc(),
        ])->all();
        $marketProbabilities = $this->marketProbabilitiesByMatch(
            $matches->pluck('id')->all(),
            $oddsService,
            $marketOdds === 'live',
            $marketOdds === 'prematch',
            $kickoffByMatch,
        );

        $rows = $matches->map(function (FootballMatch $match) use ($stats, $xgByScope, $scopeByMatch, $marketProbabilities): array {
            $home = $stats->get($match->id.':'.$match->home_team_id);
            $away = $stats->get($match->id.':'.$match->away_team_id);
            $xgProvider = $xgByScope[$scopeByMatch[$match->id] ?? 'inconnu|inconnu']['provider'] ?? null;
            $homeXg = $home?->trainingXg($xgProvider);
            $awayXg = $away?->trainingXg($xgProvider);

            return [
                'date' => Carbon::parse($match->match_date_utc)->toDateString(),
                'home_team' => $match->homeTeam?->name,
                'away_team' => $match->awayTeam?->name,
                'home_goals' => (int) $match->home_score,
                'away_goals' => (int) $match->away_score,
                'competition' => $match->league?->code ?? 'unknown',
                'season' => $match->season?->name ?? 'unknown',
                'home_xg' => $homeXg,
                'away_xg' => $awayXg,
                'home_xg_provider' => $homeXg === null ? null : $xgProvider,
                'away_xg_provider' => $awayXg === null ? null : $xgProvider,
                'home_shots' => $home?->shots,
                'away_shots' => $away?->shots,
                'home_shots_on_target' => $home?->shots_on_target,
                'away_shots_on_target' => $away?->shots_on_target,
                // Probabilités 1N2 du marché, marge retirée. Null quand aucune
                // cote complète n'existe : le tuner ignore alors ce match.
                'market_home' => $marketProbabilities[$match->id]['home'] ?? null,
                'market_draw' => $marketProbabilities[$match->id]['draw'] ?? null,
                'market_away' => $marketProbabilities[$match->id]['away'] ?? null,
                'market_odds_kind' => $marketProbabilities[$match->id]['kind'] ?? null,
            ];
        })->filter(fn (array $row): bool => $row['home_team'] !== null && $row['away_team'] !== null)->values();

        $path = (string) $this->option('output');
        $absolute = str_starts_with($path, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:/', $path)
            ? $path
            : base_path($path);
        $directory = dirname($absolute);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            $this->error("Impossible de créer le dossier {$directory}.");

            return self::FAILURE;
        }

        $payload = [
            'generated_at' => now()->utc()->toIso8601String(),
            'source' => 'prono-ia export',
            'matches' => $rows->all(),
        ];

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($encoded === false || file_put_contents($absolute, $encoded) === false) {
            $this->error("Écriture impossible dans {$absolute}.");

            return self::FAILURE;
        }

        $withXg = $rows->filter(fn (array $row): bool => $row['home_xg'] !== null && $row['away_xg'] !== null)->count();
        $withMarket = $rows->filter(fn (array $row): bool => $row['market_home'] !== null)->count();
        $sourceLabel = $xgByScope === []
            ? 'aucune'
            : collect($xgByScope)
                ->map(fn (array $entry, string $scope): string => $scope.' → '.$entry['provider'])
                ->implode(', ');

        $this->table(
            ['Matchs exportés', 'Avec xG', 'Avec cotes', 'Sources xG', 'Compétitions', 'Fichier'],
            [[
                $rows->count(),
                $withXg,
                $withMarket,
                $sourceLabel,
                $rows->pluck('competition')->unique()->implode(', '),
                $absolute,
            ]]
        );

        if ($withXg === 0) {
            $this->warn('Aucun xG disponible : le backtest comparera uniquement Dixon-Coles et la calibration.');
        }

        return self::SUCCESS;
    }

    /**
     * Probabilités 1N2 du marché pour chaque match, marge retirée.
     *
     * Par défaut, la cote de clôture est la référence et la dernière cote
     * complète sert de repli. Avec `$prematchOnly`, la dernière série complète
     * est choisie uniquement parmi les snapshots strictement antérieurs au
     * coup d'envoi. Une seule source par match.
     *
     * @param  array<int, int>  $matchIds
     * @return array<int, array{home: float, draw: float, away: float, kind: string}>
     */
    private function marketProbabilitiesByMatch(
        array $matchIds,
        OddsService $oddsService,
        bool $liveOnly = false,
        bool $prematchOnly = false,
        array $kickoffByMatch = [],
    ): array
    {
        $marketId = Market::query()->where('code', '1N2')->value('id');
        if ($marketId === null) {
            return [];
        }

        $probabilities = [];
        $closingModes = $prematchOnly ? [null] : ($liveOnly ? [false] : [true, false]);
        foreach ($closingModes as $closing) {
            $missing = array_values(array_diff($matchIds, array_keys($probabilities)));
            if ($missing === []) {
                break;
            }

            $snapshots = OddsSnapshot::query()
                ->whereIn('match_id', $missing)
                ->where('market_id', (int) $marketId)
                ->whereIn('selection', ['HOME', 'DRAW', 'AWAY'])
                ->when($closing !== null, fn ($query) => $query->where('is_closing', $closing))
                ->orderBy('snapshot_time_utc')
                ->get(['match_id', 'bookmaker_id', 'selection', 'decimal_odds', 'snapshot_time_utc']);

            if ($prematchOnly) {
                $snapshots = $snapshots->filter(function (OddsSnapshot $snapshot) use ($kickoffByMatch): bool {
                    $kickoff = $kickoffByMatch[$snapshot->match_id] ?? null;

                    return $kickoff !== null && $snapshot->snapshot_time_utc->lt($kickoff);
                });
            }

            $sets = [];
            foreach ($snapshots as $snapshot) {
                $key = $snapshot->match_id.'|'.$snapshot->bookmaker_id.'|'.$snapshot->snapshot_time_utc->timestamp;
                $sets[$key][$snapshot->selection] = (float) $snapshot->decimal_odds;
            }

            $latest = [];
            foreach ($sets as $key => $odds) {
                if (count($odds) !== 3) {
                    continue;
                }
                [$matchId, , $timestamp] = array_map('intval', explode('|', $key));
                if (! isset($latest[$matchId]) || $latest[$matchId][1] < $timestamp) {
                    $latest[$matchId] = [$odds, $timestamp];
                }
            }

            foreach ($latest as $matchId => [$odds]) {
                $decimal = [$odds['HOME'], $odds['DRAW'], $odds['AWAY']];
                if (min($decimal) <= 1.0) {
                    continue;
                }

                $fair = $oddsService->proportionalProbabilities($decimal);
                $probabilities[(int) $matchId] = [
                    'home' => round((float) $fair[0], 6),
                    'draw' => round((float) $fair[1], 6),
                    'away' => round((float) $fair[2], 6),
                    'kind' => $prematchOnly ? 'prematch' : ($closing ? 'closing' : 'live'),
                ];
            }
        }

        return $probabilities;
    }

    /** Clé de portée du choix de source xG : une compétition et une saison. */
    private function scopeKey(?string $competition, ?string $season): string
    {
        return ($competition ?? 'inconnu').'|'.($season ?? 'inconnu');
    }

    /** @param array<int, int> $matchIds */
    private function statsByMatch(array $matchIds): Collection
    {
        return TeamMatchStat::query()
            ->whereIn('match_id', $matchIds)
            ->get()
            ->keyBy(fn (TeamMatchStat $stat): string => $stat->match_id.':'.$stat->team_id);
    }
}
