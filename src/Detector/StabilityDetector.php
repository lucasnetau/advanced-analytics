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
use function min;
use function round;

/**
 * Stability detector — determines whether a parameter has reached a stable operating state.
 *
 * A parameter is stable when: derivatives are small relative to normal variation
 * and no significant trend is present. Unstable when changing rapidly or trending.
 */
class StabilityDetector implements DetectorInterface
{
    use TracksFindings;

    const float DEFAULT_DERIVATIVE_FACTOR = 3.0;
    const float DEFAULT_R2_STABLE = 0.3;
    const float DEFAULT_R2_UNSTABLE = 0.5;
    const float DEFAULT_STDDEV_RATIO_UNSTABLE = 2.0;
    const int DEFAULT_CONFIRM_COUNT = 5;

    protected float $derivativeFactorThreshold;
    protected float $r2StableThreshold;
    protected float $r2UnstableThreshold;
    protected float $stddevRatioUnstable;
    protected int $confirmCount;

    protected int $stableCount = 0;
    protected int $unstableCount = 0;

    public function __construct(
        float $derivativeFactor = self::DEFAULT_DERIVATIVE_FACTOR,
        float $r2Stable = self::DEFAULT_R2_STABLE,
        float $r2Unstable = self::DEFAULT_R2_UNSTABLE,
        float $stddevRatioUnstable = self::DEFAULT_STDDEV_RATIO_UNSTABLE,
        int $confirmCount = self::DEFAULT_CONFIRM_COUNT,
    ) {
        $this->derivativeFactorThreshold = $derivativeFactor;
        $this->r2StableThreshold = $r2Stable;
        $this->r2UnstableThreshold = $r2Unstable;
        $this->stddevRatioUnstable = $stddevRatioUnstable;
        $this->confirmCount = $confirmCount;
    }

    public static function requires(): array
    {
        return [Feature::STDDEV, Feature::DERIVATIVE, Feature::REGRESSION_R2, Feature::NOISE, Feature::STDDEV_24H];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        $metrics = $this->classify($features);

        if ($metrics !== null) {
            if ($metrics['stable']) {
                $this->stableCount++;
                $this->unstableCount = 0;
            } elseif ($metrics['unstable']) {
                $this->unstableCount++;
                $this->stableCount = 0;
            }
        }

        return $this->advanceFindings(
            $this->detect($features, $metrics),
            'stability',
            ['stable', 'unstable'],
            $features->getDatetime(),
        );
    }

    public function evaluate(FeatureVector $features): array
    {
        return $this->detect($features, $this->classify($features));
    }

    /**
     * @return array{stable: bool, unstable: bool, derivMagnitude: float, noiseRatio: float, r2: float}|null
     */
    private function classify(FeatureVector $features): ?array
    {
        $stddev = $features->getValue(Feature::STDDEV);
        $derivative = $features->getValue(Feature::DERIVATIVE);
        $r2 = $features->getValue(Feature::REGRESSION_R2);
        $noise = $features->getValue(Feature::NOISE);
        $stddev24h = $features->getValue(Feature::STDDEV_24H);

        if ($stddev === null || $derivative === null || $r2 === null) {
            return null;
        }

        $stddev = (float)$stddev;
        $r2 = (float)$r2;
        $derivative = Stats::normalizeRate((float)$derivative, $features->getValue(Feature::SAMPLE_INTERVAL));
        $derivMagnitude = $stddev > 0.0 ? abs($derivative) / $stddev : 0.0;
        $noiseRatio = ($noise !== null && $stddev24h !== null && (float)$stddev24h > 0.0)
            ? (float)$noise / (float)$stddev24h
            : 1.0;

        return [
            'stable' => $derivMagnitude < $this->derivativeFactorThreshold
                && $r2 < $this->r2StableThreshold
                && $noiseRatio < $this->stddevRatioUnstable,
            'unstable' => $r2 >= $this->r2UnstableThreshold
                || $derivMagnitude > $this->derivativeFactorThreshold * 2
                || $noiseRatio > $this->stddevRatioUnstable,
            'derivMagnitude' => $derivMagnitude,
            'noiseRatio' => $noiseRatio,
            'r2' => $r2,
        ];
    }

    /**
     * @param array{stable: bool, unstable: bool, derivMagnitude: float, noiseRatio: float, r2: float}|null $metrics
     * @return AnalyticalFinding[]
     */
    private function detect(FeatureVector $features, ?array $metrics): array
    {
        if ($metrics === null) {
            return [];
        }

        $derivMagnitude = $metrics['derivMagnitude'];
        $r2 = $metrics['r2'];
        $datetime = $features->getDatetime();

        $active = [];

        if ($this->stableCount >= $this->confirmCount) {
            $active[] = new AnalyticalFinding(
                detector: 'stability',
                finding: 'stable',
                state: FindingState::PENDING,
                certainty: min(1.0, (float)round($this->stableCount / ($this->confirmCount * 3), 2)),
                strength: min(1.0, (float)round(1.0 - max($derivMagnitude / $this->derivativeFactorThreshold, $r2), 2)),
                evidence: [
                    new Evidence(Feature::DERIVATIVE, $derivMagnitude, 0.0, $this->derivativeFactorThreshold),
                    new Evidence(Feature::REGRESSION_R2, $r2, null, $this->r2StableThreshold),
                ],
                severity: 0,
                datetime: $datetime,
                conditionActive: true,
            );
        }

        if ($this->unstableCount >= $this->confirmCount) {
            $active[] = new AnalyticalFinding(
                detector: 'stability',
                finding: 'unstable',
                state: FindingState::PENDING,
                certainty: min(1.0, (float)round($this->unstableCount / ($this->confirmCount * 3), 2)),
                strength: min(1.0, (float)round(max($r2, $derivMagnitude / ($this->derivativeFactorThreshold * 2)), 2)),
                evidence: [
                    new Evidence(Feature::DERIVATIVE, $derivMagnitude, 0.0, $this->derivativeFactorThreshold * 2),
                    new Evidence(Feature::REGRESSION_R2, $r2, null, $this->r2UnstableThreshold),
                ],
                severity: $r2 > 0.7 ? 2 : 1,
                datetime: $datetime,
                conditionActive: true,
            );
        }

        return $active;
    }

    public function getState(): array
    {
        return [
            'stableCount' => $this->stableCount,
            'unstableCount' => $this->unstableCount,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->stableCount = $state['stableCount'] ?? 0;
        $this->unstableCount = $state['unstableCount'] ?? 0;
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
