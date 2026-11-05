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
use EdgeTelemetrics\AdvancedAnalytics\Features\LevelSignal;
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
        return $this->advanceFindings($this->detect($features), 'drift', ['baseline_drifting'], $features->getDatetime());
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
        $signal = LevelSignal::fromVector($features);
        if ($signal === null) {
            return [];
        }

        $datetime = $features->getDatetime();
        $active = [];

        if ($signal->residualMode) {
            // The cycle model already removed the expected level, so drift is
            // measured in robust residual units rather than relative to a mean.
            $absDeviation = abs($signal->value) / $signal->stdDev;
            $observed = $signal->value;
            $expected = 0.0;
            $feature = Feature::RESIDUAL;
        } else {
            $mean = $features->getValue(Feature::MEAN);
            if ($mean === null || $signal->mean == 0.0 || $signal->stdDev == 0.0) {
                return [];
            }
            $absDeviation = abs(((float)$mean - $signal->mean) / abs($signal->mean));
            $observed = (float)$mean;
            $expected = $signal->mean;
            $feature = Feature::MEAN;
        }

        if ($absDeviation <= self::DRIFT_THRESHOLD) {
            return [];
        }

        $active[] = new AnalyticalFinding(
            detector: 'drift', finding: 'baseline_drifting', state: FindingState::PENDING,
            certainty: min(1.0, (float)round($absDeviation / (self::DRIFT_THRESHOLD * 3), 2)),
            strength: min(1.0, (float)round($absDeviation / (self::DRIFT_THRESHOLD * 5), 2)),
            evidence: [
                new Evidence($feature, $observed, $expected, $expected + $signal->stdDev * 2, context: [
                    'signal' => $signal->residualMode ? 'phase_residual' : 'raw_level',
                ]),
            ],
            severity: $absDeviation > self::DRIFT_THRESHOLD * 3 ? 2 : 1,
            datetime: $datetime, conditionActive: true,
        );

        return $active;
    }

    public function getState(): array { return ['findingState' => $this->findingStateToArray()]; }
    public function restoreState(array $state): void { $this->restoreFindingState($state['findingState'] ?? []); }
}
