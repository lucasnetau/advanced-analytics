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

use EdgeTelemetrics\AdvancedAnalytics\Detector\StabilityDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StabilityDetectorTest extends TestCase
{
    use DetectorTestHelper;

    private static function buildMeasurements(): array
    {
        $measurements = [];
        $base = new \DateTimeImmutable('2025-07-01T00:00:00Z');
        $step = 0;

        $addPhase = function (int $count, float $center, float $noise) use (&$measurements, &$base, &$step) {
            for ($i = 0; $i < $count; $i++) {
                $step++;
                $jitter = $noise * (($step % 5 === 0) ? 0.8 : (($step % 5 === 1) ? -0.8 : (($step % 5 === 2) ? 0.4 : (($step % 5 === 3) ? -0.4 : 0.0))));
                $measurements[] = [
                    'sensor_id' => 11,
                    'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                    'value' => round($center + $jitter, 4),
                ];
                $base = $base->modify('+1 minute');
            }
        };

        $addPhase(30, 20.0, 0.01);   // stable
        $addPhase(30, 20.0, 2.0);    // unstable (high noise)
        $addPhase(30, 20.0, 0.01);   // stable again

        return $measurements;
    }

    #[Test]
    public function detectsStableAndUnstable(): void
    {
        $calc = new FeatureCalculator();
        $detector = new StabilityDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'stable:pending');
        self::assertFinding($findings, 'unstable:pending');
    }

    #[Test]
    public function stableClearsOnInstability(): void
    {
        $calc = new FeatureCalculator();
        $detector = new StabilityDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'stable:cleared');
        self::assertFinding($findings, 'unstable:cleared');
    }
}
