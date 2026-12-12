<?php

namespace Tests\Unit;

use App\Services\Prediction\Calibration\PlattCalibrator;
use PHPUnit\Framework\TestCase;

class PlattCalibratorTest extends TestCase
{
    public function test_it_refuses_to_fit_below_the_minimum_sample(): void
    {
        $probabilities = array_fill(0, PlattCalibrator::MIN_SAMPLES - 1, [0.6, 0.25, 0.15]);
        $outcomes = array_fill(0, PlattCalibrator::MIN_SAMPLES - 1, 0);

        $calibrator = (new PlattCalibrator())->fit($probabilities, $outcomes);

        $this->assertFalse($calibrator->isFitted());
        $this->assertSame([0.6, 0.25, 0.15], $calibrator->transformRow([0.6, 0.25, 0.15]));
    }

    public function test_it_reduces_overconfidence_and_improves_log_loss(): void
    {
        // Le modèle est trop sûr : il annonce 0,70 pour le domicile, alors que
        // le domicile ne gagne que 45 % du temps.
        $probabilities = [];
        $outcomes = [];
        for ($index = 0; $index < 300; $index++) {
            $probabilities[] = [0.70, 0.20, 0.10];
            $outcomes[] = match (true) {
                $index % 20 < 9 => 0,
                $index % 20 < 14 => 1,
                default => 2,
            };
        }

        $calibrator = (new PlattCalibrator())->fit($probabilities, $outcomes);
        $this->assertTrue($calibrator->isFitted());
        $this->assertCount(3, $calibrator->state()['params']);

        $calibrated = $calibrator->transformRow([0.70, 0.20, 0.10]);
        $this->assertEqualsWithDelta(1.0, array_sum($calibrated), 1e-9);
        $this->assertLessThan(0.70, $calibrated[0]);

        $rawLoss = 0.0;
        $calibratedLoss = 0.0;
        foreach ($probabilities as $index => $row) {
            $rawLoss -= log(max($row[$outcomes[$index]], 1e-12));
            $calibratedLoss -= log(max($calibrator->transformRow($row)[$outcomes[$index]], 1e-12));
        }
        $this->assertLessThan($rawLoss, $calibratedLoss);
    }
}
