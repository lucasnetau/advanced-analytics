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

use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Measurement;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MeasurementTest extends TestCase
{
    private const string START = '2026-09-23 12:00:00';

    /**
     * @param array<int, float> $values
     * @return array<int, array<string, mixed>>
     */
    private function feed(
        FeatureCalculator $calc,
        array $values,
        int $stepSeconds = 60,
        string $quality = 'computed',
        int $startOffsetSeconds = 0,
    ): array {
        $out = [];
        $base = (new \DateTimeImmutable(self::START, new \DateTimeZone('UTC')))
            ->modify('+' . $startOffsetSeconds . ' seconds');
        foreach ($values as $index => $value) {
            $measurement = new Measurement(
                sensorId: 'm-1',
                observedAt: $base->modify('+' . ($index * $stepSeconds) . ' seconds'),
                value: $value,
                quality: $quality,
                sequence: $index + 1,
            );
            $out[] = $calc->computeMeasurement($measurement);
        }
        return $out;
    }

    #[Test]
    public function measurementRejectsUnknownQuality(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Measurement('m', new \DateTimeImmutable('@0'), 1.0, 'guessed');
    }

    #[Test]
    public function measurementRejectsNonFiniteValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Measurement('m', new \DateTimeImmutable('@0'), NAN);
    }

    #[Test]
    public function sampleIntervalIsReportedInSeconds(): void
    {
        $calc = new FeatureCalculator();
        $features = $this->feed($calc, [1.0, 2.0, 3.0], 90);

        self::assertNull($features[0][Feature::SAMPLE_INTERVAL->value]);
        self::assertSame(90.0, $features[1][Feature::SAMPLE_INTERVAL->value]);
        self::assertSame(90.0, $features[2][Feature::SAMPLE_INTERVAL->value]);
    }

    #[Test]
    public function sameValuesAtDifferentIntervalsGiveComparablePerSecondRates(): void
    {
        $fast = new FeatureCalculator();
        $fastFeatures = $this->feed($fast, [10.0, 10.2, 10.4, 10.6, 10.8, 11.0], 60);

        $slow = new FeatureCalculator();
        $slowFeatures = $this->feed($slow, [10.0, 10.4, 10.8, 11.2, 11.6, 12.0], 120);

        $fastRate = $fastFeatures[1][Feature::DERIVATIVE->value] * 60;
        $slowRate = $slowFeatures[1][Feature::DERIVATIVE->value] * 120;

        self::assertEqualsWithDelta($fastRate, $slowRate, 0.0005, 'Both streams rise 0.2 °C per minute');
    }

    #[Test]
    public function largeGapResetsShortTermStateAndIsFlagged(): void
    {
        $calc = new FeatureCalculator();
        $calc->setMaxGapSeconds(600.0);
        $this->feed($calc, [10.0, 10.1, 10.2, 10.3], 60);

        $features = $this->feed($calc, [40.0], 60, 'computed', 3660);

        self::assertSame(1, $features[0][Feature::GAP_RESET->value]);
        self::assertNull($features[0][Feature::DERIVATIVE->value], 'A 1h gap is not a normal small derivative');
        self::assertNull($features[0][Feature::SAMPLE_INTERVAL->value]);
    }

    #[Test]
    public function warmupClearsOnceEnoughHistoryAccumulates(): void
    {
        $calc = new FeatureCalculator();
        $calc->setWarmup(3, 300.0);

        $features = $this->feed($calc, [10.0, 10.0, 10.0, 10.0, 10.0, 10.0, 10.0, 10.0], 60);

        self::assertSame(1, $features[0][Feature::WARMUP->value]);
        self::assertSame(1, $features[2][Feature::WARMUP->value]);
        self::assertSame(0, $features[5][Feature::WARMUP->value], '300s of history ends warm-up');
        self::assertTrue($calc->isBaselineReady());
    }

    #[Test]
    public function nonComputedQualityDoesNotLearn(): void
    {
        $calc = new FeatureCalculator();
        $this->feed($calc, [10.0, 10.0, 10.0, 10.0, 10.0], 60);

        $features = $this->feed($calc, [99.0], 60, Measurement::QUALITY_INTERPOLATED, 300);
        $raw = $features[0][Feature::RAW->value];

        self::assertSame(99.0, $raw, 'The value is still scored');
        self::assertNotSame(99.0, $features[0][Feature::MEAN_24H->value], 'but never enters the baseline');
    }

    #[Test]
    public function outOfOrderMeasurementIsRejected(): void
    {
        $calc = new FeatureCalculator();
        $this->feed($calc, [10.0, 10.0], 60);

        $this->expectException(\InvalidArgumentException::class);
        $calc->computeMeasurement(new Measurement(
            'm-1',
            new \DateTimeImmutable('2026-09-23 11:00:00', new \DateTimeZone('UTC')),
            10.0,
        ));
    }

    #[Test]
    public function duplicateSequenceAtSameInstantIsRejected(): void
    {
        $calc = new FeatureCalculator();
        $at = new \DateTimeImmutable(self::START, new \DateTimeZone('UTC'));

        $calc->computeMeasurement(new Measurement('m', $at, 1.0, 'computed', 1));
        $calc->computeMeasurement(new Measurement('m', $at, 2.0, 'computed', 2));

        $this->expectException(\InvalidArgumentException::class);
        $calc->computeMeasurement(new Measurement('m', $at, 3.0, 'computed', 2));
    }

    #[Test]
    public function timeAndSampleModesCannotBeMixed(): void
    {
        $calc = new FeatureCalculator();
        $calc->compute(1.0);

        $this->expectException(\RuntimeException::class);
        $calc->computeMeasurement(new Measurement(
            'm',
            new \DateTimeImmutable(self::START, new \DateTimeZone('UTC')),
            1.0,
        ));
    }

    #[Test]
    public function timeModeStateRestoresIntoTimeModeOnly(): void
    {
        $calc = new FeatureCalculator();
        $this->feed($calc, [10.0, 10.5, 11.0, 11.5, 12.0], 60);
        $state = $calc->jsonSerialize();

        $restored = new FeatureCalculator();
        $restored->restoreState($state);
        $afterRestore = $this->feed($restored, [12.5, 13.0], 60, 'computed', 300);

        $reference = new FeatureCalculator();
        $uninterrupted = $this->feed($reference, [10.0, 10.5, 11.0, 11.5, 12.0, 12.5, 13.0], 60);

        self::assertSame(
            array_slice($uninterrupted, 5),
            array_slice($afterRestore, 0),
            'Restored calculator must continue exactly as the uninterrupted one',
        );

        $sampleMode = new FeatureCalculator();
        $sampleMode->compute(1.0);
        $this->expectException(\RuntimeException::class);
        $sampleMode->restoreState($state);
    }

    #[Test]
    public function baselineWindowIsBoundedByDurationInTimeMode(): void
    {
        $calc = new FeatureCalculator();

        for ($i = 0; $i < 40; $i++) {
            $calc->computeMeasurement(new Measurement(
                'm',
                (new \DateTimeImmutable(self::START, new \DateTimeZone('UTC')))->modify('-' . (48 - $i) . ' hours'),
                5.0,
            ));
        }
        for ($i = 0; $i < 10; $i++) {
            $calc->computeMeasurement(new Measurement(
                'm',
                (new \DateTimeImmutable(self::START, new \DateTimeZone('UTC')))->modify('+' . $i . ' hours'),
                20.0,
            ));
        }

        $buffer = $calc->jsonSerialize()['baselineBuffer'];
        self::assertLessThanOrEqual(25, count($buffer), 'Values older than 24h are evicted');
        self::assertSame(20.0, end($buffer));
    }
}
