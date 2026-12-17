<?php

namespace App\Services\Prediction;

use App\Models\CalibrationModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Taux de réussite réel de chaque marché, mesuré sur les pronostics publiés
 * puis réglés.
 *
 * Le moteur Python reçoit ce taux dans `market_calibration`. Sans lui, il
 * applique 0,5 à toutes les familles : la « fiabilité historique » ne mesure
 * alors rien. Le taux est lissé vers 0,5 avec un poids de 30 pronostics, donc
 * un marché à 10 exemples ne déplace pas fortement la fiabilité.
 *
 * Quand un marché réussit moins (ou plus) que sa probabilité annoncée, la
 * probabilité publiée est corrigée par un facteur mesuré. Le facteur est lissé
 * par la taille de l'échantillon et borné : le modèle s'adapte sans retirer
 * aucun marché et sans basculer sur un petit échantillon.
 */
class MarketCalibrationService
{
    /** Poids du prior 0,5 dans le lissage du taux. */
    public const PRIOR_WEIGHT = 30;

    /** En dessous, le taux n'est pas envoyé au moteur (il garde 0,5). */
    public const MIN_SAMPLE_FOR_PAYLOAD = 10;

    /** Échantillon minimal avant de corriger la probabilité publiée. */
    public const MIN_SAMPLE_FOR_ADJUSTMENT = 15;

    /** Poids du prior dans le facteur : plus l'échantillon grandit, plus il pèse. */
    public const ADJUSTMENT_PRIOR = 20;

    /** Pronostics corrigés nécessaires avant d'appliquer la correction. */
    public const MIN_CORRECTED_FOR_PROMOTION = 10;

    /** Part maximale de l'écart mesuré réellement appliquée. */
    public const MAX_ADJUSTMENT_STRENGTH = 0.5;

    /** Bornes du facteur appliqué à la probabilité. */
    public const MIN_FACTOR = 0.80;
    public const MAX_FACTOR = 1.25;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $stats = null;

    /** @var array<string, mixed>|null */
    private ?array $walkForward = null;

    /**
     * Identifiant commun entre la base et le moteur Python.
     *
     * `1N2` est le nom canonique en base, `1x2` celui du catalogue Python ;
     * les marchés de buts sont enregistrés tantôt par leur alias de règlement.
     */
    public function normalize(string $market): string
    {
        return match (strtolower(trim($market))) {
            '1n2', '1x2' => '1x2',
            'totals' => 'total_goals',
            'team_totals' => 'team_total_goals',
            'asian_totals' => 'asian_total_goals',
            default => strtolower(trim($market)),
        };
    }

    /**
     * Mesure par marché : nombre de pronostics réglés, réussites, probabilité
     * annoncée moyenne, écart, taux lissé et facteur de correction.
     *
     * @return array<string, array{n: int, won: int, hit_rate: float|null, mean_probability: float|null, gap: float|null, calibration: float, factor: float}>
     */
    public function stats(): array
    {
        if ($this->stats !== null) {
            return $this->stats;
        }

        $this->stats = [];
        try {
            if (! Schema::hasTable('prediction_evaluations') || ! Schema::hasTable('predictions')) {
                return $this->stats;
            }

            $rows = DB::table('prediction_evaluations as e')
            ->join('predictions as p', 'p.id', '=', 'e.prediction_id')
            ->where('e.market_group', 'FINAL')
            ->whereIn('e.status', ['WON', 'LOST'])
            ->whereNotNull('p.published_market')
            ->whereNotNull('e.predicted_probability')
            ->select('e.status', 'e.predicted_probability', 'p.published_market')
            ->get();
        } catch (\Throwable $exception) {
            // Sans base joignable, aucune mesure : les probabilités restent celles
            // du modèle et aucune prédiction n'échoue.
            return $this->stats;
        }

        $totals = [];
        foreach ($rows as $row) {
            $market = $this->normalize((string) $row->published_market);
            if ($market === '') {
                continue;
            }
            $totals[$market] ??= ['n' => 0, 'won' => 0, 'probability_sum' => 0.0];
            $totals[$market]['n']++;
            $totals[$market]['won'] += strtoupper((string) $row->status) === 'WON' ? 1 : 0;
            $totals[$market]['probability_sum'] += (float) $row->predicted_probability;
        }

        foreach ($totals as $market => $total) {
            $n = (int) $total['n'];
            $won = (int) $total['won'];
            $probabilitySum = (float) $total['probability_sum'];
            $hitRate = $n > 0 ? $won / $n : null;
            $meanProbability = $n > 0 ? $probabilitySum / $n : null;

            $this->stats[$market] = [
                'n' => $n,
                'won' => $won,
                'hit_rate' => $hitRate,
                'mean_probability' => $meanProbability,
                'gap' => $hitRate !== null && $meanProbability !== null ? $hitRate - $meanProbability : null,
                'calibration' => ($won + self::PRIOR_WEIGHT / 2) / ($n + self::PRIOR_WEIGHT),
                'factor' => $this->factorFor($n, $won, $probabilitySum),
            ];
        }

        ksort($this->stats);

        return $this->stats;
    }

    /**
     * Facteur multiplicatif appliqué à la probabilité d'un marché.
     *
     * 1,0 = aucune correction. Au-dessus, le marché réussit plus que ses
     * probabilités ne le disent ; en dessous, il réussit moins. L'écart mesuré
     * est réduit par le poids du prior, puis plafonné à la moitié.
     */
    public function factorFor(int $n, int $won, float $probabilitySum): float
    {
        if ($n < self::MIN_SAMPLE_FOR_ADJUSTMENT || $probabilitySum <= 0.0) {
            return 1.0;
        }

        $observed = $won / $n;
        $announced = $probabilitySum / $n;
        if ($announced <= 0.0) {
            return 1.0;
        }

        $strength = min(
            self::MAX_ADJUSTMENT_STRENGTH,
            $n / ($n + self::ADJUSTMENT_PRIOR),
        );
        $factor = 1.0 + $strength * (($observed / $announced) - 1.0);

        return round(max(self::MIN_FACTOR, min(self::MAX_FACTOR, $factor)), 4);
    }

    /**
     * Probabilité corrigée par la mesure du marché. Aucun candidat n'est
     * retiré : seule sa probabilité bouge, et seulement si la mesure
     * chronologique du marché montre un gain.
     */
    public function adaptProbability(string $market, float $probability): float
    {
        return $this->applyFactor($probability, $this->factor($market));
    }

    public function applyFactor(float $probability, float $factor): float
    {
        return round(max(0.02, min(0.98, $probability * $factor)), 4);
    }

    /**
     * Facteur réellement appliqué. Il vaut 1,0 tant que la correction n'a pas
     * battu la probabilité brute du marché sur les pronostics déjà réglés.
     */
    public function factor(string $market): float
    {
        $market = $this->normalize($market);
        $row = $this->stats()[$market] ?? null;
        if ($row === null) {
            return 1.0;
        }

        return $this->shouldAdapt($market) ? (float) $row['factor'] : 1.0;
    }

    /**
     * Un marché n'est corrigé que si sa propre mesure chronologique montre un
     * gain de log loss. Un marché dont la correction perd garde ses
     * probabilités : il n'est pas sacrifié.
     */
    public function shouldAdapt(string $market): bool
    {
        $market = $this->normalize($market);
        $row = $this->walkForwardLogLoss()['markets'][$market] ?? null;
        if ($row === null || $row['adapted'] === null) {
            return false;
        }

        return (int) ($row['adapted_n'] ?? 0) >= self::MIN_CORRECTED_FOR_PROMOTION
            && $row['raw_on_adapted'] !== null
            && $row['adapted'] < $row['raw_on_adapted'];
    }

    /**
     * Taux lissé par marché, prêt pour `market_calibration` du moteur.
     *
     * @return array<string, float>
     */
    public function calibrationForPayload(): array
    {
        $payload = [];
        foreach ($this->stats() as $market => $row) {
            if ($row['n'] < self::MIN_SAMPLE_FOR_PAYLOAD) {
                continue;
            }
            $payload[$market] = round(max(0.05, min(0.95, (float) $row['calibration'])), 4);
        }

        return $payload;
    }

    /**
     * Correction appliquée par marché, pour l'affichage.
     *
     * @return array<string, array{n: int, gap: float|null, factor: float}>
     */
    public function adjustments(): array
    {
        $adjustments = [];
        foreach ($this->stats() as $market => $row) {
            $factor = $this->factor($market);
            if ($factor === 1.0) {
                continue;
            }
            $adjustments[$market] = [
                'n' => (int) $row['n'],
                'gap' => $row['gap'],
                'factor' => $factor,
            ];
        }

        return $adjustments;
    }

    /**
     * Calibration 1N2 candidate, seulement si elle a battu le modèle servi en
     * validation chronologique. Aucun candidat n'est appliqué sans ce gain.
     *
     * @return array{version: string, params: array<string, array{a: float, b: float}>}|null
     */
    public function activeOneN2Calibration(): ?array
    {
        if (! (bool) config('services.hybrid_prediction.use_1n2_calibration', true)) {
            return null;
        }
        if (! Schema::hasTable('calibration_models')) {
            return null;
        }

        $model = CalibrationModel::query()->where('method', 'platt')->orderByDesc('id')->first();
        if ($model === null) {
            return null;
        }

        $parameters = $model->parameters;
        if (is_string($parameters)) {
            $parameters = json_decode($parameters, true);
        }
        $before = (float) data_get($model->metrics_before, 'log_loss', 1.0);
        $after = (float) data_get($model->metrics_after, 'log_loss', 1.0);
        $sample = (int) data_get($model->metrics_after, 'sample_size', 0);
        $params = is_array($parameters) ? ($parameters['params'] ?? null) : null;

        // Le candidat doit battre la référence ET reposer sur un test réel.
        if (! is_array($params) || $sample < 30 || $after >= $before) {
            return null;
        }

        $mapped = [];
        foreach (['home' => 0, 'draw' => 1, 'away' => 2] as $class => $index) {
            $pair = $params[$index] ?? $params[(string) $index] ?? null;
            if (! is_array($pair) || ! isset($pair['a'], $pair['b'])) {
                return null;
            }
            $mapped[$class] = ['a' => (float) $pair['a'], 'b' => (float) $pair['b']];
        }

        return ['version' => (string) $model->version_name, 'params' => $mapped];
    }

    /**
     * Log loss des pronostics publiés, avant et après correction du marché.
     *
     * Chaque pronostic est corrigé avec la mesure des pronostics réglés
     * antérieurs seulement : la comparaison est chronologique, donc le passé
     * n'est jamais noté avec le futur. Seuls les pronostics dont le marché
     * avait déjà 15 exemples réglés entrent dans la colonne corrigée.
     *
     * @return array{
     *     raw: array{n: int, log_loss: float|null},
     *     adapted: array{n: int, log_loss: float|null},
     *     raw_on_adapted: array{n: int, log_loss: float|null},
     *     markets: array<string, array{n: int, adapted_n: int, raw: float|null, adapted: float|null, raw_on_adapted: float|null}>
     * }
     */
    public function walkForwardLogLoss(): array
    {
        if ($this->walkForward !== null) {
            return $this->walkForward;
        }

        $result = [
            'raw' => ['n' => 0, 'log_loss' => null],
            'adapted' => ['n' => 0, 'log_loss' => null],
            'raw_on_adapted' => ['n' => 0, 'log_loss' => null],
            'markets' => [],
        ];
        if (! Schema::hasTable('prediction_evaluations') || ! Schema::hasTable('predictions')) {
            return $this->walkForward = $result;
        }

        // L'ordre suit la date du match, pas `evaluated_at_utc` : ce dernier
        // est réécrit à chaque passage d'évaluation, donc il ne donne pas un
        // historique stable. Deux lectures doivent produire la même mesure.
        $rows = DB::table('prediction_evaluations as e')
            ->join('predictions as p', 'p.id', '=', 'e.prediction_id')
            ->leftJoin('matches as m', 'm.id', '=', 'e.match_id')
            ->where('e.market_group', 'FINAL')
            ->whereIn('e.status', ['WON', 'LOST'])
            ->whereNotNull('p.published_market')
            ->whereNotNull('e.predicted_probability')
            ->select('e.id', 'e.prediction_id', 'm.match_date_utc', 'e.status', 'e.predicted_probability', 'p.published_market')
            ->get()
            ->sortBy([
                ['match_date_utc', 'asc'],
                ['prediction_id', 'asc'],
                ['id', 'asc'],
            ])
            ->values();

        $sums = ['raw' => 0.0, 'adapted' => 0.0, 'raw_on_adapted' => 0.0];
        $running = [];

        foreach ($rows as $row) {
            $market = $this->normalize((string) $row->published_market);
            if ($market === '') {
                continue;
            }

            $probability = max(1e-6, min(1.0 - 1e-6, (float) $row->predicted_probability));
            $won = strtoupper((string) $row->status) === 'WON';
            $rawLoss = -log($won ? $probability : 1.0 - $probability);

            $result['raw']['n']++;
            $sums['raw'] += $rawLoss;

            $state = $running[$market] ?? ['n' => 0, 'won' => 0, 'probability_sum' => 0.0];
            $marketRow = $result['markets'][$market] ?? [
                'n' => 0,
                'adapted_n' => 0,
                'raw' => 0.0,
                'adapted' => 0.0,
                'raw_on_adapted' => 0.0,
            ];
            $marketRow['n']++;
            $marketRow['raw'] += $rawLoss;

            // Correction avec le passé seulement.
            if ($state['n'] >= self::MIN_SAMPLE_FOR_ADJUSTMENT) {
                $factor = $this->factorFor($state['n'], $state['won'], $state['probability_sum']);
                $adapted = $this->applyFactor($probability, $factor);
                $adaptedLoss = -log($won ? $adapted : 1.0 - $adapted);
                $result['adapted']['n']++;
                $sums['adapted'] += $adaptedLoss;
                $result['raw_on_adapted']['n']++;
                $sums['raw_on_adapted'] += $rawLoss;
                $marketRow['adapted'] += $adaptedLoss;
                $marketRow['raw_on_adapted'] += $rawLoss;
                $marketRow['adapted_n']++;
            }

            $state['n']++;
            $state['won'] += $won ? 1 : 0;
            $state['probability_sum'] += $probability;
            $running[$market] = $state;
            $result['markets'][$market] = $marketRow;
        }

        if ($result['raw']['n'] > 0) {
            $result['raw']['log_loss'] = $sums['raw'] / $result['raw']['n'];
        }
        if ($result['adapted']['n'] > 0) {
            $result['adapted']['log_loss'] = $sums['adapted'] / $result['adapted']['n'];
            $result['raw_on_adapted']['log_loss'] = $sums['raw_on_adapted'] / $result['raw_on_adapted']['n'];
        }

        foreach ($result['markets'] as $market => $row) {
            $result['markets'][$market] = [
                'n' => (int) $row['n'],
                'adapted_n' => (int) $row['adapted_n'],
                'raw' => $row['n'] > 0 ? $row['raw'] / $row['n'] : null,
                'adapted' => $row['adapted_n'] > 0 ? $row['adapted'] / $row['adapted_n'] : null,
                'raw_on_adapted' => $row['adapted_n'] > 0
                    ? $row['raw_on_adapted'] / $row['adapted_n']
                    : null,
            ];
        }

        return $this->walkForward = $result;
    }
}
