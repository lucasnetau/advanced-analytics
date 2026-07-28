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

use EdgeTelemetrics\AdvancedAnalytics\Detector\DetectorInterface;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;

trait DetectorTestHelper
{
    /**
     * Feed measurements through FeatureCalculator → detector, return keyed findings.
     *
     * @param array<int, array{sensor_id: int, datetime: string, value: float}> $measurements
     * @return array<string, AnalyticalFinding>  key = "finding:state"
     */
    private static function feedMeasurements(
        FeatureCalculator $calc,
        DetectorInterface $detector,
        array $measurements,
    ): array {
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

    /**
     * Assert a finding:state was emitted, return the AnalyticalFinding.
     */
    private static function assertFinding(
        array $findings,
        string $key,
    ): AnalyticalFinding {
        \PHPUnit\Framework\Assert::assertTrue(
            isset($findings[$key]),
            "Expected finding '{$key}' was not triggered",
        );
        return $findings[$key];
    }

    /**
     * Assert a finding:state was NOT emitted.
     */
    private static function assertNoFinding(
        array $findings,
        string $key,
    ): void {
        \PHPUnit\Framework\Assert::assertFalse(
            isset($findings[$key]),
            "Finding '{$key}' should not have been triggered",
        );
    }
}
