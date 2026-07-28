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
    const float DEFAULT_ALLOWANCE_FACTOR = 0.5;
    const float DEFAULT_THRESHOLD_FACTOR = 5.0;

    protected float $allowanceFactor;
    protected float $thresholdFactor;
    protected float $positiveCusum = 0.0;
    protected float $negativeCusum = 0.0;
    protected array $seenFindings = [];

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
        return true;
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

        return $this->evaluate($features);
    }

    public function evaluate(FeatureVector $features): array
    {
        $mean = $features->getValue(Feature::MEAN_24H);
        $stdDev = $features->getValue(Feature::STDDEV_24H);

        if ($mean === null || $stdDev === null) {
            return [];
        }

        $stdDev = (float)$stdDev;
        $threshold = $this->thresholdFactor * $stdDev;
        $results = [];
        $datetime = $features->getDatetime();
        $activeFindings = [];

        // Positive CUSUM
        if ($this->positiveCusum > $threshold) {
            $excess = ($this->positiveCusum - $threshold) / ($stdDev ?: 1.0);
            $results[] = new AnalyticalFinding(
                detector: 'cusum', finding: 'positive_cusum', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, max(0.0, (float)round($excess / 5.0, 2))),
                evidence: [new Evidence(Feature::RAW, $this->positiveCusum, (float)$mean, $threshold)],
                severity: $this->positiveCusum > $threshold * 1.5 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'positive_cusum';
        } elseif (isset($this->seenFindings['positive_cusum'])) {
            $results[] = new AnalyticalFinding(
                detector: 'cusum', finding: 'positive_cusum', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        // Negative CUSUM
        if ($this->negativeCusum > $threshold) {
            $excess = ($this->negativeCusum - $threshold) / ($stdDev ?: 1.0);
            $results[] = new AnalyticalFinding(
                detector: 'cusum', finding: 'negative_cusum', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, max(0.0, (float)round($excess / 5.0, 2))),
                evidence: [new Evidence(Feature::RAW, $this->negativeCusum, (float)$mean, $threshold)],
                severity: $this->negativeCusum > $threshold * 1.5 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'negative_cusum';
        } elseif (isset($this->seenFindings['negative_cusum'])) {
            $results[] = new AnalyticalFinding(
                detector: 'cusum', finding: 'negative_cusum', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        $this->seenFindings += array_flip($activeFindings);
        return $results;
    }

    public function getState(): array
    {
        return [
            'positiveCusum' => $this->positiveCusum,
            'negativeCusum' => $this->negativeCusum,
            'seenFindings' => array_keys($this->seenFindings),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->positiveCusum = $state['positiveCusum'] ?? 0.0;
        $this->negativeCusum = $state['negativeCusum'] ?? 0.0;
        $this->seenFindings = array_flip($state['seenFindings'] ?? []);
    }
}
