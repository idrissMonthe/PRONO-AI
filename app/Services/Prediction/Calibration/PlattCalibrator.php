<?php

namespace App\Services\Prediction\Calibration;

/**
 * Calibration Platt des probabilités 1N2, une régression logistique par issue.
 *
 * Chaque classe est ajustée dans l'espace logit : p' = sigmoïde(a · logit(p) + b).
 * La ligne calibrée est ensuite renormalisée pour sommer à 1. Un calibrateur
 * non ajusté (moins de 50 exemples) est un simple passage : il ne peut pas
 * déformer une probabilité.
 */
class PlattCalibrator
{
    public const MIN_SAMPLES = 50;

    private const EPS = 1e-6;

    /** @var array<int, array{0: float, 1: float}> */
    private array $params = [];

    private int $sampleSize = 0;

    /**
     * @param  array<int, array<int, float>>  $probabilities
     * @param  array<int, int>  $outcomes  0 = domicile, 1 = nul, 2 = extérieur
     */
    public function fit(array $probabilities, array $outcomes, ?int $minSamples = null): self
    {
        $rows = array_map(fn (array $row): array => $this->normalize($row), array_values($probabilities));
        $minimum = max(2, $minSamples ?? self::MIN_SAMPLES);

        if (count($rows) < $minimum || count($rows) !== count($outcomes)) {
            $this->params = [];
            $this->sampleSize = 0;

            return $this;
        }

        $this->params = [];
        foreach ([0, 1, 2] as $class) {
            $xs = [];
            $ys = [];
            foreach ($rows as $index => $row) {
                $xs[] = $this->logit($row[$class]);
                $ys[] = (int) $outcomes[$index] === $class ? 1.0 : 0.0;
            }
            $this->params[$class] = $this->fitLogistic($xs, $ys);
        }
        $this->sampleSize = count($rows);

        return $this;
    }

    public function isFitted(): bool
    {
        return count($this->params) === 3;
    }

    public function sampleSize(): int
    {
        return $this->sampleSize;
    }

    /**
     * @param  array<int, float>  $row
     * @return array<int, float>
     */
    public function transformRow(array $row): array
    {
        if (! $this->isFitted()) {
            return $this->normalize($row);
        }

        $calibrated = [];
        foreach ([0, 1, 2] as $class) {
            [$a, $b] = $this->params[$class];
            $calibrated[$class] = $this->sigmoid($a * $this->logit((float) $row[$class]) + $b);
        }

        return $this->normalize($calibrated);
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        return [
            'method' => 'platt',
            'fitted' => $this->isFitted(),
            'sample_size' => $this->sampleSize,
            'params' => array_map(
                fn (array $pair): array => ['a' => round($pair[0], 6), 'b' => round($pair[1], 6)],
                $this->params,
            ),
        ];
    }

    /**
     * Newton-Raphson pour un modèle logistique à deux paramètres, avec une
     * pénalité L2 qui ramène la pente vers 1 (aucun changement) sans données.
     *
     * @param  array<int, float>  $xs
     * @param  array<int, float>  $ys
     * @return array{0: float, 1: float}
     */
    private function fitLogistic(array $xs, array $ys, float $l2 = 1.0, int $iterations = 100): array
    {
        $a = 1.0;
        $b = 0.0;

        foreach (range(1, $iterations) as $_) {
            $gradA = $l2 * ($a - 1.0);
            $gradB = 0.0;
            $hAA = $l2;
            $hAB = 0.0;
            $hBB = 1e-9;

            foreach ($xs as $index => $x) {
                $p = $this->sigmoid($a * $x + $b);
                $residual = $p - $ys[$index];
                $weight = max($p * (1.0 - $p), 1e-9);
                $gradA += $residual * $x;
                $gradB += $residual;
                $hAA += $weight * $x * $x;
                $hAB += $weight * $x;
                $hBB += $weight;
            }

            $determinant = $hAA * $hBB - $hAB * $hAB;
            if (abs($determinant) < 1e-12) {
                break;
            }

            $stepA = ($hBB * $gradA - $hAB * $gradB) / $determinant;
            $stepB = ($hAA * $gradB - $hAB * $gradA) / $determinant;
            $a -= $stepA;
            $b -= $stepB;

            if (abs($stepA) < 1e-9 && abs($stepB) < 1e-9) {
                break;
            }
        }

        return [(float) $a, (float) $b];
    }

    /** @param array<int, float> $row @return array<int, float> */
    private function normalize(array $row): array
    {
        $values = [];
        foreach ([0, 1, 2] as $class) {
            $values[$class] = $this->clip((float) ($row[$class] ?? 0.0));
        }
        $total = array_sum($values);
        if ($total <= 0.0) {
            return [1.0 / 3.0, 1.0 / 3.0, 1.0 / 3.0];
        }

        return array_map(fn (float $value): float => $value / $total, $values);
    }

    private function clip(float $value): float
    {
        return max(self::EPS, min(1.0 - self::EPS, $value));
    }

    private function logit(float $probability): float
    {
        $probability = $this->clip($probability);

        return log($probability / (1.0 - $probability));
    }

    private function sigmoid(float $value): float
    {
        if ($value >= 0) {
            return 1.0 / (1.0 + exp(-$value));
        }
        $z = exp($value);

        return $z / (1.0 + $z);
    }
}
