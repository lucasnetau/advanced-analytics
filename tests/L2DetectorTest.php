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

use EdgeTelemetrics\AdvancedAnalytics\Detector\OscillationDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\RateOfChangeDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\RecoveryDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\StabilityDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\TimeOutsideBandDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class L2DetectorTest extends TestCase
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

    private static function feedWithTimestamps(FeatureCalculator $calc, $detector, array $measurements): array
    {
        $allFindings = [];
        foreach ($measurements as $m) {
            $features = $calc->compute($m['value']);
            $features['sensor_id'] = $m['sensor_id'];
            $features['datetime'] = $m['datetime'];
            $vector = new FeatureVector($features);
            $findings = $detector->process($vector);
            foreach ($findings as $f) {
                $key = $f->getFinding() . ':' . $f->getState()->value;
                if (!isset($allFindings[$key])) {
                    $allFindings[$key] = $f;
                }
            }
        }
        return $allFindings;
    }

    // ── StabilityDetector ───────────────────────────────────────────

    #[Test]
    public function stabilityDetectorDetectsStableAndUnstable(): void
    {
        $calc = new FeatureCalculator();
        $detector = new StabilityDetector(confirmCount: 3);

        // Stable with small noise, then a ramp (unstable), then stable at new level
        $stable1 = array_map(fn($i) => 20.0 + (($i % 3) - 1) * 0.01, range(0, 19));
        $ramp = array_map(fn($i) => 20.0 + $i * 0.5, range(0, 19));
        $stable2 = array_map(fn($i) => 30.0 + (($i % 3) - 1) * 0.01, range(0, 19));
        $values = array_merge($stable1, $ramp, $stable2);

        $measurements = self::makeMeasurements($values);
        $findings = self::feedWithTimestamps($calc, $detector, $measurements);

        self::assertFinding($findings, 'stable:pending');
        self::assertFinding($findings, 'unstable:pending');
    }

    // ── TimeOutsideBandDetector ─────────────────────────────────────

    #[Test]
    public function timeOutsideBandDetectsExcursionAndRecovery(): void
    {
        $calc = new FeatureCalculator();
        $detector = new TimeOutsideBandDetector(lowerLimit: 15.0, upperLimit: 25.0);

        // In-band, then out-of-band, then back in-band
        $values = array_merge(
            array_fill(0, 15, 20.0),  // in band
            array_fill(0, 20, 30.0),  // out of band (above)
            array_fill(0, 15, 20.0),  // back in band
        );

        $measurements = self::makeMeasurements($values);
        $findings = self::feedWithTimestamps($calc, $detector, $measurements);

        self::assertFinding($findings, 'band_exceeded:pending');
        self::assertFinding($findings, 'band_exceeded:cleared');
    }

    #[Test]
    public function timeOutsideBandDoesNotTriggerWhenInBand(): void
    {
        $calc = new FeatureCalculator();
        $detector = new TimeOutsideBandDetector(lowerLimit: 15.0, upperLimit: 25.0);

        $values = array_fill(0, 20, 20.0);
        $measurements = self::makeMeasurements($values);
        $findings = self::feedWithTimestamps($calc, $detector, $measurements);

        self::assertNoFinding($findings, 'band_exceeded:pending');
    }

    // ── RateOfChangeDetector ────────────────────────────────────────

    #[Test]
    public function rateOfChangeDetectsRapidChange(): void
    {
        $calc = new FeatureCalculator();
        $detector = new RateOfChangeDetector(rapidThreshold: 2.0);

        // Stable baseline then sudden large jumps
        $values = array_merge(
            array_fill(0, 15, 20.0),
            [30.0, 10.0, 35.0, 5.0, 30.0],  // rapid changes
            array_fill(0, 10, 20.0),
        );

        $measurements = self::makeMeasurements($values);
        $findings = self::feedWithTimestamps($calc, $detector, $measurements);

        self::assertFinding($findings, 'rapid_change:pending');
    }

    // ── OscillationDetector ─────────────────────────────────────────

    #[Test]
    public function oscillationDetectorDetectsOscillation(): void
    {
        $calc = new FeatureCalculator();
        $detector = new OscillationDetector(minReversals: 3, windowSize: 40, minAmplitudeRatio: 0.1);

        // Create oscillating signal: 20 → 25 → 20 → 25 → 20 → 25 → 20
        $values = [];
        for ($cycle = 0; $cycle < 6; $cycle++) {
            $values = array_merge($values, array_fill(0, 3, 20.0));
            $values = array_merge($values, array_fill(0, 3, 25.0));
        }

        $measurements = self::makeMeasurements($values);
        $findings = self::feedWithTimestamps($calc, $detector, $measurements);

        self::assertFinding($findings, 'oscillation_active:pending');
    }

    #[Test]
    public function oscillationDetectorDoesNotTriggerOnStableSignal(): void
    {
        $calc = new FeatureCalculator();
        $detector = new OscillationDetector(minReversals: 3, windowSize: 30);

        $values = array_fill(0, 30, 20.0);
        $measurements = self::makeMeasurements($values);
        $findings = self::feedWithTimestamps($calc, $detector, $measurements);

        self::assertNoFinding($findings, 'oscillation_active:pending');
    }

    // ── RecoveryDetector ────────────────────────────────────────────

    #[Test]
    public function recoveryDetectorDetectsExcursionAndRecovery(): void
    {
        $calc = new FeatureCalculator();
        $detector = new RecoveryDetector(lowerLimit: 15.0, upperLimit: 25.0, slowThreshold: 600.0, failureTimeout: 3600.0);

        // In-band, excursion above, move back down, return to band
        $values = array_merge(
            array_fill(0, 15, 20.0),    // in band (stable)
            array_fill(0, 5, 30.0),     // excursion above band
            array_fill(0, 5, 28.0),     // recovering (moving down)
            array_fill(0, 5, 24.0),     // nearly back
            array_fill(0, 5, 20.0),     // back in band
        );

        $measurements = self::makeMeasurements($values);
        $findings = self::feedWithTimestamps($calc, $detector, $measurements);

        self::assertFinding($findings, 'recovery_active:pending');
        self::assertFinding($findings, 'recovery_active:cleared');
        self::assertFinding($findings, 'recovery_completed:pending');
    }

    #[Test]
    public function recoveryDetectorDoesNotTriggerWhenInBand(): void
    {
        $calc = new FeatureCalculator();
        $detector = new RecoveryDetector(lowerLimit: 15.0, upperLimit: 25.0);

        $values = array_fill(0, 20, 20.0);
        $measurements = self::makeMeasurements($values);
        $findings = self::feedWithTimestamps($calc, $detector, $measurements);

        self::assertNoFinding($findings, 'recovery_active:pending');
        self::assertNoFinding($findings, 'recovery_completed:pending');
    }

    // ── State Preservation ──────────────────────────────────────────

    #[Test]
    public function allL2DetectorsSurviveSerializeRestore(): void
    {
        $detectors = [
            new StabilityDetector(),
            new TimeOutsideBandDetector(10.0, 30.0),
            new RateOfChangeDetector(),
            new OscillationDetector(),
            new RecoveryDetector(10.0, 30.0),
        ];

        foreach ($detectors as $detector) {
            $state = $detector->getState();
            $this->assertArrayHasKey('findingState', $state, get_class($detector) . ' should have findingState');

            $class = $detector::class;
            $restored = new $class(...$this->getConstructorArgs($detector));
            $restored->restoreState($state);
            $restoredState = $restored->getState();
            $this->assertSame(
                $state['findingState'],
                $restoredState['findingState'],
                get_class($detector) . ' findingState should survive serialize/restore',
            );
        }
    }

    private function getConstructorArgs(object $detector): array
    {
        return match ($detector::class) {
            StabilityDetector::class => [],
            TimeOutsideBandDetector::class => [10.0, 30.0],
            RateOfChangeDetector::class => [],
            OscillationDetector::class => [],
            RecoveryDetector::class => [10.0, 30.0],
        };
    }
}
