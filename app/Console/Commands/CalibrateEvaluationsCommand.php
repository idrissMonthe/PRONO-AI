<?php

namespace App\Console\Commands;

use App\Models\CalibrationModel;
use App\Services\Prediction\Calibration\PlattCalibrator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Apprend des erreurs passées : ajuste une calibration Platt sur les
 * prédictions 1N2 déjà réglées, puis la compare au modèle servi.
 *
 * La comparaison est chronologique. Pour chaque fenêtre de test, la
 * calibration n'est ajustée que sur les prédictions antérieures. Les
 * probabilités de référence sont celles enregistrées par le modèle servi
 * (`predictions.prob_home/prob_draw/prob_away`), jamais recalculées.
 *
 * Règle de décision : le candidat n'est écrit dans `calibration_models` que
 * s'il bat la référence sur la log loss des fenêtres de test, avec au moins
 * `--min-test` prédictions. Aucun chemin de service ne lit cette table : un
 * candidat enregistré reste inactif.
 */
class CalibrateEvaluationsCommand extends Command
{
    protected $signature = 'oracle:calibrate-evaluations
        {--folds=2 : Nombre de fenêtres chronologiques de test}
        {--min-test=30 : Prédictions minimales par fenêtre de test}
        {--per-competition : Ajuste une calibration séparée par championnat}
        {--min-samples=50 : Prédictions minimales pour ajuster une calibration}
        {--output=storage/app/backtest/calibration-evaluations.json : Rapport JSON}
        {--dry-run : Compare sans enregistrer de candidat}';

    protected $description = 'Ajuste une calibration 1N2 sur les prédictions évaluées et la compare au modèle servi, sans l’activer';

    private const OUTCOMES = ['HOME', 'DRAW', 'AWAY'];

    public function handle(): int
    {
        $folds = max(1, (int) $this->option('folds'));
        $minTest = max(1, (int) $this->option('min-test'));
        $perCompetition = (bool) $this->option('per-competition');
        $minSamples = max(2, (int) ($this->option('min-samples') ?: PlattCalibrator::MIN_SAMPLES));
        $dryRun = (bool) $this->option('dry-run');
        $mode = $perCompetition ? 'per_competition' : 'global';

        $rows = $this->evaluatedPredictions();
        $this->line('Prédictions 1N2 déjà réglées : '.count($rows).'.');

        if (count($rows) < PlattCalibrator::MIN_SAMPLES + $minTest) {
            $this->error(sprintf(
                'Échantillon insuffisant : %d prédiction(s) pour un minimum de %d (calibration) + %d (test).',
                count($rows),
                PlattCalibrator::MIN_SAMPLES,
                $minTest,
            ));

            return self::FAILURE;
        }

        $chunks = $this->chronologicalChunks($rows, $folds + 1);
        if ($chunks === null || count($chunks[0]) < PlattCalibrator::MIN_SAMPLES) {
            $this->error('Fenêtre d’entraînement trop courte pour ajuster la calibration.');

            return self::FAILURE;
        }

        $foldReports = [];
        $rawLosses = [];
        $calibratedLosses = [];
        $rawRows = [];
        $calibratedRows = [];
        $competitionStats = [];
        $calibratedCompetitions = [];

        for ($fold = 1; $fold <= $folds; $fold++) {
            $train = array_merge(...array_slice($chunks, 0, $fold));
            $test = $chunks[$fold] ?? [];
            if (count($test) < $minTest) {
                $this->warn("Fenêtre {$fold} ignorée : ".count($test)." prédiction(s) de test, minimum {$minTest}.");

                continue;
            }

            $calibrators = $perCompetition
                ? $this->fitByCompetition($train, $minSamples)
                : ['*' => (new PlattCalibrator())->fit(
                    array_column($train, 'probabilities'),
                    array_column($train, 'outcome'),
                    $minSamples,
                )];

            if (($calibrators['*'] ?? null) instanceof PlattCalibrator && ! $calibrators['*']->isFitted()) {
                $this->warn("Fenêtre {$fold} ignorée : calibration non ajustable sur ".count($train).' prédictions.');

                continue;
            }
            if ($perCompetition && $calibrators === []) {
                $this->warn("Fenêtre {$fold} ignorée : aucun championnat n’atteint ".PlattCalibrator::MIN_SAMPLES.' prédictions.');

                continue;
            }

            $raw = [];
            $calibrated = [];
            $foldRawRows = [];
            $foldCalibratedRows = [];
            foreach ($test as $row) {
                $competition = $row['competition'];
                $calibrator = $perCompetition
                    ? ($calibrators[$competition] ?? null)
                    : $calibrators['*'];
                $transformed = $calibrator?->transformRow($row['probabilities']) ?? $row['probabilities'];
                $rawLoss = $this->logLoss($row['probabilities'], $row['outcome']);
                $calibratedLoss = $this->logLoss($transformed, $row['outcome']);
                $raw[] = $rawLoss;
                $calibrated[] = $calibratedLoss;
                $rawRows[] = ['probabilities' => $row['probabilities'], 'outcome' => $row['outcome']];
                $calibratedRows[] = ['probabilities' => $transformed, 'outcome' => $row['outcome']];
                $foldRawRows[] = ['probabilities' => $row['probabilities'], 'outcome' => $row['outcome']];
                $foldCalibratedRows[] = ['probabilities' => $transformed, 'outcome' => $row['outcome']];

                $competitionStats[$competition] ??= ['raw' => [], 'calibrated' => [], 'calibrated_by_league' => 0];
                $competitionStats[$competition]['raw'][] = $rawLoss;
                $competitionStats[$competition]['calibrated'][] = $calibratedLoss;
                if ($calibrator !== null) {
                    $calibratedCompetitions[$competition] = true;
                    $competitionStats[$competition]['calibrated_by_league'] = 1;
                }
            }
            $rawLosses = array_merge($rawLosses, $raw);
            $calibratedLosses = array_merge($calibratedLosses, $calibrated);

            $foldReports[] = [
                'fold' => $fold,
                'train_count' => count($train),
                'test_count' => count($test),
                'train_first_date' => $train[0]['date'],
                'test_first_date' => $test[0]['date'],
                'test_last_date' => $test[count($test) - 1]['date'],
                'raw_log_loss' => round($this->mean($raw), 6),
                'calibrated_log_loss' => round($this->mean($calibrated), 6),
                'delta' => round($this->mean($calibrated) - $this->mean($raw), 6),
                'raw_brier' => round($this->brier($foldRawRows), 6),
                'calibrated_brier' => round($this->brier($foldCalibratedRows), 6),
            ];
        }

        if ($foldReports === []) {
            $this->error('Aucune fenêtre de test exploitable.');

            return self::FAILURE;
        }

        $rawMean = $this->mean($rawLosses);
        $calibratedMean = $this->mean($calibratedLosses);
        $delta = $calibratedMean - $rawMean;
        $improved = $delta < 0.0 && (! $perCompetition || $calibratedCompetitions !== []);
        $finalModel = $perCompetition
            ? null
            : (new PlattCalibrator())->fit(
                array_column($rows, 'probabilities'),
                array_column($rows, 'outcome'),
                $minSamples,
            );
        $finalCalibrators = $perCompetition ? $this->fitByCompetition($rows, $minSamples) : [];

        $competitionReports = [];
        foreach ($competitionStats as $code => $stats) {
            $competitionReports[] = [
                'competition' => $code,
                'test_count' => count($stats['raw']),
                'raw_log_loss' => round($this->mean($stats['raw']), 6),
                'calibrated_log_loss' => round($this->mean($stats['calibrated']), 6),
                'delta' => round($this->mean($stats['calibrated']) - $this->mean($stats['raw']), 6),
                'calibrator_fitted' => ($stats['calibrated_by_league'] ?? 0) === 1,
            ];
        }
        usort($competitionReports, fn (array $a, array $b): int => $b['test_count'] <=> $a['test_count']);

        $summary = [
            'mode' => $mode,
            'min_samples' => $minSamples,
            'reference' => 'predictions servies (prob_home/prob_draw/prob_away)',
            'source' => 'prediction_evaluations:1N2',
            'evaluated_predictions' => count($rows),
            'test_predictions' => count($rawLosses),
            'calibrated_competitions' => array_keys($calibratedCompetitions),
            'raw_log_loss' => round($rawMean, 6),
            'calibrated_log_loss' => round($calibratedMean, 6),
            'delta' => round($delta, 6),
            'raw_brier' => round($this->brier($rawRows), 6),
            'calibrated_brier' => round($this->brier($calibratedRows), 6),
            'raw_ece' => round($this->ece($rawRows), 6),
            'calibrated_ece' => round($this->ece($calibratedRows), 6),
            'improved' => $improved,
        ];

        if ($perCompetition) {
            $this->line('Mode : calibration séparée par championnat, minimum '.$minSamples.' prédictions d’entraînement par ligue.');
        }
        $this->table(
            ['Fenêtre', 'Entraînement', 'Test', 'Log loss servi', 'Log loss calibré', 'Delta'],
            array_map(fn (array $fold): array => [
                $fold['fold'],
                $fold['train_count'],
                $fold['test_count'],
                number_format($fold['raw_log_loss'], 5),
                number_format($fold['calibrated_log_loss'], 5),
                sprintf('%+.5f', $fold['delta']),
            ], $foldReports),
        );

        if ($perCompetition && $competitionReports !== []) {
            $this->table(
                ['Ligue', 'Test', 'Calibrée', 'Log loss servi', 'Log loss calibré', 'Delta'],
                array_map(fn (array $line): array => [
                    $line['competition'],
                    $line['test_count'],
                    $line['calibrator_fitted'] ? 'oui' : 'non',
                    number_format($line['raw_log_loss'], 5),
                    number_format($line['calibrated_log_loss'], 5),
                    sprintf('%+.5f', $line['delta']),
                ], $competitionReports),
            );
        }

        $this->line(sprintf(
            'Référence (modèle servi) : log loss %.5f · calibration : %.5f · delta %+.5f.',
            $rawMean,
            $calibratedMean,
            $delta,
        ));

        $version = null;
        if (! $improved) {
            $this->warn('La calibration ne gagne pas : aucun candidat enregistré, le modèle servi reste inchangé.');
        } elseif ($dryRun) {
            $this->info('La calibration gagne. Mode dry-run : aucun candidat enregistré.');
        } elseif ($perCompetition) {
            $version = $this->storePerCompetitionCandidate($finalCalibrators, $summary, $foldReports);
            $this->info("Candidat par championnat enregistré (inactif, aucun service ne le lit) : {$version}.");
        } else {
            $version = $this->storeCandidate($finalModel, $summary, $foldReports);
            $this->info("Candidat enregistré (inactif, aucun service ne le lit) : {$version}.");
        }

        $this->writeReport([
            'generated_at' => now()->utc()->toIso8601String(),
            'folds' => $foldReports,
            'by_competition' => $competitionReports,
            'summary' => $summary,
            'candidate_version' => $version,
            'activated' => false,
            'decision' => $improved
                ? ($dryRun ? 'candidate_not_saved_dry_run' : 'candidate_saved_inactive')
                : 'rejected_no_gain',
        ]);

        return self::SUCCESS;
    }

    /**
     * Une ligne par match : la prédiction officielle d'abord, sinon la plus
     * récente. Le résultat vient du score, jamais d'un libellé recopié.
     *
     * @return array<int, array{date: string, competition: string, probabilities: array<int, float>, outcome: int}>
     */
    private function evaluatedPredictions(): array
    {
        $records = DB::select(<<<'SQL'
            SELECT p.id AS prediction_id, p.match_id, p.prob_home, p.prob_draw, p.prob_away,
                   DATE(m.match_date_utc) AS day, m.home_score, m.away_score, l.code AS competition
            FROM predictions p
            JOIN matches m ON m.id = p.match_id
            JOIN leagues l ON l.id = m.league_id
            WHERE m.status = 'FINISHED'
              AND m.home_score IS NOT NULL
              AND m.away_score IS NOT NULL
              AND EXISTS (
                  SELECT 1 FROM prediction_evaluations e
                  WHERE e.prediction_id = p.id AND e.market_key = '1N2'
              )
            ORDER BY m.match_date_utc ASC, p.is_official DESC, p.id DESC
        SQL);

        $rows = [];
        foreach ($records as $record) {
            $matchId = (int) $record->match_id;
            if (isset($rows[$matchId])) {
                continue;
            }

            $probabilities = [(float) $record->prob_home, (float) $record->prob_draw, (float) $record->prob_away];
            $total = array_sum($probabilities);
            if ($total <= 0.0) {
                continue;
            }

            $home = (int) $record->home_score;
            $away = (int) $record->away_score;
            $rows[$matchId] = [
                'date' => (string) $record->day,
                'competition' => (string) ($record->competition ?: 'unknown'),
                'probabilities' => array_map(fn (float $value): float => $value / $total, $probabilities),
                'outcome' => $home > $away ? 0 : ($home === $away ? 1 : 2),
            ];
        }

        return array_values($rows);
    }

    /**
     * Un calibrateur par championnat, ajusté sur ses seules prédictions
     * antérieures. Une ligue sous le seuil n'est pas calibrée : elle garde les
     * probabilités servies, donc ne peut pas être dégradée.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, PlattCalibrator>
     */
    private function fitByCompetition(array $rows, ?int $minSamples = null): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row['competition']][] = $row;
        }

        $calibrators = [];
        foreach ($grouped as $competition => $subset) {
            $calibrator = (new PlattCalibrator())->fit(
                array_column($subset, 'probabilities'),
                array_column($subset, 'outcome'),
                $minSamples,
            );
            if ($calibrator->isFitted()) {
                $calibrators[$competition] = $calibrator;
            }
        }

        return $calibrators;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, array<string, mixed>>>|null
     */
    private function chronologicalChunks(array $rows, int $parts): ?array
    {
        $total = count($rows);
        if ($parts < 2 || $total < $parts) {
            return null;
        }

        $base = intdiv($total, $parts);
        $remainder = $total % $parts;
        $chunks = [];
        $offset = 0;
        for ($index = 0; $index < $parts; $index++) {
            $size = $base + ($index < $remainder ? 1 : 0);
            $chunks[] = array_slice($rows, $offset, $size);
            $offset += $size;
        }

        return $chunks;
    }

    /** @param array<int, float> $probabilities */
    private function logLoss(array $probabilities, int $outcome): float
    {
        return -log(max($probabilities[$outcome], 1e-12));
    }

    /** @param array<int, float> $probabilities */
    private function oneHot(int $outcome): array
    {
        return [0 => $outcome === 0 ? 1.0 : 0.0, 1 => $outcome === 1 ? 1.0 : 0.0, 2 => $outcome === 2 ? 1.0 : 0.0];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function brier(array $rows): float
    {
        if ($rows === []) {
            return 0.0;
        }

        $total = 0.0;
        foreach ($rows as $row) {
            $probabilities = $row['probabilities'];
            $target = $this->oneHot($row['outcome']);
            foreach ([0, 1, 2] as $class) {
                $total += ($probabilities[$class] - $target[$class]) ** 2;
            }
        }

        return $total / count($rows);
    }

    /**
     * ECE sur la classe la plus probable : écart moyen entre la confiance
     * affichée et le taux de réussite observé, en 10 tranches.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function ece(array $rows): float
    {
        if ($rows === []) {
            return 0.0;
        }

        $bins = [];
        foreach ($rows as $row) {
            $probabilities = $row['probabilities'];
            $pick = array_keys($probabilities, max($probabilities))[0];
            $confidence = $probabilities[$pick];
            $bin = min(9, (int) floor($confidence * 10));
            $bins[$bin][] = ['confidence' => $confidence, 'correct' => $pick === $row['outcome']];
        }

        $total = count($rows);
        $ece = 0.0;
        foreach ($bins as $bucket) {
            $count = count($bucket);
            $ece += ($count / $total) * abs(
                $this->mean(array_column($bucket, 'confidence'))
                - (array_sum(array_column($bucket, 'correct')) / $count)
            );
        }

        return $ece;
    }

    /**
     * @param  array<int, float>  $values
     */
    private function mean(array $values): float
    {
        return $values === [] ? 0.0 : array_sum($values) / count($values);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<int, array<string, mixed>>  $foldReports
     */
    private function storeCandidate(PlattCalibrator $calibrator, array $summary, array $foldReports): string
    {
        $model = $calibrator->state();
        $version = 'calib_platt_1n2_'.now()->utc()->format('Ymd_His');
        $lastFold = $foldReports[count($foldReports) - 1];

        CalibrationModel::create([
            'version_name' => $version,
            'method' => 'platt',
            'parameters' => [
                'classes' => self::OUTCOMES,
                'params' => $model['params'],
                'fitted_on' => count($summary['evaluated_predictions']),
                'source' => $summary['source'],
                'reference' => $summary['reference'],
                'folds' => $foldReports,
            ],
            'validation_range' => $lastFold['test_first_date'].' → '.$lastFold['test_last_date'],
            'metrics_before' => [
                'log_loss' => $summary['raw_log_loss'],
                'brier' => $summary['raw_brier'],
                'ece' => $summary['raw_ece'],
                'sample_size' => $summary['test_predictions'],
            ],
            'metrics_after' => [
                'log_loss' => $summary['calibrated_log_loss'],
                'brier' => $summary['calibrated_brier'],
                'ece' => $summary['calibrated_ece'],
                'sample_size' => $summary['test_predictions'],
            ],
        ]);

        return $version;
    }

    /**
     * @param  array<string, PlattCalibrator>  $calibrators
     * @param  array<string, mixed>  $summary
     * @param  array<int, array<string, mixed>>  $foldReports
     */
    private function storePerCompetitionCandidate(array $calibrators, array $summary, array $foldReports): string
    {
        $version = 'calib_platt_1n2_by_competition_'.now()->utc()->format('Ymd_His');
        $lastFold = $foldReports[count($foldReports) - 1];

        CalibrationModel::create([
            'version_name' => $version,
            'method' => 'platt',
            'parameters' => [
                'mode' => 'per_competition',
                'classes' => self::OUTCOMES,
                'min_samples' => $summary['min_samples'],
                'calibrators' => array_map(
                    fn (PlattCalibrator $calibrator): array => $calibrator->state(),
                    $calibrators,
                ),
                'fitted_on' => $summary['evaluated_predictions'],
                'source' => $summary['source'],
                'reference' => $summary['reference'],
                'folds' => $foldReports,
            ],
            'validation_range' => $lastFold['test_first_date'].' → '.$lastFold['test_last_date'],
            'metrics_before' => [
                'log_loss' => $summary['raw_log_loss'],
                'brier' => $summary['raw_brier'],
                'ece' => $summary['raw_ece'],
                'sample_size' => $summary['test_predictions'],
            ],
            'metrics_after' => [
                'log_loss' => $summary['calibrated_log_loss'],
                'brier' => $summary['calibrated_brier'],
                'ece' => $summary['calibrated_ece'],
                'sample_size' => $summary['test_predictions'],
            ],
        ]);

        return $version;
    }

    /** @param array<string, mixed> $payload */
    private function writeReport(array $payload): void
    {
        $path = (string) $this->option('output');
        $absolute = preg_match('/^[A-Za-z]:/', $path) || str_starts_with($path, DIRECTORY_SEPARATOR)
            ? $path
            : base_path($path);
        $directory = dirname($absolute);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            $this->warn('Impossible de créer le dossier du rapport : '.$directory);

            return;
        }

        file_put_contents(
            $absolute,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
        );
        $this->line('Rapport écrit : '.$absolute);
    }
}
