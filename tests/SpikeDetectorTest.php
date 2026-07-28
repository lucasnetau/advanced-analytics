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

use EdgeTelemetrics\AdvancedAnalytics\Detector\SpikeDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SpikeDetectorTest extends TestCase
{
    use DetectorTestHelper;

    private static function buildMeasurements(): array
    {
        $measurements = [];
        $base = new \DateTimeImmutable('2025-05-01T00:00:00Z');
        $step = 0;

        $addMeasurement = function (float $value) use (&$measurements, &$base, &$step) {
            $step++;
            $measurements[] = [
                'sensor_id' => 5,
                'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                'value' => round($value, 4),
            ];
            $base = $base->modify('+1 minute');
        };

        $addStable = function (int $count, float $center) use ($addMeasurement, &$step) {
            for ($i = 0; $i < $count; $i++) {
                $noise = (($step % 3) - 1) * 0.005;
                $addMeasurement($center + $noise);
            }
        };

        // Phase 1: 15 stable samples (fills buffer)
        $addStable(15, 20.0);

        // Phase 2: positive spike then return
        $addMeasurement(20.5);
        $addStable(3, 20.0);

        // Phase 3: 10 stable samples
        $addStable(10, 20.0);

        // Phase 4: negative spike then return
        $addMeasurement(19.5);
        $addStable(3, 20.0);

        // Phase 5: 10 stable samples
        $addStable(10, 20.0);

        // Phase 6: sustained shift (NOT a spike)
        $addMeasurement(20.5);
        $addMeasurement(20.5);
        $addMeasurement(20.5);
        $addStable(10, 20.0);

        return $measurements;
    }

    #[Test]
    public function detectsPositiveSpike(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SpikeDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'positive_spike:pending');
    }

    #[Test]
    public function detectsNegativeSpike(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SpikeDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'negative_spike:pending');
    }
}
