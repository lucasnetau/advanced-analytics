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
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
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
    use TracksFindings;

    const float RESIDUAL_THRESHOLD = 2.0;

    public static function requires(): array
    {
        return [Feature::RAW, Feature::REGRESSION_SLOPE, Feature::STDDEV, Feature::MEAN];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        return $this->advanceFindings(
            $this->detect($features),
            'forecast',
            ['forecast_deviation_high', 'forecast_deviation_low'],
            $features->getDatetime(),
        );
    }

    public function evaluate(FeatureVector $features): array
    {
        return $this->detect($features);
    }

    /**
     * @return AnalyticalFinding[]
     */
    private function detect(FeatureVector $features): array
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

        $interval = $features->getValue(Feature::SAMPLE_INTERVAL);
        $forecast = $mean + $slope * ($interval !== null ? (float)$interval : 1.0);
        $residualStdDev = ($raw - $forecast) / $stdDev;
        $datetime = $features->getDatetime();
        $active = [];

        if ($residualStdDev > self::RESIDUAL_THRESHOLD) {
            $active[] = new AnalyticalFinding(
                detector: 'forecast', finding: 'forecast_deviation_high', state: FindingState::PENDING,
                certainty: min(1.0, (float)round(abs($residualStdDev) / (self::RESIDUAL_THRESHOLD * 2), 2)),
                strength: min(1.0, (float)round(($residualStdDev - self::RESIDUAL_THRESHOLD) / (self::RESIDUAL_THRESHOLD * 2), 2)),
                evidence: [new Evidence(Feature::RAW, $raw, $forecast, $forecast + $stdDev * self::RESIDUAL_THRESHOLD)],
                severity: $residualStdDev > self::RESIDUAL_THRESHOLD * 3 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        if ($residualStdDev < -self::RESIDUAL_THRESHOLD) {
            $active[] = new AnalyticalFinding(
                detector: 'forecast', finding: 'forecast_deviation_low', state: FindingState::PENDING,
                certainty: min(1.0, (float)round(abs($residualStdDev) / (self::RESIDUAL_THRESHOLD * 2), 2)),
                strength: min(1.0, (float)round((- $residualStdDev - self::RESIDUAL_THRESHOLD) / (self::RESIDUAL_THRESHOLD * 2), 2)),
                evidence: [new Evidence(Feature::RAW, $raw, $forecast, $forecast - $stdDev * self::RESIDUAL_THRESHOLD)],
                severity: $residualStdDev < -self::RESIDUAL_THRESHOLD * 3 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        return $active;
    }

    public function getState(): array { return ['findingState' => $this->findingStateToArray()]; }
    public function restoreState(array $state): void { $this->restoreFindingState($state['findingState'] ?? []); }
}
