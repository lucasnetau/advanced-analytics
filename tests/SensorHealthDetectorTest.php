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
}
