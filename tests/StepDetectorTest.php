<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics\Tests;

use EdgeTelemetrics\AdvancedAnalytics\Detector\StepDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StepDetectorTest extends TestCase
{
    use DetectorTestHelper;

    private static function buildMeasurements(): array
    {
        $measurements = [];
        $base = new \DateTimeImmutable('2025-05-01T00:00:00Z');
        $step = 0;

        $addPhase = function (int $count, float $center) use (&$measurements, &$base, &$step) {
            for ($i = 0; $i < $count; $i++) {
                $step++;
                $jitter = (($step % 3 === 0) ? 0.01 : (($step % 3 === 1) ? -0.01 : 0.005));
                $measurements[] = [
                    'sensor_id' => 8,
                    'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                    'value' => round($center + $jitter, 4),
                ];
                $base = $base->modify('+1 minute');
            }
        };

        $addPhase(25, 20.0);   // baseline
        $addPhase(25, 21.0);   // step up
        $addPhase(25, 19.0);   // step down
        $addPhase(25, 20.0);   // recovery

        return $measurements;
    }

    #[Test]
    public function detectsStepIncreaseAndDecrease(): void
    {
        $calc = new FeatureCalculator();
        $detector = new StepDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'step_increase:pending');
        self::assertFinding($findings, 'step_decrease:pending');
    }

    #[Test]
    public function stepClearsAndCanRefire(): void
    {
        $calc = new FeatureCalculator();
        $detector = new StepDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildRefireMeasurements());

        // Old latch bug never emitted CLEARED and suppressed a same-direction re-fire.
        self::assertFinding($findings, 'step_increase:cleared');
        self::assertFinding($findings, 'step_decrease:pending');
    }

    private static function buildRefireMeasurements(): array
    {
        $measurements = [];
        $base = new \DateTimeImmutable('2025-05-01T00:00:00Z');
        $step = 0;

        $addPhase = function (int $count, float $center) use (&$measurements, &$base, &$step) {
            for ($i = 0; $i < $count; $i++) {
                $step++;
                $jitter = (($step % 3 === 0) ? 0.01 : (($step % 3 === 1) ? -0.01 : 0.005));
                $measurements[] = [
                    'sensor_id' => 8,
                    'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                    'value' => round($center + $jitter, 4),
                ];
                $base = $base->modify('+1 minute');
            }
        };

        $addPhase(25, 20.0);   // baseline
        $addPhase(25, 22.0);   // step up (fires, then clears as buffer fills)
        $addPhase(25, 20.0);   // step down (fires step_decrease; step_increase already cleared)
        $addPhase(25, 22.0);   // step up again — must re-fire, not stay latched

        return $measurements;
    }
}
