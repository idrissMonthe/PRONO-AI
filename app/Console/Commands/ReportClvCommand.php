<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Suit l'avantage du modèle contre la ligne de clôture 1N2.
 *
 * Pour chaque match terminé de la période prospective, prend la dernière
 * publication officielle avant le coup d'envoi (probabilités 1N2 figées) et
 * la ligne de clôture 1N2 (série complète marquée `is_closing`). Mesure :
 * - l'écart moyen modèle − clôture sur domicile, nul et extérieur ;
 * - la log loss du modèle et de la clôture ;
 * - le CLV de la sélection publiée quand elle porte sur le 1N2 :
 *   - CLV brut = ln(cote à la publication / cote brute de clôture) ; sa
 *     valeur neutre est 0 ;
 *   - CLV juste = ln(cote à la publication / cote juste de clôture), même
 *     formule que les paris virtuels ; sa valeur neutre vaut −marge.
 * Aucune donnée n'est modifiée.
 */
class ReportClvCommand extends Command
{
    protected $signature = 'oracle:report-clv
        {--from=2026-12-12 : Premier jour WAT de la période suivie}
        {--output=backtest/clv-report.json : Rapport JSON, relatif à storage/app}';

    protected $description = 'Suit la valeur du modèle contre la ligne de clôture 1N2 (CLV et écart de probabilité).';

    public function handle(): int
    {
        $fromDate = (string) $this->option('from');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
            $this->error('Option --from invalide : utiliser le format YYYY-MM-DD.');

            return self::FAILURE;
        }

        try {
            $fromUtc = CarbonImmutable::parse($fromDate, 'Africa/Douala')->startOfDay()->utc();
        } catch (\Throwable) {
            $this->error('Option --from invalide : date calendrier incorrecte.');

            return self::FAILURE;
        }

        $marketId = DB::table('markets')->where('code', '1N2')->value('id');

        // Dernière publication officielle strictement avant le coup d'envoi.
        // Triée du plus récent au plus ancien : la première ligne conservée
        // par match est la plus récente.
        $latestByMatch = [];
        $rows = DB::table('prediction_snapshots as ps')
            ->join('matches as m', 'm.id', '=', 'ps.match_id')
            ->leftJoin('leagues as l', 'l.id', '=', 'm.league_id')
            ->where('ps.category', 'published')
            ->whereNotNull('ps.prediction_id')
            ->where('ps.published_at_utc', '>=', $fromUtc->toDateTimeString())
            ->where('m.status', 'FINISHED')
            ->whereNotNull('m.home_score')
            ->whereNotNull('m.away_score')
            ->where('m.match_date_utc', '>=', $fromUtc->toDateTimeString())
            ->whereColumn('ps.published_at_utc', '<', 'm.match_date_utc')
            ->orderByDesc('ps.published_at_utc')
            ->orderByDesc('ps.id')
            ->get([
                'ps.match_id', 'ps.prediction_id', 'ps.market_key', 'ps.selection',
                'ps.odds_at_publication', 'm.match_date_utc',
                'm.home_score', 'm.away_score', 'l.code as competition',
            ]);

        foreach ($rows as $row) {
            $matchId = (int) $row->match_id;
            if (! isset($latestByMatch[$matchId])) {
                $latestByMatch[$matchId] = $row;
            }
        }

        $rejected = ['missing_frozen_probabilities' => 0, 'missing_closing_line' => 0];
        $observations = [];

        if ($latestByMatch !== []) {
            $predictionIds = array_values(array_unique(array_map(
                fn ($row): int => (int) $row->prediction_id,
                $latestByMatch
            )));

            $modelByPrediction = [];
            foreach (DB::table('feature_snapshots')
                ->whereIn('prediction_id', $predictionIds)
                ->orderByDesc('id')
                ->get(['prediction_id', 'variables']) as $feature) {
                $predictionId = (int) $feature->prediction_id;
                if (array_key_exists($predictionId, $modelByPrediction)) {
                    continue;
                }
                $variables = json_decode((string) $feature->variables, true);
                $modelByPrediction[$predictionId] = is_array($variables)
                    ? $this->probabilityVector($variables['model_probabilities'] ?? null)
                    : null;
            }

            $closingByMatch = $marketId === null
                ? []
                : $this->closingLines(array_keys($latestByMatch), (int) $marketId);

            foreach ($latestByMatch as $matchId => $row) {
                $model = $modelByPrediction[(int) $row->prediction_id] ?? null;
                if ($model === null) {
                    $rejected['missing_frozen_probabilities']++;

                    continue;
                }

                $closing = $closingByMatch[$matchId] ?? null;
                $closingProbabilities = $closing === null ? null : $this->proportionalProbabilities($closing);
                if ($closingProbabilities === null) {
                    $rejected['missing_closing_line']++;

                    continue;
                }

                $actual = match (true) {
                    (int) $row->home_score > (int) $row->away_score => 0,
                    (int) $row->home_score === (int) $row->away_score => 1,
                    default => 2,
                };

                $oddsAtPublication = is_numeric($row->odds_at_publication)
                    ? (float) $row->odds_at_publication
                    : null;

                $observations[] = [
                    'competition' => (string) ($row->competition ?? 'inconnu'),
                    'actual' => $actual,
                    'model' => $model,
                    'closing' => $closingProbabilities,
                    'closing_odds' => $closing,
                    'published_side' => $this->selectionSide((string) $row->market_key, (string) $row->selection),
                    'odds_at_publication' => $oddsAtPublication !== null && $oddsAtPublication > 1.0
                        ? $oddsAtPublication
                        : null,
                ];
            }
        }

        $byCompetition = [];
        foreach ($observations as $observation) {
            $byCompetition[$observation['competition']][] = $observation;
        }
        ksort($byCompetition);

        $competitionRows = [];
        foreach ($byCompetition as $competition => $group) {
            $competitionRows[] = $this->summary((string) $competition, $group);
        }
        $total = $this->summary('TOTAL', $observations);

        $payload = [
            'generated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'from' => $fromDate,
            'rule' => "dernière publication officielle strictement avant le coup d'envoi ; série 1N2 de clôture complète du même bookmaker et du même horodatage, au plus tard au coup d'envoi ; marge retirée proportionnelle",
            'rejected' => $rejected,
            'by_competition' => $competitionRows,
            'total' => $total,
        ];

        $path = storage_path('app/'.ltrim((string) $this->option('output'), '/'));
        $directory = dirname($path);
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL);

        if ($observations === []) {
            $this->warn(sprintf(
                'Aucun match évaluable depuis %s. En attente de matchs terminés avec pronostic figé et ligne de clôture 1N2.',
                $fromDate
            ));
            $this->line('Rejets : '.json_encode($rejected, JSON_UNESCAPED_UNICODE));
            $this->line('Rapport : '.$path);

            return self::SUCCESS;
        }

        $this->line("Période suivie : {$fromDate} WAT → aujourd'hui ; dernière publication avant le coup d'envoi.");
        $tableRows = [];
        foreach (array_merge($competitionRows, [$total]) as $summary) {
            $tableRows[] = [
                $summary['competition'],
                $summary['matches'],
                $this->number($summary['mean_edge_home']),
                $this->number($summary['mean_edge_draw']),
                $this->number($summary['mean_edge_away']),
                $this->number($summary['model_log_loss']),
                $this->number($summary['closing_log_loss']),
                $summary['mean_margin'] === null ? '—' : sprintf('%.2f %%', 100 * $summary['mean_margin']),
                $summary['mean_clv_raw'] === null ? '—' : sprintf('%+.4f', $summary['mean_clv_raw']),
                $summary['positive_clv_raw_share'] === null ? '—' : sprintf('%.0f %%', 100 * $summary['positive_clv_raw_share']),
            ];
        }
        $this->table(
            ['Compétition', 'Matchs', 'Écart dom.', 'Écart nul', 'Écart ext.', 'Log loss modèle', 'Log loss clôture', 'Marge clôt.', 'CLV brut', 'CLV brut > 0'],
            $tableRows
        );
        $this->line('Rejets : '.json_encode($rejected, JSON_UNESCAPED_UNICODE));
        $this->line('Rapport : '.$path);

        return self::SUCCESS;
    }

    /**
     * Ligne de clôture 1N2 par match : dernière série complète HOME/DRAW/AWAY
     * d'un même bookmaker et d'un même horodatage, au plus tard au coup d'envoi.
     *
     * @param  array<int, int>  $matchIds
     * @return array<int, array<string, float>>
     */
    private function closingLines(array $matchIds, int $marketId): array
    {
        $rows = DB::table('odds_snapshots as o')
            ->join('matches as m', 'm.id', '=', 'o.match_id')
            ->whereIn('o.match_id', $matchIds)
            ->where('o.market_id', $marketId)
            ->where('o.is_closing', true)
            ->whereIn('o.selection', ['HOME', 'DRAW', 'AWAY'])
            ->whereColumn('o.snapshot_time_utc', '<=', 'm.match_date_utc')
            ->get(['o.match_id', 'o.bookmaker_id', 'o.selection', 'o.decimal_odds', 'o.snapshot_time_utc']);

        $sets = [];
        foreach ($rows as $row) {
            $key = $row->match_id.'|'.$row->bookmaker_id.'|'.$row->snapshot_time_utc;
            $sets[$key]['match_id'] = (int) $row->match_id;
            $sets[$key]['bookmaker_id'] = (int) $row->bookmaker_id;
            $sets[$key]['timestamp'] = (string) $row->snapshot_time_utc;
            $sets[$key]['odds'][(string) $row->selection] = (float) $row->decimal_odds;
        }

        $lines = [];
        foreach ($sets as $set) {
            if (count($set['odds']) !== 3) {
                continue;
            }
            $matchId = $set['match_id'];
            $current = $lines[$matchId] ?? null;
            $better = $current === null
                || $set['timestamp'] > $current['timestamp']
                || ($set['timestamp'] === $current['timestamp'] && $set['bookmaker_id'] < $current['bookmaker_id']);
            if ($better) {
                $lines[$matchId] = [
                    'timestamp' => $set['timestamp'],
                    'bookmaker_id' => $set['bookmaker_id'],
                    'odds' => $set['odds'],
                ];
            }
        }

        return array_map(fn (array $line): array => $line['odds'], $lines);
    }

    /** @return array<int, float>|null Ordre : domicile, nul, extérieur. */
    private function probabilityVector(mixed $values): ?array
    {
        if (! is_array($values)) {
            return null;
        }

        $vector = isset($values['home'], $values['draw'], $values['away'])
            ? [$values['home'], $values['draw'], $values['away']]
            : (array_is_list($values) && count($values) === 3 ? array_values($values) : null);
        if ($vector === null) {
            return null;
        }

        foreach ($vector as $probability) {
            if (! is_numeric($probability) || (float) $probability <= 0 || (float) $probability >= 1) {
                return null;
            }
        }

        $sum = array_sum(array_map('floatval', $vector));
        if ($sum < 0.99 || $sum > 1.01) {
            return null;
        }

        return array_map(fn ($probability): float => (float) $probability / $sum, $vector);
    }

    /**
     * @param  array<string, float>  $odds
     * @return array<int, float>|null Ordre : domicile, nul, extérieur.
     */
    private function proportionalProbabilities(array $odds): ?array
    {
        $decimal = [$odds['HOME'] ?? null, $odds['DRAW'] ?? null, $odds['AWAY'] ?? null];
        foreach ($decimal as $value) {
            if (! is_numeric($value) || (float) $value <= 1.0) {
                return null;
            }
        }

        $inverse = array_map(fn ($value): float => 1.0 / (float) $value, $decimal);
        $sum = array_sum($inverse);
        if ($sum <= 0.0) {
            return null;
        }

        return array_map(fn (float $value): float => $value / $sum, $inverse);
    }

    /** Issue HOME/DRAW/AWAY seulement quand la sélection publiée porte sur le 1N2. */
    private function selectionSide(string $marketKey, string $selection): ?string
    {
        if (! in_array(strtolower(trim($marketKey)), ['1n2', '1x2'], true)) {
            return null;
        }

        return match (strtolower(trim($selection))) {
            'home', '1' => 'HOME',
            'draw', 'n', 'x' => 'DRAW',
            'away', '2' => 'AWAY',
            default => null,
        };
    }

    /** @param array<int, array<string, mixed>> $observations */
    private function summary(string $competition, array $observations): array
    {
        $count = count($observations);
        if ($count === 0) {
            return [
                'competition' => $competition,
                'matches' => 0,
                'mean_edge_home' => null,
                'mean_edge_draw' => null,
                'mean_edge_away' => null,
                'model_log_loss' => null,
                'closing_log_loss' => null,
                'delta_log_loss' => null,
                'mean_margin' => null,
                'published_1n2' => 0,
                'published_edge' => null,
                'clv_count' => 0,
                'mean_clv' => null,
                'median_clv' => null,
                'positive_clv_share' => null,
                'mean_clv_raw' => null,
                'median_clv_raw' => null,
                'positive_clv_raw_share' => null,
            ];
        }

        $edge = [0.0, 0.0, 0.0];
        $modelLogLoss = 0.0;
        $closingLogLoss = 0.0;
        $marginSum = 0.0;
        $publishedCount = 0;
        $publishedEdge = 0.0;
        $clvValues = [];
        $rawClvValues = [];
        $sideIndex = ['HOME' => 0, 'DRAW' => 1, 'AWAY' => 2];
        $selectionBySide = ['HOME', 'DRAW', 'AWAY'];

        foreach ($observations as $observation) {
            $actual = (int) $observation['actual'];
            $model = $observation['model'];
            $closing = $observation['closing'];
            for ($index = 0; $index < 3; $index++) {
                $edge[$index] += $model[$index] - $closing[$index];
            }
            $modelLogLoss -= log(max(1e-12, $model[$actual]));
            $closingLogLoss -= log(max(1e-12, $closing[$actual]));
            $marginSum += array_sum(array_map(fn (float $value): float => 1.0 / $value, array_values($observation['closing_odds']))) - 1.0;

            $side = $observation['published_side'] === null ? null : $sideIndex[$observation['published_side']];
            if ($side === null) {
                continue;
            }
            $publishedCount++;
            $publishedEdge += $model[$side] - $closing[$side];
            $odds = $observation['odds_at_publication'];
            if ($odds !== null && $closing[$side] > 0.0) {
                $clvValues[] = log($odds * $closing[$side]);
                $rawClosing = $observation['closing_odds'][$selectionBySide[$side]] ?? null;
                if (is_numeric($rawClosing) && (float) $rawClosing > 1.0) {
                    $rawClvValues[] = log($odds / (float) $rawClosing);
                }
            }
        }

        $clvCount = count($clvValues);
        $meanClv = $clvCount > 0 ? array_sum($clvValues) / $clvCount : null;
        $medianClv = null;
        if ($clvCount > 0) {
            sort($clvValues);
            $middle = intdiv($clvCount, 2);
            $medianClv = $clvCount % 2 === 1
                ? $clvValues[$middle]
                : ($clvValues[$middle - 1] + $clvValues[$middle]) / 2;
        }
        $positive = $clvCount > 0
            ? count(array_filter($clvValues, fn (float $value): bool => $value > 0)) / $clvCount
            : null;

        [$meanRawClv, $medianRawClv, $positiveRaw] = $this->clvStats($rawClvValues);

        return [
            'competition' => $competition,
            'matches' => $count,
            'mean_edge_home' => round($edge[0] / $count, 6),
            'mean_edge_draw' => round($edge[1] / $count, 6),
            'mean_edge_away' => round($edge[2] / $count, 6),
            'model_log_loss' => round($modelLogLoss / $count, 6),
            'closing_log_loss' => round($closingLogLoss / $count, 6),
            'delta_log_loss' => round(($modelLogLoss - $closingLogLoss) / $count, 6),
            'mean_margin' => round($marginSum / $count, 6),
            'published_1n2' => $publishedCount,
            'published_edge' => $publishedCount > 0 ? round($publishedEdge / $publishedCount, 6) : null,
            'clv_count' => $clvCount,
            'mean_clv' => $meanClv === null ? null : round($meanClv, 6),
            'median_clv' => $medianClv === null ? null : round($medianClv, 6),
            'positive_clv_share' => $positive === null ? null : round($positive, 4),
            'mean_clv_raw' => $meanRawClv,
            'median_clv_raw' => $medianRawClv,
            'positive_clv_raw_share' => $positiveRaw,
        ];
    }

    /**
     * @param  array<int, float>  $values
     * @return array{0: float|null, 1: float|null, 2: float|null} Moyenne, médiane, part positive.
     */
    private function clvStats(array $values): array
    {
        $count = count($values);
        if ($count === 0) {
            return [null, null, null];
        }

        sort($values);
        $middle = intdiv($count, 2);
        $median = $count % 2 === 1
            ? $values[$middle]
            : ($values[$middle - 1] + $values[$middle]) / 2;
        $positive = count(array_filter($values, fn (float $value): bool => $value > 0)) / $count;

        return [
            round(array_sum($values) / $count, 6),
            round($median, 6),
            round($positive, 4),
        ];
    }

    private function number(?float $value): string
    {
        return $value === null ? '—' : sprintf('%+.4f', $value);
    }
}
