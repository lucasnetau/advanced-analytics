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
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class FeatureCalculatorTest extends TestCase
{
    public static function nonFiniteValues(): array
    {
        return [
            'nan' => [NAN],
            'positive infinity' => [INF],
            'negative infinity' => [-INF],
        ];
    }

    #[Test]
    #[DataProvider('nonFiniteValues')]
    public function nonFiniteInputYieldsUnavailableFeatures(float $bad): void
    {
        $calc = new FeatureCalculator();
        $features = $calc->compute($bad);

        foreach (Feature::cases() as $feature) {
            self::assertNull($features[$feature->value], "{$feature->value} must be unavailable");
        }
    }

    #[Test]
    #[DataProvider('nonFiniteValues')]
    public function nonFiniteInputDoesNotEnterRollingState(float $bad): void
    {
        $calc = new FeatureCalculator();
        for ($i = 0; $i < 5; $i++) {
            $calc->compute(10.0);
        }
        $before = $calc->jsonSerialize();

        $calc->compute($bad);

        self::assertSame($before, $calc->jsonSerialize(), 'Bad samples must not mutate calculator state');
    }

    #[Test]
    public function streamRecoversAfterRejectedSample(): void
    {
        $calc = new FeatureCalculator();
        $calc->compute(NAN);
        $features = $calc->compute(12.5);

        self::assertSame(12.5, $features[Feature::RAW->value]);
        self::assertSame(12.5, $features[Feature::EMA->value]);
    }

    #[Test]
    public function corruptRestoredStateIsRejected(): void
    {
        $calc = new FeatureCalculator();
        $calc->compute(10.0);

        $this->expectException(\RuntimeException::class);
        $calc->restoreState(['values' => [1.0, NAN]]);
    }

    #[Test]
    public function stateRoundTrips(): void
    {
        $calc = new FeatureCalculator();
        for ($i = 0; $i < 30; $i++) {
            $calc->compute(10.0 + $i * 0.1);
        }

        $restored = new FeatureCalculator();
        $restored->restoreState($calc->jsonSerialize());

        self::assertSame(
            $calc->compute(20.0),
            $restored->compute(20.0),
        );
    }

    #[Test]
    public function vectorMetadataIncludesSensorAndObservationTime(): void
    {
        $vector = new FeatureVector([
            'raw' => 4.2,
            'sensor_id' => 'fridge-1',
            'datetime' => '2026-09-23T22:46:34+00:00',
        ]);

        $metadata = $vector->toMetadataArray();

        self::assertSame('fridge-1', $metadata['sensor_id']);
        self::assertSame('2026-09-23T22:46:34+00:00', $metadata['datetime']);
        self::assertSame(4.2, $metadata[Feature::RAW->value]['value']);
        self::assertSame(FeatureValue::QUALITY_COMPUTED, $metadata[Feature::RAW->value]['quality']);
        self::assertSame('2026-09-23T22:46:34+00:00', $metadata[Feature::RAW->value]['timestamp']);
    }
}
