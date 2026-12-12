<?php

namespace App\Console\Commands;

use App\Models\PredictionSnapshot;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;

/**
 * Compare les probabilités réellement figées avant le coup d'envoi aux cotes
 * 1N2 pré-match archivées dans le même snapshot. Ne rejoue aucun ancien match.
 */
class ReportForwardPredictionBacktestCommand extends Command
{
    protected $signature = 'oracle:report-forward-backtest
                            {--from=2026-12-12 : Premier jour WAT de la période de test}
                            {--max-age-hours=120 : Ancienneté maximale du pronostic avant le coup d\'envoi}';

    protected $description = 'Mesure le 1N2 sur la période prospective réservée au test, contre le marché';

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

        $maxAgeHours = max(1, min(720, (int) $this->option('max-age-hours')));
        $snapshots = PredictionSnapshot::query()
            ->where('category', 'published')
            ->where('published_at_utc', '>=', $fromUtc)
            ->whereHas('match', function ($query) use ($fromUtc): void {
                $query->where('status', 'FINISHED')
                    ->whereNotNull('home_score')
                    ->whereNotNull('away_score')
                    ->where('match_date_utc', '>=', $fromUtc)
                    ->whereColumn('prediction_snapshots.published_at_utc', '<', 'matches.match_date_utc');
            })
            ->with(['match.league', 'prediction.featureSnapshot'])
            ->orderByDesc('published_at_utc')
            ->get();

        $latestByMatch = [];
        $rejected = ['late_or_stale_forecast' => 0, 'missing_frozen_vectors' => 0, 'invalid_odds_timestamps' => 0];

        foreach ($snapshots as $snapshot) {
            $match = $snapshot->match;
            $prediction = $snapshot->prediction;
            $kickoff = $match?->match_date_utc;
            $publishedAt = $snapshot->published_at_utc;

            if (! $match || ! $prediction || ! $kickoff || ! $publishedAt
                || $kickoff->getTimestamp() <= $publishedAt->getTimestamp()
                || ($kickoff->getTimestamp() - $publishedAt->getTimestamp()) > ($maxAgeHours * 3600)) {
                $rejected['late_or_stale_forecast']++;

                continue;
            }

            $features = (array) ($prediction->featureSnapshot?->variables ?? []);
            $model = $this->probabilityVector($features['model_probabilities'] ?? null);
            $market = $this->probabilityVector($features['market_probabilities'] ?? null);
            if ($model === null || $market === null) {
                $rejected['missing_frozen_vectors']++;

                continue;
            }

            if (! $this->hasStrictlyPrematchOdds($features['odds_snapshot'] ?? [], $publishedAt, $kickoff)) {
                $rejected['invalid_odds_timestamps']++;

                continue;
            }

            // La requête est triée du plus récent au plus ancien : conserver la
            // première publication admissible évite les doublons par match.
            if (isset($latestByMatch[$match->id])) {
                continue;
            }

            $actual = match (true) {
                (int) $match->home_score > (int) $match->away_score => 0,
                (int) $match->home_score === (int) $match->away_score => 1,
                default => 2,
            };

            $latestByMatch[$match->id] = [
                'competition' => $match->league?->code ?? 'unknown',
                'actual' => $actual,
                'model' => $model,
                'market' => $market,
                'model_version' => $snapshot->model_version ?? 'unknown',
            ];
        }

        if ($latestByMatch === []) {
            $this->warn(sprintf(
                'Aucun match évaluable depuis %s. En attente de matchs terminés avec pronostic, probabilités et cotes pré-match figés.',
                $fromDate
            ));
            $this->line('Rejets : '.json_encode($rejected, JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $groups = collect($latestByMatch)->groupBy('competition');
        $rows = [];
        foreach ($groups->sortKeys() as $competition => $group) {
            $rows[] = $this->metricsRow((string) $competition, $group->all());
        }
        $rows[] = $this->metricsRow('TOTAL', array_values($latestByMatch));

        $this->line("Période prospective : {$fromDate} WAT → aujourd'hui ; snapshots publiés avant le coup d'envoi.");
        $this->table(
            ['Compétition', 'N', 'Log loss modèle', 'Log loss marché', 'Brier modèle', 'Brier marché'],
            array_map(fn (array $row): array => [
                $row['competition'],
                $row['sample_size'],
                $row['model_log_loss'],
                $row['market_log_loss'],
                $row['model_brier'],
                $row['market_brier'],
            ], $rows)
        );
        $this->line('Prévisions écartées : '.json_encode($rejected, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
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
        if ($vector === null || count($vector) !== 3) {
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
     * Vérifie que les trois cotes utilisées existaient au moment du pronostic
     * et avant le coup d'envoi.
     */
    private function hasStrictlyPrematchOdds(mixed $snapshots, CarbonInterface $publishedAt, CarbonInterface $kickoff): bool
    {
        if (! is_array($snapshots)) {
            return false;
        }

        $bySelection = [];
        foreach ($snapshots as $snapshot) {
            if (! is_array($snapshot) || ! is_string($snapshot['snapshot_time_utc'] ?? null)) {
                continue;
            }

            try {
                $capturedAt = CarbonImmutable::parse($snapshot['snapshot_time_utc'])->utc();
            } catch (\Throwable) {
                continue;
            }

            if ($capturedAt->gt($publishedAt) || ! $capturedAt->lt($kickoff)) {
                continue;
            }

            $selection = strtoupper((string) ($snapshot['selection'] ?? ''));
            if (in_array($selection, ['HOME', 'DRAW', 'AWAY'], true)
                && is_numeric($snapshot['decimal_odds'] ?? null)
                && (float) $snapshot['decimal_odds'] > 1.0) {
                $bySelection[$selection] = [
                    'bookmaker_id' => $snapshot['bookmaker_id'] ?? null,
                    'timestamp' => $capturedAt->getTimestamp(),
                ];
            }
        }

        if (count($bySelection) !== 3) {
            return false;
        }

        $bookmakers = array_unique(array_column($bySelection, 'bookmaker_id'));
        $timestamps = array_unique(array_column($bySelection, 'timestamp'));

        return count($bookmakers) === 1
            && reset($bookmakers) !== null
            && count($timestamps) === 1;
    }

    /** @param array<int, array<string, mixed>> $observations */
    private function metricsRow(string $competition, array $observations): array
    {
        $modelLogLoss = 0.0;
        $marketLogLoss = 0.0;
        $modelBrier = 0.0;
        $marketBrier = 0.0;

        foreach ($observations as $observation) {
            $actual = (int) $observation['actual'];
            $model = $observation['model'];
            $market = $observation['market'];
            $modelLogLoss -= log(max(1e-12, $model[$actual]));
            $marketLogLoss -= log(max(1e-12, $market[$actual]));

            for ($index = 0; $index < 3; $index++) {
                $label = $index === $actual ? 1.0 : 0.0;
                $modelBrier += ($model[$index] - $label) ** 2;
                $marketBrier += ($market[$index] - $label) ** 2;
            }
        }

        $count = count($observations);

        return [
            'competition' => $competition,
            'sample_size' => $count,
            'model_log_loss' => round($modelLogLoss / $count, 6),
            'market_log_loss' => round($marketLogLoss / $count, 6),
            'model_brier' => round($modelBrier / $count, 6),
            'market_brier' => round($marketBrier / $count, 6),
        ];
    }
}
