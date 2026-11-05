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
use function max;
use function min;
use function round;

/**
 * CUSUM detector — detects small persistent shifts via cumulative sums.
 *
 * Maintains positive and negative cumulative sum accumulators.
 * Each new reading updates both accumulators.
 */
class CUSUMDetector implements DetectorInterface
{
    use TracksFindings;

    const float DEFAULT_ALLOWANCE_FACTOR = 0.5;
    const float DEFAULT_THRESHOLD_FACTOR = 5.0;

    protected float $allowanceFactor;
    protected float $thresholdFactor;
    protected float $positiveCusum = 0.0;
    protected float $negativeCusum = 0.0;

    public function __construct(float $allowanceFactor = self::DEFAULT_ALLOWANCE_FACTOR, float $thresholdFactor = self::DEFAULT_THRESHOLD_FACTOR)
    {
        $this->allowanceFactor = $allowanceFactor;
        $this->thresholdFactor = $thresholdFactor;
    }

    public static function requires(): array
    {
        return [Feature::RAW, Feature::MEAN_24H, Feature::STDDEV_24H];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        $mean = $features->getValue(Feature::MEAN_24H);
        $stdDev = $features->getValue(Feature::STDDEV_24H);

        if ($raw === null || $mean === null || $stdDev === null) {
            return [];
        }

        $raw = (float)$raw;
        $mean = (float)$mean;
        $stdDev = (float)$stdDev;

        $allowance = $this->allowanceFactor * $stdDev;
        $rawMinusTarget = $raw - $mean;

        $this->positiveCusum = max(0.0, $this->positiveCusum + $rawMinusTarget - $allowance);
        $this->negativeCusum = max(0.0, $this->negativeCusum - $rawMinusTarget - $allowance);

        return $this->advanceFindings($this->detect($features), 'cusum', ['positive_cusum', 'negative_cusum'], $features->getDatetime());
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

        $mean = $signal->mean;
        $stdDev = $signal->stdDev;
        $threshold = $this->thresholdFactor * $stdDev;
        $datetime = $features->getDatetime();
        $active = [];

        if ($this->positiveCusum > $threshold) {
            $excess = ($this->positiveCusum - $threshold) / ($stdDev ?: 1.0);
            $active[] = new AnalyticalFinding(
                detector: 'cusum', finding: 'positive_cusum', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, max(0.0, (float)round($excess / 5.0, 2))),
                evidence: [new Evidence(Feature::CUSUM, $this->positiveCusum, $mean, $threshold, context: ['direction' => 'positive'])],
                severity: $this->positiveCusum > $threshold * 1.5 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        if ($this->negativeCusum > $threshold) {
            $excess = ($this->negativeCusum - $threshold) / ($stdDev ?: 1.0);
            $active[] = new AnalyticalFinding(
                detector: 'cusum', finding: 'negative_cusum', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, max(0.0, (float)round($excess / 5.0, 2))),
                evidence: [new Evidence(Feature::CUSUM, $this->negativeCusum, $mean, $threshold, context: ['direction' => 'negative'])],
                severity: $this->negativeCusum > $threshold * 1.5 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        return $active;
    }

    public function getState(): array
    {
        return [
            'positiveCusum' => $this->positiveCusum,
            'negativeCusum' => $this->negativeCusum,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->positiveCusum = $state['positiveCusum'] ?? 0.0;
        $this->negativeCusum = $state['negativeCusum'] ?? 0.0;
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
