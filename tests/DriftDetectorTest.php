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

use EdgeTelemetrics\AdvancedAnalytics\Detector\DriftDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class DriftDetectorTest extends TestCase
{
    use DetectorTestHelper;

    private static function buildMeasurements(): array
    {
        $measurements = [];
        $base = new \DateTimeImmutable('2025-03-01T00:00:00Z');
        $step = 0;

        $addPhase = function (int $count, float $center) use (&$measurements, &$base, &$step) {
            for ($i = 0; $i < $count; $i++) {
                $step++;
                $value = $center + (($step % 3 === 0) ? 0.02 : (($step % 3 === 1) ? -0.02 : 0.01));
                $measurements[] = [
                    'sensor_id' => 6,
                    'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                    'value' => round($value, 4),
                ];
                $base = $base->modify('+1 minute');
            }
        };

        $addPhase(50, 20.0);   // baseline
        $addPhase(50, 20.5);   // drift up
        $addPhase(50, 20.0);   // recovery
        $addPhase(50, 19.5);   // drift down
        $addPhase(30, 20.0);   // recovery

        return $measurements;
    }

    #[Test]
    public function detectsBaselineDriftAndClears(): void
    {
        $calc = new FeatureCalculator();
        $detector = new DriftDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'baseline_drifting:pending');
        self::assertFinding($findings, 'baseline_drifting:cleared');
    }

    #[Test]
    public function driftFindingHasStrength(): void
    {
        $calc = new FeatureCalculator();
        $detector = new DriftDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        $pending = self::assertFinding($findings, 'baseline_drifting:pending');
        $this->assertGreaterThan(0.0, $pending->getStrength());
    }
}
