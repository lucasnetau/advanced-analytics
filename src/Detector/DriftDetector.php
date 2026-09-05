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
use function abs;
use function min;
use function round;

/**
 * Drift detector — detects long-term baseline movement.
 *
 * Compares short-term mean against long-term baseline mean.
 * Sustained offset indicates sensor calibration drift or gradual efficiency loss.
 *
 * Stateless.
 */
class DriftDetector implements DetectorInterface
{
    use TracksFindings;

    const float DRIFT_THRESHOLD = 0.02;

    public static function requires(): array
    {
        return [Feature::MEAN, Feature::MEAN_24H, Feature::STDDEV_24H];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        return $this->evaluate($features);
    }

    public function evaluate(FeatureVector $features): array
    {
        $mean = $features->getValue(Feature::MEAN);
        $mean24h = $features->getValue(Feature::MEAN_24H);
        $stdDev24h = $features->getValue(Feature::STDDEV_24H);

        if ($mean === null || $mean24h === null || $stdDev24h === null) {
            return [];
        }

        $mean = (float)$mean;
        $mean24h = (float)$mean24h;
        $stdDev24h = (float)$stdDev24h;

        if ($mean24h == 0.0 || $stdDev24h == 0.0) {
            return [];
        }

        $deviation = ($mean - $mean24h) / abs($mean24h);
        $absDeviation = abs($deviation);
        $datetime = $features->getDatetime();
        $active = [];

        if ($absDeviation > self::DRIFT_THRESHOLD) {
            $active[] = new AnalyticalFinding(
                detector: 'drift', finding: 'baseline_drifting', state: FindingState::PENDING,
                certainty: min(1.0, (float)round($absDeviation / (self::DRIFT_THRESHOLD * 3), 2)),
                strength: min(1.0, (float)round($absDeviation / (self::DRIFT_THRESHOLD * 5), 2)),
                evidence: [new Evidence(Feature::MEAN, $mean, $mean24h, $mean24h + $stdDev24h * 2), new Evidence(Feature::MEAN_24H, $mean24h)],
                severity: $absDeviation > self::DRIFT_THRESHOLD * 3 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        return $this->advanceFindings($active, 'drift', ['baseline_drifting'], $datetime);
    }

    public function getState(): array { return ['findingState' => $this->findingStateToArray()]; }
    public function restoreState(array $state): void { $this->restoreFindingState($state['findingState'] ?? []); }
}
