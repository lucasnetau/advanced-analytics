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

use EdgeTelemetrics\AdvancedAnalytics\Detector\CycleDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CycleDetectorTest extends TestCase
{
    use DetectorTestHelper;

    private static function makeMeasurements(array $values, int $sensorId = 1, string $startTime = '2025-01-01T00:00:00Z'): array
    {
        $measurements = [];
        $base = new \DateTimeImmutable($startTime);
        foreach ($values as $i => $value) {
            $measurements[] = [
                'sensor_id' => $sensorId,
                'datetime' => $base->modify("+{$i} minutes")->format('Y-m-d\TH:i:s\Z'),
                'value' => $value,
            ];
        }
        return $measurements;
    }

    /**
     * Plateau → rise to 25 → fall to 20 → rise again.
     * One complete cycle with amplitude 5 and duration 10 minutes.
     */
    private static function riseFallRiseValues(): array
    {
        return array_merge(
            array_fill(0, 5, 20.0),
            [21.0, 22.0, 23.0, 24.0, 25.0],
            [24.0, 23.0, 22.0, 21.0, 20.0],
            [21.0, 22.0],
        );
    }

    #[Test]
    public function detectsCompletedCycle(): void
    {
        $calc = new FeatureCalculator();
        $detector = new CycleDetector();

        $findings = self::feedMeasurements($calc, $detector, self::makeMeasurements(self::riseFallRiseValues()));

        self::assertFinding($findings, 'cycle_started:pending');
        $completed = self::assertFinding($findings, 'cycle_completed:pending');

        $duration = $completed->getEvidence()[0]->getObserved();
        $amplitude = $completed->getEvidence()[1]->getObserved();
        $this->assertEquals(600.0, $duration, 'cycle duration should be 10 minutes');
        $this->assertEquals(5.0, $amplitude, 'cycle amplitude should be 25 - 20');
    }

    #[Test]
    public function detectsAbortedCycle(): void
    {
        $calc = new FeatureCalculator();
        $detector = new CycleDetector();

        // Rise that stalls back into a plateau before ever falling
        $values = array_merge(
            array_fill(0, 5, 20.0),
            [21.0, 22.0, 23.0, 24.0, 25.0],
            array_fill(0, 5, 25.0),
        );
        $findings = self::feedMeasurements($calc, $detector, self::makeMeasurements($values));

        self::assertFinding($findings, 'cycle_started:pending');
        self::assertFinding($findings, 'cycle_aborted:pending');
        self::assertNoFinding($findings, 'cycle_completed:pending');
    }

    #[Test]
    public function emitsNothingOnConstantSignal(): void
    {
        $calc = new FeatureCalculator();
        $detector = new CycleDetector();

        $values = array_fill(0, 12, 20.0);
        $findings = self::feedMeasurements($calc, $detector, self::makeMeasurements($values));

        self::assertNoFinding($findings, 'cycle_started:pending');
        self::assertNoFinding($findings, 'cycle_completed:pending');
        self::assertNoFinding($findings, 'cycle_aborted:pending');
    }

    #[Test]
    public function survivesSerializeRestore(): void
    {
        $calc = new FeatureCalculator();
        $detector = new CycleDetector();
        $measurements = self::makeMeasurements(self::riseFallRiseValues());

        foreach ($measurements as $m) {
            $features = $calc->compute($m['value']);
            $features['sensor_id'] = $m['sensor_id'];
            $features['datetime'] = $m['datetime'];
            $detector->process(new \EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector($features));
        }

        $state = $detector->getState();
        $restored = new CycleDetector();
        $restored->restoreState($state);

        $this->assertSame($state, $restored->getState());
    }
}
