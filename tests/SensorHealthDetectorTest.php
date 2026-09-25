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

use EdgeTelemetrics\AdvancedAnalytics\Detector\SensorHealthDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SensorHealthDetectorTest extends TestCase
{
    use DetectorTestHelper;

    #[Test]
    public function detectsSampleGap(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SensorHealthDetector();
        $base = new \DateTimeImmutable('2025-07-01T00:00:00Z');

        // 15 normal readings, 1-minute intervals
        for ($i = 0; $i < 15; $i++) {
            $features = $calc->compute(20.0 + (($i % 3 === 0) ? 0.01 : -0.01));
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $detector->process(new FeatureVector($features));
            $base = $base->modify('+1 minute');
        }

        // 10-minute gap
        $base = $base->modify('+10 minutes');
        $features = $calc->compute(20.0);
        $features['sensor_id'] = 10;
        $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
        $findings = $detector->process(new FeatureVector($features));

        $found = false;
        foreach ($findings as $f) {
            if ($f->getFinding() === 'sample_gap' && $f->getState()->value === 'pending') {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'sample_gap finding not triggered');
    }

    #[Test]
    public function detectsFlatline(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SensorHealthDetector();
        $base = new \DateTimeImmutable('2025-07-01T00:00:00Z');

        // 15 normal readings
        for ($i = 0; $i < 15; $i++) {
            $features = $calc->compute(20.0 + (($i % 3 === 0) ? 0.01 : -0.01));
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $detector->process(new FeatureVector($features));
            $base = $base->modify('+1 minute');
        }

        // 15 flatline readings (all 20.0)
        $found = false;
        for ($i = 0; $i < 15; $i++) {
            $features = $calc->compute(20.0);
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $findings = $detector->process(new FeatureVector($features));
            foreach ($findings as $f) {
                if ($f->getFinding() === 'flatline' && $f->getState()->value === 'pending') {
                    $found = true;
                }
            }
            $base = $base->modify('+1 minute');
        }

        $this->assertTrue($found, 'flatline finding not triggered');
    }

    #[Test]
    public function detectsSensorStuck(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SensorHealthDetector();
        $base = new \DateTimeImmutable('2025-07-01T00:00:00Z');

        // 15 normal readings
        for ($i = 0; $i < 15; $i++) {
            $features = $calc->compute(20.0 + (($i % 3 === 0) ? 0.01 : -0.01));
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $detector->process(new FeatureVector($features));
            $base = $base->modify('+1 minute');
        }

        // 25 stuck readings (tiny jitter)
        $found = false;
        for ($i = 0; $i < 25; $i++) {
            $jitter = (($i % 5 === 0) ? 0.0001 : (($i % 5 === 1) ? -0.0001 : 0.0));
            $features = $calc->compute(round(20.0 + $jitter, 6));
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $findings = $detector->process(new FeatureVector($features));
            foreach ($findings as $f) {
                if ($f->getFinding() === 'sensor_stuck' && $f->getState()->value === 'pending') {
                    $found = true;
                }
            }
            $base = $base->modify('+1 minute');
        }

        $this->assertTrue($found, 'sensor_stuck finding not triggered');
    }

    #[Test]
    public function detectsSignalSaturated(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SensorHealthDetector(upperLimit: 30.0);
        $base = new \DateTimeImmutable('2025-07-01T00:00:00Z');

        // 15 normal readings
        for ($i = 0; $i < 15; $i++) {
            $features = $calc->compute(20.0 + (($i % 3 === 0) ? 0.01 : -0.01));
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $detector->process(new FeatureVector($features));
            $base = $base->modify('+1 minute');
        }

        // 12 readings pinned at the upper limit → 12 of the 20-sample window saturated
        $found = false;
        for ($i = 0; $i < 12; $i++) {
            $features = $calc->compute(30.0);
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $findings = $detector->process(new FeatureVector($features));
            foreach ($findings as $f) {
                if ($f->getFinding() === 'signal_saturated' && $f->getState()->value === 'pending') {
                    $found = true;
                }
            }
            $base = $base->modify('+1 minute');
        }

        $this->assertTrue($found, 'signal_saturated finding not triggered');
    }

    #[Test]
    public function doesNotFlagSaturationBeforeThreshold(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SensorHealthDetector(upperLimit: 30.0);
        $base = new \DateTimeImmutable('2025-07-01T00:00:00Z');

        // 15 normal + only 5 at the limit — below the 12-sample saturation count
        for ($i = 0; $i < 15; $i++) {
            $features = $calc->compute(20.0 + (($i % 3 === 0) ? 0.01 : -0.01));
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $detector->process(new FeatureVector($features));
            $base = $base->modify('+1 minute');
        }
        for ($i = 0; $i < 5; $i++) {
            $features = $calc->compute(30.0);
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $findings = $detector->process(new FeatureVector($features));
            $base = $base->modify('+1 minute');
        }

        $this->assertCount(0, array_filter($findings, fn($f) => $f->getFinding() === 'signal_saturated'));
    }

    #[Test]
    public function detectsResolutionLoss(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SensorHealthDetector();
        $base = new \DateTimeImmutable('2025-07-01T00:00:00Z');

        // 40 fine-resolution readings (deltas of 0.01/0.02, never repeating)
        for ($i = 0; $i < 40; $i++) {
            $features = $calc->compute(20.0 + (($i % 3 === 0) ? 0.01 : -0.01));
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $detector->process(new FeatureVector($features));
            $base = $base->modify('+1 minute');
        }

        // 20 readings that repeat exactly — signal degraded to whole-degree steps
        $found = false;
        for ($i = 0; $i < 20; $i++) {
            $features = $calc->compute(20.0);
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $findings = $detector->process(new FeatureVector($features));
            foreach ($findings as $f) {
                if ($f->getFinding() === 'resolution_loss' && $f->getState()->value === 'pending') {
                    $found = true;
                }
            }
            $base = $base->modify('+1 minute');
        }

        $this->assertTrue($found, 'resolution_loss finding not triggered');
    }

    #[Test]
    public function doesNotFlagResolutionLossForChronicallyQuantizedSignal(): void
    {
        $calc = new FeatureCalculator();
        $detector = new SensorHealthDetector();
        $base = new \DateTimeImmutable('2025-07-01T00:00:00Z');

        // A signal that has always repeated values (e.g. a door sensor) is not
        // degraded — the baseline zero-fraction stays high and the gate blocks.
        for ($i = 0; $i < 60; $i++) {
            $features = $calc->compute(1.0);
            $features['sensor_id'] = 10;
            $features['datetime'] = $base->format('Y-m-d\TH:i:s\Z');
            $findings = $detector->process(new FeatureVector($features));
            $base = $base->modify('+1 minute');
        }

        $this->assertCount(0, array_filter($findings, fn($f) => $f->getFinding() === 'resolution_loss'));
    }
}
