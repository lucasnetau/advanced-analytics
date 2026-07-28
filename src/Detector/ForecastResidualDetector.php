<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics\Detector;

use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\Evidence;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use function min;
use function round;

/**
 * Forecast residual detector — compares actual values against linear forecast.
 *
 * Uses regression slope and mean to forecast next value, then flags large residuals.
 *
 * Stateless.
 */
class ForecastResidualDetector implements DetectorInterface
{
    const float RESIDUAL_THRESHOLD = 2.0;

    public static function requires(): array
    {
        return [Feature::RAW, Feature::REGRESSION_SLOPE, Feature::STDDEV, Feature::MEAN];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return true;
    }

    protected array $seenFindings = [];

    public function process(FeatureVector $features): array
    {
        return $this->evaluate($features);
    }

    public function evaluate(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        $slope = $features->getValue(Feature::REGRESSION_SLOPE);
        $stdDev = $features->getValue(Feature::STDDEV);
        $mean = $features->getValue(Feature::MEAN);

        if ($raw === null || $slope === null || $stdDev === null || $mean === null) {
            return [];
        }

        $raw = (float)$raw;
        $slope = (float)$slope;
        $stdDev = (float)$stdDev;
        $mean = (float)$mean;

        if ($stdDev <= 0.0) {
            return [];
        }

        $forecast = $mean + $slope;
        $residualStdDev = ($raw - $forecast) / $stdDev;
        $datetime = $features->getDatetime();
        $results = [];
        $activeFindings = [];

        // High residual
        if ($residualStdDev > self::RESIDUAL_THRESHOLD) {
            $results[] = new AnalyticalFinding(
                detector: 'forecast', finding: 'forecast_deviation_high', state: FindingState::PENDING,
                certainty: min(1.0, (float)round(abs($residualStdDev) / (self::RESIDUAL_THRESHOLD * 2), 2)),
                strength: min(1.0, (float)round(($residualStdDev - self::RESIDUAL_THRESHOLD) / (self::RESIDUAL_THRESHOLD * 2), 2)),
                evidence: [new Evidence(Feature::RAW, $raw, $forecast, $forecast + $stdDev * self::RESIDUAL_THRESHOLD)],
                severity: $residualStdDev > self::RESIDUAL_THRESHOLD * 3 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'forecast_deviation_high';
        } elseif (isset($this->seenFindings['forecast_deviation_high'])) {
            $results[] = new AnalyticalFinding(
                detector: 'forecast', finding: 'forecast_deviation_high', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        // Low residual
        if ($residualStdDev < -self::RESIDUAL_THRESHOLD) {
            $results[] = new AnalyticalFinding(
                detector: 'forecast', finding: 'forecast_deviation_low', state: FindingState::PENDING,
                certainty: min(1.0, (float)round(abs($residualStdDev) / (self::RESIDUAL_THRESHOLD * 2), 2)),
                strength: min(1.0, (float)round((- $residualStdDev - self::RESIDUAL_THRESHOLD) / (self::RESIDUAL_THRESHOLD * 2), 2)),
                evidence: [new Evidence(Feature::RAW, $raw, $forecast, $forecast - $stdDev * self::RESIDUAL_THRESHOLD)],
                severity: $residualStdDev < -self::RESIDUAL_THRESHOLD * 3 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'forecast_deviation_low';
        } elseif (isset($this->seenFindings['forecast_deviation_low'])) {
            $results[] = new AnalyticalFinding(
                detector: 'forecast', finding: 'forecast_deviation_low', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        $this->seenFindings += array_flip($activeFindings);
        return $results;
    }

    public function getState(): array { return ['seenFindings' => array_keys($this->seenFindings)]; }
    public function restoreState(array $state): void { $this->seenFindings = array_flip($state['seenFindings'] ?? []); }
}
