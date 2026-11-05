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

use EdgeTelemetrics\AdvancedAnalytics\Detector\CUSUMDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CusumDetectorTest extends TestCase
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
                $noise = (($step % 5) - 2) * 0.01;
                $measurements[] = [
                    'sensor_id' => 3,
                    'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                    'value' => round($center + $noise, 4),
                ];
                $base = $base->modify('+1 minute');
            }
        };

        $addPhase(60, 20.0);   // baseline
        $addPhase(30, 20.15);  // positive shift
        $addPhase(100, 20.0);  // recovery
        $addPhase(30, 19.85);  // negative shift
        $addPhase(100, 20.0);  // recovery

        return $measurements;
    }

    #[Test]
    public function detectsPositiveCusumAndClears(): void
    {
        $calc = new FeatureCalculator();
        $detector = new CUSUMDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'positive_cusum:pending');
        self::assertFinding($findings, 'positive_cusum:cleared');
    }

    #[Test]
    public function detectsNegativeCusumAndClears(): void
    {
        $calc = new FeatureCalculator();
        $detector = new CUSUMDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        self::assertFinding($findings, 'negative_cusum:pending');
        self::assertFinding($findings, 'negative_cusum:cleared');
    }

    #[Test]
    public function cusumFindingsHavePositiveStrength(): void
    {
        $calc = new FeatureCalculator();
        $detector = new CUSUMDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        $pending = self::assertFinding($findings, 'positive_cusum:pending');
        $this->assertGreaterThan(0.0, $pending->getStrength());
    }

    #[Test]
    public function evidenceIdentifiesAccumulatorAsCusumNotRawTemperature(): void
    {
        $calc = new FeatureCalculator();
        $detector = new CUSUMDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        $positive = self::assertFinding($findings, 'positive_cusum:pending');
        $evidence = $positive->getEvidence()[0];

        self::assertSame(Feature::CUSUM, $evidence->getFeature());
        self::assertSame('positive', $evidence->getContext()['direction']);
        self::assertNotSame(
            $evidence->getObserved(),
            $positive->getEvidence()[0]->getExpected(),
            'Accumulator must not be reported as the raw reading',
        );
    }

    #[Test]
    public function negativeEvidenceIsLabelledWithDirection(): void
    {
        $calc = new FeatureCalculator();
        $detector = new CUSUMDetector();
        $findings = self::feedMeasurements($calc, $detector, self::buildMeasurements());

        $negative = self::assertFinding($findings, 'negative_cusum:pending');

        self::assertSame(Feature::CUSUM, $negative->getEvidence()[0]->getFeature());
        self::assertSame('negative', $negative->getEvidence()[0]->getContext()['direction']);
    }
}
