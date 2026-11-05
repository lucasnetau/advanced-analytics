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

use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\Evidence;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
use function abs;
use function array_slice;
use function array_sum;
use function count;
use function max;
use function min;
use function round;

/**
 * Step detector — detects sudden level shifts in the signal.
 *
 * Compares mean of first half vs second half of a fixed-size buffer.
 * Maintains a circular buffer of recent readings.
 */
class StepDetector implements DetectorInterface
{
    use TracksFindings;

    const int BUFFER_SIZE = 20;
    const int HALF_BUFFER = 10;
    const float STEP_THRESHOLD_STDDEV = 3.0;
    const float STEP_THRESHOLD_ABSOLUTE = 0.1;

    /** @var float[] */
    protected array $buffer = [];

    public static function requires(): array
    {
        return [Feature::RAW];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        if ($raw === null) {
            return [];
        }

        $this->buffer[] = (float)$raw;
        if (count($this->buffer) > self::BUFFER_SIZE) {
            $this->buffer = array_slice($this->buffer, -self::BUFFER_SIZE);
        }

        return $this->advanceFindings(
            $this->detect($features),
            'step',
            ['step_increase', 'step_decrease'],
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
        if (count($this->buffer) < self::BUFFER_SIZE) {
            return [];
        }

        $datetime = $features->getDatetime();
        $firstHalf = array_slice($this->buffer, 0, self::HALF_BUFFER);
        $secondHalf = array_slice($this->buffer, self::HALF_BUFFER);

        $mean1 = array_sum($firstHalf) / count($firstHalf);
        $mean2 = array_sum($secondHalf) / count($secondHalf);

        $stepSize = $mean2 - $mean1;
        $absStep = abs($stepSize);

        $localStdDev = FeatureCalculator::calculateStdDev($firstHalf, 6) ?? 0.0;
        $threshold = max(self::STEP_THRESHOLD_ABSOLUTE, $localStdDev * self::STEP_THRESHOLD_STDDEV);

        $active = [];
        if ($absStep >= $threshold) {
            $finding = $stepSize > 0 ? 'step_increase' : 'step_decrease';
            $active[] = new AnalyticalFinding(
                detector: 'step', finding: $finding, state: FindingState::PENDING,
                certainty: min(1.0, (float)round($absStep / ($threshold * 2), 2)),
                strength: min(1.0, (float)round($absStep / ($threshold * 3), 2)),
                evidence: [new Evidence(Feature::RAW, $mean2, $mean1, $threshold)],
                severity: $absStep > $threshold * 2 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        return $active;
    }

    public function getState(): array
    {
        return ['buffer' => $this->buffer, 'findingState' => $this->findingStateToArray()];
    }

    public function restoreState(array $state): void
    {
        $this->buffer = $state['buffer'] ?? [];
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
