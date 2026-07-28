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

use EdgeTelemetrics\AdvancedAnalytics\Detector\TrendDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class TrendDetectorTest extends TestCase
{
    use DetectorTestHelper;

    private static function buildMeasurements(): array
    {
        $measurements = [];
        $base = new \DateTimeImmutable('2025-04-01T00:00:00Z');
        $step = 0;

        // Phase 1: stable oscillation
        for ($i = 0; $i < 25; $i++) {
            $step++;
            $noise = (($step % 3) - 1) * 0.02;
            $measurements[] = [
                'sensor_id' => 4,
                'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                'value' => round(20.0 + $noise, 4),
            ];
            $base = $base->modify('+1 minute');
        }

        // Phase 2: upward trend
        for ($i = 0; $i < 30; $i++) {
            $step++;
            $value = 20.0 + ($i * 1.5 / 29.0);
            $noise = (($step % 3) - 1) * 0.01;
            $measurements[] = [
                'sensor_id' => 4,
                'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                'value' => round($value + $noise, 4),
            ];
            $base = $base->modify('+1 minute');
        }

        // Phase 3: stable
        for ($i = 0; $i < 25; $i++) {
            $step++;
            $noise = (($step % 3) - 1) * 0.02;
            $measurements[] = [
                'sensor_id' => 4,
                'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                'value' => round(21.5 + $noise, 4),
            ];
            $base = $base->modify('+1 minute');
        }

        // Phase 4: downward trend
        for ($i = 0; $i < 30; $i++) {
            $step++;
            $value = 21.5 - ($i * 1.5 / 29.0);
            $noise = (($step % 3) - 1) * 0.01;
            $measurements[] = [
                'sensor_id' => 4,
                'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                'value' => round($value + $noise, 4),
            ];
            $base = $base->modify('+1 minute');
        }

        // Phase 5: stable
        for ($i = 0; $i < 25; $i++) {
            $step++;
            $noise = (($step % 3) - 1) * 0.02;
            $measurements[] = [
                'sensor_id' => 4,
                'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                'value' => round(20.0 + $noise, 4),
            ];
            $base = $base->modify('+1 minute');
        }

        return $measurements;
    }

    #[Test]
    public function detectsUpwardTrendAndClears(): void
    {
        $calc = new FeatureCalculator();
        $detector = new TrendDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'trending_up:pending');
        self::assertFinding($findings, 'trending_up:cleared');
    }

    #[Test]
    public function detectsDownwardTrendAndClears(): void
    {
        $calc = new FeatureCalculator();
        $detector = new TrendDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'trending_down:pending');
        self::assertFinding($findings, 'trending_down:cleared');
    }
}
