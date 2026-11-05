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

use EdgeTelemetrics\AdvancedAnalytics\Detector\SeasonalDeviationDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SeasonalDeviationDetectorTest extends TestCase
{
    use DetectorTestHelper;

    /**
     * Hourly readings: even hours sit at 20.0, odd hours at 30.0.
     * Two full passes build the hour-of-day baseline; the third pass
     * introduces deviations.
     *
     * @return array<int, array{sensor_id: int, datetime: string, value: float}>
     */
    private static function seasonalMeasurements(): array
    {
        $measurements = [];
        $base = new \DateTimeImmutable('2025-01-01T00:00:00Z');
        $i = 0;

        for ($pass = 1; $pass <= 2; $pass++) {
            for ($hour = 0; $hour < 24; $hour++) {
                $measurements[] = [
                    'sensor_id' => 1,
                    'datetime' => $base->modify("+{$i} hours")->format('Y-m-d\TH:i:s\Z'),
                    'value' => $hour % 2 === 0 ? 20.0 : 30.0,
                ];
                $i++;
            }
        }

        // Third pass: hour 0 normal, hour 1 far below baseline, hour 2 normal,
        // hour 3 far above baseline
        $deviations = [20.0, 20.0, 20.0, 40.0];
        foreach ($deviations as $hour => $value) {
            $measurements[] = [
                'sensor_id' => 1,
                'datetime' => $base->modify("+{$i} hours")->format('Y-m-d\TH:i:s\Z'),
                'value' => $value,
            ];
            $i++;
        }

        return $measurements;
    }

    #[Test]
    public function detectsDeviationsFromTimeOfDayBaseline(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SeasonalDeviationDetector(minBucketSamples: 2);

        $findings = self::feedMeasurements($calc, $detector, self::seasonalMeasurements());

        $low = self::assertFinding($findings, 'seasonal_deviation_low:pending');
        $high = self::assertFinding($findings, 'seasonal_deviation_high:pending');

        $this->assertEquals(20.0, $low->getEvidence()[0]->getObserved());
        $this->assertEquals(30.0, $low->getEvidence()[0]->getExpected());
        $this->assertEquals(40.0, $high->getEvidence()[0]->getObserved());
        $this->assertEquals(30.0, $high->getEvidence()[0]->getExpected());
        $this->assertSame(2, $low->getSeverity());
        $this->assertSame(2, $high->getSeverity());
    }

    #[Test]
    public function doesNotFireWhileBaselineIsBuilding(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SeasonalDeviationDetector(minBucketSamples: 2);

        // First pass only — each hour bucket has at most 1 sample
        $measurements = array_slice(self::seasonalMeasurements(), 0, 24);
        $findings = self::feedMeasurements($calc, $detector, $measurements);

        self::assertNoFinding($findings, 'seasonal_deviation_high:pending');
        self::assertNoFinding($findings, 'seasonal_deviation_low:pending');
    }

    #[Test]
    public function survivesSerializeRestore(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SeasonalDeviationDetector(minBucketSamples: 2);

        foreach (self::seasonalMeasurements() as $m) {
            $features = $calc->compute($m['value']);
            $features['sensor_id'] = $m['sensor_id'];
            $features['datetime'] = $m['datetime'];
            $detector->process(new \EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector($features));
        }

        $state = $detector->getState();
        $restored = new SeasonalDeviationDetector(minBucketSamples: 2);
        $restored->restoreState($state);

        $this->assertSame($state, $restored->getState());
    }
}
