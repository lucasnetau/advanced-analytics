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
use EdgeTelemetrics\AdvancedAnalytics\Stats;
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
use function min;
use function round;

/**
 * Rate of change detector — measures how fast a parameter changes and identifies acceleration.
 *
 * Compares instantaneous rate (derivative) against rolling baseline (stddev).
 * Tracks rate history to detect acceleration and deceleration.
 */
class RateOfChangeDetector implements DetectorInterface
{
    use TracksFindings;

    const float DEFAULT_RAPID_THRESHOLD = 3.0;
    const float DEFAULT_SLOW_THRESHOLD = 0.1;
    const int DEFAULT_RATE_WINDOW = 10;
    const float DEFAULT_ACCELERATION_FACTOR = 2.0;

    protected float $rapidThreshold;
    protected float $slowThreshold;
    protected int $rateWindow;
    protected float $accelerationFactor;

    /** @var float[] */
    protected array $rateHistory = [];

    public function __construct(
        float $rapidThreshold = self::DEFAULT_RAPID_THRESHOLD,
        float $slowThreshold = self::DEFAULT_SLOW_THRESHOLD,
        int $rateWindow = self::DEFAULT_RATE_WINDOW,
        float $accelerationFactor = self::DEFAULT_ACCELERATION_FACTOR,
    ) {
        $this->rapidThreshold = $rapidThreshold;
        $this->slowThreshold = $slowThreshold;
        $this->rateWindow = $rateWindow;
        $this->accelerationFactor = $accelerationFactor;
    }

    public static function requires(): array
    {
        return [Feature::DERIVATIVE, Feature::REGRESSION_SLOPE, Feature::STDDEV];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        $derivative = $features->getValue(Feature::DERIVATIVE);
        $stddev = $features->getValue(Feature::STDDEV);

        if ($derivative === null || $stddev === null) {
            return [];
        }

        $derivative = (float)$derivative;
        $stddev = (float)$stddev;
        $derivative = Stats::normalizeRate($derivative, $features->getValue(Feature::SAMPLE_INTERVAL));
        $normalizedRate = $stddev > 0.0 ? abs($derivative) / $stddev : 0.0;

        $this->rateHistory[] = $normalizedRate;
        if (count($this->rateHistory) > $this->rateWindow) {
            $this->rateHistory = array_slice($this->rateHistory, -$this->rateWindow);
        }

        return $this->advanceFindings(
            $this->detect($features),
            'rate_of_change',
            ['rapid_change', 'slow_change', 'increasing_rate', 'decreasing_rate'],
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
        $derivative = $features->getValue(Feature::DERIVATIVE);
        $stddev = $features->getValue(Feature::STDDEV);
        $slope = $features->getValue(Feature::REGRESSION_SLOPE);

        if ($derivative === null || $stddev === null) {
            return [];
        }

        $derivative = (float)$derivative;
        $stddev = (float)$stddev;
        $slope = $slope !== null ? (float)$slope : 0.0;
        $datetime = $features->getDatetime();

        $derivative = Stats::normalizeRate($derivative, $features->getValue(Feature::SAMPLE_INTERVAL));
        $normalizedRate = $stddev > 0.0 ? abs($derivative) / $stddev : 0.0;
        $active = [];

        // Rapid change
        if ($normalizedRate > $this->rapidThreshold) {
            $active[] = new AnalyticalFinding(
                detector: 'rate_of_change',
                finding: 'rapid_change',
                state: FindingState::PENDING,
                certainty: 1.0,
                strength: min(1.0, (float)round(($normalizedRate - $this->rapidThreshold) / $this->rapidThreshold, 2)),
                evidence: [new Evidence(Feature::DERIVATIVE, $derivative, 0.0, $this->rapidThreshold * $stddev)],
                severity: $normalizedRate > $this->rapidThreshold * 2 ? 2 : 1,
                datetime: $datetime,
                conditionActive: true,
            );
        }

        // Slow change (moving but sluggishly)
        if ($normalizedRate > 0.0 && $normalizedRate < $this->slowThreshold && abs($slope) > 0.0) {
            $active[] = new AnalyticalFinding(
                detector: 'rate_of_change',
                finding: 'slow_change',
                state: FindingState::PENDING,
                certainty: 1.0,
                strength: min(1.0, (float)round(1.0 - $normalizedRate / $this->slowThreshold, 2)),
                evidence: [new Evidence(Feature::DERIVATIVE, $derivative, 0.0, $this->slowThreshold * $stddev)],
                severity: 0,
                datetime: $datetime,
                conditionActive: true,
            );
        }

        // Acceleration / deceleration (needs enough history)
        if (count($this->rateHistory) >= $this->rateWindow) {
            $recentSlice = array_slice($this->rateHistory, -(int)($this->rateWindow / 2));
            $olderSlice = array_slice($this->rateHistory, 0, (int)($this->rateWindow / 2));

            $recentAvg = array_sum($recentSlice) / count($recentSlice);
            $olderAvg = array_sum($olderSlice) / count($olderSlice);

            if ($olderAvg > 0.001 && $recentAvg > $olderAvg * $this->accelerationFactor) {
                $active[] = new AnalyticalFinding(
                    detector: 'rate_of_change',
                    finding: 'increasing_rate',
                    state: FindingState::PENDING,
                    certainty: 1.0,
                    strength: min(1.0, (float)round(($recentAvg - $olderAvg) / $olderAvg, 2)),
                    evidence: [new Evidence(Feature::DERIVATIVE, $recentAvg, $olderAvg)],
                    severity: 1,
                    datetime: $datetime,
                    conditionActive: true,
                );
            }

            if ($olderAvg > 0.001 && $recentAvg < $olderAvg / $this->accelerationFactor) {
                $active[] = new AnalyticalFinding(
                    detector: 'rate_of_change',
                    finding: 'decreasing_rate',
                    state: FindingState::PENDING,
                    certainty: 1.0,
                    strength: min(1.0, (float)round(($olderAvg - $recentAvg) / $olderAvg, 2)),
                    evidence: [new Evidence(Feature::DERIVATIVE, $recentAvg, $olderAvg)],
                    severity: 0,
                    datetime: $datetime,
                    conditionActive: true,
                );
            }
        }

        return $active;
    }

    public function getState(): array
    {
        return [
            'rateHistory' => $this->rateHistory,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->rateHistory = $state['rateHistory'] ?? [];
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
